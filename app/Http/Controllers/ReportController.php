<?php

namespace App\Http\Controllers;

use App\Enums\MediaPurpose;
use App\Enums\ReportStatus;
use App\Enums\RestrictionCapability;
use App\Http\Requests\Report\StoreReportRequest;
use App\Models\ChatMessage;
use App\Models\Media;
use App\Models\Report;
use App\Models\User;
use App\Models\VideoMoment;
use App\Notifications\AbuseReportFiled;
use App\Services\Chat\ChatGate;
use App\Services\Favorites\FavoriteService;
use App\Services\Media\VideoMomentService;
use App\Services\Moderation\RestrictionGate;
use App\Support\BlockGraph;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;

class ReportController extends Controller
{
    public function __construct(
        private readonly FavoriteService $favorites,
        private readonly ChatGate $chatGate,
        private readonly VideoMomentService $moments,
        private readonly RestrictionGate $restrictions,
    ) {}

    /**
     * File an abuse report against content, a character, or a user profile. The
     * reporter must be able to see the target (its own privacy decides that) and
     * cannot report their own content or profiles. Re-reporting a target with an
     * open report is a no-op, so the dialog can be submitted safely more than once.
     */
    public function store(StoreReportRequest $request): JsonResponse
    {
        $user = $request->user();
        if ($request->validated('type') === 'chat_message') {
            // Serialize evidence capture with withdrawal and explicit cleanup.
            return DB::transaction(fn (): JsonResponse => $this->storeChatMessage($request, $user));
        }
        if ($request->validated('type') === 'video_moment') {
            return $this->storeVideoMoment($request, $user);
        }

        $item = $this->favorites->resolve($request->validated('type'), (int) $request->validated('id'));

        if ($item === null) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }
        if (! BlockGraph::canViewModelIdentity($user, $item)) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        if (! $this->favorites->canViewerSee($user, $item)) {
            return response()->json(['success' => false, 'message' => __('You cannot report this.')], 403);
        }

        $owner = $this->favorites->ownerOf($item);
        if ($owner instanceof User && $owner->id === $user->id) {
            return response()->json(['success' => false, 'message' => __('You cannot report your own content.')], 422);
        }

        $report = Report::query()->firstOrCreate(
            [
                'reporter_user_id' => $user->id,
                'reportable_type' => $item->getMorphClass(),
                'reportable_id' => $item->getKey(),
                'status' => ReportStatus::Open->value,
            ],
            [
                'reason' => $request->validated('reason'),
                'details' => $request->validated('details'),
            ],
        );

        // Alert admins on a genuinely new report (a repeat is a silent no-op).
        if ($report->wasRecentlyCreated) {
            $admins = User::query()
                ->where(fn ($q) => $q->where('is_admin', true)->orWhere('id', 1))
                ->whereNotNull('approved_at')
                ->active()
                ->get();
            Notification::send($admins, new AbuseReportFiled($report));
        }

        return response()->json([
            'success' => true,
            'message' => __('Thanks — our team will review this report.'),
        ], 201);
    }

    /**
     * Report another viewer's moment. The reporter must be able to watch the
     * video and see the moment, so private moments and moments hidden by a
     * block answer 404 like a missing one. The caption and the moment's frame
     * are kept as evidence, because the author can delete the moment.
     */
    private function storeVideoMoment(StoreReportRequest $request, User $reporter): JsonResponse
    {
        $moment = VideoMoment::query()->with('media')->where('ulid', Str::lower((string) $request->validated('id')))->first();
        $video = $moment?->media;
        if (! $moment instanceof VideoMoment
            || ! $video instanceof Media
            || $video->trashed() || $video->isRejected() || ! $video->type->isVideo()
            || $video->purpose !== MediaPurpose::Gallery
            || $moment->user_id === $reporter->id
            || ! Gate::allows('view', $video)
            || ($video->user_id !== $reporter->id && $this->restrictions->denies($reporter, RestrictionCapability::MediaView))
            || ! $this->moments->visibleTo($video, $reporter, includeCopies: false)->whereKey($moment->id)->exists()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        $presented = $this->moments->present($moment, $video, $reporter);
        $report = Report::query()->firstOrCreate(
            [
                'reporter_user_id' => $reporter->id,
                'reportable_type' => $moment->getMorphClass(),
                'reportable_id' => $moment->id,
                'status' => ReportStatus::Open->value,
            ],
            [
                'reason' => $request->validated('reason'),
                'details' => $request->validated('details'),
                'evidence' => [
                    'moment_id' => $moment->ulid,
                    'caption' => $moment->caption,
                    'time_ms' => $moment->time_ms,
                    'saved_at' => $moment->created_at?->toIso8601String(),
                    'media_id' => $video->ulid,
                    'media_title' => $video->title,
                    // Only the server's frame: a provisional capture is never
                    // shown to anyone but its author, reporters included.
                    'content_id' => $moment->content_id,
                    // The account, for admins only: the author can delete the
                    // moment, and must not escape account actions by doing so.
                    'author_user_id' => $moment->user_id,
                    'author' => [
                        'display_name' => $presented['author']['display_name'] ?? null,
                    ],
                ],
            ],
        );

        if ($report->wasRecentlyCreated) {
            $admins = User::query()
                ->where(fn ($query) => $query->where('is_admin', true)->orWhere('id', 1))
                ->whereNotNull('approved_at')
                ->active()
                ->get();
            Notification::send($admins, new AbuseReportFiled($report));
        }

        return response()->json([
            'success' => true,
            'message' => __('Thanks — our team will review this report.'),
        ], 201);
    }

    private function storeChatMessage(StoreReportRequest $request, User $reporter): JsonResponse
    {
        $message = ChatMessage::query()->unexpired()->lockForUpdate()
            ->with(['conversation', 'sender'])
            ->where('ulid', $request->validated('id'))
            ->first();

        if (! $message instanceof ChatMessage
            || ($message->media_id !== null && $message->viewed_at === null)
            || $message->sender_user_id === $reporter->id
            || ! $this->chatGate->mayRead($reporter, $message->conversation)) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        $report = Report::query()->firstOrCreate(
            [
                'reporter_user_id' => $reporter->id,
                'reportable_type' => $message->getMorphClass(),
                'reportable_id' => $message->id,
                'status' => ReportStatus::Open->value,
            ],
            [
                'reason' => $request->validated('reason'),
                'details' => $request->validated('details'),
                'evidence' => [
                    'body' => $message->body,
                    'sent_at' => $message->created_at?->toIso8601String(),
                    'conversation_id' => $message->conversation->ulid,
                    'message_id' => $message->ulid,
                    ...($message->media_id !== null ? ['has_photo' => true, 'video' => Media::whereKey($message->media_id)->where('type', 'video')->exists()] : []),
                    'sender' => [
                        'id' => $message->sender_public_ulid,
                        'display_name' => $message->sender_public_name,
                    ],
                ],
            ],
        );

        if ($report->wasRecentlyCreated) {
            $admins = User::query()
                ->where(fn ($query) => $query->where('is_admin', true)->orWhere('id', 1))
                ->whereNotNull('approved_at')
                ->active()
                ->get();
            Notification::send($admins, new AbuseReportFiled($report));
        }

        return response()->json([
            'success' => true,
            'message' => __('Thanks — our team will review this report.'),
        ], 201);
    }
}
