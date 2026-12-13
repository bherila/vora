<?php

namespace App\Services\Media;

use App\Enums\MediaDerivativeKind;
use App\Models\Media;
use App\Services\FileStorageService;
use App\Support\MediaPresenter;
use App\Support\PaginationMeta;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

class AdminMediaResponseService
{
    public function __construct(
        private readonly HlsService $hls,
        private readonly FileStorageService $storage,
        private readonly MediaProcessingRefresh $refresh,
    ) {}

    /**
     * Review shows the original (`url`, or for HEIC/HEIF its uploader preview,
     * checked against the original in the browser) and, separately, the
     * thumbnail and the display copy viewers are shown (`display_url`), so
     * every image the approval publishes is seen.
     *
     * @return array{url: ?string, download_url: ?string, thumbnail_url: ?string, display_url: ?string, video: ?array<string, mixed>, live: ?array<string, mixed>}
     */
    public function extras(Media $media, bool $downloadAll = false): array
    {
        $extras = ['url' => null, 'download_url' => null, 'thumbnail_url' => null, 'display_url' => null, 'video' => null, 'live' => null];

        if (! $media->isReady()) {
            return $extras;
        }

        $playbackKey = $media->playbackObjectKey();
        $ttl = (int) config('media.view_url_ttl', 60);

        if (! $media->requiresPhotoPreview()) {
            $extras['url'] = $this->storage->getSignedViewUrl(
                $media->disk,
                $playbackKey,
                $ttl,
                $media->mime_type,
                stable: ! $media->type->isVideo(),
            );
        }

        if ($downloadAll || $media->type->isVideo() || $media->requiresPhotoPreview()) {
            $extras['download_url'] = $this->storage->getSignedDownloadUrl(
                $media->disk,
                $playbackKey,
                $media->original_filename,
                $ttl,
            );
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

        $displayKey = $media->playbackDisplayKey();
        if ($displayKey !== null) {
            $extras['display_url'] = $this->storage->getSignedViewUrl(
                MediaDerivativeKind::Display->disk(),
                $displayKey,
                $ttl,
                'image/jpeg',
                stable: true,
            );
        }

        if ($media->requiresPhotoPreview()) {
            // The uploader's preview, now the display copy (older rows kept
            // it in the thumbnail slot).
            $extras['url'] = $extras['display_url'] ?? $extras['thumbnail_url'];
        }

        if ($media->type->isVideo()) {
            // Cached state only: building an admin page never waits on object
            // storage. Unresolved rows are refreshed in the background
            // (refreshUnresolved) and by the scheduled media:resolve-derived run.
            $extras['video'] = $this->hls->status($media, resolve: false);
        }
        // Cached state, as for videos: the reviewer's item view resolves it.
        $extras['live'] = $this->hls->liveStatus($media, resolve: false);

        return $extras;
    }

    /**
     * @return array<string, mixed>
     */
    public function item(Media $media, bool $downloadAll = false): array
    {
        return MediaPresenter::adminView($media, $this->extras($media, $downloadAll));
    }

    /**
     * Queue a background read of worker results for the rows shown unresolved
     * (pending streams, PDQ hashes that raise duplicate flags). Returns the ids
     * queued, so the client knows which rows to poll.
     *
     * @param  iterable<Media>  $media
     * @return list<int>
     */
    public function refreshUnresolved(iterable $media): array
    {
        return $this->refresh->queue($media);
    }

    /**
     * Cached processing state for rows a client is waiting on: database only.
     *
     * `pending` stays true while a worker result is still expected (a video's
     * stream, a photo's PDQ hash), whatever the media type.
     *
     * @return array{id: int, pending: bool, video: ?array<string, mixed>, duplicate_of_media_id: ?int, border_crop: ?array{x: float, y: float, width: float, height: float, aspect_ratio: float}}
     */
    public function processingState(Media $media): array
    {
        return [
            'id' => $media->id,
            'pending' => $this->refresh->needsRefresh($media),
            'video' => $media->type->isVideo() ? $this->hls->status($media, resolve: false) : null,
            'duplicate_of_media_id' => $media->duplicate_of_media_id,
            // Read with the PDQ hash, so it can appear once the refresh ends.
            'border_crop' => PdqImageService::borderCrop($media),
        ];
    }

    /**
     * @param  LengthAwarePaginator<int, Media>  $paginator
     * @return array{data: list<array<string, mixed>>, meta: array<string, mixed>}
     */
    public function page(LengthAwarePaginator $paginator, bool $downloadAll = false): array
    {
        $items = collect($paginator->items());
        $extras = $items
            ->mapWithKeys(fn (Media $media): array => [$media->id => $this->extras($media, $downloadAll)])
            ->all();

        $data = $items
            ->map(fn (Media $media): array => MediaPresenter::adminView($media, $extras[$media->id]))
            ->values()
            ->all();

        return [
            'data' => $data,
            'meta' => PaginationMeta::from($paginator),
        ];
    }
}
