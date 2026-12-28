<?php

namespace App\Http\Controllers\Admin;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminMediaIndexRequest;
use App\Http\Requests\Admin\MediaProcessingStateRequest;
use App\Http\Requests\Admin\ModerateMediaRequest;
use App\Http\Requests\Admin\UpdatePhotoBorderRequest;
use App\Models\Media;
use App\Services\Events\EventMediaQueries;
use App\Services\Media\AdminMediaResponseService;
use App\Services\Media\GlobalMediaDuplicateService;
use App\Services\Media\MediaReview;
use App\Services\Media\PdqImageService;
use App\Services\SettingsService;
use App\Support\InstanceFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class AdminMediaController extends Controller
{
    public function __construct(
        private readonly AdminMediaResponseService $responder,
        private readonly GlobalMediaDuplicateService $duplicates,
        private readonly EventMediaQueries $events,
    ) {}

    /**
     * Admin media review page (mounts the React admin UI).
     */
    public function index(SettingsService $settings): View
    {
        return view('admin.media', ['initialData' => [
            'media_settings' => ['explore_show_uploader' => $settings->exploreShowsUploader()],
        ]]);
    }

    /**
     * JSON list of ALL media for review, regardless of owner, privacy, or
     * review state. Optionally filtered by ?status=: a moderation status, or
     * `borders` for the photos with a solid border (MEDIA_PHOTO_BORDERS),
     * boldest crop first. ?events=hide leaves out what the Event review queue
     * lists (the work queue's Media link uses it); it does nothing while Events
     * is off, when that queue does not exist. Includes the internal moderation
     * fields (admin-only view).
     */
    public function apiIndex(AdminMediaIndexRequest $request): JsonResponse
    {
        $status = $request->query('status');
        $borders = $status === 'borders';
        $perPage = (int) config('media.page_size', 24);
        $viewer = $request->user();
        $uploader = $request->accountId();
        $withoutEventQueue = $request->query('events') === 'hide' && InstanceFeatures::enabled('events');

        $query = Media::query()->inReviewQueue()->with(['interests', 'user'])
            ->when(in_array($status, ModerationStatus::values(), true), function (Builder $q) use ($status): void {
                $q->where('moderation_status', $status);
            })
            ->when($uploader !== null, fn (Builder $q) => $q->where('user_id', $uploader))
            ->when($withoutEventQueue, fn (Builder $q) => $this->events->exceptAwaitingReview($q, $viewer));
        if ($borders) {
            // Rejected photos are never shown, so their borders do not matter.
            // Nothing is listed while borders are off: no crop is shown then.
            $query->where('type', MediaType::Photo->value)
                ->whereNotNull('photo_border_kept')
                ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
                ->when(PdqImageService::photoBorderMode() === 'off', fn (Builder $q) => $q->whereRaw('1 = 0'))
                // The boldest crops are the likeliest to be wrong: check them first.
                ->orderBy('photo_border_kept')
                ->orderBy('id');
        } else {
            // Pending first so the review queue surfaces new uploads, then newest.
            $query->orderByRaw('CASE WHEN moderation_status = ? THEN 0 ELSE 1 END', [ModerationStatus::Pending->value])
                ->latest()
                ->orderByDesc('id');
        }

        // "Load more" after moderating rows in place: the client sends how many
        // rows it already holds, because moderated rows leave (or move within)
        // the filtered order and page numbers would skip the rows behind them.
        $offset = $request->query('offset');
        if (is_string($offset) && ctype_digit($offset)) {
            $total = (clone $query)->toBase()->getCountForPagination();
            $rows = $query->skip((int) $offset)->take($perPage)->get();
            $paginator = new LengthAwarePaginator($rows, $total, $perPage, intdiv((int) $offset, max(1, $perPage)) + 1);
            $hasMore = (int) $offset + $rows->count() < $total;
        } else {
            $paginator = $query->paginate($perPage);
            $hasMore = $paginator->hasMorePages();
        }

        $page = $this->responder->page($paginator);
        $page['meta']['has_more'] = $hasMore;
        $summaries = $this->duplicates->summariesFor(collect($paginator->items()));
        $page['data'] = collect($page['data'])->map(function (array $item) use ($summaries): array {
            $item['cross_account_duplicates'] = $summaries[$item['id']] ?? [
                'other_account_count' => 0,
                'match_count' => 0,
                'matches' => [],
            ];

            return $item;
        })->all();

        return response()->json([
            'success' => true,
            'duplicate_scan' => $this->duplicates->scanStatus(),
            // Videos still being copied for review, not listed yet.
            'preparing_videos' => $borders || in_array($status, [ModerationStatus::Approved->value, ModerationStatus::Rejected->value], true)
                ? 0
                : $this->preparing()
                    ->when($uploader !== null, fn (Builder $q) => $q->where('user_id', $uploader))
                    ->when($withoutEventQueue, fn (Builder $q) => $this->events->exceptAwaitingReview($q, $viewer))
                    ->count(),
            'filtered_user' => $request->account(),
            // What the app does with solid photo borders (off, detect or on).
            'photo_border_mode' => PdqImageService::photoBorderMode(),
            // Rows whose worker results are being read in the background; poll
            // their state with GET /api/admin/media/processing-state.
            'refreshing' => $this->responder->refreshUnresolved($paginator->items()),
            ...$page,
        ]);
    }

    /**
     * Cached processing state (stream readiness, duplicate flag) for rows the
     * review page is waiting on. Database only: never reads object storage.
     */
    public function processingState(MediaProcessingStateRequest $request): JsonResponse
    {
        $rows = Media::withTrashed()->where('purpose', '!=', MediaPurpose::Chat->value)->whereKey($request->ids())->get();
        // A PDQ hash read in the background can raise a cross-account warning
        // the list could not show yet; recompute those for the polled rows.
        $summaries = $this->duplicates->summariesForRows($rows);

        return response()->json([
            'success' => true,
            'data' => $rows->map(fn (Media $media): array => [
                ...$this->responder->processingState($media),
                'cross_account_duplicates' => $summaries[$media->id],
            ])->values()->all(),
        ]);
    }

    /**
     * Approve or reject a media item.
     */
    public function moderate(ModerateMediaRequest $request, Media $media, MediaReview $review): JsonResponse
    {
        $moderated = $review->decide($request->user(), $media, $request->validated());
        if ($moderated instanceof JsonResponse) {
            return $moderated;
        }
        if (is_array($moderated)) {
            // The stored bytes changed after the page loaded (most often the
            // scheduled pre-review copy of a video): refuse, and send the row
            // as it is now, with its new review version and stream state.
            return response()->json([
                ...MediaReview::changedMessage(),
                'data' => $this->adminRow($moderated['changed']),
            ], 409);
        }

        // Answer from the row as moderated; a newly published copy's stream is
        // read in the background (outside the row lock), never awaited here.
        return response()->json(['success' => true, 'data' => $this->adminRow($moderated)]);
    }

    /** @return Builder<Media> */
    private function preparing(): Builder
    {
        return Media::query()
            ->where('upload_status', 'ready')
            ->where('moderation_status', ModerationStatus::Pending->value)
            ->where(fn (Builder $pending) => $pending
                ->where(fn (Builder $video) => $video->where('type', MediaType::Video->value)->whereNull('reviewed_object_key'))
                ->orWhere(fn (Builder $clip) => $clip->whereNotNull('live_object_key')->whereNull('live_reviewed_object_key')));
    }

    /**
     * Show a photo whole although a solid border was found (a wrong crop), or
     * crop it again. The measured border is kept either way.
     */
    public function photoBorder(UpdatePhotoBorderRequest $request, Media $media): JsonResponse
    {
        if ($media->type !== MediaType::Photo) {
            return response()->json(['success' => false, 'message' => __('Only photos have a border.')], 422);
        }

        $showWhole = $request->boolean('show_whole');
        if ($showWhole !== ($media->photo_border_ignored_at !== null)) {
            $media->forceFill([
                'photo_border_ignored_at' => $showWhole ? now() : null,
                'photo_border_ignored_by_user_id' => $showWhole ? $request->user()->id : null,
            ])->saveQuietly();
        }

        return response()->json([
            'success' => true,
            'data' => ['id' => $media->id, 'border_ignored' => $media->photo_border_ignored_at !== null],
        ]);
    }

    /**
     * One review-queue row as the list shows it, outside the row lock.
     *
     * @return array<string, mixed>
     */
    private function adminRow(Media $media): array
    {
        $media->load(['interests', 'user']);

        $data = $this->responder->item($media);
        $data['refreshing'] = $this->responder->refreshUnresolved([$media]) !== [];
        $data['cross_account_duplicates'] = $this->duplicates->summariesFor(collect([$media]))[$media->id];

        return $data;
    }
}
