<?php

namespace App\Services\Media;

use App\Enums\EventVisibility;
use App\Enums\MediaDerivativeKind;
use App\Enums\MediaPurpose;
use App\Models\Media;
use App\Models\MediaObject;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\FileStorageService;
use App\Support\SignedUrlWindow;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves an image variant (`thumbnail`, `display` or `original`) of media the
 * caller has already authorized. `display` is a photo's ≤2048px display copy,
 * which viewers show instead of the original when there is one. Listings and the visitor/Library asset routes share
 * the same direct-delivery eligibility and signing window.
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
 * account switch can retain previously authorized images. Issued storage
 * URLs also remain usable until expiry; see the separate signature and byte
 * cache bounds in docs/media/storage-and-buckets.md.
 */
class MediaAssetResponder
{
    /** @var \WeakMap<Media, bool> */
    private \WeakMap $upgradeRoutes;

    public function __construct(private readonly FileStorageService $storage, private readonly PhotoDisplayUpgrade $upgrades)
    {
        $this->upgradeRoutes = new \WeakMap;
    }

    /** @param list<Media> $items */
    public function prepareRoutes(array $items): void
    {
        $viewer = auth()->user();
        $widths = $viewer instanceof User ? $this->upgrades->largest($items, $viewer) : [];
        foreach ($items as $item) {
            $this->upgradeRoutes[$item] = PhotoDisplayUpgrade::eligible($item)
                && ($widths[$item->version_group_ulid] ?? 0) > $item->version_width;
        }
    }

    public function upgradeRoute(Media $media): bool
    {
        if (! PhotoDisplayUpgrade::eligible($media)) {
            return false;
        }
        if (! isset($this->upgradeRoutes[$media])) {
            $this->prepareRoutes([$media]);
        }

        return $this->upgradeRoutes[$media];
    }

