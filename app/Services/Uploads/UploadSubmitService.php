<?php

namespace App\Services\Uploads;

use App\Enums\MediaPurpose;
use App\Http\Requests\Uploads\SubmitUploadsRequest;
use App\Models\Media;
use App\Models\UploadSubmitRequest;
use App\Models\User;
use App\Services\Media\AccountStorageQuota;
use App\Services\Media\MediaDuplicateService;
use App\Services\Uploads\Destinations\LockedDestination;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Submit: send the owner's uploads to their destination and apply its
 * privacy, all or nothing (docs/media/upload-draft-review.md, "Submit").
 *
 * One transaction locks the account, then the event, then the media rows in
 * id order, as reservation and completion do. Every row is checked before
 * any is changed. A row already submitted in this batch to this destination
 * is a success, and each call's request id replays its recorded result, so a
 * retried or concurrent call never applies twice. Storage work (an Event
 * review exemption's reviewed copy) runs after the transaction commits.
 *
 * What each destination kind locks, refuses and does with a file is its
 * strategy's (App\Services\Uploads\Destinations); this class is the order.
 */
class UploadSubmitService
{
    public function __construct(
        private readonly AccountStorageQuota $quota,
        private readonly MediaDuplicateService $duplicates,
        private readonly UploadBatches $batches,
        private readonly UploadReuse $reuse,
    ) {}

    /**
     * @return array{upload_batch: string, request_id: string, destination: array{kind: string, ulid: ?string}, results: list<array{ulid: string, status: string}>}
     */
    public function submit(User $user, SubmitUploadsRequest $request): array
    {
        $destination = $request->destination();

        return DB::transaction(function () use ($user, $request, $destination): array {
            $user = $this->quota->lock($user);

            $prior = UploadSubmitRequest::query()->where('user_id', $user->id)->where('request_id', $request->requestId())->lockForUpdate()->first();
            if ($prior instanceof UploadSubmitRequest) {
                if (! hash_equals($prior->fingerprint, $request->fingerprint())) {
                    throw ValidationException::withMessages(['request_id' => 'This request id was used for a different Submit. Send a new one.']);
                }

                return $prior->response;
            }

            [$target, $plan] = $this->prepare($user, $request);
            $results = $this->apply($user, $request, $target, $plan);
            $this->batches->settle($user, $request->batch(), $destination);

            $response = [
                'upload_batch' => $request->batch(),
                'request_id' => $request->requestId(),
                'destination' => $destination->toArray(),
                'results' => $results,
            ];
            $record = new UploadSubmitRequest([
                'request_id' => $request->requestId(), 'batch' => $request->batch(),
                'fingerprint' => $request->fingerprint(), 'response' => $response,
            ]);
            $record->forceFill(['user_id' => $user->id])->save();

            return $response;
        });
    }

    /**
     * Read-only part of Submit, also used for owner confirmation. The caller
     * already holds the account lock. No batch or idempotency row is created.
     *
     * @return array{LockedDestination, list<array{media: Media, action: string}>}
     */
    public function prepare(User $user, SubmitUploadsRequest $request): array
    {
        $destination = $request->destination();
        $target = $destination->strategy->lockForSubmit($user, $destination, $request);
        $ulids = $request->mediaUlids();
        /** @var Collection<string, Media> $rows */
        $rows = Media::withTrashed()->where('user_id', $user->id)->whereIn('ulid', $ulids)
            ->with('character')->orderBy('id')->lockForUpdate()->get()
            ->keyBy('ulid');

        $plan = $this->plan($user, $request, $target, $rows, $ulids);

        return [$target, $plan];
    }

    /**
     * Decide what happens to every file before anything changes.
     *
     * @param  Collection<string, Media>  $rows
     * @param  list<string>  $ulids
     * @return list<array{media: Media, action: string}>
     */
    private function plan(User $user, SubmitUploadsRequest $request, LockedDestination $target, Collection $rows, array $ulids): array
    {
        $destination = $target->destination;
        $characterId = $target->character?->id;
        $errors = [];
        $plan = [];
        $edits = $request->privacyEdits();
        $conflicts = [];
        $hashes = [];
        foreach ($ulids as $index => $ulid) {
            $media = $rows->get($ulid);
            $key = 'media_ulids.'.$index;
            if (! $media instanceof Media) {
                $errors[$key] = 'This upload is not available.';

                continue;
            }
            if ($media->isReady() && ! $media->isRejected() && $this->alreadyInBatch($user, $media, $request->batch(), $destination)) {
                $plan[] = ['media' => $media, 'action' => 'unchanged'];

                continue;
            }
            $refusal = $this->reuse->refusal($user, $media, $destination, $characterId, $target->sharedCollection);
            if ($refusal !== null) {
                $errors[$key] = $refusal;

                continue;
            }

            if ($media->purpose === MediaPurpose::Gallery && ! $media->isSubmitted()) {
                $refusal = $this->adoptionRefusal($user, $media, $destination);
                $hash = $media->file_hash;
                if ($refusal === null && $hash !== null && isset($hashes[$hash])) {
                    $refusal = 'The same file is in this Submit twice.';
                }
                if ($refusal !== null) {
                    $errors[$key] = $refusal;

                    continue;
                }
                if ($hash !== null) {
                    $hashes[$hash] = true;
                }
                if (isset($edits[$ulid])) {
                    $errors[$key] = 'A file not submitted yet takes the privacy chosen for this Submit.';

                    continue;
                }
                $plan[] = ['media' => $media, 'action' => 'adopt'];

                continue;
            }

            $action = $destination->strategy->planCommitted($media, $edits[$ulid] ?? null, $request);
            if ($action === 'conflict') {
                $conflicts[] = $ulid;

                continue;
            }
            $plan[] = ['media' => $media, 'action' => $action];
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        if ($conflicts !== []) {
            throw new HttpResponseException(response()->json([
                'success' => false,
                'message' => 'The privacy of some files changed since you looked. Review them and try again.',
                'conflicts' => $conflicts,
            ], 409));
        }

        return $plan;
    }

    /**
     * Why an unsubmitted upload cannot go to the destination: its bytes are
     * already there, or the destination's own reason (for an event, a
     * discussion, a feed update or someone else's Library reference that
     * Event privacy would change).
     */
    private function adoptionRefusal(User $user, Media $media, UploadDestination $destination): ?string
    {
        if ($this->duplicates->findExactDuplicateInDestination($user, $media->file_hash, $destination, $media->id) !== null) {
            return $destination->strategy->duplicateRefusal();
        }

        return $destination->strategy->adoptionRefusal($user, $media);
    }

    private function alreadyInBatch(User $user, Media $media, string $batch, UploadDestination $destination): bool
    {
        if (! $media->isSubmitted() || $media->trashed() || strtolower((string) $media->upload_batch) !== $batch) {
            return false;
        }

        return $destination->strategy->holds($user, $media, $destination);
    }

    /**
     * @param  list<array{media: Media, action: string}>  $plan
     * @return list<array{ulid: string, status: string}>
     */
    private function apply(User $user, SubmitUploadsRequest $request, LockedDestination $target, array $plan): array
    {
        $strategy = $target->destination->strategy;
        $results = [];
        $adopted = 0;
        foreach ($plan as ['media' => $media, 'action' => $action]) {
            $status = match ($action) {
                'unchanged' => 'unchanged',
                'update' => $strategy->update($user, $request, $target, $media),
                'adopt' => $strategy->adopt($user, $request, $target, $media),
                default => throw new \LogicException('Unknown Submit action '.$action.'.'),
            };
            $adopted += $action === 'adopt' ? 1 : 0;
            $results[] = ['ulid' => $media->ulid, 'status' => $status];
        }
        $strategy->afterSubmit($user, $request, $adopted);

        return $results;
    }
}
