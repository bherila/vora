<?php

namespace App\Services\Media\Backup;

/**
 * The backup bucket opened with a key that may delete, which an operator types
 * in for one media:backup-purge run. It cannot open any other bucket, and the
 * site stores no such key.
 */
final class ErasableBackupBucket extends BackupBucket
{
    public static function withKey(string $accessKeyId, string $secretAccessKey): self
    {
        return self::open((string) config('media.backup.disk'), ['key' => $accessKeyId, 'secret' => $secretAccessKey]);
    }

    public function erase(string $key): void
    {
        $this->client->deleteObject(['Bucket' => $this->bucket, 'Key' => $key]);
    }
}
