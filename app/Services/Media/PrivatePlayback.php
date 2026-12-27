<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Models\MediaPlaybackAuditLog;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The caller must resolve the Library item, message or report on every request. */
final class PrivatePlayback
{
    public function __construct(private readonly HlsService $hls) {}

    public function respond(Request $request, Media $media, string $ulid, string $path, bool $live = false, ?string $privateRoute = null): Response
    {
        abort_unless($this->hls->isSafeRelativePath($path) && $this->hls->isPlayerAssetPath($path), 404, __('Not found.'));
        $ready = $live
            ? $media->hasLiveClip() && $this->hls->ensureLiveResolved($media)
            : $media->type->isVideo() && $this->hls->ensureResolved($media);
        abort_unless($ready, 404, __('Not found.'));
        $action = $privateRoute ? 'chat_hls' : ($live ? 'library_live' : 'library_hls');
        if (($dkId = $this->hls->keyId($path)) !== null) {
            $key = $this->hls->dataKey($media, $dkId, $live);
            abort_if($key === null, 404, __('Not found.'));
            $this->audit($request, $media, $ulid, 'hls_key', $path);

            return response($key, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store']);
        }

        if ($this->hls->isManifestPath($path)) {
            $childUrl = fn (string $child): string => route($privateRoute ?? ($live ? 'library.live' : 'library.hls'), ['ulid' => $ulid, 'path' => $child], false);
            $manifest = $live ? $this->hls->liveManifest($media, $path, $childUrl) : $this->hls->manifest($media, $path, $childUrl);
            abort_unless($manifest !== null, 404, __('Not found.'));
            $this->audit($request, $media, $ulid, $action.'_manifest', $path);
            app(MediaAccessLog::class)->played($request->user(), $media);

            return response($manifest['body'], 200, ['Content-Type' => $manifest['contentType'], 'Cache-Control' => 'private, no-store']);
        }
        if ($privateRoute !== null) {
            // Never issue a reusable storage URL for expiring content.
            $segment = $this->hls->privateSegment($media, $path);
            abort_if($segment === null, 404);
            $this->audit($request, $media, $ulid, 'chat_hls_segment', $path);

            return response()->stream(static function () use ($segment): void {
                try {
                    fpassthru($segment['stream']);
                } finally {
                    fclose($segment['stream']);
                }
            }, 200, ['Content-Type' => $segment['type'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
        }
        $segment = $live ? $this->hls->liveSegmentRedirect($media, $path) : $this->hls->segmentRedirect($media, $path);
        abort_unless($segment !== null, 404, __('Not found.'));
        // Repeat fetches within the redirect's max-age come from the browser
        // cache and are not audited again.
        $this->audit($request, $media, $ulid, $action.'_segment_redirect', $path);

        return redirect()->away($segment['url'], 302, ['Cache-Control' => $segment['cache_control']]);
    }

    private function audit(Request $request, Media $media, string $ulid, string $action, string $path): void
    {
        MediaPlaybackAuditLog::query()->create([
            'media_id' => $media->id, 'user_id' => $request->user()->id,
            'action' => $action, 'path' => $path,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            'metadata' => $request->routeIs('library.*') ? ['library_item_ulid' => $ulid] : ['private' => true],
        ]);
    }
}
