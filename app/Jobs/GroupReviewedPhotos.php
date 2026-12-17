<?php

namespace App\Jobs;

use App\Services\Media\PhotoVersionGroups;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;

/**
 * One pending pass per uploader, regardless of batch size. New approvals can
 * queue a follow-up while this pass runs. A missed job is covered by cron.
 */
final class GroupReviewedPhotos implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public const LIMIT = 20;

    public int $uniqueFor = 300;

    public int $timeout = 60;

    // A second worker may pick up our follow-up before this pass ends.
    public int $tries = 20;

    public int $maxExceptions = 1;

    public function __construct(public readonly int $ownerId) {}

    public function uniqueId(): string
    {
        return (string) $this->ownerId;
    }

    /** @return list<WithoutOverlapping> */
    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->uniqueId()))->expireAfter(90)->releaseAfter(5)];
    }

    public function handle(PhotoVersionGroups $groups): void
    {
        $groups->processPending(self::LIMIT, $this->ownerId, microtime(true) + 20);
    }
}
