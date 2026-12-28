<?php

namespace App\Services\Media;

use App\Enums\MediaDerivativeKind;
use App\Models\Media;
use App\Models\MediaObject;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MediaModerationService
{
    public function __construct(
        private readonly FileStorageService $storage,
        private readonly VideoWorkerWaker $waker,
    ) {}

    /** Null moderator is reserved for server-authorized automatic approval. */
    public function approve(Media $media, ?User $admin, ?string $notes = null, bool $restore = false): bool
    {
        if (($media->isGalleryHidden() && (! $restore || ! $admin?->isAdmin())) || ! $this->snapshot($media)) {
            return false;
        }
        $media->approve($admin, $notes);

        return true;
    }

    public function hide(Media $media, User $admin, ?string $notes): bool
    {
        if (! $admin->isAdmin() || $media->isRejected() || ! $this->snapshot($media)) {
            return false;
        }
        $media->hideFromGalleries($admin, $notes);

        return true;
    }

    private function snapshot(Media $media): bool
    {
        if (! $media->isReady()) {
            return false;
        }

        // A copy prepared before review is what the reviewer saw and what the
        // transcoder already processed; publish it rather than re-copying the
        // original, which the uploader's upload URL could still overwrite.
        if (! $this->hasReviewedCopies($media) && ! $this->copyReviewedObjects($media)) {
            return false;
        }
        // The Live clip is published from the copy the reviewer played.
        if ($media->hasLiveClip() && ! $this->hasReviewedLiveCopy($media) && ! $this->copyReviewedLiveClip($media)) {
            return false;
        }

        return true;
    }

    /**
     * Prepare one video by id under its row lock (it may have been approved,
     * rejected or deleted since it was queued). A failed attempt touches the
     * row so the scheduled retry takes the least recently attempted first.
     */
    public function prepareForReviewById(int $id): bool
    {
        try {
            return DB::transaction(function () use ($id): bool {
                $media = Media::query()->whereKey($id)->lockForUpdate()->first();
                if (! $media instanceof Media) {
                    return false;
                }
                if ($this->prepareForReview($media)) {
                    return true;
                }
                if ($media->isReady() && $media->isPendingReview()
                    && (($media->type->isVideo() && $media->reviewed_object_key === null) || ($media->hasLiveClip() && $media->live_reviewed_object_key === null))) {
                    $media->touch();
                }

                return false;
            });
        } catch (\Throwable $exception) {
            report($exception);
            Media::query()->whereKey($id)->touch();

            return false;
        }
    }

    /**
     * Copy a video awaiting review into reviewed storage without approving it.
     * Every video is reviewed (and transcoded) from this immutable copy, which
     * approval then publishes; the original is never processed. The video stays
     * visible only to its uploader and administrators.
     */
    public function prepareForReview(Media $media): bool
    {
        if (! $media->isReady() || ! $media->isPendingReview()) {
            return false;
        }

        // A Live Photo's still is copied on approval like any photo; only its
        // clip needs a review copy now, for the reviewer to play.
        if ($media->hasLiveClip()) {
            if ($this->hasReviewedLiveCopy($media)) {
                return true;
            }
            if (! $this->copyReviewedLiveClip($media)) {
                return false;
            }
            $media->save();

            return true;
        }

        if (! $media->type->isVideo()) {
            return false;
        }

        if ($this->hasReviewedCopies($media)) {
            return true;
        }

        if (! $this->copyReviewedObjects($media)) {
            return false;
        }

        $media->save();

        return true;
    }

    public function reject(Media $media, User $admin, ?string $notes = null): void
    {
        DB::transaction(function () use ($media, $admin, $notes): void {
            // A worker can have promoted this row since it was read. Hold the
            // original lock through the entire takedown, including retained
            // Library rows. A racing attach must see the retired identity.
            $media->setRawAttributes(Media::withTrashed()->lockForUpdate()->findOrFail($media->id)->getAttributes(), true);
            if (str_starts_with($media->object_key, MediaObject::VERIFIED_PREFIX)) {
                $object = MediaObject::lockForUpdate()->findOrFail($media->original_object_id);
                $object->forceFill(['dedup_identity' => null, 'taken_down_at' => now()])->save();
                $others = Media::withTrashed()->where('original_object_id', $object->id)
                    ->whereKeyNot($media->id)->orderBy('id')->lockForUpdate()->get();
                foreach ($others as $other) {
                    if (! $other->isRejected()) {
                        $this->rejectOne($other, $admin, null);
                    }
                }
            }

            $this->rejectOne($media, $admin, $notes);
        }, 3);
    }

    /**
     * Reject this upload alone. Other uploads of the same bytes, in other
     * Events or galleries, are not the caller's to decide on.
     */
    public function rejectUpload(Media $media, User $reviewer, ?string $notes = null): void
    {
        $this->rejectOne($media, $reviewer, $notes);
    }

    private function rejectOne(Media $media, User $admin, ?string $notes): void
    {
        // Clearing the reviewed slots releases their bytes at commit.
        // Browser captures of the video live outside its HLS output; delete
        // them now rather than leave copies of rejected content behind.
        app(VideoMomentService::class)->deleteProvisionalsForMedia($media);

        $media->reviewed_object_key = null;
        $media->reviewed_thumbnail_key = null;
        $media->reviewed_display_key = null;
        $media->hls_content_id = null;
        $media->hls_checked_at = null;
        // Its similarity record goes with its content id; the scheduled
        // resolver skips rejected rows, so neither is read back.
        $media->hls_similar_content_ids = null;
        $media->hls_similarity_checked_at = null;
        $media->live_reviewed_object_key = null;
        $media->live_hls_content_id = null;
        $media->live_hls_checked_at = null;
        $media->reject($admin, $notes);
    }

    private function hasReviewedLiveCopy(Media $media): bool
    {
        return $media->live_reviewed_object_key !== null
            && $this->storage->fileExists((string) $media->live_disk, $media->live_reviewed_object_key);
    }

    /**
     * Snapshot the Live clip into its reviewed key, inside the transcoder's
     * source prefix, so it gets a rendition. The caller saves.
     */
    private function copyReviewedLiveClip(Media $media): bool
    {
        $disk = (string) $media->live_disk;
        if (! $this->storage->fileExists($disk, (string) $media->live_object_key)) {
            return false;
        }
        $extension = pathinfo((string) $media->live_object_key, PATHINFO_EXTENSION) ?: 'mov';
        $key = $this->unusedKey($disk, MediaObjectKeys::reviewedLiveClip((int) $media->user_id, $media->ulid, $extension));
        if (! $this->storage->copyFile($disk, (string) $media->live_object_key, $disk, $key, $media->live_mime_type)) {
            return false;
        }
        $media->live_reviewed_object_key = $key;
        $media->live_hls_content_id = null;
        $media->live_hls_checked_at = null;
        $this->waker->transcoderWhenDone();

        return true;
    }

    private function hasReviewedCopies(Media $media): bool
    {
        return $media->reviewed_object_key !== null
            && ($media->thumbnail_key === null || $media->reviewed_thumbnail_key !== null)
            && ($media->display_key === null || $media->reviewed_display_key !== null)
            && $this->storage->fileExists($media->disk, $media->reviewed_object_key);
    }

    /**
     * Snapshot the original, its thumbnail and its display copy into reviewed
     * keys; the caller saves. Nothing changes unless every copy succeeds.
     */
    private function copyReviewedObjects(Media $media): bool
    {
        if (! $this->storage->fileExists($media->disk, $media->object_key)) {
            return false;
        }

        $reviewedObjectKey = $this->reviewedObjectKey($media);
        if (! $this->storage->copyFile($media->disk, $media->object_key, $media->disk, $reviewedObjectKey, $media->mime_type)) {
            return false;
        }

        $thumbnailDisk = (string) config('media.thumbnail_disk');
        // Each derivative's reviewed copy, made from its working key. A key
        // another column of the row still uses is never overwritten (a HEIC
        // preview moved to the display slot keeps its reviewed-thumbnail key).
        $derivatives = [
            'reviewed_thumbnail_key' => [$media->thumbnail_key, $this->freshKey($media, MediaObjectKeys::reviewedThumbnail($media->ulid), MediaDerivativeKind::Thumbnail)],
            'reviewed_display_key' => [$media->display_key, $this->freshKey($media, MediaObjectKeys::reviewedDisplay($media->ulid), MediaDerivativeKind::Display)],
        ];
        $made = [];
        foreach ($derivatives as $column => [$working, $reviewed]) {
            if ($working === null) {
                $made[$column] = null;

                continue;
            }
            if (! $this->storage->copyFile($thumbnailDisk, $working, $thumbnailDisk, $reviewed, 'image/jpeg')) {
                app(MediaObjectService::class)->discard($media->disk, $reviewedObjectKey);
                foreach (array_filter($made) as $copy) {
                    app(MediaObjectService::class)->discard($thumbnailDisk, $copy);
                }

                return false;
            }
            $made[$column] = $reviewed;
        }

        $media->reviewed_object_key = $reviewedObjectKey;
        $media->reviewed_thumbnail_key = $made['reviewed_thumbnail_key'];
        $media->reviewed_display_key = $made['reviewed_display_key'];
        $media->hls_content_id = null;
        $media->hls_checked_at = null;
        if ($media->type->isVideo()) {
            $this->waker->transcoderWhenDone();
        }

        return true;
    }

    /**
     * The reviewed key for a derivative, unless another key column of the
     * row holds it: then a new one, so no copy overwrites bytes in use.
     */
    private function freshKey(Media $media, string $key, MediaDerivativeKind $kind): string
    {
        $inUse = [$media->thumbnail_key, $media->display_key];
        $other = $kind === MediaDerivativeKind::Thumbnail ? $media->reviewed_display_key : $media->reviewed_thumbnail_key;
        $inUse[] = $other;

        return in_array($key, $inUse, true) || $key !== $this->unusedKey($kind->disk(), $key) ? $kind->reviewedKey($media, Str::lower((string) Str::ulid())) : $key;
    }

    private function reviewedObjectKey(Media $media): string
    {
        $extension = pathinfo($media->object_key, PATHINFO_EXTENSION) ?: 'bin';

        return $this->unusedKey($media->disk, MediaObjectKeys::reviewedOriginal($media->type, (int) $media->user_id, $media->ulid, $extension));
    }

    // Re-approval must never reuse a key an earlier deletion job targets.
    private function unusedKey(string $disk, string $key): string
    {
        if (MediaObject::where('locator', MediaObject::locator($disk, $key))->exists()) {
            return substr($key, 0, strrpos($key, '.')).'-'.Str::lower((string) Str::ulid()).'.'.pathinfo($key, PATHINFO_EXTENSION);
        }

        return $key;
    }
}
