<?php

namespace App\Services\Media;

use App\Jobs\DeleteMediaObject;
use App\Models\Media;
use App\Models\MediaObject;
use App\Services\FileStorageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * All ownership changes and physical deletes serialize on the same disk/key
 * row. The media foreign keys cover soft deletes and retained Library Saves.
 * A public link is a grant on its parent, never a copy: the parent pins its
 * bytes until a hard purge atomically revokes the link by FK cascade.
 */
final class MediaObjectService
{
    public function register(string $disk, string $key, string $kind, ?int $size = null): MediaObject
    {
        $locator = MediaObject::locator($disk, $key);
        $inserted = DB::table('media_objects')->insertOrIgnore(compact('locator', 'disk', 'key', 'kind', 'size'));
        $object = MediaObject::where('locator', $locator)->lockForUpdate()->firstOrFail();
        $object->wasRecentlyCreated = $inserted === 1;
        if ($object->disk !== $disk || $object->key !== $key) {
            throw new \LogicException('Inconsistent media object locator.');
        }

        return $object;
    }

    public function backfill(object $row): void
    {
        $ids = [];
        foreach (MediaObject::slots($row) as $fk => [$disk, $key, $kind, $size]) {
            $object = $this->register($disk, $key, $kind, $size);
            $ids[$fk] = $object->id;
            if (! str_contains($fk, 'reviewed')) {
                $this->extendPut($object, Carbon::parse($row->created_at)->addMinutes((int) config('media.upload_url_ttl') + 1));
            }
        }
        if ($ids !== []) {
            DB::table('media')->where('id', $row->id)->update($ids);
        }
    }

    private function extendPut(MediaObject $object, Carbon $until): void
    {
        if ($until->isFuture() && ($object->put_until === null || $until->gt($object->put_until))) {
            $object->forceFill(['put_until' => $until])->save();
        }
    }

    public const CAPTURE_TTL = 15;

    public function capture(string $key, Carbon $signedAt): MediaObject
    {
        $object = $this->register(config('media.thumbnail_disk'), $key, 'thumbnail');
        $this->extendPut($object, $signedAt->copy()->addMinutes(self::CAPTURE_TTL + 1));

        return $object;
    }

    /** Called inside the reservation transaction, after signing the last PUT. */
    public function signed(Media $media, int $minutes, bool $originalOnly = false): void
    {
        foreach (MediaObject::SLOTS as [$fk]) {
            if (! $media->$fk || str_contains($fk, 'reviewed') || ($originalOnly && $fk !== 'original_object_id')) {
                continue;
            }
            $object = MediaObject::lockForUpdate()->findOrFail($media->$fk);
            MediaObject::assertWritable($object->key);
            if ($object->kind === 'reviewed' || $object->retired_at !== null || $object->delete_after !== null || ($originalOnly && $this->mediaReference($object->id, $media->id))) {
                throw new \LogicException('Cannot issue a PUT for a shared or retired key.');
            }
            $this->extendPut($object, now()->addMinutes($minutes + 1));
        }
    }

    /**
     * Save the key and FK together, including quiet saves. Merge only dirty
     * attributes onto a locking read, never the stale snapshot of another
     * derivative an uploader or moderator might have replaced meanwhile.
     */
    public function save(Media $media, \Closure $write): bool
    {
        $dirty = $media->getDirty();
        if ($media->exists && ! array_intersect(array_keys($dirty), [
            ...array_keys(MediaObject::SLOTS), ...array_column(MediaObject::SLOTS, 0),
            'disk', 'live_disk', 'size_bytes', 'live_size_bytes',
        ])) {
            return $write();
        }

        return DB::transaction(function () use ($media, $dirty, $write): bool {
            $before = $media->exists ? DB::table('media')->where('id', $media->id)->lockForUpdate()->firstOrFail() : null;
            $slots = MediaObject::slots((object) array_replace((array) $before, $dirty));
            $released = [];
            foreach (MediaObject::SLOTS as [$fk]) {
                $old = $before->$fk ?? null;
                $id = null;
                if (isset($slots[$fk])) {
                    [$disk, $key, $kind, $size] = $slots[$fk];
                    $object = $this->register($disk, $key, $kind, $size);
                    if ($old !== $object->id) {
                        $this->assertAttachable($object, $media->id);
                    }
                    if ($size !== null && $object->size === null) {
                        $object->forceFill(['size' => $size])->save();
                    }
                    $id = $object->id;
                }
                if ($old && $old !== $id) {
                    $released[] = $old;
                }
                if ($old !== $id || array_key_exists($fk, $dirty)) {
                    $media->setAttribute($fk, $id);
                }
            }
            $this->lockObjects($released);
            $saved = $write();
            if ($saved) {
                $this->release($released);
            }

            return $saved;
        });
    }

