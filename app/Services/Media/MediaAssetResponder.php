<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Services\FileStorageService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves an image variant (`thumbnail` or `original`) of media the caller has
 * already authorized. Shared by the visitor asset route and the Library's
 * asset route so both apply the same caching rules.
 *
 * Approved images may be kept in the viewer's browser for
 * `media.asset_cache_max_age` seconds (`private`, varying on the session
 * cookie) and are then revalidated with a strong ETag. A 304 is only ever
 * produced here, after the caller's authorization ran, so revalidation never
 * bypasses MediaPolicy or Library access. Everything else (video originals,
 * pending or rejected media) stays `no-store`.
 */
class MediaAssetResponder
{
    public function __construct(private readonly FileStorageService $storage) {}

    public function respond(Request $request, Media $media, string $variant, bool $allowVideoOriginal = false): Response
    {
        if ($variant === 'thumbnail') {
            $disk = (string) config('media.thumbnail_disk');
            $key = $media->playbackThumbnailKey();
            $contentType = 'image/jpeg';
        } else {
            abort_unless($variant === 'original' && (! $media->type->isVideo() || $allowVideoOriginal), 404, 'Not found.');
            $disk = $media->disk;
            $key = $media->playbackObjectKey();
            $contentType = $media->mime_type;
        }
        abort_unless(is_string($key) && $key !== '', 404, 'Not found.');

        $metadata = $this->storage->objectMetadata($disk, $key);
        abort_unless($metadata !== null, 404, 'Not found.');

        $maxAge = $this->cacheMaxAge($media, $variant);
        $headers = [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($maxAge === 0) {
            // Do not let a browser reuse bytes after logout, account switch,
            // or access revocation without re-running authorization.
            $headers['Cache-Control'] = 'private, no-store';
        } else {
            $etag = $this->etag($disk, $key, $metadata);
            $cacheHeaders = [
                'Cache-Control' => 'private, max-age='.$maxAge,
                'ETag' => $etag,
                // The URL carries no viewer-specific token; the session does.
                'Vary' => 'Cookie',
            ];
            if ($this->matches($request, $etag)) {
                return response('', 304, $cacheHeaders);
            }
            $headers += $cacheHeaders;
        }

        $stream = $this->storage->readStream($disk, $key);
        abort_unless(is_resource($stream), 404, 'Not found.');
        $headers['Content-Length'] = (string) $metadata['size'];

        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, $headers);
    }

    /**
     * Seconds a browser may keep this variant, or 0 for `no-store`. Only
     * images of approved media are cacheable: a pending or rejected item can
     * change hands between review states, and a video original is a large,
     * owner/admin-only download.
     */
    public function cacheMaxAge(Media $media, string $variant): int
    {
        if (! $media->isApprovedContent() || ($variant === 'original' && $media->type->isVideo())) {
            return 0;
        }

        return max(0, (int) config('media.asset_cache_max_age', 0));
    }

    /**
     * Strong validator for the stored bytes. Keyed with the app key so it
     * cannot be used to test guesses about the storage key, which for legacy
     * uploads contains the uploader's numeric user id.
     *
     * @param  array{size: int, last_modified: ?int, etag: ?string}  $metadata
     */
    private function etag(string $disk, string $key, array $metadata): string
    {
        $material = implode("\n", [$disk, $key, $metadata['size'], $metadata['last_modified'] ?? '', $metadata['etag'] ?? '']);

        return '"'.substr(hash_hmac('sha256', $material, (string) config('app.key')), 0, 32).'"';
    }

    private function matches(Request $request, string $etag): bool
    {
        foreach ($request->getETags() as $candidate) {
            $candidate = str_starts_with($candidate, 'W/') ? substr($candidate, 2) : $candidate;
            if ($candidate === '*' || $candidate === $etag) {
                return true;
            }
        }

        return false;
    }
}
