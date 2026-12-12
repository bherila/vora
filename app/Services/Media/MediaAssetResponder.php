<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\FileStorageService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves an image variant (`thumbnail` or `original`) of media the caller has
 * already authorized. Shared by the visitor asset route and the Library's
 * asset route so both apply the same rules.
 *
 * An approved image whose storage key is opaque (MediaObjectKeys: no user-id
 * segment) is answered with a 302 to a presigned GET, so PHP does not carry
 * the bytes. The URL is signed as of the start of a time bucket, so it is the
 * same for every request in that bucket and the browser reuses the image it
 * cached for it; the 302 itself is privately cacheable for less than the URL
 * has left to live.
 *
 * Any other approved image (a legacy key, which must never reach a browser, or
 * a disk that cannot presign) is streamed and may be kept in the viewer's
 * browser for `media.asset_cache_max_age` seconds, then revalidated with a
 * strong ETag. Every answer, 302 and 304 included, is produced only after the
 * caller's authorization ran, so caching never bypasses MediaPolicy or
 * Library access. Video and Event originals and pending or rejected media are always
 * streamed with `no-store`.
 *
 * There is deliberately no `Vary: Cookie`. Laravel re-encrypts the session
 * and XSRF cookies with a fresh IV on every response, so the Cookie header
 * changes after every request and a Cookie-varied entry would never be
 * reused. `private` keeps shared caches out; within one browser profile an
 * account switch can see an image the previous session was allowed to see
 * for at most the same short max-age (docs/media/storage-and-buckets.md).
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
            if ($media->purpose === MediaPurpose::Event) {
                $viewer = $request->user();
                abort_unless($viewer instanceof User && app(EventAccess::class)->canDownloadOriginal($viewer, $media), 404, 'Not found.');
            }
            $disk = $media->disk;
            $key = $media->playbackObjectKey();
            $contentType = $media->mime_type;
        }
        abort_unless(is_string($key) && $key !== '', 404, 'Not found.');

        if ($this->isCacheableImage($media, $variant) && $this->mayRedirect($disk, $key)) {
            return $this->redirect($disk, $key, $contentType);
        }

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
        if (! $this->isCacheableImage($media, $variant)) {
            return 0;
        }

        return max(0, (int) config('media.asset_cache_max_age', 0));
    }

    private function isCacheableImage(Media $media, string $variant): bool
    {
        return $media->isApprovedContent() && ! ($variant === 'original' && ($media->type->isVideo() || $media->purpose === MediaPurpose::Event));
    }

    /**
     * A key with a user-id segment is never handed to a browser: the redirect
     * target would link the image to the uploader's account.
     */
    private function mayRedirect(string $disk, string $key): bool
    {
        return (bool) config('media.direct_assets.enabled', false)
            && ! MediaObjectKeys::exposesUserId($key)
            && $this->storage->providesDirectUrls($disk);
    }

    private function redirect(string $disk, string $key, string $contentType): Response
    {
        $timing = self::directUrlTiming(now()->getTimestamp());
        $url = $this->storage->getStableViewUrl(
            $disk,
            $key,
            $timing['signed_at'],
            $timing['expires_at'],
            $contentType,
            'private, max-age='.$timing['image_max_age'],
        );

        return redirect()->away($url, 302, [
            'Cache-Control' => $timing['redirect_max_age'] > 0 ? 'private, max-age='.$timing['redirect_max_age'] : 'private, no-store',
        ]);
    }

    /**
     * Signing window for a request at $now: signed at the start of the
     * current bucket, valid for url_ttl from then. The bucket is at most half
     * the lifetime, and the redirect is cached for no longer than the
     * shortest life a URL from this bucket can have left, so a cached 302
     * never points at an expired URL.
     *
     * @return array{signed_at: int, expires_at: int, redirect_max_age: int, image_max_age: int}
     */
    public static function directUrlTiming(int $now): array
    {
        $ttl = min(604_800, max(60, (int) config('media.direct_assets.url_ttl', 1200)));
        $bucket = max(1, min((int) config('media.direct_assets.url_bucket', 600), intdiv($ttl, 2)));
        $signedAt = intdiv($now, $bucket) * $bucket;

        return [
            'signed_at' => $signedAt,
            'expires_at' => $signedAt + $ttl,
            'redirect_max_age' => max(0, min((int) config('media.direct_assets.redirect_max_age', 300), $ttl - $bucket)),
            // Only reachable through a redirect the app issued after
            // authorization, so the bytes may live as long as the URL.
            'image_max_age' => $ttl,
        ];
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