    public function assertAttachable(MediaObject $object, ?int $owner): void
    {
        if ($object->retired_at !== null || $object->delete_after !== null) {
            throw new \LogicException('Cannot attach a retired media object.');
        }
        if (! $object->shareable() && (str_starts_with($object->key, MediaObject::VERIFIED_PREFIX)
            || (! $object->wasRecentlyCreated && $this->mediaReference($object->id, $owner)))) {
            throw new \LogicException('Only verified immutable bytes can be shared.');
        }
    }

    public function purge(Media $media, \Closure $delete): ?bool
    {
        return DB::transaction(function () use ($media, $delete): ?bool {
            $row = DB::table('media')->where('id', $media->id)->lockForUpdate()->first();
            if ($row === null) {
                return false;
            }
            $ids = $this->ids($row);
            $this->lockObjects($ids);
            $deleted = $delete();
            if ($deleted) {
                $this->release($ids);
            }

            return $deleted;
        });
    }

    /** @return list<int> */
    public function ids(object $row): array
    {
        $ids = [];
        foreach (MediaObject::SLOTS as [$fk]) {
            if (isset($row->$fk)) {
                $ids[] = $row->$fk;
            }
        }

        return array_values(array_unique($ids));
    }

    /** @param list<int> $ids */
    private function lockObjects(array $ids): void
    {
        if ($ids !== []) {
            MediaObject::whereIn('id', $ids)->orderBy('id')->lockForUpdate()->get();
        }
    }

    /** Hold the source, both expected derivatives and the new files until close. */
    public function pinRebuild(object $rebuild, bool $signed = false): void
    {
        $kind = $rebuild->kind instanceof \BackedEnum ? $rebuild->kind->value : $rebuild->kind;
        $sourceDisk = DB::table('media')->where('id', $rebuild->media_id)->value('disk');
        foreach (['source_key', 'expected_working_key', 'expected_reviewed_key', 'object_key', 'reviewed_key'] as $column) {
            $key = $rebuild->$column ?? null;
            $disk = $column === 'source_key' ? $sourceDisk : $rebuild->disk;
            if (! $key || ! $disk) {
                continue;
            }
            $object = $this->register($disk, $key, $column === 'source_key' ? 'original' : $kind);
            if ($object->retired_at !== null) {
                throw new \LogicException('Cannot rebuild a retired object.');
            }
            if ($column === 'object_key' && $signed) {
                // Re-signing the same size leaves updated_at unchanged.
                $this->extendPut($object, now()->addMinutes((int) config('media.upload_url_ttl', 30) + 1));
            }
            DB::table('media_rebuild_objects')->insertOrIgnore(['rebuild_id' => $rebuild->id, 'object_id' => $object->id]);
        }
    }

    public function releaseRebuild(int $id): void
    {
        $pins = DB::table('media_rebuild_objects')->where('rebuild_id', $id);
        $ids = $pins->lockForUpdate()->pluck('object_id')->all();
        $this->lockObjects($ids);
        $pins->delete();
        $this->release($ids);
    }

    private function mediaReference(int $id, ?int $except = null): bool
    {
        return DB::table('media')->when($except !== null, fn ($q) => $q->where('id', '!=', $except))
            ->where(function ($q) use ($id): void {
                foreach (MediaObject::SLOTS as [$fk]) {
                    $q->orWhere($fk, $id);
                }
            })->lockForUpdate()->first(['id']) !== null;
    }

    private function pinned(MediaObject $object, ?int $except = null): bool
    {
        return $this->mediaReference($object->id, $except)
            || DB::table('video_moments')->where('provisional_object_id', $object->id)->lockForUpdate()->first() !== null
            || DB::table('media_rebuild_objects')->where('object_id', $object->id)->lockForUpdate()->first() !== null;
    }

    /** Caller holds the object lock. Legacy rekey holds survive rebuilds. */
    public function canRelease(MediaObject $object, ?Media $detachingOriginal = null): bool
    {
        if ($detachingOriginal) {
            foreach (MediaObject::SLOTS as [$fk]) {
                if ($fk !== 'original_object_id' && $object->id === $detachingOriginal->$fk) {
                    return false;
                }
            }
        }

        return ! $this->pinned($object, $detachingOriginal?->id) && ! DB::table('media_key_moves')
            ->whereNull('old_deleted_at')->where('disk', $object->disk)
            ->where('old_key', $object->key)->lockForUpdate()->first(['id']);
    }

