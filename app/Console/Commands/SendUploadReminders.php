<?php

namespace App\Console\Commands;

use App\Services\Uploads\UploadReminderDispatcher;
use App\Services\Uploads\UploadReminders;
use Illuminate\Console\Command;

/**
 * Send interrupted-upload reminders that are due and prune expired tracking
 * rows (docs/media/upload-draft-review.md). Safe to run twice: each batch is
 * claimed once. Prints counts only.
 */
final class SendUploadReminders extends Command
{
    protected $signature = 'uploads:send-reminders {--limit=200 : Most due batches to consider in one run}';

    protected $description = 'Send opt-in reminders for interrupted upload transfers';

    public function handle(UploadReminderDispatcher $dispatcher, UploadReminders $reminders): int
    {
        $pruned = $reminders->prune();
        $sent = $dispatcher->run(max(1, min(1000, (int) $this->option('limit'))));
        $this->info("Sent {$sent} upload reminder(s); pruned {$pruned} expired tracking row(s).");

        return self::SUCCESS;
    }
}
