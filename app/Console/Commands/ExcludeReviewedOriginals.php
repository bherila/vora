<?php

namespace App\Console\Commands;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\FileStorageService;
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
 * transcoder's next cleanup pass remove their mappings.
 *
 * An original whose mapping exists while its copy's does not is held back:
 * the copy has the same bytes and will reuse that output, and cleanup would
 * otherwise delete it first and force a fresh transcode. Run the command
 * again once the copy streams. An original with no mapping is marked at once,
 * which also stops the transcoder spending time on it.
 *
 * Rejected videos are left to media:exclude-rejected, and videos without a
 * copy (legacy ones still streamed from the original) are never marked.
 */
class ExcludeReviewedOriginals extends Command
{
    protected $signature = 'media:exclude-reviewed-originals
        {--dry-run : Report what would be marked; write nothing}';

    protected $description = 'Mark the originals of videos reviewed from a copy for the transcoder to skip.';

    public function handle(TranscodeExclusionService $exclusions, FileStorageService $storage): int
    {
        if (! $exclusions->enabled()) {
            $this->error('Transcode exclusion is off (MEDIA_TRANSCODE_EXCLUDE_PREFIX is empty); nothing can be marked.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $hlsDisk = (string) config('media.hls_disk', 'hls');
        $mapped = fn (string $key): bool => $storage->fileExists($hlsDisk, 'mappings/'.$key.'.json');

        $marked = 0;
        $waiting = 0;
        $failed = 0;
        $ids = [];
        Media::withTrashed()
            ->where('type', MediaType::Video->value)
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            ->whereNotNull('reviewed_object_key')
            ->whereColumn('reviewed_object_key', '!=', 'object_key')
            ->whereNull('processing_excluded_at')
            ->chunkById(200, function (Collection $videos) use ($exclusions, $mapped, $dryRun, &$marked, &$waiting, &$failed, &$ids): void {
                foreach ($videos as $video) {
                    try {
                        if ($mapped($video->object_key) && ! $mapped((string) $video->reviewed_object_key)) {
                            $waiting++;

                            continue;
                        }
                        if ($dryRun) {
                            $marked++;
                            if (count($ids) < 20) {
                                $ids[] = $video->id;
                            }

                            continue;
                        }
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

        $held = "{$waiting} held back until their copy streams (run again later)";
        if ($dryRun) {
            $this->info("Dry run: {$marked} original(s) of videos reviewed from a copy would be marked; {$held}; {$failed} could not be checked; first ids: ".($ids === [] ? 'none' : implode(', ', $ids)));

            return $failed > 0 ? self::FAILURE : self::SUCCESS;
        }

        $this->info("Marked {$marked} original(s) for the transcoder to skip; {$held}; {$failed} failed (run again to retry).");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
