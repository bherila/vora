<?php

namespace App\Services\Events;

use App\Enums\MediaType;
use App\Models\Event;
use App\Models\User;
use App\Services\Media\MediaAssetResponder;
use App\Support\HideGraph;

/**
 * The photos an Event's slideshow shows on a TV or projector. A room sees the
 * screen, so this is stricter than the gallery: only approved photos, never
 * the viewer's own pending uploads or, for an admin, the review queue. It
 * never shows more than the signed-in account could open itself.
 */
final class EventSlideshow
{
    /** The most photos one slideshow holds; past this, the oldest arrivals drop out. */
    public const MAX_PHOTOS = 500;

    public function __construct(
        private readonly EventPhotoVersions $versions,
        private readonly EventAccess $access,
        private readonly MediaAssetResponder $assets,
    ) {}

    /**
     * Newest arrival first. An arrival is an approval, so a photo that waited
     * for review counts as new when it becomes visible, not when it was taken.
     *
     * @return list<array{ulid: string, url: string, uploader: ?string}>
     */
    public function photos(User $viewer, Event $event): array
    {
        $query = $this->versions->publishedMedia($viewer)
            ->where('media.event_id', $event->id)->where('media.type', MediaType::Photo->value);
        // Before versions are ranked, as in the gallery, so another version can take the place.
        HideGraph::excludeHidden($query, $viewer->id);
        $photos = $this->versions->collapse($query)->with('user')
            ->orderByRaw('COALESCE(media.moderated_at, media.created_at) DESC')->orderByDesc('media.id')
            ->limit(self::MAX_PHOTOS)->get();
        $this->assets->prepareRoutes($photos->all());

        $items = [];
        foreach ($photos as $photo) {
            $photo->setRelation('event', $event);
            $variant = $this->assets->displayVariant($photo, previewOnly: ! $this->access->canDownloadOriginal($viewer, $photo));
            if ($variant === null) {
                continue; // Nothing a browser can show.
            }
            $items[] = [
                'ulid' => $photo->ulid,
                // The app's own route, not a signed storage URL: a slideshow
                // runs for hours, and access is checked on every load.
                'url' => route('media.asset', ['ulid' => $photo->ulid, 'variant' => $variant], false),
                'uploader' => $photo->user?->display_name,
            ];
        }

        return $items;
    }
}
