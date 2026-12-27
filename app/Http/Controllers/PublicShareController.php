<?php

namespace App\Http\Controllers;

use App\Enums\MediaDerivativeKind;
use App\Enums\RestrictionCapability;
use App\Models\Media;
use App\Models\MediaPlaybackAuditLog;
use App\Models\MediaShareLink;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\HlsService;
use App\Services\Media\PdqImageService;
use App\Services\Media\ShareLinkService;
use App\Services\Media\SharePreview;
use App\Services\Moderation\RestrictionGate;
use App\Support\HeifPhoto;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The page and files behind a public share link, for visitors without an
 * account. Every request re-checks the link (ShareLinkService::isUsable), so
 * revoking it, its expiry, or any change to the item or the people involved
 * takes effect at once. Nothing here is cached by the browser or indexed.
 *
 * A signed-in visitor who can see the item anyway is sent to its usual page,
 * whatever state the link is in: the link only ever adds access for people
 * without it, and that is decided when they open it.
 */
class PublicShareController extends Controller
{
    /** Sent with every response: the token in the URL must not leak onward. */
    private const PRIVATE_HEADERS = [
        'Cache-Control' => 'private, no-store',
        'Referrer-Policy' => 'no-referrer',
        'X-Robots-Tag' => 'noindex, nofollow, noarchive',
    ];

    public function __construct(
        private readonly ShareLinkService $links,
        private readonly FileStorageService $storage,
        private readonly HlsService $hls,
        private readonly RestrictionGate $restrictions,
    ) {}

    public function show(Request $request, string $token): Response|RedirectResponse
    {
        $link = $this->links->findByToken($token);
        $media = $link?->media;

        if ($media instanceof Media && $this->viewerCanAlreadySee($request->user(), $media)) {
            return redirect()->route('media.view', ['ulid' => $media->ulid])->withHeaders(self::PRIVATE_HEADERS);
        }

        if (! $link instanceof MediaShareLink || ! $media instanceof Media || ! $this->links->isUsable($link)) {
            return $this->unavailable($request);
        }

        if (! $request->isMethod('HEAD') && ! SharePreview::isUnfurler($request->userAgent())) {
            $this->links->recordView($link);
        }
        $isVideo = $media->type->isVideo();
        $live = null;
        if ($this->includesLive($link, $media)) {
            $live = $this->hls->liveStatus($media);
            if (($live['status'] ?? null) === 'ready') {
                $live['master_url'] = route('share.hls', ['token' => $token, 'path' => 'master.m3u8'], false);
            }
        }

        $preview = $this->includesPreview($link, $media) ? [
            'title' => trim((string) $media->title) ?: ($isVideo ? __('Shared video') : __('Shared photo')),
            'image' => $media->playbackThumbnailKey() !== null ? route('share.preview', ['token' => $token]) : null,
        ] : null;

        return response()->view('share.show', ['preview' => $preview, 'initialData' => ['share' => [
            'title' => $media->title,
            'byline' => $this->links->byline($media),
            'type' => $media->type->value,
            'image_url' => $isVideo ? null : route('share.image', ['token' => $token, 'variant' => 'display'], false),
            'display_crop' => PdqImageService::displayCrop($media),
            'poster_url' => $media->playbackThumbnailKey() !== null ? route('share.image', ['token' => $token, 'variant' => 'poster'], false) : null,
            'live' => $live,
            'thumbnails_url' => $isVideo && $this->hls->status($media)['thumbnails_url'] !== null
                ? route('share.hls', ['token' => $token, 'path' => HlsService::THUMBNAILS], false) : null,
            'hls_url' => $isVideo ? route('share.hls', ['token' => $token, 'path' => 'master.m3u8'], false) : null,
            'expires_at' => $link->expires_at->toIso8601String(),
        ]]], 200, self::PRIVATE_HEADERS);
    }

    private function includesPreview(MediaShareLink $link, Media $media): bool
    {
        return $link->include_preview && $link->creator instanceof User && $this->links->canIncludePreview($link->creator, $media);
    }

