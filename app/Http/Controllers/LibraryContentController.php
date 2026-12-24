<?php

namespace App\Http\Controllers;

use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\User;
use App\Services\Library\LibraryAccess;
use App\Services\Media\MediaAssetResponder;
use App\Services\Media\PrivatePlayback;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

class LibraryContentController extends Controller
{
    public function __construct(
        private readonly LibraryAccess $access,
        private readonly MediaAssetResponder $assets,
        private readonly PrivatePlayback $playback,
    ) {}

    public function asset(Request $request, string $ulid, string $variant): SymfonyResponse
    {
        return $this->assets->respond($request, $this->media($request->user(), $ulid), $variant);
    }

    public function hls(Request $request, string $ulid, string $path = 'master.m3u8'): SymfonyResponse
    {
        return $this->play($request, $ulid, $path, live: false);
    }

    public function live(Request $request, string $ulid, string $path = 'master.m3u8'): SymfonyResponse
    {
        return $this->play($request, $ulid, $path, live: true);
    }

    private function play(Request $request, string $ulid, string $path, bool $live): SymfonyResponse
    {
        $media = $this->media($request->user(), $ulid);

        return $this->playback->respond($request, $media, $ulid, $path, $live);
    }

    private function media(User $viewer, string $ulid): Media
    {
        $item = LibraryItem::query()->where('ulid', $ulid)->with(['owner', 'media', 'members', 'collections.members'])->firstOrFail();
        abort_unless($this->access->canViewItem($viewer, $item)
            && $item->media instanceof Media && $this->access->canViewMedia($viewer, $item->media), 404, __('Not found.'));

        return $item->media;
    }
}
