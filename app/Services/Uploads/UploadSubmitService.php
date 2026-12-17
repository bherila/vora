<?php

namespace App\Services\Uploads;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Enums\UploadDestinationKind;
use App\Http\Requests\Uploads\SubmitUploadsRequest;
use App\Models\Character;
use App\Models\Event;
use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\PostAttachment;
use App\Models\PrivacyAuditLog;
use App\Models\UploadSubmitRequest;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Events\EventPhotoVersions;
use App\Services\Library\LibraryService;
use App\Services\Media\AccountStorageQuota;
use App\Services\Media\GalleryPrivacy;
use App\Services\Media\MediaDuplicateService;
use App\Services\Media\MediaUploadService;
use App\Services\Privacy\PrivacyAuditor;
use App\Support\CaptureTime;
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
 */
class UploadSubmitService
{
    public function __construct(
        private readonly AccountStorageQuota $quota,
        private readonly MediaDuplicateService $duplicates,
        private readonly MediaUploadService $uploads,
        private readonly GalleryPrivacy $privacy,
        private readonly PrivacyAuditor $auditor,
        private readonly LibraryService $library,
        private readonly UploadBatches $batches,
        private readonly UploadReuse $reuse,
        private readonly EventAccess $events,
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

            $event = null;
            if ($destination->event instanceof Event) {
                // Bind the event ACL under its lock, as reservation does.
                $event = Event::query()->whereKey($destination->event->id)->lockForUpdate()->first();
                abort_unless($this->events->canView($user, $event), 404, 'Not found.');
            }

            $shared = false;
            if ($destination->collection !== null) {
                // Membership writers take this lock too. An invitation made
                // since the upload must require fresh confirmation.
                $collection = $user->libraryCollections()->lockForUpdate()->findOrFail($destination->collection->id);
                $shared = $collection->members()->exists();
                if ($shared && ! $request->confirmsSharedCollection()) {
                    throw ValidationException::withMessages([
                        'destination.confirm_shared' => 'This collection is shared. Its members will see these files. Confirm to continue.',
                    ]);
                }
            }
            $character = $request->isProfile() ? $request->character() : null;
            $ulids = $request->mediaUlids();
            /** @var Collection<string, Media> $rows */
            $rows = Media::withTrashed()->where('user_id', $user->id)->whereIn('ulid', $ulids)
                ->with('character')->orderBy('id')->lockForUpdate()->get()
                ->keyBy('ulid');

            $plan = $this->plan($user, $request, $destination, $event, $rows, $ulids, $character?->id, $shared);
            $results = $this->apply($user, $request, $destination, $event, $character, $plan);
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
     * Decide what happens to every file before anything changes.
     *
     * @param  Collection<string, Media>  $rows
     * @param  list<string>  $ulids
     * @return list<array{media: Media, action: string}>
     */
    private function plan(User $user, SubmitUploadsRequest $request, UploadDestination $destination, ?Event $event, Collection $rows, array $ulids, ?int $characterId, bool $shared): array
    {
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
            $refusal = $this->reuse->refusal($user, $media, $destination, $characterId, $shared);
            if ($refusal !== null) {
                $errors[$key] = $refusal;

                continue;
            }

            if ($media->purpose === MediaPurpose::Gallery && ! $media->isSubmitted()) {
                $refusal = $this->adoptionRefusal($user, $media, $destination, $event);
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

            if ($destination->kind !== UploadDestinationKind::Profile) {
                $plan[] = ['media' => $media, 'action' => 'reference'];

                continue;
            }
            if (! isset($edits[$ulid])) {
                // Committed media is left as it is unless the owner opted in.
                $plan[] = ['media' => $media, 'action' => 'unchanged'];

                continue;
            }
            $current = $media->privacySnapshot();
            if ($current !== $edits[$ulid] && $current !== $this->targetSnapshot($request)) {
                $conflicts[] = $ulid;

                continue;
            }
            $plan[] = ['media' => $media, 'action' => 'edit'];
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
     * already there, or (for an event) it has a discussion, a feed update or
     * someone else's Library reference that Event privacy would change.
     */
    private function adoptionRefusal(User $user, Media $media, UploadDestination $destination, ?Event $event): ?string
    {
        if ($this->duplicates->findExactDuplicateInDestination($user, $media->file_hash, $destination, $media->id) !== null) {
            return match ($destination->kind) {
                UploadDestinationKind::Event => 'You have already shared this file in this event.',
                UploadDestinationKind::Collection => 'This file is already in your library.',
                UploadDestinationKind::Profile => 'You have already uploaded this file.',
            };
        }
        if (! $event instanceof Event) {
            return null;
        }
        $hasPost = $media->canonical_post_id !== null || $media->announcement_post_id !== null
            || PostAttachment::query()->where('attachable_type', $media->getMorphClass())->where('attachable_id', $media->id)->exists();
        if ($hasPost) {
            return 'This file has a post or discussion, so it cannot become Event media.';
        }
        if (LibraryItem::query()->where('media_id', $media->id)->where('user_id', '!=', $user->id)->exists()) {
            return 'Someone saved this file to their Library, so it cannot become Event media.';
        }

        return null;
    }

    private function alreadyInBatch(User $user, Media $media, string $batch, UploadDestination $destination): bool
    {
        if (! $media->isSubmitted() || $media->trashed() || strtolower((string) $media->upload_batch) !== $batch) {
            return false;
        }

        return match ($destination->kind) {
            UploadDestinationKind::Profile => $media->purpose === MediaPurpose::Gallery,
            UploadDestinationKind::Event => $media->purpose === MediaPurpose::Event && $media->event_id === $destination->event?->id,
            UploadDestinationKind::Collection => LibraryItem::query()->where('user_id', $user->id)->where('media_id', $media->id)
                ->when($destination->collection !== null, fn ($items) => $items->whereHas(
                    'collections', fn ($collections) => $collections->whereKey($destination->collection?->id),
                ))->exists(),
        };
    }

    /** @return array{audience: string, discoverable: bool, member_ids: list<int>} */
    private function targetSnapshot(SubmitUploadsRequest $request): array
    {
        $audience = $request->audience();
        $members = $audience === Audience::SpecificPeople ? $request->audienceUserIds() : [];
        sort($members);

        return ['audience' => $audience->value, 'discoverable' => $request->discoverable(), 'member_ids' => array_values($members)];
    }

    /**
     * @param  list<array{media: Media, action: string}>  $plan
     * @return list<array{ulid: string, status: string}>
     */
    private function apply(User $user, SubmitUploadsRequest $request, UploadDestination $destination, ?Event $event, ?Character $character, array $plan): array
    {
        $characterMembers = $character instanceof Character ? $this->privacy->characterAudienceUserIds($character) : [];
        $results = [];
        $adoptedToProfile = false;
        foreach ($plan as ['media' => $media, 'action' => $action]) {
            $status = match ($action) {
                'unchanged' => 'unchanged',
                'edit' => $this->editPrivacy($user, $request, $media),
                'reference' => $this->reference($user, $destination, $media),
                default => match ($destination->kind) {
                    UploadDestinationKind::Profile => $this->adoptToProfile($user, $request, $character, $characterMembers, $media),
                    UploadDestinationKind::Event => $this->adoptToEvent($user, $request, $event ?? throw new \LogicException('Missing event.'), $media),
                    UploadDestinationKind::Collection => $this->adoptToCollection($user, $request, $destination, $media),
                },
            };
            $adoptedToProfile = $adoptedToProfile || ($action === 'adopt' && $destination->kind === UploadDestinationKind::Profile);
            $results[] = ['ulid' => $media->ulid, 'status' => $status];
        }
        if ($adoptedToProfile) {
            // Remember the selection so the next upload can pre-fill it.
            $user->last_media_interest_ids = $request->interestIds();
            $user->save();
        }

        return $results;
    }

    /**
     * The profile: through the same rules as an edit. Announce and the batch
     * are set last, after the audience members, because saving is what
     * announces an approved item (ContentAnnouncementObserver).
     *
     * @param  list<int>  $characterMembers
     */
    private function adoptToProfile(User $user, SubmitUploadsRequest $request, ?Character $character, array $characterMembers, Media $media): string
    {
        $before = $media->privacySnapshot();
        if ($character instanceof Character) {
            $this->privacy->assignCharacter($media, $character, $characterMembers);
        } else {
            $this->privacy->setPrivacy($media, $request->audience(), $request->discoverable(), $request->audienceUserIds());
        }
        $media->interests()->sync($request->interestIds());
        $media->forceFill([
            'upload_batch' => $request->batch(),
            'announce_on_approval' => $request->announce(),
            'submitted_at' => $media->freshTimestamp(),
        ])->save();
        $this->auditor->record($media, $user, $before, $media->privacySnapshot(), $request, PrivacyAuditLog::ACTION_SUBMITTED);
        // Near-duplicates compare within the owner's gallery, now that it is there.
        $this->duplicates->flagPerceptualDuplicate($media);

        return 'submitted';
    }

    /**
     * An event: the upload becomes Event media, as if it had been uploaded
     * there. Event media never becomes gallery media again.
     */
    private function adoptToEvent(User $user, SubmitUploadsRequest $request, Event $event, Media $media): string
    {
        $before = $media->privacySnapshot();
        $media->interests()->detach();
        $media->forceFill([
            'purpose' => MediaPurpose::Event,
            'event_id' => $event->id,
            'audience' => Audience::Everyone,
            'discoverable' => false,
            'announce_on_approval' => false,
            'character_id' => null,
            // Gallery near-duplicate flags do not apply: event photos group as versions.
            'duplicate_of_media_id' => null,
            'upload_batch' => $request->batch(),
            'submitted_at' => $media->freshTimestamp(),
        ]);
        $media->setRelation('event', $event);
        $media->setRelation('character', null);
        if ($media->type === MediaType::Photo && EventPhotoVersions::supportsMime($media->mime_type)) {
            $media->perceptual_hash = EventPhotoVersions::normalizeHash($media->perceptual_hash);
        }
        $media->captured_at = CaptureTime::parse($media->reported_captured_at, $event->timezone);
        $media->gallery_sort_at = $media->captured_at ?? $media->created_at;
        // A gallery review exemption does not cover events: an upload it
        // approved goes back to review unless the Event exemption covers it.
        if ($media->isApprovedContent() && $media->moderated_by_user_id === null
            && ! $this->uploads->hasReviewExemption($media, $user)) {
            $media->moderation_status = ModerationStatus::Pending;
            $media->moderated_at = null;
            $media->moderation_notes = null;
        }
        $media->save();
        $media->syncAudienceMembers([]);
        app(EventPhotoVersions::class)->groupCompletedPhoto($media);
        $this->auditor->record($media, $user, $before, $media->privacySnapshot(), $request, PrivacyAuditLog::ACTION_SUBMITTED);
        if ($media->isPendingReview()) {
            $id = $media->id;
            DB::afterCommit(fn () => $this->uploads->approveIfReviewExempt($id));
        }

        return 'submitted';
    }

    /** The Library: a reference in the collection; the upload stays "Only me". */
    private function adoptToCollection(User $user, SubmitUploadsRequest $request, UploadDestination $destination, Media $media): string
    {
        $item = $this->library->referenceMedia($user, $media);
        $this->library->addToCollection($user, $item, $destination->collection?->ulid);
        $policy = $media->privacySnapshot();
        $media->forceFill(['upload_batch' => $request->batch(), 'submitted_at' => $media->freshTimestamp()])->save();
        $this->auditor->record($media, $user, $policy, $policy, $request, PrivacyAuditLog::ACTION_SUBMITTED);

        return 'submitted';
    }

    /** Committed media into the Library, or a no-op in its own event. */
    private function reference(User $user, UploadDestination $destination, Media $media): string
    {
        if ($destination->kind !== UploadDestinationKind::Collection) {
            return 'unchanged';
        }
        $existing = LibraryItem::query()->where('user_id', $user->id)->where('media_id', $media->id)->first();
        if ($existing instanceof LibraryItem && ($destination->collection === null
            || $existing->collections()->whereKey($destination->collection->id)->exists())) {
            return 'unchanged';
        }
        $item = $existing ?? $this->library->referenceMedia($user, $media);
        $this->library->addToCollection($user, $item, $destination->collection?->ulid);

        return 'updated';
    }

    /** The opted-in privacy edit of media already on the profile; never announced. */
    private function editPrivacy(User $user, SubmitUploadsRequest $request, Media $media): string
    {
        $before = $media->privacySnapshot();
        $this->privacy->setPrivacy($media, $request->audience(), $request->discoverable(), $request->audienceUserIds());
        $after = $media->privacySnapshot();
        $this->auditor->record($media, $user, $before, $after, $request);

        return $before === $after ? 'unchanged' : 'updated';
    }
}
