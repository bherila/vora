<?php

namespace App\Console\Commands;

use App\Services\Media\Backup\BackupException;
use App\Services\Media\Backup\BackupMonitor;
use App\Services\Media\Backup\BackupPurge;
use App\Services\Media\Backup\ErasableBackupBucket;
use App\Services\Media\Backup\MediaRestore;
use Illuminate\Console\Command;
use Throwable;

/** Run by hand. Never scheduled, and useless without a key the site does not have. */
final class PurgeMediaBackup extends Command
{
    private const MIN_DAYS = 7;

    protected $signature = 'media:backup-purge
        {--older-than=30 : Only files this site permanently deleted at least this many days ago (minimum 7)}
        {--apply : Delete them. Without this the command only counts them}';

    protected $description = 'Remove the backup\'s copies of uploads this site permanently deleted';

    public function handle(BackupMonitor $monitor, BackupPurge $purge, MediaRestore $restore): int
    {
        $problems = $monitor->configurationProblems();
        $days = (string) $this->option('older-than');
        if (! ctype_digit($days) || (int) $days < self::MIN_DAYS || (int) $days > 3650) {
            $problems[] = '--older-than must be a number of days from '.self::MIN_DAYS.' to 3650.';
        }
        if ($problems !== []) {
            array_map($this->error(...), $problems);

            return self::FAILURE;
        }

        try {
            $before = now()->subDays((int) $days);
            $candidates = $purge->candidates($before);
            $this->info(count($candidates)." file(s) in the backup were permanently deleted here more than {$days} days ago.");
            if ($candidates === [] || ! $this->option('apply')) {
                if ($candidates !== []) {
                    $this->warn('Dry run: nothing was deleted. Add --apply to do it.');
                }

                return self::SUCCESS;
            }

            if (($refusal = $this->refusal($monitor, $restore)) !== null) {
                $this->error($refusal);

                return self::FAILURE;
            }

            $this->line('This needs a key that may delete from the backup bucket. It is used for this run and not stored.');
            $keyId = (string) $this->ask('Access key ID');
            $secret = (string) $this->secret('Secret access key');
            if ($keyId === '' || $secret === '' || ! $this->confirm('Delete the backup copies of '.count($candidates).' file(s)?')) {
                $this->warn('Nothing was deleted.');

                return self::FAILURE;
            }

            // Again, because the questions can wait for hours.
            if (($refusal = $this->refusal($monitor, $restore)) !== null) {
                $this->error($refusal);

                return self::FAILURE;
            }

            $bucket = ErasableBackupBucket::withKey($keyId, $secret);
            $erased = 0;
            foreach ($candidates as $original => $names) {
                $erased += (int) $purge->erase($bucket, (string) $original, $names, $before);
            }
            $this->info("Deleted the backup copies of {$erased} file(s).");
        } catch (Throwable $e) {
            $this->error('Purge stopped: '.BackupException::describe($e).' Run it again to carry on.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /** Why nothing may be deleted now, or null when it may. */
    private function refusal(BackupMonitor $monitor, MediaRestore $restore): ?string
    {
        // A deleted file's bytes can live on under another name, which must be
        // in the backup before this one leaves it.
        if ($monitor->lastSuccess() === null || $monitor->staleReason() !== null) {
            return 'No complete backup has finished recently, so nothing was deleted. Fix that first: php artisan media:backup-check';
        }

        // If that other name's file was lost before it was backed up, the
        // deleted file's copy may be the only one left.
        $lost = count(array_filter($restore->missing(), fn (array $file): bool => $file['copies'] === []));

        return $lost === 0 ? null
            : "{$lost} file(s) of finished uploads are in neither storage nor the backup, so nothing was deleted: a copy this would delete may be the last one. See docs/media/backup.md.";
    }
}
