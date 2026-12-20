<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Models\MediaAccessEvent;
use App\Models\User;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Records views, plays and downloads of media: who did what for admins
 * (media_access_events) and per-item daily counts anyone who can see the item
 * may read (media_daily_stats). The uploader's own use is not counted.
 *
 * Callers record only after they have authorized the access.
 */
final class MediaAccessLog
{
    public const VIEW = 'view';

    public const PLAY = 'play';

    public const DOWNLOAD = 'download';

    public const ARCHIVE_DOWNLOAD = 'archive_download';

    /** Opening an item in a viewer. Counts once per person, item and day. */
    public function viewed(User $user, Media $media): void
    {
        $this->once($user, $media, self::VIEW, 'views');
    }

    /** Starting a video. Counts once per person, item and day. */
    public function played(User $user, Media $media): void
    {
        $this->once($user, $media, self::PLAY, 'plays');
    }

    /**
     * Starting a download of the original. Returns the function to call with
     * the bytes actually sent and whether the download finished; it does
     * nothing for the uploader's own downloads.
     *
     * @return Closure(int, bool): void
     */
    public function downloadStarted(User $user, Media $media, string $kind = self::DOWNLOAD): Closure
    {
        if ($this->isOwn($user, $media)) {
            return static function (int $bytes, bool $completed): void {};
        }
        $day = $this->today();
        $event = MediaAccessEvent::query()->create([
            'media_id' => $media->id, 'user_id' => $user->id, 'kind' => $kind,
            'day' => $day, 'bytes_sent' => 0, 'completed' => false,
        ]);
        $this->bump($media->id, $day, ['downloads' => 1]);
        $recorded = 0;

        return function (int $bytes, bool $completed) use ($event, $media, $day, &$recorded): void {
            $added = max(0, $bytes - $recorded);
            $recorded = max($recorded, $bytes);
            MediaAccessEvent::query()->whereKey($event->id)->update(['bytes_sent' => $recorded, 'completed' => $completed]);
            if ($added > 0) {
                $this->bump($media->id, $day, ['bytes_sent' => $added]);
            }
        };
    }

    /**
     * Totals anyone who can see the item may read.
     *
     * @return array{views: int, downloads: int}
     */
    public function totals(Media $media): array
    {
        $row = DB::table('media_daily_stats')->where('media_id', $media->id)
            ->selectRaw('COALESCE(SUM(views), 0) as views, COALESCE(SUM(downloads), 0) as downloads')->first();

        return ['views' => (int) ($row->views ?? 0), 'downloads' => (int) ($row->downloads ?? 0)];
    }

    private function once(User $user, Media $media, string $kind, string $counter): void
    {
        if ($this->isOwn($user, $media)) {
            return;
        }
        $day = $this->today();
        $now = Carbon::now();
        $inserted = DB::table('media_access_events')->insertOrIgnore([
            'media_id' => $media->id, 'user_id' => $user->id, 'kind' => $kind, 'day' => $day,
            'dedupe_key' => $kind.':'.$media->id.':'.$user->id.':'.$day,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        if ($inserted > 0) {
            $this->bump($media->id, $day, [$counter => 1]);
        }
    }

    /** @param array<string, int> $increments */
    private function bump(int $mediaId, string $day, array $increments): void
    {
        $now = Carbon::now();
        DB::table('media_daily_stats')->insertOrIgnore([
            'media_id' => $mediaId, 'day' => $day, 'views' => 0, 'plays' => 0, 'downloads' => 0, 'bytes_sent' => 0,
            'created_at' => $now, 'updated_at' => $now,
        ]);
        $query = DB::table('media_daily_stats')->where('media_id', $mediaId)->where('day', $day);
        $updates = ['updated_at' => $now];
        foreach ($increments as $column => $amount) {
            $updates[$column] = DB::raw($query->getGrammar()->wrap($column).' + '.(int) $amount);
        }
        $query->update($updates);
    }

    private function isOwn(User $user, Media $media): bool
    {
        return $media->user_id === $user->id;
    }

    private function today(): string
    {
        return Carbon::now()->utc()->toDateString();
    }
}
