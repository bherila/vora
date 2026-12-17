<?php

namespace App\Console\Commands;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\Media\HlsService;
use App\Services\Media\PdqImageService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Reads back what the out-of-band workers derived from finished uploads: each
 * photo's PDQ hash (image-hashing worker) and each video's content id and
 * perceptual matches (transcoder). Resolving them is what raises the
 * near-duplicate flags, and otherwise only happens when someone plays a video
 * or an admin opens the moderation list, so an item nobody looked at was
 * never compared. It is also the only place a video's perceptual matches are
 * read, so page builds (the admin review queue included) never wait on an
 * extra storage call per row. Rejected items are skipped.
 *
 * A bounded batch per run, least recently attempted first
 * (`derived_lookup_attempted_at`, stamped for every row a run picks up,
 * whatever the outcome), so neither a row whose worker output is not there
 * yet nor one whose lookup keeps failing can starve the rest; a failed row
 * stays eligible and comes round again. The services themselves rate-limit
 * rechecks of the same row.
 *
 * Each pick also counts (`derived_lookup_attempts`, reset when the row
 * resolves a step). A row still unresolved after STUCK_AFTER_ATTEMPTS picks and
 * STUCK_AFTER_HOURS since upload is raised to ops once (an error log plus
 * `report()`, one per run for all such rows), so a worker that never produced
 * output for it is noticed rather than retried quietly forever.
 */
class ResolveDerivedMedia extends Command
{
    protected $signature = 'media:resolve-derived {--limit= : Rows of each kind to check this run (default: media.resolve_batch_size)}';

    protected $description = 'Resolve pending PDQ hashes and HLS content ids for finished uploads, raising their near-duplicate flags.';

    public const STUCK_AFTER_ATTEMPTS = 12;

    public const STUCK_AFTER_HOURS = 24;

    /** How many ids an alert names per step; the counts are always complete. */
    private const ALERT_MAX_IDS = 20;

    /** @var array<string, list<int>> step => rows raised as stuck this run */
    private array $stuck = [];

    public function handle(PdqImageService $pdq, HlsService $hls): int
    {
        $limit = max(1, (int) ($this->option('limit') ?? config('media.resolve_batch_size', 200)));

        $this->stuck = [];

        // Without a PDQ results bucket there is nothing to read; picking photos
        // anyway would count them towards a stuck alert no worker can clear.
        $photos = ! $pdq->diskConfigured() ? [0, 0] : $this->resolve(
            Media::query()->where('type', MediaType::Photo->value)->whereNull('pdq_hash'),
            'pdq_checked_at', $limit, fn (Media $photo): bool => $pdq->ensureResolved($photo), 'photo hash',
        );

        // Without an HLS bucket there are no mappings or metadata to read.
        $hlsDisk = (string) config('media.hls_disk', 'hls');
        $hlsConfigured = (string) config("filesystems.disks.{$hlsDisk}.bucket", '') !== '';

        // A video reaches the transcoder only through its review copy: one
        // still without a copy has no output that failed to appear, so it
        // never counts towards a stuck alert until the copy exists.
        $videos = ! $hlsConfigured ? [0, 0] : $this->resolve(
            Media::query()->where('type', MediaType::Video->value)->whereNull('hls_content_id'),
            'hls_checked_at', $limit, fn (Media $video): bool => $hls->ensureResolved($video), 'video content id',
            fn (Media $video): bool => $video->reviewed_object_key !== null || ! $video->isPendingReview(),
        );

        // Resolved videos whose perceptual matches have not been read (or whose
        // read found no record, retried daily) get them now, so their
        // similar-video flags appear. Never-read rows first.
        $similar = ! $hlsConfigured ? [0, 0] : $this->resolve(
            Media::query()->where('type', MediaType::Video->value)->whereNotNull('hls_content_id')
                ->where(fn (Builder $due) => $due->whereNull('hls_similarity_checked_at')->orWhere(
                    fn (Builder $unknown) => $unknown->whereNull('hls_similar_content_ids')
                        ->where('hls_similarity_checked_at', '<', now()->subHours(HlsService::UNKNOWN_SIMILARITY_RECHECK_HOURS)),
                )),
            'hls_similarity_checked_at', $limit, fn (Media $video): bool => $hls->backfillPerceptualMatches($video), 'video similarity',
        );

        $sizes = ! $hlsConfigured ? [0, 0] : $this->readVideoSizes($hls, $limit);
        $live = ! $hlsConfigured ? [0, 0] : $this->resolveLiveClips($hls, $limit);

        // Hashed photos whose border the worker had not measured when their
        // hash was read (MEDIA_PHOTO_BORDERS), and bordered photos whose
        // picture it had not hashed yet. The worker reaches earlier images
        // on its sweep, so these are re-read at most hourly; and since a
        // worker without border detection never writes one, they never
        // count towards a stuck alert.
        $borders = ! $pdq->diskConfigured() || PdqImageService::photoBorderMode() === 'off' ? [0, 0] : $this->resolve(
            Media::query()->where('type', MediaType::Photo->value)->whereNotNull('pdq_hash')
                ->where(fn (Builder $unread) => $unread->whereNull('photo_border')->orWhere('border_pdq_pending', true))
                ->where(fn (Builder $due) => $due->whereNull('photo_border_checked_at')
                    ->orWhere('photo_border_checked_at', '<', now()->subMinutes(PdqImageService::BORDER_RECHECK_AFTER_MINUTES))),
            'photo_border_checked_at', $limit, fn (Media $photo): bool => $pdq->ensureBorderResolved($photo), 'photo border',
            fn (Media $photo): bool => false,
        );

        $this->info("photos: {$photos[0]} hashed of {$photos[1]} checked; videos: {$videos[0]} resolved of {$videos[1]} checked; similar-video matches: {$similar[0]} read of {$similar[1]} checked; video sizes: {$sizes[0]} read of {$sizes[1]} checked; photo borders: {$borders[0]} read of {$borders[1]} checked; live clips: {$live[0]} resolved of {$live[1]} checked");

        $this->raiseStuck();

        return self::SUCCESS;
    }

