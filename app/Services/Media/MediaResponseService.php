<?php

namespace App\Services\Media;

use App\Enums\MediaDerivativeKind;
use App\Models\Media;
use App\Models\MediaObject;
use App\Models\User;
use App\Services\FileStorageService;
use App\Support\MediaPresenter;
use App\Support\PaginationMeta;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Turns Media models into API payloads. Centralising this keeps every surface —
 * the owner's library, single-item views, and cross-user exploration — emitting
 * the exact same shape (signed original URL where allowed, signed thumbnail URL,
 * HLS status) so the listings cannot drift apart.
 */
class MediaResponseService
{
    public function __construct(
        private readonly FileStorageService $storage,
        private readonly HlsService $hls,
        private readonly MediaAssetResponder $assets,
    ) {}

    /**
     * Compute the signed view URLs and (for videos) HLS playback status for one
     * item. Pass $resolveHls=false in listings to skip the per-item R2 read that
     * resolves a transcoder content id.
     *
     * @return array{url: ?string, thumbnail_url: ?string, video: ?array<string, mixed>, live: ?array<string, mixed>}
     */
    public function extras(Media $media, bool $resolveHls = true, bool $includeOriginalVideoUrl = false): array
    {
        $extras = ['url' => null, 'thumbnail_url' => null, 'video' => null, 'live' => null];

        if (! $media->isReady()) {
            return $extras;
        }

        if ($this->assets->upgradeRoute($media)) {
            return array_replace($extras, $this->assets->imageUrls($media), ['live' => $this->hls->liveStatus($media, $resolveHls)]);
        }

        $ttl = (int) config('media.view_url_ttl', 60);

        $shouldSignOriginal = ! $media->type->isVideo() || $includeOriginalVideoUrl;
        $displayKey = $media->playbackDisplayKey();
        if ($displayKey !== null) {
            // Viewers show the display copy; the original is for downloads.
            $extras['url'] = $this->storage->getSignedViewUrl(
                MediaDerivativeKind::Display->disk(),
                $displayKey,
                $ttl,
                'image/jpeg',
                stable: true,
            );
        } elseif ($shouldSignOriginal && ! $media->requiresPhotoPreview()) {
            // A rejected item's working original can be a shared object.
            // Never expose its common storage key to the uploader.
            $key = $media->playbackObjectKey();
            $extras['url'] = str_starts_with($key, MediaObject::VERIFIED_PREFIX)
                ? route('media.asset', ['ulid' => $media->ulid, 'variant' => 'original'], false)
                : $this->storage->getSignedViewUrl($media->disk, $key, $ttl, $media->mime_type, stable: ! $media->type->isVideo());
        }

        $thumbnailKey = $media->playbackThumbnailKey();
        if ($thumbnailKey !== null) {
            $extras['thumbnail_url'] = $this->storage->getSignedViewUrl(
                (string) config('media.thumbnail_disk'),
                $thumbnailKey,
                $ttl,
                'image/jpeg',
                stable: true,
            );
        }

        if ($media->requiresPhotoPreview() && $displayKey === null) {
            $extras['url'] = $extras['thumbnail_url'];
        }

        if ($media->type->isVideo()) {
            $extras['video'] = $this->hls->status($media, $resolveHls);
        }
        $extras['live'] = $this->hls->liveStatus($media, $resolveHls);

        return $extras;
    }

    /**
     * Present a single owned/visible item (no moderation fields).
     *
     * @return array<string, mixed>
     */
    public function item(Media $media, bool $resolveHls = true, bool $includeOriginalVideoUrl = false): array
    {
        return MediaPresenter::ownerView($media, $this->extras($media, $resolveHls, $includeOriginalVideoUrl));
    }

    /**
     * Add the uploader-only block (MediaPresenter::uploaderOnly()) when, and
     * only when, the viewer uploaded this item. Admins, collaborators and
     * visitors never get it, whatever shape the rest of the payload has.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function forUploader(array $payload, Media $media, ?User $viewer): array
    {
        if ($viewer instanceof User && $media->user_id !== null && $media->user_id === $viewer->id) {
            $payload['uploader_only'] = MediaPresenter::uploaderOnly($media);
        }

        return $payload;
    }

    /**
     * Present media already authorized for a cross-user surface. Approved
     * opaque images use storage directly, with the authorized app route as
     * their expiry fallback. Legacy keys never reach the visitor.
     *
     * @return array<string, mixed>
     */
    public function visitorItem(Media $media, bool $resolveHls = true): array
    {
        return MediaPresenter::visitorView($media, $this->visitorExtras($media, $resolveHls));
    }