    public function respond(Request $request, Media $media, string $variant, bool $allowVideoOriginal = false, bool $privateChat = false): Response
    {
        $kind = MediaDerivativeKind::tryFrom($variant);
        $viewer = $request->user();
        if (! $privateChat && $kind !== null && $viewer instanceof User) {
            $jpeg = $this->upgrades->jpeg($media, $viewer, $kind);
            if ($jpeg !== null) {
                return response($jpeg, 200, [
                    'Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => 'inline',
                ]);
            }
        }
        // Small gallery photos have no display derivative. If a better
        // version disappears, serve the same source their listing used.
        if ($variant === 'display' && $media->isGalleryMedia() && ! $media->type->isVideo()
            && $media->playbackDisplayKey() === null && ! $media->requiresPhotoPreview() && $media->version_sha256 !== null) {
            $variant = 'original';
        }
        $asset = $this->asset($media, $variant, $allowVideoOriginal);
        abort_unless($asset !== null, 404, __('Not found.'));
        ['disk' => $disk, 'key' => $key, 'content_type' => $contentType] = $asset;
        if ($variant === 'original' && $media->purpose === MediaPurpose::Event) {
            $viewer = $request->user();
            abort_unless($viewer instanceof User && app(EventAccess::class)->canDownloadOriginal($viewer, $media), 404, __('Not found.'));
        }

        if (! $privateChat && $this->canServeDirectly($media, $variant, $disk, $key)) {
            return $this->redirect($disk, $key, $contentType);
        }

        $metadata = $this->storage->objectMetadata($disk, $key);
        abort_unless($metadata !== null, 404, __('Not found.'));

        $maxAge = $privateChat ? 0 : $this->cacheMaxAge($media, $variant);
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
        abort_unless(is_resource($stream), 404, __('Not found.'));
        $headers['Content-Length'] = (string) $metadata['size'];

        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, $headers);
    }

    /** @return array{disk: string, key: string, content_type: string}|null */
    private function asset(Media $media, string $variant, bool $allowVideoOriginal = false): ?array
    {
        if ($variant === 'thumbnail') {
            $disk = (string) config('media.thumbnail_disk');
            $key = $media->playbackThumbnailKey();
            $contentType = 'image/jpeg';
        } elseif ($variant === 'display') {
            $disk = MediaDerivativeKind::Display->disk();
            $key = $media->playbackDisplayKey();
            $contentType = 'image/jpeg';
        } else {
            if ($variant !== 'original' || ($media->type->isVideo() && ! $allowVideoOriginal)) {
                return null;
            }
            $disk = $media->disk;
            $key = $media->playbackObjectKey();
            $contentType = $media->mime_type;
        }

        return is_string($key) && $key !== '' ? ['disk' => $disk, 'key' => $key, 'content_type' => $contentType] : null;
    }

    /**
     * Image locations for a listing its caller has already authorized. The
     * Library supplies its own route/ULID, retaining its independent access.
     * No object reads, network requests or stored signed URLs are involved.
     *
     * @return array{url: ?string, thumbnail_url: ?string, url_fallback: ?string, thumbnail_url_fallback: ?string}
     */
    public function imageUrls(Media $media, string $routeName = 'media.asset', ?string $routeUlid = null, bool $previewOnly = false): array
    {
        $urls = ['url' => null, 'thumbnail_url' => null, 'url_fallback' => null, 'thumbnail_url_fallback' => null];
        if (! $media->isReady()) {
            return $urls;
        }
        if ($this->upgradeRoute($media)) {
            foreach (['url' => 'display', 'thumbnail_url' => 'thumbnail'] as $field => $kind) {
                if ($kind === 'thumbnail' && $media->playbackThumbnailKey() === null) {
                    continue;
                }
                $urls[$field] = route($routeName, ['ulid' => $routeUlid ?? $media->ulid, 'variant' => $kind], false);
            }

            return $urls;
        }
        $variants = [];
        $display = $this->displayVariant($media, $previewOnly);
        if ($display !== null) {
            $variants['url'] = $display;
        }
        if ($media->playbackThumbnailKey() !== null) {
            $variants['thumbnail_url'] = 'thumbnail';
        }
        foreach ($variants as $field => $variant) {
            $fallback = route($routeName, ['ulid' => $routeUlid ?? $media->ulid, 'variant' => $variant], false);
            $asset = $this->asset($media, $variant);
            if ($asset !== null && $this->canServeDirectly($media, $variant, $asset['disk'], $asset['key'])) {
                $urls[$field] = $this->signedUrl($asset['disk'], $asset['key'], $asset['content_type'], self::directUrlTiming(now()->getTimestamp()));
                $urls[$field.'_fallback'] = $fallback;
            } else {
                $urls[$field] = $fallback;
            }
        }

        return $urls;
    }

    /**
     * The variant a viewer shows as the photo itself: its display copy when
     * it has one, otherwise the original, or the thumbnail when the original
     * may not be shown ($previewOnly: an Event original this viewer may not
     * download) or browsers cannot show it (HEIC/HEIF without a display copy).
     * Null for a video, or when there is nothing to show.
     */
    public function displayVariant(Media $media, bool $previewOnly = false): ?string
    {
        if ($media->type->isVideo()) {
            return null;
        }
        if ($media->playbackDisplayKey() !== null || $this->upgradeRoute($media)) {
            return 'display';
        }
        if ($previewOnly || $media->requiresPhotoPreview()) {
            return $media->playbackThumbnailKey() !== null ? 'thumbnail' : null;
        }

        return 'original';
    }

    private function canServeDirectly(Media $media, string $variant, string $disk, string $key): bool
    {
        return $media->isReady() && $this->isCacheableImage($media, $variant) && $this->mayRedirect($disk, $key);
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
        if ($media->purpose === MediaPurpose::Event) {
            // Revoking a guest's membership must also revoke a previously
            // listed preview. Only all-attendee thumbnails and display copies
            // can go direct; originals keep their download check.
            // Never lazy-load an Event for each card in a mixed listing.
            if ($variant === 'original' || ! $media->relationLoaded('event')
                || $media->event?->visibility !== EventVisibility::Everyone) {
                return false;
            }
        }

        return $media->isApprovedContent() && ! ($variant === 'original' && $media->type->isVideo());
    }

    /**
     * A key with a user-id segment is never handed to a browser: the redirect
     * target would link the image to the uploader's account.
     */
    private function mayRedirect(string $disk, string $key): bool
    {
        return (bool) config('media.direct_assets.enabled', false)
            && ! str_starts_with($key, MediaObject::VERIFIED_PREFIX)
            && ! MediaObjectKeys::exposesUserId($key)
            && $this->storage->providesDirectUrls($disk);
    }

    private function redirect(string $disk, string $key, string $contentType): Response
    {
        $timing = self::directUrlTiming(now()->getTimestamp());
        $url = $this->signedUrl($disk, $key, $contentType, $timing);

        return redirect()->away($url, 302, [
            'Cache-Control' => $timing['redirect_max_age'] > 0 ? 'private, max-age='.$timing['redirect_max_age'] : 'private, no-store',
        ]);
    }

    /** @param array{signed_at: int, expires_at: int, redirect_max_age: int, image_max_age: int} $timing */
    private function signedUrl(string $disk, string $key, string $contentType, array $timing): string
    {
        return $this->storage->getStableViewUrl(
            $disk, $key, $timing['signed_at'], $timing['expires_at'], $contentType,
            'private, max-age='.$timing['image_max_age'],
        );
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
        $window = SignedUrlWindow::at($now, (int) config('media.direct_assets.url_ttl', 1200), (int) config('media.direct_assets.url_bucket', 600));
        $ttl = $window['expires_at'] - $window['signed_at'];

        return [
            'signed_at' => $window['signed_at'],
            'expires_at' => $window['expires_at'],
            'redirect_max_age' => max(0, min((int) config('media.direct_assets.redirect_max_age', 300), $ttl - $window['bucket'])),
            // Issued only after listing or asset-route authorization. Byte
            // freshness starts at retrieval, independently of URL expiry.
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
