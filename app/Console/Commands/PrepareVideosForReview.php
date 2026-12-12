<?php

namespace App\Console\Commands;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\Media\MediaModerationService;
use Illuminate\Console\Command;

/**
 * Fallback for the PrepareVideoForReview job queued when an upload completes:
 * copy each completed video awaiting review that still has no review copy into
 * reviewed storage. The video enters the review queue, and reaches the
 * transcoder, only through that copy, which approval publishes. Videos that
 * failed to copy are retried on the next run, least recently attempted first.
 */
class PrepareVideosForReview extends Command
{
    protected $signature = 'media:prepare-videos-for-review {--limit=25 : Maximum videos to prepare in one run}';

    protected $description = 'Copy completed videos awaiting review into reviewed storage so they are transcoded before approval.';

    public function handle(MediaModerationService $moderation): int
    {
        $ids = Media::query()
            ->where('upload_status', 'ready')
            ->where('moderation_status', ModerationStatus::Pending->value)
            // Videos, and Live Photos whose clip has no review copy yet.
            ->where(fn ($due) => $due->where(fn ($video) => $video->where('type', MediaType::Video->value)->whereNull('reviewed_object_key'))
                ->orWhere(fn ($live) => $live->where('type', MediaType::Photo->value)->whereNotNull('live_object_key')->whereNull('live_reviewed_object_key')))
            // Least recently attempted first: a failed attempt touches the row,
            // so videos that keep failing cannot hold every batch.
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(max(1, (int) $this->option('limit')))
            ->pluck('id');

        $prepared = 0;
        $failed = 0;
        foreach ($ids as $id) {
            $moderation->prepareForReviewById((int) $id) ? $prepared++ : $failed++;
        }

        $this->info("Prepared {$prepared} video(s) for review; {$failed} not prepared.");

        return self::SUCCESS;
    }
}
