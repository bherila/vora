<?php

namespace App\Console\Commands;

use App\Models\Media;
use App\Models\MediaObject;
use App\Services\FileStorageService;
use App\Services\Media\MediaObjectKeys;
use App\Services\Media\MediaObjectService;
use App\Services\Media\PdqImageService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Moves existing image and thumbnail objects whose keys contain the uploader's
 * numeric user id (`uploads/<user-id>/<ulid>.<ext>` and friends) to the
 * opaque keys new uploads use (MediaObjectKeys), so the asset routes may serve
 * them from storage directly.
 *
 * Rekey pass (default; dry run unless --apply): for each ready row it copies
 * every legacy photo original/reviewed copy and every thumbnail/poster (of
 * photos and videos) to its opaque key on the same disk, checks the copy's
 * size and storage ETag against the source, and only then switches the row's
 * columns in a transaction that re-reads them under a lock. Video source keys
 * are never moved: the transcoder's mappings are keyed by them. A copy that
 * already exists with the same bytes is reused, so an interrupted run resumes.
 * Old objects are never deleted by this pass.
 *
 * Delete pass (--delete-old; dry run unless --apply): removes a legacy object
 * only when no media row still references it, its move is older than
 * --min-age hours (pages rendered before the switch may still hold signed URLs
 * for it), and the opaque copy its row now uses exists. It also removes the
 * image-hashing worker's mapping for the old key.
 *
 * Output names media by ULID and counts only; it never prints storage keys.
 */
class RekeyOpaqueMedia extends Command
{
    protected $signature = 'media:rekey-opaque
        {--apply : Write changes; without it the command only reports}
        {--delete-old : Run the delete pass for legacy objects of rows already switched}
        {--min-age=24 : Delete pass: only remove objects moved at least this many hours ago}
        {--limit=0 : Rekey pass: switch at most this many rows (0 = all)}';

    protected $description = 'Copy legacy image/thumbnail objects to opaque keys (or, with --delete-old, remove the legacy copies).';

    private const KEY_COLUMNS = ['object_key', 'reviewed_object_key', 'thumbnail_key', 'reviewed_thumbnail_key', 'display_key', 'reviewed_display_key'];

    private const MAX_LISTED = 50;

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, list<string>> */
    private array $listed = [];

    private FileStorageService $storage;

    public function handle(FileStorageService $storage): int
    {
        $this->storage = $storage;
        $this->counts = [];
        $this->listed = [];
        $apply = (bool) $this->option('apply');

        return $this->option('delete-old') ? $this->deleteOld($apply) : $this->rekey($apply);
    }

