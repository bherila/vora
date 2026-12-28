<?php

namespace App\Services\Uploads;

use App\Enums\MediaPurpose;
use App\Http\Requests\Uploads\SubmitUploadsRequest;
use App\Models\Media;
use App\Models\UploadSubmitRequest;
use App\Models\User;
use App\Services\Media\AccountStorageQuota;
use App\Services\Post\AnnouncementPostService;
use App\Services\Privacy\PrivacyAuditor;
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
        private readonly PrivacyAuditor $auditor,
        private readonly AnnouncementPostService $announcements,
        private readonly UploadBatches $batches,
        private readonly UploadReuse $reuse,
    ) {}

    /**
     * @return array{upload_batch: string, request_id: string, destination: array{kind: string, ulid: ?string}, results: list<array{ulid: string, status: string}>}
     */
    public function submit(User $user, SubmitUploadsRequest $request): array
    {
        $destination = $request->destination();
        // A retry of a finished Submit needs no locks: its record never changes.
        $recorded = $this->recorded($user, $request);
        if ($recorded !== null) {
            return $recorded;
        }

        return DB::transaction(function () use ($user, $request, $destination): array {
            $user = $this->quota->lock($user);
            $target = $destination->strategy->lockForSubmit($user, $destination, $request);

            // The same request may have finished while this one waited for the
            // account. Not a locking read: under MariaDB, one that finds
            // nothing locks the gap where the record would go, and two guests
            // holding the same gap deadlock, one waiting for the Event and the
            // other to insert its record. Not before the locks either, because
            // the first plain read fixes what this transaction can see.
            $recorded = $this->recorded($user, $request);
            if ($recorded !== null) {
                return $recorded;
            }

            $plan = $this->planLocked($user, $request, $target);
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
     * What this request id already did, for a retried call.
     *
     * @return array{upload_batch: string, request_id: string, destination: array{kind: string, ulid: ?string}, results: list<array{ulid: string, status: string}>}|null
     */
    private function recorded(User $user, SubmitUploadsRequest $request): ?array
    {
        $prior = UploadSubmitRequest::query()->where('user_id', $user->id)->where('request_id', $request->requestId())->first();
        if (! $prior instanceof UploadSubmitRequest) {
            return null;
        }
        if (! hash_equals($prior->fingerprint, $request->fingerprint())) {
            throw ValidationException::withMessages(['request_id' => __('This request id was used for a different Submit. Send a new one.')]);
        }

        return $prior->response;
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

        return [$target, $this->planLocked($user, $request, $target)];
    }

    /** @return list<array{media: Media, action: string}> */
    private function planLocked(User $user, SubmitUploadsRequest $request, LockedDestination $target): array
    {
        $ulids = $request->mediaUlids();
        /** @var Collection<string, Media> $rows */
        $rows = Media::withTrashed()->where('user_id', $user->id)->whereIn('ulid', $ulids)
            ->with('character')->orderBy('id')->lockForUpdate()->get()
            ->keyBy('ulid');

        return $this->plan($user, $request, $target, $rows, $ulids);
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
        $batch = $request->batch();
        $drafts = $rows->filter(fn (Media $item) => $item->purpose === MediaPurpose::Gallery && ! $item->isSubmitted())->values()->all();
        $refusals = $drafts === [] ? [] : $this->adoptionRefusals($user, $drafts, $target);
        $hashes = [];
        foreach ($ulids as $index => $ulid) {
            $media = $rows->get($ulid);
            $key = 'media_ulids.'.$index;
            if (! $media instanceof Media) {
                $errors[$key] = __('This upload is not available.');

                continue;
            }
            if ($media->isReady() && ! $media->isRejected() && $this->alreadyInBatch($user, $media, $batch, $destination)) {
                $plan[] = ['media' => $media, 'action' => 'unchanged'];

                continue;
            }
            $refusal = $this->reuse->refusal($user, $media, $destination, $characterId, $target->sharedCollection);
            if ($refusal !== null) {
                $errors[$key] = $refusal;

                continue;
            }

            if ($media->purpose === MediaPurpose::Gallery && ! $media->isSubmitted()) {
                $refusal = $refusals[$media->id] ?? null;
                $hash = $media->file_hash;
                if ($refusal === null && $hash !== null && isset($hashes[$hash])) {
                    $refusal = __('The same file is in this Submit twice.');
                }
                if ($refusal !== null) {
                    $errors[$key] = $refusal;

                    continue;
                }
                if ($hash !== null) {
                    $hashes[$hash] = true;
                }
                if (isset($edits[$ulid])) {
                    $errors[$key] = __('A file not submitted yet takes the privacy chosen for this Submit.');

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
                'message' => __('The privacy of some files changed since you looked. Review them and try again.'),
                'conflicts' => $conflicts,
            ], 409));
        }

        return $plan;
    }

    /**
     * Exclude the drafts themselves. The plan also checks for a repeated hash
     * within the request, in the owner's order, before applying any changes.
     *
     * @param  list<Media>  $drafts
     * @return array<int,string>
     */
    private function adoptionRefusals(User $user, array $drafts, LockedDestination $target): array
    {
        $destination = $target->destination;
        $strategy = $destination->strategy;
        $errors = $strategy->adoptionRefusals($user, $drafts, $target);
        $hashes = array_values(array_unique(array_filter(array_column($drafts, 'file_hash'))));
        $existing = array_flip($strategy->exactDuplicateHashes($user, $hashes, $destination, array_column($drafts, 'id')));
        foreach ($drafts as $media) {
            if (isset($existing[$media->file_hash])) {
                $errors[$media->id] = $strategy->duplicateRefusal();
            }
        }

        return $errors;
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
        $drafts = [];
        foreach ($plan as ['media' => $media, 'action' => $action]) {
            if ($action === 'adopt') {
                $drafts[] = $media;
            }
        }
        if ($drafts !== []) {
            $before = $this->auditor->mediaSnapshots($drafts);
            $this->announcements->duringSubmit($drafts, fn () => $strategy->adopt($user, $request, $target, $drafts));
            $this->auditor->recordSubmissions($user, $request, $drafts, $before);
        }

        foreach ($plan as ['media' => $media, 'action' => $action]) {
            $status = match ($action) {
                'unchanged' => 'unchanged',
                'update' => $strategy->update($user, $request, $target, $media),
                'adopt' => 'submitted',
                default => throw new \LogicException('Unknown Submit action '.$action.'.'),
            };
            $results[] = ['ulid' => $media->ulid, 'status' => $status];
        }
        $strategy->afterSubmit($user, $request, count($drafts));

        return $results;
    }
}
