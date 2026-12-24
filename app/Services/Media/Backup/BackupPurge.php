<?php

namespace App\Services\Media\Backup;

use App\Models\MediaObject;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Finds and removes the backup's copies of files this site permanently deleted.
 *
 * The only grounds are the site's own record of a completed deletion
 * (media_objects.retired_at). A file that is merely gone, from storage or from
 * the database, is what the backup is for, and is never a candidate.
 */
final class BackupPurge
{
    /** @return array<string, list<string>> names in the backup bucket, by "<disk>/<original key>" */
    public function candidates(DateTimeInterface $deletedBefore): array
    {
        $backup = BackupBucket::open((string) config('media.backup.disk'));
        $candidates = $batch = [];
        $check = function () use (&$candidates, &$batch, $deletedBefore): void {
            foreach ($this->deleted(array_keys($batch), $deletedBefore)->pluck('locator') as $locator) {
                [$original, $names] = $batch[$locator];
                $candidates[$original] = [...$candidates[$original] ?? [], ...$names];
            }
            $batch = [];
        };

        // Receipts first, so an interrupted purge never leaves a receipt
        // without its file.
        foreach ([BackupLayout::RECEIPTS, BackupLayout::MEDIA] as $folder) {
            foreach ($backup->list($folder) as $name => $_) {
                if (($copy = BackupLayout::parse($name)) === null) {
                    continue;
                }
                $locator = MediaObject::locator($copy['disk'], $copy['key']);
                $batch[$locator] ??= [$copy['disk'].'/'.$copy['key'], []];
                $batch[$locator][1][] = $name;
                if (count($batch) >= 500) {
                    $check();
                }
            }
            $check();
        }

        return $candidates;
    }

    /**
     * @param  list<string>  $names
     * @return bool false when the site no longer records the deletion
     */
    public function erase(ErasableBackupBucket $backup, string $original, array $names, DateTimeInterface $deletedBefore): bool
    {
        [$disk, $key] = explode('/', $original, 2);
        if (! $this->deleted([MediaObject::locator($disk, $key)], $deletedBefore)->exists()) {
            return false;
        }
        foreach ($names as $name) {
            $backup->erase($name);
        }

        return true;
    }

    /**
     * @param  list<string>  $locators
     * @return Builder<MediaObject>
     */
    private function deleted(array $locators, DateTimeInterface $before): Builder
    {
        return MediaObject::query()->whereIn('locator', $locators)->where('retired_at', '<', $before);
    }
}