    /**
     * Live Photo clips with a review copy whose rendition has not been
     * found, so the review queue (which reads stored state only) can play
     * a clip nobody has opened yet. Rotated on live_hls_checked_at, which
     * every lookup stamps, and kept off the shared derived-lookup counters
     * that the photo's own hash and border steps use.
     *
     * @return array{0: int, 1: int}
     */
    private function resolveLiveClips(HlsService $hls, int $limit): array
    {
        $rows = Media::query()->where('type', MediaType::Photo->value)
            ->whereNotNull('live_reviewed_object_key')->whereNull('live_hls_content_id')
            ->where('upload_status', 'ready')
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            ->where(fn (Builder $due) => $due->whereNull('live_hls_checked_at')
                ->orWhere('live_hls_checked_at', '<=', now()->subMinutes(HlsService::RECHECK_AFTER_MINUTES)))
            ->orderBy('live_hls_checked_at')->orderBy('id')->limit($limit)->get();

        $resolved = 0;
        foreach ($rows as $photo) {
            try {
                if ($hls->ensureLiveResolved($photo)) {
                    $resolved++;
                }
            } catch (\Throwable $e) {
                report($e);
                $this->warn("media #{$photo->id}: {$e->getMessage()}");
                Media::withTrashed()->whereKey($photo->id)->toBase()->update(['live_hls_checked_at' => now()]);
            }
        }

        return [$resolved, $rows->count()];
    }

    /**
     * Resolved videos whose original size or frame rate has not been read (or
     * whose last read found none, retried daily), so the 4K and
     * high-frame-rate badges and filters cover videos nobody has opened.
     * Rotated on video_metadata_checked_at, which every read stamps, rather
     * than the shared derived-lookup columns: a missing size is not a stuck
     * worker, and these reads must not reorder the other steps' batches.
     *
     * @return array{0: int, 1: int}
     */
    private function readVideoSizes(HlsService $hls, int $limit): array
    {
        $rows = Media::query()->where('type', MediaType::Video->value)->whereNotNull('hls_content_id')
            ->where('upload_status', 'ready')
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            ->where(fn (Builder $due) => $due->whereNull('video_metadata_checked_at')->orWhere(
                fn (Builder $unknown) => $unknown->where(fn (Builder $missing) => $missing->whereNull('video_width')->orWhereNull('video_frame_rate')->orWhereNull('video_has_trickplay'))
                    ->where('video_metadata_checked_at', '<', now()->subHours(HlsService::METADATA_RECHECK_HOURS)),
            )->orWhere(fn (Builder $backfill) => $backfill->where('video_has_trickplay', false)
                ->where('video_metadata_checked_at', '<', now()->subDays(HlsService::TRICKPLAY_RECHECK_DAYS))))
            ->orderBy('video_metadata_checked_at')->orderBy('id')->limit($limit)->get();

        $read = 0;
        foreach ($rows as $video) {
            try {
                $hls->ensureVideoMetadata($video);
            } catch (\Throwable $e) {
                report($e);
                $this->warn("media #{$video->id}: {$e->getMessage()}");
                Media::withTrashed()->whereKey($video->id)->toBase()->update(['video_metadata_checked_at' => now()]);

                continue;
            }
            if ($video->video_width !== null && $video->video_frame_rate !== null) {
                $read++;
            }
        }

        return [$read, $rows->count()];
    }

