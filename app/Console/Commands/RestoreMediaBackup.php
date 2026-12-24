<?php

namespace App\Console\Commands;

use App\Services\Media\Backup\BackupException;
use App\Services\Media\Backup\BackupMonitor;
use App\Services\Media\Backup\MediaRestore;
use Illuminate\Console\Command;
use Illuminate\Support\Number;
use Throwable;

final class RestoreMediaBackup extends Command
{
    protected $signature = 'media:backup-restore
        {what : "file" (one file) or "missing" (every file that finished uploads need and storage lost)}
        {--disk= : file: the disk it was on, e.g. photos or s3}
        {--key= : file: its storage key, from the backup\'s list of uploads}
        {--copy= : file: which copy, when the backup holds several}
        {--as= : file: restore under this key instead, e.g. restore-test/example.jpg}
        {--apply : Do it. Without this the command only says what it would do}';

    protected $description = 'Restore uploads from the backup, never replacing a file that exists';

    public function handle(BackupMonitor $monitor, MediaRestore $restore): int
    {
        $problems = $monitor->configurationProblems();
        if ($problems !== []) {
            array_map($this->error(...), $problems);

            return self::FAILURE;
        }

        try {
            $done = match ($this->argument('what')) {
                'file' => $this->restoreFile($restore),
                'missing' => $this->restoreMissing($restore),
                default => throw new BackupException('Say what to restore: file or missing.'),
            };
        } catch (Throwable $e) {
            $this->error('Restore failed: '.BackupException::describe($e));

            return self::FAILURE;
        }

        if ($done && ! $this->option('apply')) {
            $this->warn('Dry run: nothing was written. Add --apply to do it.');
        }

        return $done ? self::SUCCESS : self::FAILURE;
    }

    private function restoreFile(MediaRestore $restore): bool
    {
        $disk = (string) $this->option('disk');
        $key = (string) $this->option('key');
        if ($key === '' || ! in_array($disk, BackupMonitor::sourceDisks(), true)) {
            throw new BackupException('Give --key and --disk ('.implode(' or ', BackupMonitor::sourceDisks()).').');
        }

        $copies = $restore->copies($disk, $key);
        if ($copies === []) {
            throw new BackupException("The backup has no verified copy of {$key} from {$disk}.");
        }

        $copyId = (string) ($this->option('copy') ?: (count($copies) === 1 ? array_key_first($copies) : ''));
        if (! isset($copies[$copyId])) {
            $this->error("The backup holds these copies of {$key}. Choose one with --copy:");
            foreach ($copies as $id => $size) {
                $this->line("  {$id} (".Number::fileSize($size).')');
            }

            return false;
        }

        $to = filled($this->option('as')) ? (string) $this->option('as') : $key;
        if (($refusal = $restore->refusal($disk, $to)) !== null) {
            throw new BackupException($refusal);
        }

        if ($this->option('apply')) {
            $restore->restore($disk, $key, $copyId, $to);
        }
        $this->info(($this->option('apply') ? 'Restored ' : 'Would restore ')."{$key} to {$to} (".Number::fileSize($copies[$copyId]).').');

        return true;
    }

    private function restoreMissing(MediaRestore $restore): bool
    {
        $restored = $failed = $bytes = 0;
        foreach ($restore->missing() as ['disk' => $disk, 'key' => $key, 'copies' => $copies]) {
            if (count($copies) !== 1) {
                $this->warn($copies === []
                    ? "{$disk}/{$key} is not in the backup."
                    : "{$disk}/{$key} has several copies. Restore it with: media:backup-restore file --disk={$disk} --key={$key}");
                $failed++;

                continue;
            }

            try {
                if ($this->option('apply')) {
                    $restore->restore($disk, $key, (string) array_key_first($copies), $key);
                }
                $restored++;
                $bytes += reset($copies);
            } catch (Throwable $e) {
                $this->error("{$disk}/{$key}: ".BackupException::describe($e));
                $failed++;
            }
        }

        $this->info(($this->option('apply') ? 'Restored ' : 'Would restore ')."{$restored} missing file(s) (".Number::fileSize($bytes)."); {$failed} need attention.");

        return $failed === 0;
    }
}