    /**
     * Present a paginated listing as the standard `{ data, meta }` envelope.
     * Listings never resolve HLS per item (no per-row R2 read). Pass the
     * viewer as $uploader on the owner's own listings: their own items then
     * carry the uploader-only block.
     *
     * @param  LengthAwarePaginator<int, Media>  $paginator
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function page(LengthAwarePaginator $paginator, bool $includeOriginalVideoUrls = false, ?User $uploader = null): array
    {
        $this->assets->prepareRoutes($paginator->items());
        $data = collect($paginator->items())
            ->map(fn (Media $m): array => $this->forUploader($this->item($m, resolveHls: false, includeOriginalVideoUrl: $includeOriginalVideoUrls), $m, $uploader))
            ->values()
            ->all();

        return [
            'data' => $data,
            'meta' => PaginationMeta::from($paginator),
        ];
    }

    /**
     * Present a cross-user listing without owner-only metadata or storage keys.
     *
     * @param  LengthAwarePaginator<int, Media>  $paginator
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function visitorPage(LengthAwarePaginator $paginator): array
    {
        $this->assets->prepareRoutes($paginator->items());
        $data = collect($paginator->items())
            ->map(fn (Media $media): array => $this->visitorItem($media, resolveHls: false))
            ->values()
            ->all();

        return [
            'data' => $data,
            'meta' => PaginationMeta::from($paginator),
        ];
    }

    /**
     * Thumbnail-first preview for an already-authorized card or attachment.
     * Video sources are never an image fallback.
     *
     * @return array{thumbnail_url: ?string, thumbnail_url_fallback: ?string}
     */
    public function visitorPreview(Media $media): array
    {
        $urls = $this->assets->imageUrls($media);

        return [
            'thumbnail_url' => $urls['thumbnail_url'] ?? $urls['url'],
            'thumbnail_url_fallback' => $urls['thumbnail_url'] !== null ? $urls['thumbnail_url_fallback'] : $urls['url_fallback'],
        ];
    }

    /**
     * Opaque app-relative URL for scalar avatar contracts that have no retry
     * field. Prefer the thumbnail when one exists, then the display copy, and
     * otherwise use the original photo.
     */
    public function visitorAssetUrl(Media $media): ?string
    {
        if (! $media->isReady()) {
            return null;
        }
        $variant = match (true) {
            $media->playbackThumbnailKey() !== null => 'thumbnail',
            $media->type->isVideo() => 'original',
            default => $this->assets->displayVariant($media),
        };
        if ($variant === null) {
            return null;
        }

        return route('media.asset', ['ulid' => $media->ulid, 'variant' => $variant], false);
    }

    /**
     * The opaque app-relative URL a cross-user view shows for a photo (its
     * display copy, else its original, or the preview for formats browsers
     * cannot show); null for a video or an item that is not ready.
     */
    public function visitorDisplayUrl(Media $media): ?string
    {
        $variant = $media->isReady() ? $this->assets->displayVariant($media) : null;
        if ($variant === null) {
            return null;
        }

        return route('media.asset', ['ulid' => $media->ulid, 'variant' => $variant], false);
    }

    /**
     * @return array{url: ?string, thumbnail_url: ?string, url_fallback: ?string, thumbnail_url_fallback: ?string, live: ?array<string, mixed>, video: ?array<string, mixed>}
     */
    private function visitorExtras(Media $media, bool $resolveHls): array
    {
        $extras = $this->assets->imageUrls($media) + ['video' => null, 'live' => null];
        if (! $media->isReady()) {
            return $extras;
        }
        if ($media->type->isVideo()) {
            $extras['video'] = $this->hls->status($media, $resolveHls);
        }
        $extras['live'] = $this->hls->liveStatus($media, $resolveHls);

        return $extras;
    }
}