    private function raiseStuck(): void
    {
        $total = array_sum(array_map('count', $this->stuck));
        if ($total === 0) {
            return;
        }

        $summary = sprintf(
            '%d media row(s) still unresolved after %d attempts and %dh: %s.',
            $total, self::STUCK_AFTER_ATTEMPTS, self::STUCK_AFTER_HOURS,
            implode('; ', array_map(fn (string $step, array $ids): string => $step.' '.implode(', ', array_slice($ids, 0, self::ALERT_MAX_IDS)).(count($ids) > self::ALERT_MAX_IDS ? ' …' : ''), array_keys($this->stuck), $this->stuck)),
        );
        $this->warn($summary);
        Log::error('Derived media lookups stuck', [
            'count' => $total,
            'ids' => array_map(fn (array $ids): array => array_slice($ids, 0, self::ALERT_MAX_IDS), $this->stuck),
        ]);
        report(new \RuntimeException($summary));
    }

    /**
     * @param  Builder<Media>  $query
     * @param  callable(Media): bool  $resolve
     * @param  (callable(Media): bool)|null  $expected  whether the row's worker output is due yet; rows it is not due for never count towards a stuck alert
     * @return array{0: int, 1: int}
     */
    private function resolve(Builder $query, string $checkedColumn, int $limit, callable $resolve, string $step, ?callable $expected = null): array
    {
        $rows = $query->where('upload_status', 'ready')
            // A rejected item's processing references were removed on
            // rejection; reading the worker output back would restore them.
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            // Never-attempted rows first (NULL sorts first ascending on SQLite
            // and MariaDB), then the least recently attempted, so failures
            // rotate out of the next batch; then never-checked first.
            ->orderBy('derived_lookup_attempted_at')
            ->orderBy($checkedColumn)
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $counted = $expected === null ? $rows : $rows->filter($expected);
        $uncounted = $rows->diff($counted);
        if ($rows->isNotEmpty()) {
            // Stamped before the lookups, so a run that dies midway still
            // rotates the rows it picked up.
            Media::withTrashed()->whereKey($rows->modelKeys())->toBase()->update(['derived_lookup_attempted_at' => now()]);
        }
        if ($counted->isNotEmpty()) {
            Media::withTrashed()->whereKey($counted->modelKeys())->toBase()
                ->update(['derived_lookup_attempts' => DB::raw('derived_lookup_attempts + 1')]);
        }
        if ($uncounted->isNotEmpty()) {
            // Not due yet: its count starts when the output can appear.
            Media::withTrashed()->whereKey($uncounted->modelKeys())->where('derived_lookup_attempts', '>', 0)->toBase()
                ->update(['derived_lookup_attempts' => 0]);
        }
        $countedIds = array_flip($counted->modelKeys());

        $resolved = 0;
        $done = [];
        $stuck = [];
        $stuckBefore = now()->subHours(self::STUCK_AFTER_HOURS);
        foreach ($rows as $media) {
            try {
                if ($resolve($media)) {
                    $resolved++;
                    $done[] = $media->id;

                    continue;
                }
            } catch (\Throwable $e) {
                // One unreadable object must not stop the rest of the batch.
                report($e);
                $this->warn("media #{$media->id}: {$e->getMessage()}");
            }
            // The count read with the row, plus this run's pick.
            if (isset($countedIds[$media->id])
                && (int) $media->derived_lookup_attempts + 1 >= self::STUCK_AFTER_ATTEMPTS
                && $media->derived_lookup_alerted_at === null
                && $media->created_at !== null && $media->created_at->lte($stuckBefore)) {
                $stuck[] = $media->id;
            }
        }

        if ($done !== []) {
            // A resolved step starts the next one (a video's similarity read
            // after its content id) with a fresh count and a fresh alert.
            Media::withTrashed()->whereKey($done)
                ->where(fn (Builder $changed) => $changed->where('derived_lookup_attempts', '>', 0)->orWhereNotNull('derived_lookup_alerted_at'))
                ->toBase()->update(['derived_lookup_attempts' => 0, 'derived_lookup_alerted_at' => null]);
        }
        if ($stuck !== []) {
            Media::withTrashed()->whereKey($stuck)->toBase()->update(['derived_lookup_alerted_at' => now()]);
            $this->stuck[$step] = $stuck;
        }

        return [$resolved, $rows->count()];
    }
}
