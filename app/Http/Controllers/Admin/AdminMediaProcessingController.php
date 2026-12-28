<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\PhotoCopiesRequest;
use App\Models\Media;
use App\Services\Media\PhotoCopies;
use App\Services\Media\VideoQueue;
use App\Services\Media\VideoQueueRefresh;
use App\Services\Media\VideoRetry;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Admin → Media processing (docs/media/media-processing.md). */
class AdminMediaProcessingController extends Controller
{
    public function __construct(
        private readonly VideoQueue $videos,
        private readonly PhotoCopies $photos,
    ) {}

    public function index(): View
    {
        return view('admin.media-processing');
    }

    /** Polled while the page is open. Answers from the database and the cache alone. */
    public function status(VideoQueueRefresh $refresh): JsonResponse
    {
        $data = ['now' => now()->toIso8601String(), 'videos' => $this->videos->overview(), 'photos' => $this->photos->overview()];
        $refresh->afterResponse();

        return response()->json(['success' => true, 'data' => $data])->header('Cache-Control', 'private, no-store');
    }

    public function photos(PhotoCopiesRequest $request): JsonResponse
    {
        $page = $this->photos->page($request->cursor());

        return response()->json(['success' => true, 'data' => $page['items'], 'meta' => ['next_cursor' => $page['next_cursor']]]);
    }

    public function retry(Request $request, Media $media, VideoRetry $retry): JsonResponse
    {
        if (! $this->videos->isUnfinished($media)) {
            return response()->json(['success' => false, 'message' => __('This video isn’t waiting any more. Refresh the list.')], 409);
        }
        $retry->retry($request, $request->user(), $media);

        return response()->json(['success' => true]);
    }
}