    public function preview(string $token, SharePreview $preview): Response
    {
        $link = $this->usableLink($token);
        $media = $link->media;
        abort_unless($media instanceof Media && $this->includesPreview($link, $media), 404);
        $jpeg = $preview->jpeg($media);
        abort_if($jpeg === null, 404);

        return response($jpeg, 200, self::PRIVATE_HEADERS + [
            'Content-Type' => 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function image(string $token, string $variant): StreamedResponse
    {
        $media = $this->usableLink($token)->media;

        if ($variant === 'poster') {
            $disk = (string) config('media.thumbnail_disk');
            $key = $media->playbackThumbnailKey();
            $contentType = 'image/jpeg';
        } elseif ($media->playbackDisplayKey() !== null) {
            // The display copy, never the original: a share link shows the
            // photo, it does not hand out the uploaded file.
            $disk = MediaDerivativeKind::Display->disk();
            $key = $media->playbackDisplayKey();
            $contentType = 'image/jpeg';
        } elseif (! $media->type->isVideo() && ! HeifPhoto::isMimeType($media->mime_type)) {
            $disk = $media->disk;
            $key = $media->playbackObjectKey();
            $contentType = $media->mime_type;
        } else {
            // Browsers cannot show a HEIC/HEIF original; its JPEG preview is
            // what every page shows. A video's original is never served here.
            abort_if($media->type->isVideo(), 404, __('Not found.'));
            $disk = (string) config('media.thumbnail_disk');
            $key = $media->playbackThumbnailKey();
            $contentType = 'image/jpeg';
        }

        abort_unless(is_string($key) && $key !== '', 404, __('Not found.'));
        $stream = $this->storage->readStream($disk, $key);
        abort_unless(is_resource($stream), 404, __('Not found.'));

        $headers = self::PRIVATE_HEADERS + [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
        ];
        $size = $this->storage->getFileSize($disk, $key);
        if ($size !== null) {
            $headers['Content-Length'] = (string) $size;
        }

        return response()->stream(static function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, 200, $headers);
    }

    public function hls(Request $request, string $token, string $path = 'master.m3u8'): BaseResponse
    {
        $link = $this->usableLink($token);
        $media = $link->media;
        $live = $this->includesLive($link, $media);
        abort_unless($live || $media->type->isVideo(), 404, __('Not found.'));
        abort_unless($this->hls->isSafeRelativePath($path) && $this->hls->isPlayerAssetPath($path), 404, __('Not found.'));
        abort_unless($live ? $this->hls->ensureLiveResolved($media) : $this->hls->ensureResolved($media), 404, __('Not found.'));

        if (($dkId = $this->hls->keyId($path)) !== null) {
            $key = $this->hls->dataKey($media, $dkId, $live);
            abort_if($key === null, 404, __('Not found.'));
            $this->audit($request, $media, $token, 'hls_key', $path);

            return response($key, 200, self::PRIVATE_HEADERS + ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store']);
        }

        if ($this->hls->isManifestPath($path)) {
            $base = route('share.hls', ['token' => $token]);
            $childUrl = fn (string $child): string => $base.'/'.$child;
            $manifest = $live ? $this->hls->liveManifest($media, $path, $childUrl) : $this->hls->manifest($media, $path, $childUrl);
            abort_if($manifest === null, 404, __('Not found.'));
            $this->audit($request, $media, $token, 'hls_manifest', $path);

            return response($manifest['body'], 200, self::PRIVATE_HEADERS + ['Content-Type' => $manifest['contentType']]);
        }

        $url = $live ? ($this->hls->liveSegmentRedirect($media, $path)['url'] ?? null) : $this->hls->segmentUrl($media, $path);
        abort_if($url === null, 404, __('Not found.'));
        $this->audit($request, $media, $token, 'hls_segment_redirect', $path);

        return redirect()->away($url, 302)->withHeaders(self::PRIVATE_HEADERS);
    }

    private function includesLive(MediaShareLink $link, Media $media): bool
    {
        return $link->include_live && $link->creator instanceof User && $this->links->canIncludeLive($link->creator, $media);
    }

    private function usableLink(string $token): MediaShareLink
    {
        $link = $this->links->findByToken($token);
        abort_unless($link instanceof MediaShareLink && $this->links->isUsable($link) && $link->media instanceof Media, 404, __('Not found.'));

        return $link;
    }

    private function viewerCanAlreadySee(?User $viewer, Media $media): bool
    {
        if (! $viewer instanceof User || ! $viewer->isApproved() || ! $viewer->canLogin()) {
            return false;
        }
        if ($media->user_id !== $viewer->id && $this->restrictions->denies($viewer, RestrictionCapability::MediaView)) {
            return false;
        }

        return $viewer->can('view', $media);
    }

    /**
     * The same page whether the link never existed, expired or was revoked.
     * A visitor without an account is offered a sign-in that returns here, so
     * someone who can see the item anyway reaches it.
     */
    private function unavailable(Request $request): Response
    {
        if ($request->user() === null && $request->hasSession()) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return response()->view('share.unavailable', [
            'signedIn' => $request->user() !== null,
        ], 404, self::PRIVATE_HEADERS);
    }

    private function audit(Request $request, Media $media, string $token, string $action, string $path): void
    {
        MediaPlaybackAuditLog::query()->create([
            'media_id' => $media->id,
            'user_id' => $request->user()?->id,
            'action' => $action,
            'path' => $path,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'metadata' => ['share_link_hash_prefix' => substr(MediaShareLink::hashToken($token), 0, 12)],
        ]);
    }
}
