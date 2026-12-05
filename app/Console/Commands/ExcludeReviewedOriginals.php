<?php

namespace App\Console\Commands;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\Media\TranscodeExclusionService;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * One-off step before the transcoder's SOURCE_PREFIX is narrowed to review
 * copies (docs/media/s3-hls-integration.md). A video reviewed from a copy is
 * streamed from the copy's mapping, never its original's; but an original the
 * transcoder processed while it scanned the whole bucket still has a mapping,
 * and once the prefix is narrowed the transcoder never cleans that mapping up,
 * and it keeps the shared output alive after the video is rejected or deleted.
 * Marking those originals while the wider prefix is still configured lets the
 * transcoder's next cleanup pass remove their mappings; the output stays while
 * the copy's mapping uses it.
 *
 * Rejected videos are left to media:exclude-rejected, and videos without a
 * copy (legacy ones still streamed from the original) are never marked.
 */
class ExcludeReviewedOriginals extends Command
{
    protected $signature = 'media:exclude-reviewed-originals
        {--dry-run : Report what would be marked; write nothing}';

    protected $description = 'Mark the originals of videos reviewed from a copy for the transcoder to skip.';

    public function handle(TranscodeExclusionService $exclusions): int
    {
        if (! $exclusions->enabled()) {
            $this->error('Transcode exclusion is off (MEDIA_TRANSCODE_EXCLUDE_PREFIX is empty); nothing can be marked.');

            return self::FAILURE;
        }

        $query = Media::withTrashed()
            ->where('type', MediaType::Video->value)
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            ->whereNotNull('reviewed_object_key')
            ->whereColumn('reviewed_object_key', '!=', 'object_key')
            ->whereNull('processing_excluded_at');

        if ($this->option('dry-run')) {
            $total = (clone $query)->count();
            $ids = $query->orderBy('id')->limit(20)->pluck('id')->all();
            $this->info("Dry run: {$total} original(s) of videos reviewed from a copy would be marked; first ids: ".($ids === [] ? 'none' : implode(', ', $ids)));

            return self::SUCCESS;
        }

        $marked = 0;
        $failed = 0;
        $query->chunkById(200, function (Collection $videos) use ($exclusions, &$marked, &$failed): void {
            foreach ($videos as $video) {
                try {
                    $ok = $exclusions->exclude($video, 'reviewed-from-copy');
                } catch (\Throwable $e) {
                    report($e);
                    $ok = false;
                }
                if (! $ok) {
                    $failed++;

                    continue;
                }
                // The marker covers the original whatever happens to the row
                // next; a later rejection then finds it already marked.
                Media::withTrashed()->whereKey($video->id)->whereNull('processing_excluded_at')
                    ->toBase()->update(['processing_excluded_at' => now()]);
                $marked++;
            }
        });

        $this->info("Marked {$marked} original(s) for the transcoder to skip; {$failed} failed (run again to retry).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
