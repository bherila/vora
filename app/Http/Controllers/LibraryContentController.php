<?php

namespace App\Http\Controllers;

use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\MediaPlaybackAuditLog;
use App\Models\User;
use App\Services\Library\LibraryAccess;
use App\Services\Media\HlsService;
use App\Services\Media\MediaAssetResponder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class LibraryContentController extends Controller
{
    public function __construct(
        private readonly LibraryAccess $access,
        private readonly MediaAssetResponder $assets,
        private readonly HlsService $hls,
    ) {}

    public function asset(Request $request, string $ulid, string $variant): SymfonyResponse
    {
        return $this->assets->respond($request, $this->media($request->user(), $ulid), $variant);
    }

    public function hls(Request $request, string $ulid, string $path = 'master.m3u8'): Response|RedirectResponse
    {
        return $this->play($request, $ulid, $path, live: false);
    }

    public function live(Request $request, string $ulid, string $path = 'master.m3u8'): Response|RedirectResponse
    {
        return $this->play($request, $ulid, $path, live: true);
    }

    private function play(Request $request, string $ulid, string $path, bool $live): Response|RedirectResponse
    {
        $media = $this->media($request->user(), $ulid);
        abort_unless($this->hls->isSafeRelativePath($path) && $this->hls->isPlayerAssetPath($path), 404, 'Not found.');
        $ready = $live
            ? $media->hasLiveClip() && $this->hls->ensureLiveResolved($media)
            : $media->type->isVideo() && $this->hls->ensureResolved($media);
        abort_unless($ready, 404, 'Not found.');
        $action = $live ? 'library_live' : 'library_hls';
        if (($dkId = $this->hls->keyId($path)) !== null) {
            $key = $this->hls->dataKey($media, $dkId, $live);
            abort_if($key === null, 404, 'Not found.');
            $this->audit($request, $media, $ulid, 'hls_key', $path);

            return response($key, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store']);
        }

        if ($this->hls->isManifestPath($path)) {
            $childUrl = fn (string $child): string => route($live ? 'library.live' : 'library.hls', ['ulid' => $ulid, 'path' => $child], false);
            $manifest = $live ? $this->hls->liveManifest($media, $path, $childUrl) : $this->hls->manifest($media, $path, $childUrl);
            abort_unless($manifest !== null, 404, 'Not found.');
            $this->audit($request, $media, $ulid, $action.'_manifest', $path);

            return response($manifest['body'], 200, ['Content-Type' => $manifest['contentType'], 'Cache-Control' => 'private, no-store']);
        }
        $segment = $live ? $this->hls->liveSegmentRedirect($media, $path) : $this->hls->segmentRedirect($media, $path);
        abort_unless($segment !== null, 404, 'Not found.');
        // Repeat fetches within the redirect's max-age come from the browser
        // cache and are not audited again.
        $this->audit($request, $media, $ulid, $action.'_segment_redirect', $path);

        return redirect()->away($segment['url'], 302, ['Cache-Control' => $segment['cache_control']]);
    }

    private function media(User $viewer, string $ulid): Media
    {
        $item = LibraryItem::query()->where('ulid', $ulid)->with(['owner', 'media', 'members', 'collections.members'])->firstOrFail();
        abort_unless($this->access->canViewItem($viewer, $item)
            && $item->media instanceof Media && $this->access->canViewMedia($viewer, $item->media), 404, 'Not found.');

        return $item->media;
    }

    private function audit(Request $request, Media $media, string $ulid, string $action, string $path): void
    {
        MediaPlaybackAuditLog::query()->create([
            'media_id' => $media->id, 'user_id' => $request->user()->id,
            'action' => $action, 'path' => $path,
            'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(),
            'metadata' => ['library_item_ulid' => $ulid],
        ]);
    }
}
