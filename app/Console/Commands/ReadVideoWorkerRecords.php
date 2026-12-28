<?php

namespace App\Console\Commands;

use App\Services\Media\VideoQueueRefresh;
use Illuminate\Console\Command;

/**
 * Keeps what Admin → Media processing knows about the video workers up to date
 * while nobody has the page open, for the counts in the admin menu.
 */
class ReadVideoWorkerRecords extends Command
{
    protected $signature = 'media:read-video-worker-records';

    protected $description = 'Read the video workers\' status, failures and cloud jobs from the output bucket.';

    public function handle(VideoQueueRefresh $refresh): int
    {
        $refresh->readRecords();

        return self::SUCCESS;
    }
}
