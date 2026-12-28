<?php

namespace App\Services\Events;

use App\Enums\OriginalDownloadOverride;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Library\LibraryAccess;
use App\Services\Media\AdminMediaResponseService;
use App\Services\Media\MediaResponseService;

class EventPresenter
{
    public function __construct(
        private readonly MediaResponseService $media,
        private readonly AdminMediaResponseService $admin,
    ) {}

    /** @return array<string, mixed> */
    public function summary(Event $event, User $viewer): array
    {
        $data = [
            'ulid' => $event->ulid, 'name' => $event->name, 'description' => $event->description,
            'visibility' => $event->visibility->value, 'timezone' => $event->timezone,
            'starts_at' => $event->starts_at?->toIso8601String(), 'ends_at' => $event->ends_at?->toIso8601String(),
            'discussions_enabled' => $event->discussions_enabled ?? true,
            // Runs the guest list, reviews and pins; only administrators edit the Event itself.
            'can_manage' => app(EventAccess::class)->canManage($viewer, $event),
            'can_edit' => $viewer->isAdmin(),
            'original_downloads' => app(EventAccess::class)->eventDefault($event)->value,
            // What this viewer's uploads must have been taken within; null when nothing is checked.
            'capture_window' => app(EventCaptureWindow::class)->forViewer($event, $viewer),
        ];
        if ($viewer->isAdmin()) {
            $data['member_ids'] = $event->members->modelKeys();
            $data['host_ids'] = array_values($event->members->filter(fn (User $member): bool => (bool) $member->getRelationValue('pivot')?->getAttribute('is_host'))->modelKeys());
            $data['member_count'] = $event->members->count();
            // The Event form's setting: null when the capture-time rule is off.
            $data['capture_window_hours'] = $event->capture_window_hours;
        }

        return $data;
    }

    /** @return array<string, mixed> */
    public function media(Media $media, User $viewer, bool $favorited = false, bool $resolveHls = false, ?string $libraryItemUlid = null, ?array $photoVersions = null, ?int $discussionCount = null, bool $pinned = false): array
    {
        $owned = $media->user_id === $viewer->id;
        $data = $owned ? $this->media->item($media, resolveHls: $resolveHls) : $this->media->visitorItem($media, resolveHls: $resolveHls);
        $canDownload = app(EventAccess::class)->canDownloadOriginal($viewer, $media);
        // Without the original, a photo is shown from its display copy when it
        // has one (already in `url`), otherwise from its thumbnail.
        if (! $canDownload && ! $media->type->isVideo() && $media->playbackDisplayKey() === null) {
            $data['url'] = $data['thumbnail_url'] ?? null;
            $data['url_fallback'] = $data['thumbnail_url_fallback'] ?? null;
        }
        $review = $this->review($media, $viewer, $owned, $resolveHls, $data);

        return $data + [
            'event' => $media->event === null ? null : ['ulid' => $media->event->ulid, 'name' => $media->event->name, 'timezone' => $media->event->timezone,
                'original_downloads' => app(EventAccess::class)->eventDefault($media->event)->value],
            // When the device captured it, if known; the gallery is ordered by
            // gallery_at, which falls back to upload time.
            'taken_at' => $media->captured_at?->toIso8601String(),
            'gallery_at' => $media->gallery_sort_at?->toIso8601String(),
            'uploader' => ['id' => $media->user_id, 'display_name' => $media->user?->display_name],
            'tags' => $media->tags->values(),
            'owned' => $owned, 'favorited' => $favorited,
            // Kept above its own Event's gallery by an organizer.
            'pinned' => $pinned,
            'can_save_to_library' => $viewer->canUseLibrary() && app(LibraryAccess::class)->canSaveMedia($viewer, $media),
            'library_item_ulid' => $libraryItemUlid,
            // Absent, not a link that would fail, when this viewer may not
            // download the original (the uploader's or the Event's choice).
            'download_url' => $media->isReady() && $canDownload
                ? route('events.media.download', ['ulid' => $media->ulid], false) : null,
            // The uploader's own setting for this item; others never see it.
            'original_download' => $owned ? ($media->original_download ?? OriginalDownloadOverride::Inherit)->value : null,
            'photo_versions' => $photoVersions,
            'discussion_count' => $discussionCount,
            'review' => $review,
            'photo_details' => $media->photo_width === null && $media->photo_metadata === null ? null : [
                'width' => $media->photo_width, 'height' => $media->photo_height,
                'metadata_known' => $media->photo_metadata !== null,
                'has_gps' => $media->photo_metadata['has_gps'] ?? false,
                'has_capture_time' => $media->photo_metadata['has_capture_time'] ?? false,
                'has_camera' => $media->photo_metadata['has_camera'] ?? false,
            ],
        ];
    }

    /**
     * Organizers review pending Event uploads in place. They see the same signed
     * preview the admin review page uses, and HEIC/HEIF photos expose the stored
     * original so the reviewer can decode it before approving.
     *
     * @param  array<string, mixed>  $data
     * @return array{pending: true, batch_original_url: ?string, review_url: string, rejects_copies: bool, review_version: string, preparing: bool, requires_original_check: bool, original_url: ?string, original_size_bytes: ?int, original_filename: string, display_url: ?string}|null
     */
    private function review(Media $media, User $viewer, bool $owned, bool $resolveHls, array &$data): ?array
    {
        if (! $media->isPendingEventUpload() || ! app(EventAccess::class)->canManage($viewer, $media->event)) {
            return null;
        }
        // Cached HLS state: the visitor payload above already resolved it when asked.
        $extras = $this->admin->extras($media);
        // Visitor payloads omit the flag; restoring it keeps the viewer polling,
        // so signed preview and original URLs are renewed before they expire.
        $data['under_review'] = true;
        if (! $owned) {
            $data['url'] = $extras['url'];
            $data['thumbnail_url'] = $extras['thumbnail_url'];
            $data['video'] = $extras['video'];
        }

        return [
            'pending' => true,
            // An administrator's rejection is site-wide; a host's stays in the Event (MediaReview).
            'review_url' => $viewer->isAdmin() ? '/api/admin/media/'.$media->id.'/moderate' : route('events.media.review', ['ulid' => $media->ulid], false),
            'rejects_copies' => $viewer->isAdmin(),
            'batch_original_url' => $media->canBatchApproveEventPhoto()
                && ($media->playbackThumbnailKey() === null || $data['thumbnail_url'] !== null)
                && ($media->playbackDisplayKey() === null || $extras['display_url'] !== null)
                ? $extras['url'] : null,
            'review_version' => $media->reviewVersion(),
            // A video is approved only from its review copy, made moments
            // after the upload completes.
            'preparing' => $media->type->isVideo() && $media->reviewed_object_key === null,
            'requires_original_check' => $media->requiresPhotoPreview(),
            'original_url' => $media->requiresPhotoPreview() ? $extras['download_url'] : null,
            'original_size_bytes' => $media->size_bytes,
            'original_filename' => $media->original_filename,
            // The display copy attendees will see instead of the original.
            'display_url' => $extras['display_url'],
        ];
    }
}
