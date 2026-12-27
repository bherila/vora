<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ReportStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminActOnReportRequest;
use App\Http\Requests\Admin\AdminReportIndexRequest;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\Media;
use App\Models\Post;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Models\VideoMoment;
use App\Services\Admin\AdminActivityLog;
use App\Services\Media\FrameRequestService;
use App\Services\Media\VideoMomentService;
use App\Services\Moderation\AccountModeration;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AdminReportController extends Controller
{
    public function __construct(
        private readonly AccountModeration $accounts,
        private readonly AdminActivityLog $activity,
        private readonly VideoMomentService $moments,
        private readonly FrameRequestService $frames,
    ) {}

    /**
     * Map of report-type aliases to their model classes.
     *
     * @var array<string, class-string<Model>>
     */
    private const TYPES = [
        'media' => Media::class,
        'story' => Story::class,
        'post' => Post::class,
        'character' => Character::class,
        'user' => User::class,
        'chat_message' => ChatMessage::class,
        'video_moment' => VideoMoment::class,
    ];

    /**
     * Admin abuse-report review page (mounts the React admin UI).
     */
    public function index(): View
    {
        return view('admin.reports');
    }

    /**
     * JSON list of reports for review, newest first, filtered by ?status=
     * (defaults to open), and by ?user_id= (about that account or its content)
     * or ?reporter_id= (filed by it). Each row carries the reporter, the
     * reported item (with its owner), and — once reviewed — the resolution.
     */
    public function apiIndex(AdminReportIndexRequest $request): JsonResponse
    {
        $status = $request->query('status', ReportStatus::Open->value);
        $about = $request->accountId();
        $reporter = $request->accountId('reporter_id');

        $paginator = Report::query()
            ->with(['reporter', 'reviewer'])
            ->when(in_array($status, ReportStatus::values(), true), fn (Builder $q) => $q->where('status', $status))
            ->when($about !== null, fn (Builder $q) => $this->aboutAccount($q, (int) $about))
            ->when($reporter !== null, fn (Builder $q) => $q->where('reporter_user_id', $reporter))
            // Open first, then newest, so the live queue surfaces what needs action.
            ->orderByRaw('CASE WHEN status = ? THEN 0 ELSE 1 END', [ReportStatus::Open->value])
            ->latest()
            ->paginate((int) config('media.page_size', 24));

        $data = collect($paginator->items())->map(fn (Report $report): array => $this->present($report))->all();

        return response()->json([
            'success' => true,
            'data' => $data,
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'has_more' => $paginator->hasMorePages(),
            ],
            'filtered_user' => $request->account(),
            'filtered_reporter' => $request->account('reporter_id'),
        ]);
    }

    /**
     * Take an action on a report: dismiss it, remove the reported item, or act on
     * the owning account (suspend or legal hold). Account-scoped actions also
     * remove the reported item. Every action resolves the report and clears the
     * other open reports filed against the same item.
     */
    public function act(AdminActOnReportRequest $request, Report $report): JsonResponse
    {
        $admin = $request->user();
        $action = $request->validated('action');
        // Notes stay with the report, for admins. Only reason_for_person
        // reaches the person, on their ban notice.
        $notes = $request->validated('notes');
        $reasonForPerson = $request->validated('reason_for_person');

        $item = $this->resolveReportable($report);
        $owner = $this->reportOwner($report, $item);

        // A user report targets the profile/account itself, not a deletable
        // content row. Account-scoped actions below are the reviewed paths for
        // suspending or placing that user on legal hold.
        if ($action === 'delete_item' && $item instanceof User) {
            return response()->json(['success' => false, 'message' => __('Use an account action for a reported user.')], 422);
        }
        if ($action === 'delete_item' && $report->reportable_type === 'chat_message') {
            return response()->json(['success' => false, 'message' => __('Use an account action for a reported message.')], 422);
        }

        // Guard account-scoped actions: never the acting admin or the primary
        // admin account.
        if (in_array($action, ['suspend_owner', 'legal_hold_owner'], true)) {
            if (! $owner instanceof User) {
                return response()->json(['success' => false, 'message' => __('The owning account is no longer available.')], 422);
            }
            if ($owner->id === $admin->id || $owner->isPrimaryAdmin()) {
                return response()->json(['success' => false, 'message' => __('You cannot take account actions against this user.')], 422);
            }
        }

        $resolution = match ($action) {
            'dismiss' => 'Dismissed — no action taken',
            'delete_item' => 'Reported content removed',
            'suspend_owner' => 'Owner suspended; content removed',
            'legal_hold_owner' => 'Owner placed on legal hold; content removed',
            default => null,
        };

        if ($action === 'suspend_owner' && $owner instanceof User) {
            // From a report, a suspension also hides everything the person posted.
            $this->accounts->ban($owner, $admin, $reasonForPerson, hideContent: true);
        }

        if ($action !== 'dismiss') {
            $this->removeItem($item);
        }

        if ($action === 'legal_hold_owner' && $owner instanceof User) {
            $this->accounts->placeLegalHold($owner, $admin, $notes);
        }

        $newStatus = $action === 'dismiss' ? ReportStatus::Dismissed : ReportStatus::Resolved;
        $this->resolveReport($report, $newStatus, $admin, $resolution, $notes);
        // Account actions from a report are recorded under the account; the
        // report's own row keeps the note.
        $this->activity->record($request, AdminActivityLog::REPORT_ACTED, $owner instanceof User ? $owner : null, [
            'report_id' => $report->id,
            'action' => $action,
            'item_type' => Str::snake(class_basename((string) $report->reportable_type)),
            'reason_shown' => $action === 'suspend_owner' && $reasonForPerson !== null && trim($reasonForPerson) !== '',
        ]);

        // Clear the other open reports against the same item — one decision covers
        // them all.
        if ($action !== 'dismiss') {
            Report::query()
                ->open()
                ->whereKeyNot($report->id)
                ->where('reportable_type', $report->reportable_type)
                ->where('reportable_id', $report->reportable_id)
                ->update([
                    'status' => ReportStatus::Resolved->value,
                    'reviewed_by_user_id' => $admin->id,
                    'reviewed_at' => now(),
                    'resolution' => 'Resolved with a related report',
                ]);
        }

        $report->load(['reporter', 'reviewer']);

        return response()->json(['success' => true, 'data' => $this->present($report)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(Report $report): array
    {
        $item = $this->resolveReportable($report);
        $alias = $this->aliasFor($report->reportable_type);
        $owner = $this->reportOwner($report, $item);
        $presentOwner = fn (?User $owner): ?array => $owner instanceof User ? [
            'id' => $owner->id,
            'display_name' => $owner->display_name ?: $owner->name,
            'email' => $owner->email,
            'is_banned' => $owner->isBanned(),
            'is_on_legal_hold' => $owner->isOnLegalHold(),
        ] : null;
        $evidence = is_array($report->evidence) ? $report->evidence : [];

        return [
            'id' => $report->id,
            'reason' => $report->reason->value,
            'reason_label' => $report->reason->label(),
            'details' => $report->details,
            'status' => $report->status->value,
            'resolution' => $this->resolutionLabel($report->resolution),
            'created_at' => $report->created_at?->toIso8601String(),
            'reviewed_at' => $report->reviewed_at?->toIso8601String(),
            'evidence' => $report->evidence,
            'moment_frame_url' => $this->momentFrameUrl($report),
            'adjacent_context' => $item instanceof ChatMessage ? $this->adjacentChatContext($item) : [],
            'reporter' => $report->reporter instanceof User ? [
                'id' => $report->reporter->id,
                'display_name' => $report->reporter->display_name ?: $report->reporter->name,
                'email' => $report->reporter->email,
            ] : null,
            'reviewer' => $report->reviewer instanceof User ? [
                'id' => $report->reviewer->id,
                'display_name' => $report->reviewer->display_name ?: $report->reviewer->name,
            ] : null,
            'reportable' => $item instanceof Model ? [
                'type' => $alias,
                'id' => $item instanceof ChatMessage || $item instanceof VideoMoment ? $item->ulid : $item->getKey(),
                'label' => $this->labelFor($item),
                'href' => $this->hrefFor($alias, $item),
                'deleted' => $this->isTrashed($item),
                'owner' => $presentOwner($owner),
            ] : ($alias === 'video_moment' && is_string($evidence['moment_id'] ?? null) ? [
                // The author deleted the moment; its evidence and account remain.
                'type' => $alias,
                'id' => $evidence['moment_id'],
                'label' => $this->momentLabel((int) ($evidence['time_ms'] ?? 0), is_string($evidence['media_title'] ?? null) ? $evidence['media_title'] : null),
                'href' => null,
                'deleted' => true,
                'owner' => $presentOwner($owner),
            ] : null),
        ];
    }

    /**
     * Resolve the report's polymorphic target including soft-deleted rows, so the
     * admin keeps context even after the item is removed.
     */
    private function resolveReportable(Report $report): ?Model
    {
        $alias = $this->aliasFor($report->reportable_type);
        $class = self::TYPES[$alias] ?? null;
        if ($class === null) {
            return null;
        }

        $query = $class::query();
        if (in_array(SoftDeletes::class, class_uses_recursive($class), true)) {
            $query->withTrashed();
        }

        if ($class === ChatMessage::class) {
            $query->with(['sender', 'conversation']);
        } elseif ($class === VideoMoment::class) {
            $query->with(['user', 'media']);
        } elseif ($class !== User::class) {
            $query->with('user');
        }

        return $query->find($report->reportable_id);
    }

    private function removeItem(?Model $item): void
    {
        // A moment has no soft delete; its service also removes the author's
        // capture and any pending frame request.
        if ($item instanceof VideoMoment) {
            $this->moments->delete($item);

            return;
        }
        if ($item instanceof Model && ! $item instanceof User && ! $this->isTrashed($item) && method_exists($item, 'delete')) {
            $item->delete();
        }
    }

    /** The stored outcome, which is in English, in the reader's language. An admin's note after it stays as written. */
    private function resolutionLabel(?string $resolution): ?string
    {
        foreach ([
            'Resolved with a related report' => __('Resolved with a related report'),
            'Dismissed — no action taken' => __('Dismissed — no action taken'),
            'Reported content removed' => __('Reported content removed'),
            'Owner suspended; content removed' => __('Owner suspended; content removed'),
            'Owner placed on legal hold; content removed' => __('Owner placed on legal hold; content removed'),
        ] as $stored => $label) {
            if ($resolution === $stored || str_starts_with((string) $resolution, $stored.' — ')) {
                return $label.substr((string) $resolution, strlen($stored));
            }
        }

        return $resolution;
    }

    private function resolveReport(Report $report, ReportStatus $status, User $admin, ?string $resolution, ?string $notes): void
    {
        $report->forceFill([
            'status' => $status->value,
            'reviewed_by_user_id' => $admin->id,
            'reviewed_at' => now(),
            'resolution' => $notes !== null && $notes !== '' ? trim($resolution.' — '.$notes) : $resolution,
        ])->save();
    }

    /**
     * The account a report acts on. A deleted moment's report still names its
     * author, from the evidence filed with it.
     */
    private function reportOwner(Report $report, ?Model $item): ?User
    {
        if ($item instanceof Model) {
            return $this->ownerOf($item);
        }
        $authorId = is_array($report->evidence) ? ($report->evidence['author_user_id'] ?? null) : null;
        if ($this->aliasFor($report->reportable_type) === 'video_moment' && is_int($authorId)) {
            return User::query()->find($authorId);
        }

        return null;
    }

    /**
     * The same accounts reportOwner() names: the reported person, the owner of
     * the reported item (deleted or not), or a deleted moment's author.
     *
     * @param  Builder<Report>  $query
     * @return Builder<Report>
     */
    private function aboutAccount(Builder $query, int $userId): Builder
    {
        return $query->where(function (Builder $reports) use ($userId): void {
            foreach (self::TYPES as $alias => $class) {
                $reports->orWhere(function (Builder $report) use ($alias, $class, $userId): void {
                    $report->whereIn('reportable_type', array_values(array_unique([(new $class)->getMorphClass(), $class])));
                    if ($class === User::class) {
                        $report->where('reportable_id', $userId);

                        return;
                    }
                    $owned = $class::query()->withoutGlobalScope(SoftDeletingScope::class)
                        ->where($class === ChatMessage::class ? 'sender_user_id' : 'user_id', $userId)
                        ->select('id');
                    $report->where(fn (Builder $item) => $item->whereIn('reportable_id', $owned)
                        ->when($alias === 'video_moment', fn (Builder $q) => $q->orWhere('evidence->author_user_id', $userId)));
                });
            }
        });
    }

    private function ownerOf(Model $item): ?User
    {
        if ($item instanceof User) {
            return $item;
        }
        if ($item instanceof ChatMessage) {
            return $item->sender;
        }

        $owner = $item->getAttribute('user');

        return $owner instanceof User ? $owner : null;
    }

    private function aliasFor(string $morphClass): string
    {
        foreach (self::TYPES as $alias => $class) {
            if ((new $class)->getMorphClass() === $morphClass || $class === $morphClass) {
                return $alias;
            }
        }

        return $morphClass;
    }

    private function labelFor(Model $item): string
    {
        if ($item instanceof Media) {
            return $item->title ?: $item->original_filename;
        }
        if ($item instanceof Story) {
            return $item->title ?: __('Untitled story');
        }
        if ($item instanceof Post) {
            return Str::limit((string) $item->body, 80) ?: __('Feed post');
        }
        if ($item instanceof Character) {
            return $item->display_name;
        }
        if ($item instanceof User) {
            return $item->display_name ?: $item->name;
        }
        if ($item instanceof ChatMessage) {
            return __('Private message');
        }
        if ($item instanceof VideoMoment) {
            return $this->momentLabel($item->time_ms, $item->media?->title);
        }

        return __('Reported item');
    }

    private function momentLabel(int $timeMs, ?string $title): string
    {
        return $title === null || $title === ''
            ? __('Moment at :time in a video', ['time' => $this->clock($timeMs)])
            : __('Moment at :time in :title', ['time' => $this->clock($timeMs), 'title' => $title]);
    }

    private function hrefFor(string $alias, Model $item): ?string
    {
        if ($item instanceof User) {
            return "/users/{$item->id}";
        }
        if ($item instanceof Character) {
            return "/users/{$item->user_id}";
        }
        if ($item instanceof ChatMessage) {
            return "/messages/{$item->conversation?->ulid}";
        }
        if ($item instanceof VideoMoment) {
            $ulid = $item->media?->ulid;

            return $ulid !== null ? '/m/'.$ulid.'#t='.(($item->time_ms + 1) / 1000) : null;
        }

        $prefix = match ($alias) {
            'media' => '/m/',
            'story' => '/s/',
            'post' => '/p/',
            default => null,
        };
        $ulid = $item->getAttribute('ulid');

        return $prefix !== null && $ulid !== null ? $prefix.$ulid : null;
    }

    /**
     * A short-lived link to a reported moment's server frame, which outlives
     * the moment until the video's output is cleaned up. Never the author's
     * provisional capture.
     */
    private function momentFrameUrl(Report $report): ?string
    {
        $evidence = $report->evidence;
        if ($this->aliasFor($report->reportable_type) !== 'video_moment' || ! is_array($evidence)
            || ! is_string($evidence['content_id'] ?? null) || ! is_int($evidence['time_ms'] ?? null)) {
            return null;
        }
        if ($this->frames->status($evidence['content_id'], $evidence['time_ms']) !== FrameRequestService::STATUS_READY) {
            return null;
        }

        return $this->frames->signedFrameUrl($evidence['content_id'], $evidence['time_ms'], false);
    }

    private function clock(int $ms): string
    {
        $seconds = intdiv($ms, 1000);

        return $seconds >= 3600
            ? sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60)
            : sprintf('%d:%02d', intdiv($seconds, 60), $seconds % 60);
    }

    private function isTrashed(Model $item): bool
    {
        return method_exists($item, 'trashed') && $item->trashed();
    }

    /** @return list<array<string, mixed>> */
    private function adjacentChatContext(ChatMessage $reported): array
    {
        $before = ChatMessage::query()->unexpired()
            ->where('conversation_id', $reported->conversation_id)
            ->where('id', '<', $reported->id)
            ->latest('id')
            ->limit(2)
            ->get()
            ->reverse();
        $after = ChatMessage::query()->unexpired()
            ->where('conversation_id', $reported->conversation_id)
            ->where('id', '>', $reported->id)
            ->oldest('id')
            ->limit(2)
            ->get();

        return $before->concat([$reported])->concat($after)
            ->map(fn (ChatMessage $message): array => [
                'message_id' => $message->ulid,
                'body' => $message->body,
                'sent_at' => $message->created_at?->toIso8601String(),
                'sender' => [
                    'id' => $message->sender_public_ulid,
                    'display_name' => $message->sender_public_name,
                ],
                'reported' => $message->id === $reported->id,
            ])
            ->values()
            ->all();
    }
}
