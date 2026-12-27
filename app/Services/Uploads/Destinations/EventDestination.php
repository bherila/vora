<?php

namespace App\Services\Uploads\Destinations;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Enums\SiteFeature;
use App\Enums\UploadDestinationKind;
use App\Exceptions\UploadDestinationUnavailable;
use App\Http\Requests\Uploads\SubmitUploadsRequest;
use App\Models\Event;
use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\PostAttachment;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Events\EventCaptureWindow;
use App\Services\Events\EventPhotoVersions;
use App\Services\Media\GalleryPrivacy;
use App\Services\Media\MediaDuplicateService;
use App\Services\Media\MediaUploadService;
use App\Services\Media\PhotoVersionGroups;
use App\Services\Uploads\UploadDestination;
use App\Support\CaptureTime;
use Illuminate\Support\Facades\DB;

/**
 * An event the caller can see. EventAccess carries the events module gate:
 * with the module off no event is visible, so every event answers 404.
 * Submit turns an unsubmitted upload into Event media; nothing already shared
 * elsewhere moves into an event.
 */
final class EventDestination implements UploadDestinationStrategy
{
    public function __construct(
        private readonly MediaDuplicateService $duplicates,
        private readonly GalleryPrivacy $privacy,
        private readonly MediaUploadService $uploads,
        private readonly EventAccess $events,
        private readonly EventCaptureWindow $captureWindow,
    ) {}

    public function kind(): UploadDestinationKind
    {
        return UploadDestinationKind::Event;
    }

    public function resolve(User $user, ?string $ulid): UploadDestination
    {
        UploadDestinationUnavailable::unless(SiteFeature::Events);
        $event = $ulid === null ? null : $this->events->visibleTo(Event::query(), $user)->where('ulid', $ulid)->first();

        return new UploadDestination($this, event: $event ?? abort(404, __('Not found.')));
    }

    public function ulidRule(): DestinationUlid
    {
        return DestinationUlid::Required;
    }

    public function allowedFields(): array
    {
        return [];
    }

    /** The destination's ACL under its lock, as an event upload binds it. */
    public function lockForReserve(User $lockedUser, UploadDestination $destination): void
    {
        $this->lockEvent($lockedUser, $destination);
    }

    /** Scoped to the event: the same bytes on the profile or in another event are not a duplicate. */
    public function findExactDuplicate(User $user, ?string $fileHash, UploadDestination $destination, ?int $excludeId = null): ?Media
    {
        return $this->duplicates->findExactDuplicateInEvent($user, $fileHash, $this->event($destination), $excludeId);
    }

    public function exactDuplicateHashes(User $user, array $hashes, UploadDestination $destination, array $excludeIds = []): array
    {
        return $this->duplicates->exactDuplicateHashes($user, $hashes, MediaPurpose::Event, $this->event($destination), excludeIds: $excludeIds);
    }

    public function duplicateRefusal(): string
    {
        return __('You have already shared this file in this event.');
    }

    public function postsAsIdentity(): bool
    {
        return false;
    }

    public function committedRefusal(Media $media, UploadDestination $destination, ?int $characterId, bool $sharedCollection): ?string
    {
        return $media->purpose === MediaPurpose::Event && $media->event_id === $destination->event?->id
            ? null : __('Media shared elsewhere cannot be moved into an event.');
    }

    /** Bind the event ACL under its lock, as reservation does. */
    public function lockForSubmit(User $lockedUser, UploadDestination $destination, SubmitUploadsRequest $request): LockedDestination
    {
        return new LockedDestination($destination, event: $this->lockEvent($lockedUser, $destination));
    }

    public function holds(User $user, Media $media, UploadDestination $destination): bool
    {
        return $media->purpose === MediaPurpose::Event && $media->event_id === $destination->event?->id;
    }

    /**
     * A discussion, a feed update or someone else's Library reference that
     * Event privacy would change, or a capture time outside the Event's
     * capture-time rule (read under the Event lock, as adopt() stores it).
     */
    public function adoptionRefusals(User $user, array $drafts, LockedDestination $target): array
    {
        $event = $target->event ?? throw new \LogicException('Missing event.');
        $ids = array_column($drafts, 'id');
        $attached = PostAttachment::query()->where('attachable_type', (new Media)->getMorphClass())
            ->whereIn('attachable_id', $ids)->pluck('attachable_id')->flip();
        $saved = LibraryItem::query()->whereIn('media_id', $ids)->where('user_id', '!=', $user->id)->pluck('media_id')->flip();
        $errors = [];
        foreach ($drafts as $media) {
            if ($media->canonical_post_id !== null || $media->announcement_post_id !== null || $attached->has($media->id)) {
                $errors[$media->id] = __('This file has a post or discussion, so it cannot become Event media.');
            } elseif ($saved->has($media->id)) {
                $errors[$media->id] = __('Someone has saved this file privately, so it cannot become Event media.');
            } elseif (($outside = $this->captureWindow->refusalForReported($event, $user, $media->reported_captured_at)) !== null) {
                $errors[$media->id] = $outside;
            }
        }

        return $errors;
    }

