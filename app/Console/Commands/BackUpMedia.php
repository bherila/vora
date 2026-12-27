<?php

namespace App\Console\Commands;

use App\Services\Media\Backup\BackupException;
use App\Services\Media\Backup\BackupMonitor;
use App\Services\Media\Backup\MediaBackup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Number;
use Throwable;

final class BackUpMedia extends Command
{
    /** Longer than one large video can take after the run's time is up. */
    private const LOCK_MARGIN_MINUTES = 120;

    protected $signature = 'media:backup
        {--minutes= : Start no new file after this long (default MEDIA_BACKUP_MAX_RUN_MINUTES)}';

    protected $description = 'Copy new uploads and a list of them to the backup bucket (docs/media/backup.md)';

    public function handle(MediaBackup $backup, BackupMonitor $monitor): int
    {
        $problems = $monitor->configurationProblems();
        if (! $monitor->enabled()) {
            $this->warn('The media backup is off, so uploads have no second copy. Set MEDIA_BACKUP_ENABLED=true and its bucket settings; see docs/media/backup.md.');
            array_map($this->line(...), $problems);

            return self::FAILURE;
        }
        if ($problems !== []) {
            return $this->failRun($monitor, implode(' ', $problems));
        }

        $minutes = max(0, (int) ($this->option('minutes') ?? config('media.backup.max_run_minutes')));
        // Expires by itself if the host kills the process.
        $lock = Cache::lock('media.backup', ($minutes + self::LOCK_MARGIN_MINUTES) * 60);
        if (! $lock->get()) {
            $this->warn('Another backup run is still going.');

            return self::SUCCESS;
        }

        try {
            $result = $backup->run($minutes);
        } catch (Throwable $e) {
            return $this->failRun($monitor, BackupException::describe($e));
        } finally {
            $lock->release();
        }

        $summary = sprintf(
            'Copied %d file(s) (%s); %d already backed up, %d still to copy, %d missing from storage, %s upload(s) in the list.',
            $result['copied'],
            Number::fileSize($result['copied_bytes']),
            $result['already_safe'],
            $result['remaining'],
            $result['missing'],
            $result['listed'] ?? 'no',
        );
        $this->info($summary);
        Log::info("Media backup: {$summary}");

        if ($result['failures'] !== []) {
            $count = count($result['failures']);

            return $this->failRun($monitor, "{$count} problem(s). ".implode(' | ', array_slice($result['failures'], 0, 5)));
        }

        if ($result['remaining'] > 0) {
            $this->warn('Not complete yet. The next run carries on from here.');
        }

        return self::SUCCESS;
    }

    private function failRun(BackupMonitor $monitor, string $reason): int
    {
        $message = "Media backup failed: {$reason}";
        $this->error($message);
        $monitor->alert('run', $message);

        return self::FAILURE;
    }
}
