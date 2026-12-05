<?php

namespace App\Jobs;

use App\Services\Media\MediaModerationService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Copies a just-completed video into reviewed storage, so it enters the review
 * queue (and reaches the transcoder) within moments of the upload finishing.
 * One attempt: the scheduled media:prepare-videos-for-review run retries any
 * video still without a copy.
 */
class PrepareVideoForReview implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    /** A server-side copy of a large video can take a while. */
    public int $timeout = 300;

    public function __construct(public readonly int $mediaId) {}

    public function handle(MediaModerationService $moderation): void
    {
        $moderation->prepareForReviewById($this->mediaId);
    }
}
