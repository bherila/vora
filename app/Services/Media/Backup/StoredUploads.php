<?php

namespace App\Services\Media\Backup;

use App\Models\MediaObject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What the site stores, read from its own tables: every file a finished upload
 * uses, including deleted items an administrator can still recover and files
 * kept for someone's Library. Streams are left out, since they can be made again.
 */
final class StoredUploads
{
    /** @return array<string, array<string, true>> original keys by disk */
    public function keys(): array
    {
        $keys = [];
        foreach ($this->rows() as $row) {
            foreach (MediaObject::slots($row) as [$disk, $key]) {
                $keys[$disk][$key] = true;
            }
        }

        return $keys;
    }

    /**
     * Which of these files the storage holds.
     *
     * @param  array<string, true>  $keys
     * @return array<string, array{size: int, etag: string}>
     */
    public function present(BackupBucket $bucket, array $keys): array
    {
        $folders = [];
        foreach ($keys as $key => $_) {
            $key = (string) $key;
            $folders[str_contains($key, '/') ? strstr($key, '/', true).'/' : $key] = true;
        }

        $present = [];
        foreach (array_keys($folders) as $folder) {
            foreach ($bucket->list((string) $folder) as $key => $object) {
                if (isset($keys[$key])) {
                    $present[$key] = $object;
                }
            }
        }

        return $present;
    }

    /**
     * How many of these files the site has no record of deleting, by its own
     * hand, for good. A deletion is recorded when it is scheduled
     * (delete_after) and when it is done (retired_at).
     *
     * @param  list<string>  $locators
     */
    public function neverDeleted(array $locators): int
    {
        $deleted = 0;
        foreach (array_chunk($locators, 500) as $some) {
            $deleted += MediaObject::query()->whereIn('locator', $some)
                ->where(fn (Builder $object) => $object->whereNotNull('retired_at')->orWhereNotNull('delete_after'))->count();
        }

        return count($locators) - $deleted;
    }

    /**
     * What each file is, who uploaded it and to which Event: one JSON line per
     * upload, gzipped. It lets a person make sense of the files if the database
     * is lost. It is not a copy of the database.
     *
     * @return array{rows: int, fingerprint: string, content: string}
     */
    public function list(): array
    {
        $hash = hash_init('sha256');
        $gzip = deflate_init(ZLIB_ENCODING_GZIP);
        if ($gzip === false) {
            throw new BackupException('Could not compress the list of uploads.');
        }
        $content = '';
        $rows = 0;

        foreach ($this->rows(true) as $row) {
            $files = [];
            foreach (MediaObject::slots($row) as $slot => [$disk, $key]) {
                $files[substr($slot, 0, -strlen('_object_id'))] = ['disk' => $disk, 'key' => $key];
            }
            $line = json_encode([
                'ulid' => $row->ulid,
                'type' => $row->type,
                'purpose' => $row->purpose,
                'title' => $row->title,
                'original_filename' => $row->original_filename,
                'size_bytes' => $row->size_bytes === null ? null : (int) $row->size_bytes,
                'captured_at' => $row->captured_at,
                'uploaded_at' => $row->created_at,
                'audience' => $row->audience,
                'review' => $row->moderation_status,
                'deleted_at' => $row->deleted_at,
                'uploader' => $row->user_id === null ? null : ['id' => (int) $row->user_id, 'name' => $row->uploader_display_name ?: $row->uploader_name, 'email' => $row->uploader_email],
                'event' => $row->event_ulid === null ? null : ['ulid' => $row->event_ulid, 'name' => $row->event_name],
                'files' => $files,
            ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)."\n";
            hash_update($hash, $line);
            $content .= deflate_add($gzip, $line, ZLIB_NO_FLUSH);
            $rows++;
        }

        return ['rows' => $rows, 'fingerprint' => substr(hash_final($hash), 0, 16), 'content' => $content.deflate_add($gzip, '', ZLIB_FINISH)];
    }

    /** @return iterable<object> */
    private function rows(bool $described = false): iterable
    {
        $query = DB::table('media')->where('media.upload_status', 'ready')
            ->select(['media.id', 'media.disk', 'media.live_disk', 'media.size_bytes', 'media.live_size_bytes', ...array_map(fn (string $column): string => "media.{$column}", array_keys(MediaObject::SLOTS))]);
        if ($described) {
            $query->leftJoin('users', 'users.id', '=', 'media.user_id')->leftJoin('events', 'events.id', '=', 'media.event_id')
                ->addSelect(['media.ulid', 'media.type', 'media.purpose', 'media.title', 'media.original_filename', 'media.captured_at', 'media.created_at', 'media.audience', 'media.moderation_status', 'media.deleted_at', 'media.user_id',
                    'users.name as uploader_name', 'users.display_name as uploader_display_name', 'users.email as uploader_email', 'events.ulid as event_ulid', 'events.name as event_name']);
        }

        return $query->lazyById(500, 'media.id', 'id');
    }
}
