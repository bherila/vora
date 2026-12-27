<?php

namespace App\Console\Commands;

use App\Services\Media\Backup\BackupMonitor;
use Illuminate\Console\Command;

final class CheckMediaBackup extends Command
{
    protected $signature = 'media:backup-check
        {--test-alert : Send a test alert, to confirm that someone receives it}';

    protected $description = 'Alert when the media backup has not completed recently';

    public function handle(BackupMonitor $monitor): int
    {
        $this->line('Alerts go to log channel(s): '.implode(', ', $monitor->alertChannels()).'.');

        if ($this->option('test-alert')) {
            $sent = $monitor->send('Test alert from the media backup. Nothing is wrong.');
            $this->line($sent ? 'Test alert sent. Confirm that it arrived.' : 'The test alert could not be sent.');

            return $sent ? self::SUCCESS : self::FAILURE;
        }

        if (! $monitor->enabled()) {
            $this->warn('The media backup is off, so uploads have no second copy. See docs/media/backup.md.');

            return self::FAILURE;
        }

        if ($monitor->sharesProviderAccount()) {
            $this->warn('The backup bucket is at the same endpoint as an uploads bucket, so one account problem could lose both.');
        }

        $problems = $monitor->configurationProblems();
        if (($stale = $monitor->staleReason()) !== null) {
            $problems[] = $stale;
        }
        if ($problems !== []) {
            $message = 'Media backup problem: '.implode(' ', $problems);
            $this->error($message);
            $monitor->alert('stale', $message);

            return self::FAILURE;
        }

        $last = $monitor->lastSuccess();
        $this->info($last === null
            ? 'No backup has completed yet.'
            : "The last complete backup was at {$last->toDateTimeString()} UTC.");

        return self::SUCCESS;
    }
}