    private function rekey(bool $apply): int
    {
        $limit = max(0, (int) $this->option('limit'));
        // A thumbnail's presigned PUT stays usable for this long after the row
        // is reserved, so a very recent row's object may still change.
        $settledBefore = now()->subMinutes(max(1, (int) config('media.upload_url_ttl', 30)) + 5);

        Media::withTrashed()
            ->select(['id', 'ulid', 'type', 'disk', 'upload_status', 'multipart_upload_id', 'created_at', ...self::KEY_COLUMNS])
            ->chunkById(200, function (Collection $rows) use ($apply, $limit, $settledBefore): bool {
                foreach ($rows as $media) {
                    if ($limit > 0 && $this->count('rows switched') + $this->count('rows that would switch') >= $limit) {
                        return false;
                    }
                    $this->rekeyRow($media, $apply, $settledBefore);
                }

                return true;
            });

        $this->summary($apply ? 'Rekey' : 'Rekey dry run (pass --apply to write)');

        return $this->count('rows blocked by an object problem') > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function rekeyRow(Media $media, bool $apply, \DateTimeInterface $settledBefore): void
    {
        $this->bump('rows scanned');
        $moves = [];
        foreach ($this->movableColumns($media) as $column => $disk) {
            $old = $media->getAttribute($column);
            if (! is_string($old) || $old === '' || ! MediaObjectKeys::exposesUserId($old)) {
                continue;
            }
            $new = MediaObjectKeys::opaqueEquivalent($old, (string) $media->ulid);
            if ($new === null) {
                $this->note('keys with an unrecognised shape (left as they are)', $media);

                continue;
            }
            $moves[$column] = ['disk' => $disk, 'old' => $old, 'new' => $new];
        }
        if ($moves === []) {
            return;
        }
        if ($media->upload_status !== 'ready' || $media->multipart_upload_id !== null || $media->created_at > $settledBefore) {
            $this->note('rows skipped until their upload settles', $media);

            return;
        }

        $objects = [];
        foreach ($moves as $move) {
            $objects[$move['disk']."\n".$move['old']] = $move;
        }
        foreach ($objects as $object) {
            $status = $apply ? $this->copy($object) : $this->inspect($object);
            $this->bump('objects '.$status);
            if (! in_array($status, ['copied', 'reused', 'to copy', 'already copied'], true)) {
                $this->note('rows blocked by an object problem', $media);

                return;
            }
        }

        if (! $apply) {
            $this->bump('rows that would switch');

            return;
        }

        $switched = DB::transaction(function () use ($media, $moves): bool {
            $current = DB::table('media')->where('id', $media->id)->lockForUpdate()->first(self::KEY_COLUMNS);
            if ($current === null) {
                return false;
            }
            foreach ($moves as $column => $move) {
                if ($current->{$column} !== $move['old']) {
                    return false;
                }
            }
            // Keep legacy bytes until the explicit delete-old pass.
            $updates = [];
            foreach ($moves as $column => $move) {
                [$fk, , $kind] = MediaObject::SLOTS[$column];
                $object = app(MediaObjectService::class)->register($move['disk'], $move['new'], $kind);
                app(MediaObjectService::class)->assertAttachable($object, $media->id);
                $oldId = DB::table('media')->where('id', $media->id)->value($fk);
                if ($oldId !== null) {
                    MediaObject::lockForUpdate()->findOrFail($oldId);
                }
                $updates[$column] = $move['new'];
                $updates[$fk] = $object->id;
            }
            DB::table('media')->where('id', $media->id)->update($updates);
            $now = now();
            DB::table('media_key_moves')->insert(array_map(fn (string $column, array $move): array => [
                'media_id' => $media->id, 'column' => $column, 'disk' => $move['disk'],
                'old_key' => $move['old'], 'new_key' => $move['new'], 'moved_at' => $now,
            ], array_keys($moves), $moves));

            return true;
        });

        $switched ? $this->bump('rows switched') : $this->note('rows changed while copying (run again)', $media);
    }

    /**
     * Key columns that may be moved, with their disk. A video's source and
     * reviewed copy stay where the transcoder expects them.
     *
     * @return array<string, string>
     */
    private function movableColumns(Media $media): array
    {
        $thumbnailDisk = (string) config('media.thumbnail_disk');
        $columns = ['thumbnail_key' => $thumbnailDisk, 'reviewed_thumbnail_key' => $thumbnailDisk];

        // A photo's display copy shares the thumbnail disk. A HEIC/HEIF
        // preview moved there from the thumbnail slot may have a legacy key.
        return $media->type->isVideo()
            ? $columns
            : ['object_key' => (string) $media->disk, 'reviewed_object_key' => (string) $media->disk] + $columns
                + ['display_key' => $thumbnailDisk, 'reviewed_display_key' => $thumbnailDisk];
    }

    /** @param  array{disk: string, old: string, new: string}  $object */
    private function inspect(array $object): string
    {
        $source = $this->storage->objectMetadata($object['disk'], $object['old']);
        if ($source === null) {
            return 'missing';
        }
        $target = $this->storage->objectMetadata($object['disk'], $object['new']);
        if ($target === null) {
            return 'to copy';
        }

        return $this->sameObject($source, $target) ? 'already copied' : 'in conflict';
    }

    /** @param  array{disk: string, old: string, new: string}  $object */
    private function copy(array $object): string
    {
        $source = $this->storage->objectMetadata($object['disk'], $object['old']);
        if ($source === null) {
            return 'missing';
        }
        $target = $this->storage->objectMetadata($object['disk'], $object['new']);
        if ($target !== null) {
            return $this->sameObject($source, $target) ? 'reused' : 'in conflict';
        }

        try {
            $this->storage->copyFile($object['disk'], $object['old'], $object['disk'], $object['new']);
        } catch (\Throwable $e) {
            report($e);

            return 'not copied';
        }
        $target = $this->storage->objectMetadata($object['disk'], $object['new']);
        if ($target === null || ! $this->sameObject($source, $target)) {
            // Only this run's own, unreferenced copy is removed.
            app(MediaObjectService::class)->discard($object['disk'], $object['new']);

            return 'failing verification';
        }

        return 'copied';
    }

    /**
     * Same size, and the same storage ETag when both have a single-part one
     * (a server-side copy of a multipart object gets a different ETag).
     *
     * @param  array{size: int, last_modified: ?int, etag: ?string}  $source
     * @param  array{size: int, last_modified: ?int, etag: ?string}  $target
     */
    private function sameObject(array $source, array $target): bool
    {
        if ($source['size'] !== $target['size']) {
            return false;
        }
        if ($source['etag'] === null || $target['etag'] === null || str_contains($source['etag'], '-')) {
            return true;
        }

        return strtolower($source['etag']) === strtolower($target['etag']);
    }

    private function deleteOld(bool $apply): int
    {
        $movedBefore = now()->subHours(max(0, (int) $this->option('min-age')));
        $hashedDisk = (string) config('media.disks.photo');
        $pdq = app(PdqImageService::class);
        $pdqDisk = $pdq->diskConfigured() ? (string) config('media.pdq_disk', 'hls') : null;

        $moves = DB::table('media_key_moves')->whereNull('old_deleted_at')->orderBy('id')->get();
        foreach ($moves->groupBy(fn (object $move): string => $move->disk."\n".$move->old_key) as $group) {
            $first = $group->first();
            $ulid = $this->ulidFor($group);
            $this->bump('old objects checked');

            if ($group->contains(fn (object $move): bool => Carbon::parse($move->moved_at)->gt($movedBefore))) {
                $this->bump('old objects held (moved too recently)');

                continue;
            }
            if ($this->stillReferenced($first->old_key)) {
                $this->noteUlid('old objects still referenced by a row (kept)', $ulid);

                continue;
            }
            if (! $this->opaqueCopiesInPlace($group)) {
                $this->noteUlid('old objects whose opaque copy is missing (kept)', $ulid);

                continue;
            }
            if (! $apply) {
                $this->bump('old objects to delete');

                continue;
            }

            try {
                $deleted = app(MediaObjectService::class)->discard($first->disk, $first->old_key);
                if ($deleted && $pdqDisk !== null && $first->disk === $hashedDisk) {
                    $deleted = app(MediaObjectService::class)->discard($pdqDisk, 'image-mappings/'.$first->old_key.'.json');
                }
            } catch (\Throwable $e) {
                report($e);
                $deleted = false;
            }
            if (! $deleted) {
                $this->noteUlid('old objects that failed to delete', $ulid);

                continue;
            }
            DB::table('media_key_moves')->whereIn('id', $group->pluck('id'))->update(['old_deleted_at' => now()]);
            $this->bump('old objects deleted');
        }

        $this->summary($apply ? 'Delete old' : 'Delete old dry run (pass --apply to delete)');

        return $this->count('old objects that failed to delete') > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function stillReferenced(string $key): bool
    {
        return DB::table('media')->where(function ($query) use ($key): void {
            foreach (self::KEY_COLUMNS as $column) {
                $query->orWhere($column, $key);
            }
        })->exists();
    }

    /**
     * Each surviving row that still uses the opaque key it was moved to must
     * have that object; a row that moved on since (re-approval, a new cover)
     * no longer needs it.
     *
     * @param  Collection<int, object>  $group
     */
    private function opaqueCopiesInPlace(Collection $group): bool
    {
        foreach ($group as $move) {
            if ($move->media_id === null) {
                continue;
            }
            $current = DB::table('media')->where('id', $move->media_id)->value($move->column);
            if ($current === $move->new_key && $this->storage->objectMetadata($move->disk, $move->new_key) === null) {
                return false;
            }
        }

        return true;
    }

    /** @param  Collection<int, object>  $group */
    private function ulidFor(Collection $group): string
    {
        $id = $group->pluck('media_id')->filter()->first();

        return $id === null ? '(permanently deleted media)' : (string) (DB::table('media')->where('id', $id)->value('ulid') ?? '(permanently deleted media)');
    }

    private function bump(string $counter): void
    {
        $this->counts[$counter] = ($this->counts[$counter] ?? 0) + 1;
    }

    private function count(string $counter): int
    {
        return $this->counts[$counter] ?? 0;
    }

    private function note(string $counter, Media $media): void
    {
        $this->noteUlid($counter, (string) $media->ulid);
    }

    private function noteUlid(string $counter, string $ulid): void
    {
        $this->bump($counter);
        if (count($this->listed[$counter] ?? []) < self::MAX_LISTED) {
            $this->listed[$counter][] = $ulid;
        }
    }

    private function summary(string $title): void
    {
        $this->info($title.':');
        if ($this->counts === []) {
            $this->line('  nothing to do');
        }
        foreach ($this->counts as $counter => $count) {
            $this->line("  {$counter}: {$count}");
        }
        foreach ($this->listed as $counter => $ulids) {
            $this->line("  {$counter} (media ULIDs): ".implode(', ', array_unique($ulids)));
        }
    }
}
