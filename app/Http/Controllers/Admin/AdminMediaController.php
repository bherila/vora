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
use App\Models\User;
use App\Services\Events\EventMediaQueries;
use App\Services\Media\AdminMediaResponseService;
use App\Services\Media\GlobalMediaDuplicateService;
use App\Services\Media\MediaModerationService;
use App\Services\Media\PdqImageService;
use App\Services\SettingsService;
use App\Support\InstanceFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class AdminMediaController extends Controller
{
    public function __construct(
        private readonly AdminMediaResponseService $responder,
        private readonly GlobalMediaDuplicateService $duplicates,
        private readonly MediaModerationService $moderation,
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
    public function moderate(ModerateMediaRequest $request, Media $media): JsonResponse
    {
        // Moderate a fresh, locked row: the scheduled pre-review preparation
        // copies objects under the same lock, and a route-bound model loaded
        // before it finished would miss (and so never delete) those copies.
        $moderated = DB::transaction(function () use ($request, $media): JsonResponse|Media|array {
            // Owner before media, the order uploads lock in: approving can
            // group the item into its owner's feed update, which locks the
            // owner, and a finishing upload holds the owner first.
            if ($media->user_id !== null) {
                User::withTrashed()->whereKey($media->user_id)->lockForUpdate()->first();
            }
            $media = Media::withTrashed()->whereKey($media->id)->lockForUpdate()->first();
            if (! $media instanceof Media) {
                abort(404);
            }

            // Guard the same bypass as the listing: never let a not-yet-uploaded
            // row be approved/rejected.
            if (! $media->isReady()) {
                return response()->json([
                    'success' => false,
                    'message' => __('This upload has not completed yet and cannot be reviewed.'),
                ], 422);
            }

            // The batch reviews stills from the Event queue. A byte version alone
            // cannot tell us another moderator rejected an unchanged original.
            if ($request->boolean('pending_event_photo') && ! $media->canBatchApproveEventPhoto()) {
                return response()->json([
                    'success' => false,
                    'message' => __('This photo is no longer eligible for bulk approval.'),
                ], 409);
            }

            $grid = $request->boolean('pending_event_review');
            if ($grid && ! $media->isPendingEventUpload()) {
                return response()->json([
                    'success' => false,
                    'message' => __('This upload is no longer awaiting Event review.'),
                ], 409);
            }

            $admin = $request->user();
            $notes = $request->validated()['notes'] ?? null;

            $action = $request->validated('action');
            if (in_array($action, ['hide', 'restore', 'keep_hidden'], true)) {
                abort_unless(in_array($media->purpose, [MediaPurpose::Gallery, MediaPurpose::Event], true) && ! $media->trashed() && ! $media->isRejected(), 422);
                abort_unless($media->isGalleryHidden() === ($action !== 'hide'), 409);
                abort_if($action === 'keep_hidden' && $media->moderation_status !== ModerationStatus::Requested, 409);
            }
            abort_if($action === 'approve' && $media->isGalleryHidden(), 409, __('Use Restore to clear this restriction.'));
            if ($action !== 'reject') {
                // Never publish bytes the reviewer could not have seen: a video,
                // and a Live Photo's clip, are approved only from a review copy.
                $videoPending = $media->type->isVideo() && $media->reviewed_object_key === null;
                $clipPending = $media->hasLiveClip() && $media->live_reviewed_object_key === null;
                if ($media->isPendingReview() && ($videoPending || $clipPending)) {
                    return response()->json([
                        'success' => false,
                        'code' => 'review_copy_pending',
                        'message' => $clipPending
                            ? __('This Live Photo’s motion is still being prepared for review. Try again in a minute.')
                            : __('This video is still being prepared for review. Try again in a minute.'),
                    ], 409);
                }
            }
            $reviewed = $request->validated()['review_version'] ?? null;
            if (($grid || $action !== 'reject') && $reviewed !== null && ! hash_equals($media->reviewVersion(), $reviewed)) {
                // Grid rejections must also match the reviewer's selection.
                return ['changed' => $media];
            }
            if ($action !== 'reject') {
                $ok = in_array($action, ['hide', 'keep_hidden'], true)
                    ? $this->moderation->hide($media, $admin, $notes)
                    : $this->moderation->approve($media, $admin, $notes, $action === 'restore');
                if (! $ok) {
                    return response()->json([
                        'success' => false,
                        'message' => __('Media could not be copied into reviewed storage.'),
                    ], 422);
                }
            } else {
                $this->moderation->reject($media, $admin, $notes);
            }

            return $media;
        }, $request->validated()['action'] === 'reject' ? 3 : 1);
        if ($moderated instanceof JsonResponse) {
            return $moderated;
        }
        if (is_array($moderated)) {
            // The stored bytes changed after the page loaded (most often the
            // scheduled pre-review copy of a video): refuse, and send the row
            // as it is now, with its new review version and stream state.
            return response()->json([
                'success' => false,
                'code' => 'review_version_changed',
                'message' => __('This media changed after you opened it. Review it again before deciding.'),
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
