<?php

namespace App\Services\Media\Backup;

use App\Models\MediaObject;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Copies files back from the backup. It never writes over a file that exists
 * in storage; there is no option to. It changes no database row.
 */
final class MediaRestore
{
    public function __construct(private readonly StoredUploads $uploads) {}

    /**
     * Copies of one original that are there and were verified.
     *
     * @return array<string, int> size by copy id
     */
    public function copies(string $disk, string $key): array
    {
        $backup = $this->backup();
        $stored = iterator_to_array($backup->list(BackupLayout::MEDIA."{$disk}/{$key}/"));
        $copies = [];
        foreach ($backup->list(BackupLayout::RECEIPTS."{$disk}/{$key}/") as $name => $_) {
            $copy = BackupLayout::parse($name);
            if ($copy !== null && $copy['key'] === $key
                && ($stored[BackupLayout::media($disk, $key, $copy['copy_id'])]['size'] ?? null) === $copy['size']) {
                $copies[$copy['copy_id']] = $copy['size'];
            }
        }

        return $copies;
    }

    /**
     * Files that finished uploads need and storage no longer has, with their
     * verified copies (none, if the backup never got one).
     *
     * @return list<array{disk: string, key: string, copies: array<string, int>}>
     */
    public function missing(): array
    {
        $missing = [];
        foreach ($this->uploads->keys() as $disk => $keys) {
            foreach (array_keys(array_diff_key($keys, $this->uploads->present(BackupBucket::open($disk), $keys))) as $key) {
                $missing[] = ['disk' => $disk, 'key' => (string) $key, 'copies' => $this->copies($disk, (string) $key)];
            }
        }

        return $missing;
    }

    /** Why this file must not be written here, or null when it can be. */
    public function refusal(string $disk, string $to): ?string
    {
        if (MediaObject::query()->where('locator', MediaObject::locator($disk, $to))->whereNotNull('retired_at')->exists()) {
            return $this->deleted($to);
        }

        return BackupBucket::open($disk)->size($to) === null ? null
            : "{$to} already exists in storage, so nothing was written. Use --as to restore a copy beside it.";
    }

    /**
     * Copy one file back, checked against the checksum taken when it was
     * backed up before the restored object is committed.
     */
    public function restore(string $disk, string $key, string $copyId, string $to): void
    {
        if (($refusal = $this->refusal($disk, $to)) !== null) {
            throw new BackupException($refusal);
        }

        $backup = $this->backup();
        $receipt = json_decode($backup->contents(BackupLayout::receipt($disk, $key, $copyId)), true);
        if (! is_array($receipt) || ! isset($receipt['sha256'], $receipt['size'], $receipt['content_type'])) {
            throw new BackupException("The receipt for {$key} cannot be read.");
        }

        $copy = $backup->read(BackupLayout::media($disk, $key, $copyId));
        if ($copy['size'] !== $receipt['size']) {
            throw new BackupException("The copy of {$key} in the backup has the wrong size.");
        }

        BackupBucket::open($disk)->write($to, $copy['body'], $receipt['size'], $receipt['content_type'], sha256: $receipt['sha256'], createOnly: true,
            // Someone may delete it for good during the transfer. Deleting
            // takes this same lock, so it is either seen here or comes after,
            // when it removes the restored file.
            around: fn (Closure $commit) => DB::transaction(function () use ($disk, $to, $receipt, $commit): void {
                $object = MediaObject::query()->where('locator', MediaObject::locator($disk, $to))->lockForUpdate()->first();
                if ($object?->retired_at !== null) {
                    throw new BackupException($this->deleted($to));
                }
                if ($object?->sha256 !== null && ! hash_equals($object->sha256, $receipt['sha256'])) {
                    throw new BackupException("The copy is not the file this site verified as {$to}, so nothing was written.");
                }
                $commit();
            }));
    }

    private function deleted(string $to): string
    {
        return "{$to} was permanently deleted on this site. Use --as to restore a copy beside it.";
    }

    private function backup(): BackupBucket
    {
        return BackupBucket::open((string) config('media.backup.disk'));
    }
}
