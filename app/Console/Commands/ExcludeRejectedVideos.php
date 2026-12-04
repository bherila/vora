<?php

namespace App\Console\Commands;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\Media\TranscodeExclusionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Marks rejected videos' originals for the transcoder to skip, so a rejected
 * upload is never processed again and the transcoder's cleanup can reclaim
 * its unshared output. Runs on a schedule rather than inside the rejection
 * (which holds the row lock): bounded per run, idempotent, and a failed write
 * is retried on a later run. Rows are taken least recently attempted first
 * (`processing_exclusion_attempted_at`, stamped whatever the outcome), so
 * writes that keep failing cannot starve the rest of the backlog. The first
 * run also marks videos rejected before this existed; --dry-run reports what
 * it would mark without writing. Failures are counted per video
 * (`processing_exclusion_failures`); the run in which a video reaches
 * ALERT_AFTER_FAILURES raises it to ops once.
 */
class ExcludeRejectedVideos extends Command
{
    protected $signature = 'media:exclude-rejected
        {--limit=200 : Videos to mark this run}
        {--dry-run : Report what would be marked; write nothing}';

    protected $description = 'Mark rejected videos for the transcoder to skip and reclaim.';

    public const ALERT_AFTER_FAILURES = 10;

    public function handle(TranscodeExclusionService $exclusions): int
    {
        if (! $exclusions->enabled()) {
            $this->line('Transcode exclusion is off (MEDIA_TRANSCODE_EXCLUDE_PREFIX is empty).');

            return self::SUCCESS;
        }

        $query = Media::withTrashed()
            ->where('type', MediaType::Video->value)
            ->where('moderation_status', ModerationStatus::Rejected->value)
            ->whereNull('processing_excluded_at')
            // Never attempted first (NULL sorts first), then least recently.
            ->orderBy('processing_exclusion_attempted_at')
            ->orderBy('id');

        if ($this->option('dry-run')) {
            $total = (clone $query)->count();
            $ids = $query->limit(max(1, (int) $this->option('limit')))->pluck('id')->all();
            $this->info("Dry run: {$total} rejected video(s) would be marked; first ids: ".($ids === [] ? 'none' : implode(', ', $ids)));

            return self::SUCCESS;
        }

        $marked = 0;
        $failed = 0;
        $stuck = [];
        $videos = $query->limit(max(1, (int) $this->option('limit')))->get();
        if ($videos->isNotEmpty()) {
            Media::withTrashed()->whereKey($videos->modelKeys())->toBase()->update(['processing_exclusion_attempted_at' => now()]);
        }
        foreach ($videos as $video) {
            try {
                $ok = $exclusions->exclude($video);
            } catch (\Throwable $e) {
                report($e);
                $ok = false;
            }
            if (! $ok) {
                $failed++;
                Media::withTrashed()->whereKey($video->id)->toBase()
                    ->update(['processing_exclusion_failures' => DB::raw('processing_exclusion_failures + 1')]);
                if ((int) $video->processing_exclusion_failures + 1 === self::ALERT_AFTER_FAILURES) {
                    $stuck[] = $video->id;
                }

                continue;
            }
            // Only while still rejected: an approval since the row was read
            // publishes a new review copy, which the marker does not touch, but
            // the timestamp should describe a rejected row.
            Media::withTrashed()->whereKey($video->id)
                ->where('moderation_status', ModerationStatus::Rejected->value)
                ->toBase()->update(['processing_excluded_at' => now()]);
            $marked++;
        }

        $this->info("Marked {$marked} rejected video(s) for the transcoder to skip; {$failed} failed (retried on a later run).");

        if ($stuck !== []) {
            $summary = sprintf('%d rejected video(s) could not be marked for the transcoder to skip after %d attempts: %s.', count($stuck), self::ALERT_AFTER_FAILURES, implode(', ', $stuck));
            $this->warn($summary);
            Log::error('Rejected video exclusion keeps failing', ['ids' => $stuck, 'failures' => self::ALERT_AFTER_FAILURES]);
            report(new \RuntimeException($summary));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
