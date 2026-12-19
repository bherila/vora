<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Models\MediaObject;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class PhotoConsolidation
{
    public function __construct(private VerifiedOriginals $verifier, private MediaObjectService $objects, private PdqImageService $pdq) {}

    /** The optional browser guard must reauthorize the exact row under lock. */
    public function check(Media $photo, bool $apply = false, ?\Closure $guard = null): bool
    {
        if (config('media.deduplicate_originals')) {
            return false;
        }
        // No database lock during remote reads. Never trust client hashes.
        if ($this->verifier->digest($photo, $photo->object_key) !== $this->verifier->digest($photo, $photo->reviewed_object_key)) {
            if ($guard !== null) {
                return false;
            }
            throw new \RuntimeException('Original differs from review.');
        }

        return DB::transaction(function () use ($photo, $apply, $guard): bool {
            $current = $this->candidates()->whereKey($photo->id)->lockForUpdate()->first();
            if (! $current || $current->original_object_id !== $photo->original_object_id
                || $current->reviewed_object_id !== $photo->reviewed_object_id
                || $current->object_key !== $photo->object_key || $current->reviewed_object_key !== $photo->reviewed_object_key
                || $current->disk !== $photo->disk || $current->size_bytes !== $photo->size_bytes) {
                return false;
            }
            $source = MediaObject::lockForUpdate()->findOrFail($current->original_object_id);
            $target = MediaObject::lockForUpdate()->findOrFail($current->reviewed_object_id);
            if ($source->disk !== $current->disk || $target->disk !== $current->disk
                || $source->key !== $current->object_key || $target->key !== $current->reviewed_object_key
                || ! $this->objects->canRelease($source, $current)) {
                return false;
            }
            if ($guard !== null) {
                $guard($current);
            }
            if ($apply) {
                $this->pdq->deleteMapping($current);
                $current->object_key = $current->reviewed_object_key;
                if (! Media::withoutTimestamps(fn () => $current->saveQuietly())) {
                    throw new \RuntimeException('Could not attach reviewed copy.');
                }
            }

            return true;
        }, 3);
    }

    /** @return Builder<Media> */
    public function candidates(): Builder
    {
        return Media::query()->select('media.*')
            ->join('media_objects as src', 'media.original_object_id', '=', 'src.id')
            ->join('media_objects as dest', 'media.reviewed_object_id', '=', 'dest.id')
            ->whereColumn('src.id', '!=', 'dest.id')
            ->where('media.type', MediaType::Photo->value)->whereNull('media.live_object_key')
            ->where('media.moderation_status', ModerationStatus::Approved->value)
            ->where('media.upload_status', 'ready')->whereNull('media.multipart_upload_id')
            ->whereBetween('media.size_bytes', [1, MediaType::Photo->maxBytes()])
            ->whereIn('src.kind', ['original', 'reviewed'])->where('dest.kind', 'reviewed')
            ->whereNull('src.sha256')->whereNull('dest.sha256')
            ->whereNull('src.retired_at')->whereNull('dest.retired_at')
            ->whereNull('src.delete_after')->whereNull('dest.delete_after')->whereNull('dest.put_until')
            ->where(fn ($q) => $q->whereNull('src.put_until')->orWhere('src.put_until', '<', now()))
            ->where(fn ($q) => $q->whereNull('src.verification_attempted_at')->orWhere('src.verification_attempted_at', '<', now()->subHours(24)));
    }
}
