<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Models\Media;
use App\Models\MediaObject;
use App\Services\FileStorageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Only the background sweep examines other uploaders' storage. All reads and
 * copies finish before taking a lock visible to an uploader. The first copy
 * gets a fresh random key just as it would if a second never arrived.
 */
final class VerifiedOriginals
{
    public function __construct(
        private readonly FileStorageService $storage,
        private readonly MediaObjectService $objects,
        private readonly PdqImageService $pdq,
        private readonly TranscodeExclusionService $exclusions,
    ) {}

    public function verify(Media $media): bool
    {
        $source = MediaObject::find($media->original_object_id);
        if (! $source || ! $this->eligible($media, $source)) {
            return false;
        }

        // Rotate failures behind new files and retry them on a later pass.
        $source->forceFill(['verification_attempted_at' => now()])->save();
        $sha = $this->digest($media, $media->object_key);
        // A PUT could replace a working original *after* review but before
        // expiry. Never link a different photo or video to a shared original.
        if ($sha !== $this->digest($media, $media->reviewed_object_key)) {
            throw new RuntimeException('Reviewed and working originals differ.');
        }

        $identity = hash('sha256', implode("\0", [$media->disk, $media->type->value, (string) $media->size_bytes, $sha]));
        $match = MediaObject::where('dedup_identity', $identity)->first();
        $target = $match ?? $this->stage($media);
        $attached = false;
        try {
            // Check even an existing target before replacing a good local
            // reference. A storage loss must not spread to another owner.
            if ($sha !== $this->digest($media, $target->key)) {
                throw new RuntimeException('Verified copy failed readback.');
            }

            $attached = DB::transaction(function () use ($media, $target, $match, $sha, $identity): bool {
                $current = Media::whereKey($media->id)->lockForUpdate()->first();
                if ($current === null || $current->original_object_id !== $media->original_object_id
                    || $current->reviewed_object_id !== $media->reviewed_object_id
                    || $current->size_bytes !== $media->size_bytes || $current->type !== $media->type
                    || $current->reviewed_object_key !== $media->reviewed_object_key) {
                    return false;
                }

                $locked = MediaObject::whereKey([$current->original_object_id, $target->id])
                    ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
                $copy = $locked->get($target->id);
                if (! $this->eligible($current, $locked->get($current->original_object_id))
                    || ! $copy || $copy->retired_at !== null || $copy->key !== $target->key
                    || $copy->disk !== $current->disk || $copy->size !== $current->size_bytes) {
                    return false;
                }

                if ($match === null) {
                    // Publish the verified key and its first reference together.
                    // A concurrent winner of the unique identity leaves our
                    // staged copy queued for deletion and our source intact.
                    $copy->forceFill(['sha256' => $sha, 'dedup_identity' => $identity, 'delete_after' => null])->save();
                }
                if (! $copy->shareable() || $copy->sha256 !== $sha || $copy->dedup_identity !== $identity) {
                    throw new RuntimeException('Verified target changed during verification.');
                }

                if ($current->type === MediaType::Photo) {
                    $this->pdq->deleteMapping($current);
                } elseif ($current->processing_excluded_at !== null) {
                    $this->exclusions->forget($current);
                    $current->processing_excluded_at = null;
                }

                // Keep edit timestamps, version groups, moderation and HLS
                // unchanged. saveQuietly still runs the locked FK transition.
                $current->object_key = $copy->key;
                if ($current->purpose === MediaPurpose::Chat && ! $current->type->isVideo()) {
                    // The immutable verified original replaces both full-size copies.
                    $current->reviewed_object_key = $copy->key;
                }
                if (! Media::withoutTimestamps(fn () => $current->saveQuietly())) {
                    throw new RuntimeException('Could not attach verified original.');
                }

                return true;
            }, 3);

            return $attached;
        } finally {
            if (! $attached && $match === null) {
                // Discard checks for live references under the same lock. The
                // staged row's outbox also survives a crash before this point.
                $this->objects->discard($target->disk, $target->key);
            }
        }
    }

    private function eligible(Media $media, ?MediaObject $object): bool
    {
        return ! $media->trashed() && $media->isReady() && ! $media->isRejected()
            && $media->reviewed_object_key !== null && $media->reviewed_object_id !== null
            && $media->multipart_upload_id === null
            && $media->size_bytes > 0 && $media->size_bytes <= $media->type->maxBytes()
            && $object !== null && $object->kind === 'original' && $object->disk === $media->disk
            && $object->sha256 === null && $object->key === $media->object_key && ! str_starts_with($object->key, MediaObject::VERIFIED_PREFIX)
            && $object->retired_at === null && $object->delete_after === null
            && ($object->put_until === null || Carbon::parse($object->put_until)->isPast());
    }

    public function digest(Media $media, string $key): string
    {
        $stream = $this->storage->readStream($media->disk, $key);
        if (! is_resource($stream)) {
            throw new RuntimeException('Cannot read original.');
        }
        try {
            $hash = hash_init('sha256');
            $size = hash_update_stream($hash, $stream, (int) $media->size_bytes + 1);
            if ($size !== (int) $media->size_bytes || ! feof($stream)) {
                throw new RuntimeException('Incorrect original size.');
            }

            return hash_final($hash);
        } finally {
            fclose($stream);
        }
    }

    private function stage(Media $media): MediaObject
    {
        $extension = strtolower(pathinfo($media->object_key, PATHINFO_EXTENSION));
        $key = MediaObject::VERIFIED_PREFIX.Str::uuid().'.'.(preg_match('/^[a-z0-9]{1,10}$/D', $extension) ? $extension : 'bin');
        $staged = DB::transaction(function () use ($media, $key): MediaObject {
            $object = $this->objects->register($media->disk, $key, 'original', $media->size_bytes);
            if (! $object->wasRecentlyCreated) {
                throw new RuntimeException('Verified key already reserved.');
            }
            $object->forceFill(['delete_after' => now()->addHour()])->save();

            return $object;
        });

        // Only this new, unreachable object is locked over the copy. A
        // janitor cannot retire it in the middle of a long storage request.
        DB::transaction(function () use ($media, $staged): void {
            $copy = MediaObject::lockForUpdate()->findOrFail($staged->id);
            if (! $this->storage->copyOriginalOnce($media->object_key, $copy, $media->mime_type)) {
                throw new RuntimeException('Original copy failed.');
            }
        });

        return $staged;
    }
}
