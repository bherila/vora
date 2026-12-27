<?php

namespace App\Http\Controllers;

use App\Enums\MediaPurpose;
use App\Http\Requests\Hidden\HideSelectionRequest;
use App\Http\Requests\Hidden\StoreHiddenItemRequest;
use App\Http\Requests\Hidden\UnhideSelectionRequest;
use App\Models\Media;
use App\Models\MediaHide;
use App\Models\User;
use App\Services\Media\HiddenItems;
use App\Services\Media\MediaAssetResponder;
use App\Services\Media\MediaResponseService;
use App\Services\Media\PdqImageService;
use App\Support\PaginationMeta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Photos and videos a person hid from their own view (docs/media/hidden-items.md). */
class HiddenItemController extends Controller
{
    public function __construct(
        private readonly HiddenItems $hidden,
        private readonly MediaResponseService $responder,
        private readonly MediaAssetResponder $assets,
    ) {}

    public function page(): View
    {
        return view('user.hidden-items');
    }

    public function index(Request $request): JsonResponse
    {
        $page = $this->hidden->page($request->user());
        $this->assets->prepareRoutes(array_column($page->items(), 'media'));

        return response()->json([
            'success' => true,
            'data' => array_map(fn (array $entry): array => ['media' => $this->media($entry['media'])] + $entry, $page->items()),
            'meta' => PaginationMeta::from($page),
        ]);
    }

    public function store(StoreHiddenItemRequest $request): JsonResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $media = Media::query()->where('ulid', $request->validated('media'))->first();
        if ($media instanceof Media && $media->user_id === $viewer->id && $viewer->can('view', $media)) {
            return response()->json(['success' => false, 'message' => __('You can’t hide your own upload.')], 422);
        }
        // The same answer for a missing item and one this viewer cannot see.
        $media = $media === null ? null : $this->hidden->visible($viewer)->whereKey($media->id)->first();
        abort_unless($media instanceof Media, 404, __('Not found.'));

        $hide = $this->hidden->hide($viewer, $media, $request->validated('scope') === 'photo');

        return response()->json(['success' => true, 'data' => $this->hidden->presentState($hide) + [
            // Where the Event viewer goes next: another version in view, which
            // after hiding the whole photo can only be the viewer's own.
            'next_ulid' => $this->hidden->remainingVersion($viewer, $media),
        ]], 201);
    }

    /** Unhiding what is already back is not an error: the answer is the same. */
    public function destroy(Request $request, string $ulid): JsonResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $still = $this->hidden->unhide($viewer, $ulid);

        return response()->json(['success' => true, 'data' => [
            'still_hidden' => $still === null ? null : $this->hidden->presentState($still),
        ]]);
    }

    /** Hides what it can of a selection; `hidden` says how many items that was. */
    public function storeSelection(HideSelectionRequest $request): JsonResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $ulids = $request->validated('ulids');
        $hides = $this->hidden->hideSelection($viewer, $ulids);
        if ($hides === []) {
            $own = Media::query()->whereIn('ulid', $ulids)->where('user_id', $viewer->id)->exists();
            // The same answer for missing items and ones this viewer cannot see.
            abort_unless($own, 404, __('Not found.'));

            return response()->json(['success' => false, 'message' => __('You can’t hide your own uploads.')], 422);
        }

        return response()->json(['success' => true, 'data' => [
            // What one Undo names. Two versions of the same photo share a hide.
            'hides' => array_values(array_unique(array_map(fn (MediaHide $hide): string => $hide->set_ulid, $hides))),
            'hidden' => count($hides),
        ]], 201);
    }

    public function destroySelection(UnhideSelectionRequest $request): JsonResponse
    {
        /** @var User $viewer */
        $viewer = $request->user();
        $this->hidden->unhideSelection($viewer, $request->validated('hides'));

        return response()->json(['success' => true]);
    }

    /** @return array<string, mixed> */
    private function media(Media $media): array
    {
        $event = $media->purpose === MediaPurpose::Event ? $media->event : null;
        $preview = $this->responder->visitorPreview($media);

        return [
            'ulid' => $media->ulid,
            'type' => $media->type->value,
            'title' => $media->title,
            'href' => $event !== null ? '/events?media='.$media->ulid : route('media.view', ['ulid' => $media->ulid], false),
            'event' => $event === null ? null : ['name' => $event->name, 'timezone' => $event->timezone],
            'taken_at' => ($event === null ? $media->created_at : $media->gallery_sort_at)?->toIso8601String(),
            // Media shared as a persona names the persona, never its account.
            'uploader' => $media->character?->display_name ?? ($media->user?->display_name ?: $media->user?->name),
            'display_crop' => $preview['thumbnail_url'] === null ? null : PdqImageService::displayCrop($media),
            ...$preview,
        ];
    }
}