    /** The event's own media is a no-op there. */
    public function planCommitted(Media $media, ?array $edit, SubmitUploadsRequest $request): string
    {
        return 'unchanged';
    }

    /**
     * The upload becomes Event media, as if it had been uploaded there. Event
     * media never becomes gallery media again.
     */
    public function adopt(User $user, SubmitUploadsRequest $request, LockedDestination $target, array $drafts): void
    {
        $event = $target->event ?? throw new \LogicException('Missing event.');
        $batch = $request->batch();
        $this->privacy->replaceInterests($drafts, []);
        $exempt = null;
        $submitted = now();
        $groups = [];
        $times = [];
        foreach ($drafts as $media) {
            $media->forceFill([
                'purpose' => MediaPurpose::Event,
                'event_id' => $event->id,
                'audience' => Audience::Everyone,
                'discoverable' => false,
                'announce_on_approval' => false,
                'character_id' => null,
                // Gallery near-duplicate flags do not apply: event photos group as versions.
                'duplicate_of_media_id' => null,
                'upload_batch' => $batch,
                'submitted_at' => $submitted,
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
            $exempt ??= $this->uploads->hasReviewExemption($media, $user);
            if ($media->isApprovedContent() && $media->moderated_by_user_id === null
                && ! $exempt) {
                $media->moderation_status = ModerationStatus::Pending;
                $media->moderated_at = null;
                $media->moderation_notes = null;
            }
            // Existing version groups must leave their old scope through
            // the model hooks. Other locked drafts share the same changes
            // except for capture time and any review exemption transition.
            if ($media->version_sha256 !== null || $media->version_group_ulid !== null || $media->version_inherited) {
                $media->save();
            } else {
                $changes = $media->getDirty();
                if (isset($changes['gallery_sort_at']) || array_key_exists('captured_at', $changes)) {
                    $times[$media->id] = $media->getAttributes()['captured_at'];
                    unset($changes['captured_at'], $changes['gallery_sort_at']);
                }
                $key = serialize($changes);
                $groups[$key]['changes'] = $changes;
                $groups[$key]['ids'][] = $media->id;
                $media->syncOriginal();
            }
            if ($exempt && $media->isPendingReview()) {
                $id = $media->id;
                DB::afterCommit(fn () => $this->uploads->approveIfReviewExempt($id));
            }
        }
        foreach ($groups as $group) {
            Media::query()->whereKey($group['ids'])->update($group['changes']);
        }
        if ($times !== []) {
            // Use bound parameters for each parsed timestamp. A missing
            // capture time sorts by the original upload date, as above.
            $bindings = [];
            foreach ($times as $id => $time) {
                $bindings[] = $id;
                $bindings[] = $time;
            }
            $case = 'CASE id '.str_repeat('WHEN ? THEN ? ', count($times)).'END';
            DB::update('UPDATE media SET captured_at = '.$case.', gallery_sort_at = COALESCE('.$case.', created_at)
                WHERE id IN ('.implode(',', array_fill(0, count($times), '?')).')', [...$bindings, ...$bindings, ...array_keys($times)]);
        }
        $this->privacy->replaceMembers($drafts, []);
        app(EventPhotoVersions::class)->groupSubmittedPhotos($drafts);
        app(PhotoVersionGroups::class)->queue($drafts);
    }

    public function update(User $user, SubmitUploadsRequest $request, LockedDestination $target, Media $media): string
    {
        return 'unchanged';
    }

    public function afterSubmit(User $user, SubmitUploadsRequest $request, int $adopted): void {}

    private function event(UploadDestination $destination): Event
    {
        return $destination->event ?? throw new \InvalidArgumentException('Missing event.');
    }

    private function lockEvent(User $lockedUser, UploadDestination $destination): Event
    {
        UploadDestinationUnavailable::unless(SiteFeature::Events);
        $event = Event::query()->whereKey($this->event($destination)->id)->lockForUpdate()->first();
        abort_unless($this->events->canView($lockedUser, $event), 404, __('Not found.'));
        assert($event instanceof Event);

        return $event;
    }
}
