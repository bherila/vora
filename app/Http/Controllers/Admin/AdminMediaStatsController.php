<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AdminMediaAccessRequest;
use App\Http\Requests\Admin\AdminMediaStatsRequest;
use App\Models\Event;
use App\Models\Media;
use App\Models\MediaAccessEvent;
use App\Models\User;
use App\Support\LogRetention;
use App\Support\PaginationMeta;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * Admins only: views, plays, downloads and bandwidth by Event and item, and
 * who viewed or downloaded an item, or what one person did. Uploaders and
 * attendees see totals only (see docs/media/moderation-and-privacy.md#views-and-downloads).
 */
class AdminMediaStatsController extends Controller
{
    private const EVENT_LIMIT = 200;

    private const ITEM_LIMIT = 50;

    private const ACCESS_PAGE = 50;

    public function index(): View
    {
        return view('admin.media-stats');
    }

    /** Totals for the range, and per Event (media outside any Event together). */
    public function events(AdminMediaStatsRequest $request): JsonResponse
    {
        [$from, $to] = $request->range();
        $sums = 'COALESCE(SUM(s.views), 0) as views, COALESCE(SUM(s.plays), 0) as plays, COALESCE(SUM(s.downloads), 0) as downloads, COALESCE(SUM(s.bytes_sent), 0) as bytes_sent, COUNT(DISTINCT s.media_id) as items';
        $total = $this->stats($from, $to, $request->accountId())->selectRaw($sums)->first();
        $rows = $this->stats($from, $to, $request->accountId())
            ->leftJoin('events as e', 'e.id', '=', 'm.event_id')
            ->groupBy('m.event_id', 'e.ulid', 'e.name')
            ->selectRaw('e.ulid as ulid, e.name as name, '.$sums)
            ->orderByDesc($this->sortColumn($request->sort()))
            ->orderBy('e.name')
            ->limit(self::EVENT_LIMIT)
            ->get();

        return response()->json([
            'success' => true,
            'range' => ['from' => $from, 'to' => $to],
            'totals' => $this->numbers($total),
            'filtered_user' => $request->account(),
            'data' => $rows->map(fn (object $row): array => [
                'event' => $row->ulid === null ? null : ['ulid' => $row->ulid, 'name' => $row->name],
                ...$this->numbers($row),
            ])->values(),
        ]);
    }

    /** The Event's most viewed, downloaded or downloaded-by-bytes items in the range. */
    public function eventItems(AdminMediaStatsRequest $request, string $ulid): JsonResponse
    {
        [$from, $to] = $request->range();
        $event = $ulid === 'none' ? null : Event::query()->where('ulid', $ulid)->firstOrFail();
        $rows = $this->stats($from, $to, $request->accountId())
            ->where(fn (Builder $query) => $event === null ? $query->whereNull('m.event_id') : $query->where('m.event_id', $event->id))
            ->leftJoin('users as u', 'u.id', '=', 'm.user_id')
            ->groupBy('m.id', 'm.ulid', 'm.title', 'm.original_filename', 'm.type', 'u.id', 'u.display_name', 'u.name')
            ->selectRaw('m.ulid as ulid, m.title as title, m.original_filename as filename, m.type as type, u.id as uploader_id, COALESCE(u.display_name, u.name) as uploader,
                COALESCE(SUM(s.views), 0) as views, COALESCE(SUM(s.plays), 0) as plays, COALESCE(SUM(s.downloads), 0) as downloads, COALESCE(SUM(s.bytes_sent), 0) as bytes_sent, 1 as items')
            ->orderByDesc($this->sortColumn($request->sort()))
            ->orderBy('m.id')
            ->limit(self::ITEM_LIMIT)
            ->get();

        return response()->json([
            'success' => true,
            'range' => ['from' => $from, 'to' => $to],
            'event' => $event === null ? null : ['ulid' => $event->ulid, 'name' => $event->name],
            'data' => $rows->map(fn (object $row): array => [
                'ulid' => $row->ulid,
                'title' => $row->title ?: $row->filename,
                'type' => $row->type,
                'uploader' => $row->uploader_id === null ? null : ['id' => (int) $row->uploader_id, 'name' => $row->uploader],
                ...collect($this->numbers($row))->except('items')->all(),
            ])->values(),
        ]);
    }

    /** Who viewed, played and downloaded one item, newest first, within the access log's retention. */
    public function mediaAccess(AdminMediaAccessRequest $request, string $ulid): JsonResponse
    {
        $media = Media::withTrashed()->where('ulid', $ulid)->firstOrFail();
        $page = $this->accessEvents($request)->where('media_id', $media->id)->with('user:id,name,display_name')->paginate(self::ACCESS_PAGE);
        $totals = DB::table('media_daily_stats')->where('media_id', $media->id)
            ->selectRaw('COALESCE(SUM(views), 0) as views, COALESCE(SUM(plays), 0) as plays, COALESCE(SUM(downloads), 0) as downloads, COALESCE(SUM(bytes_sent), 0) as bytes_sent, 0 as items')
            ->first();

        return response()->json([
            'success' => true,
            'totals' => collect($this->numbers($totals))->except('items')->all(),
            'retention_days' => $this->retentionDays(),
            'data' => $page->getCollection()->map(fn (MediaAccessEvent $event): array => [
                ...$this->accessEvent($event),
                'user' => $event->user === null ? null : ['id' => $event->user->id, 'name' => $event->user->display_name ?: $event->user->name],
            ])->values(),
            'meta' => PaginationMeta::from($page),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** What one person viewed, played and downloaded, newest first, within the same retention. */
    public function userAccess(AdminMediaAccessRequest $request, User $user): JsonResponse
    {
        $page = $this->accessEvents($request)->where('user_id', $user->id)
            ->with(['media' => fn ($media) => $media->withTrashed()->select(['id', 'ulid', 'title', 'original_filename', 'event_id', 'deleted_at'])->with('event:id,ulid')])
            ->paginate(self::ACCESS_PAGE);

        return response()->json([
            'success' => true,
            'user' => ['id' => $user->id, 'name' => $user->display_name ?: $user->name],
            'retention_days' => $this->retentionDays(),
            'data' => $page->getCollection()->map(fn (MediaAccessEvent $event): array => [
                ...$this->accessEvent($event),
                'media' => $event->media === null ? null : [
                    'ulid' => $event->media->ulid,
                    'title' => $event->media->title ?: $event->media->original_filename,
                    'event_ulid' => $event->media->event?->ulid,
                    'deleted' => $event->media->trashed(),
                ],
            ])->values(),
            'meta' => PaginationMeta::from($page),
        ])->header('Cache-Control', 'private, no-store');
    }

    /** @return EloquentBuilder<MediaAccessEvent> */
    private function accessEvents(AdminMediaAccessRequest $request): EloquentBuilder
    {
        $days = $this->retentionDays();
        $kind = $request->validated('kind');

        return MediaAccessEvent::query()
            // Apply the same cutoff even between scheduled pruning runs.
            ->when($days !== null, fn (EloquentBuilder $events) => $events->where('created_at', '>=', now()->subDays((int) $days)))
            ->when($kind !== null, fn (EloquentBuilder $events) => $events->where('kind', $kind))
            ->orderByDesc('created_at')->orderByDesc('id');
    }

    private function retentionDays(): ?int
    {
        return LogRetention::days(config('media.access_log.retention_days'));
    }

    /** @return array{id: int, kind: string, bytes_sent: int|null, completed: bool|null, at: string|null} */
    private function accessEvent(MediaAccessEvent $event): array
    {
        return [
            'id' => $event->id,
            'kind' => $event->kind,
            'bytes_sent' => $event->bytes_sent,
            'completed' => $event->completed,
            'at' => $event->created_at?->toIso8601String(),
        ];
    }

    private function stats(string $from, string $to, ?int $uploaderId): Builder
    {
        return DB::table('media_daily_stats as s')
            ->join('media as m', 'm.id', '=', 's.media_id')
            ->when($uploaderId !== null, fn (Builder $query) => $query->where('m.user_id', $uploaderId))
            ->whereBetween('s.day', [$from, $to]);
    }

    private function sortColumn(string $sort): string
    {
        return match ($sort) {
            'downloads' => 'downloads',
            'bytes' => 'bytes_sent',
            default => 'views',
        };
    }

    /** @return array{views: int, plays: int, downloads: int, bytes_sent: int, items: int} */
    private function numbers(?object $row): array
    {
        return [
            'views' => (int) ($row->views ?? 0),
            'plays' => (int) ($row->plays ?? 0),
            'downloads' => (int) ($row->downloads ?? 0),
            'bytes_sent' => (int) ($row->bytes_sent ?? 0),
            'items' => (int) ($row->items ?? 0),
        ];
    }
}