    /** @param list<int> $ids */
    private function release(array $ids): void
    {
        foreach (array_unique($ids) as $id) {
            $object = MediaObject::lockForUpdate()->findOrFail($id);
            if ($this->canRelease($object)) {
                $this->schedule($object);
            }
        }
    }

    /**
     * Detach an abandoned reservation and leave the soft-deleted quota row
     * until the post-commit jobs succeed. A subsequent prune can finish a
     * partially failed pass without charging less than is actually stored.
     *
     * @return list<DeleteMediaObject>
     */
    public function abandon(Media $media): array
    {
        if (! $media->trashed()) {
            $media->delete();
        }
        $objects = [];
        foreach (MediaObject::slots($media) as [$disk, $key, $kind]) {
            $objects[] = $this->register($disk, $key, $kind);
        }
        DB::table('media')->where('id', $media->id)->update(array_fill_keys(array_column(MediaObject::SLOTS, 0), null));
        $jobs = [];
        foreach ($objects as $object) {
            if ($object->retired_at === null && ! $this->pinned($object)) {
                $jobs[] = $this->schedule($object, true);
            }
        }

        return $jobs;
    }

    /**
     * A worker mapping or exclusion is keyed by its source. It must survive
     * as long as that source, even across a delayed or failed source delete.
     */
    public function retireWithSource(?int $id, string $disk, string $key): void
    {
        if ($id === null) {
            return;
        }
        $object = MediaObject::lockForUpdate()->findOrFail($id);
        $sidecars = $object->sidecars ?? [];
        $sidecars[MediaObject::locator($disk, $key)] = [$disk, $key];
        $object->forceFill(['sidecars' => $sidecars])->save();
    }

    /** Also used for failed copies and auxiliary objects without a media FK. */
    public function discard(string $disk, string $key): bool
    {
        $job = DB::transaction(function () use ($disk, $key): ?DeleteMediaObject {
            $object = $this->register($disk, $key, 'auxiliary');
            if ($this->pinned($object)) {
                return null;
            }

            return $this->schedule($object);
        });

        return $job !== null && $job->succeeded;
    }

    private function schedule(MediaObject $object, bool $probe = false): DeleteMediaObject
    {
        $when = $object->put_until ? max(now(), Carbon::parse($object->put_until)) : now();
        $object->forceFill(['dedup_identity' => null, 'delete_after' => $when])->save();
        $job = new DeleteMediaObject($object->id, $probe);
        DB::afterCommit(fn () => $job->handle($this));

        return $job;
    }

    /**
     * A fresh transaction after the detach committed. Keep the lock through
     * the final storage call. A crash before acknowledgement repeats an
     * idempotent DELETE. Retired keys cannot be reattached by a stale writer.
     */
    public function runDelete(int $id, bool $probe = false): bool
    {
        return DB::transaction(function () use ($id, $probe): bool {
            $object = MediaObject::lockForUpdate()->find($id);
            if ($object === null || $object->delete_after === null) {
                return true;
            }
            if (now()->lt($object->delete_after) || ($object->put_until && now()->lt($object->put_until))) {
                return false;
            }
            if ($this->pinned($object)) {
                $object->forceFill(['delete_after' => null])->save();

                return false;
            }
            try {
                $storage = app(FileStorageService::class);
                if ((! $probe || $storage->fileExists($object->disk, $object->key))
                    && ! $storage->deleteFile($object->disk, $object->key)) {
                    throw new \RuntimeException('Storage refused delete.');
                }
                foreach ($object->sidecars ?? [] as [$disk, $key]) {
                    if (! $storage->deleteFile($disk, $key)) {
                        throw new \RuntimeException('Storage refused sidecar delete.');
                    }
                }
            } catch (\Throwable $error) {
                $object->forceFill(['attempts' => $object->attempts + 1, 'delete_after' => now()->addMinutes(min(60, 2 ** min(6, $object->attempts)))])->save();
                Log::warning('Media object deletion pending retry.', ['object_id' => $id, 'error' => $error::class]);

                return false;
            }
            if ($object->kind === 'auxiliary') {
                $object->delete();
            } else {
                $object->forceFill(['delete_after' => null, 'retired_at' => now(), 'sidecars' => null])->save();
            }

            return true;
        });
    }
}
