<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Support\Facades\DB;

class MediaModerationService
{
    public function __construct(private readonly FileStorageService $storage) {}

    /** Null moderator is reserved for server-authorized automatic approval. */
    public function approve(Media $media, ?User $admin, ?string $notes = null): bool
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

        $media->approve($admin, $notes);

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
        $this->deleteReviewedCopies($media);
        // Browser captures of the video live outside its HLS output; delete
        // them now rather than leave copies of rejected content behind.
        app(VideoMomentService::class)->deleteProvisionalsForMedia($media);

        $media->reviewed_object_key = null;
        $media->reviewed_thumbnail_key = null;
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

    public function deleteReviewedCopies(Media $media): void
    {
        if ($media->reviewed_object_key !== null) {
            $this->storage->deleteFile($media->disk, $media->reviewed_object_key);
        }

        if ($media->reviewed_thumbnail_key !== null) {
            $this->storage->deleteFile((string) config('media.thumbnail_disk'), $media->reviewed_thumbnail_key);
        }

        if ($media->live_reviewed_object_key !== null && $media->live_disk !== null) {
            $this->storage->deleteFile($media->live_disk, $media->live_reviewed_object_key);
        }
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
        $key = MediaObjectKeys::reviewedLiveClip((int) $media->user_id, $media->ulid, $extension);
        if (! $this->storage->copyFile($disk, (string) $media->live_object_key, $disk, $key, $media->live_mime_type)) {
            return false;
        }
        if ($media->live_reviewed_object_key !== null && $media->live_reviewed_object_key !== $key) {
            $this->storage->deleteFile($disk, $media->live_reviewed_object_key);
        }
        $media->live_reviewed_object_key = $key;
        $media->live_hls_content_id = null;
        $media->live_hls_checked_at = null;

        return true;
    }

    private function hasReviewedCopies(Media $media): bool
    {
        return $media->reviewed_object_key !== null
            && ($media->thumbnail_key === null || $media->reviewed_thumbnail_key !== null)
            && $this->storage->fileExists($media->disk, $media->reviewed_object_key);
    }

    /** Snapshot the original (and thumbnail) into reviewed keys; the caller saves. */
    private function copyReviewedObjects(Media $media): bool
    {
        if (! $this->storage->fileExists($media->disk, $media->object_key)) {
            return false;
        }

        $reviewedObjectKey = $this->reviewedObjectKey($media);
        $oldReviewedObjectKey = $media->reviewed_object_key;
        $oldReviewedThumbnailKey = $media->reviewed_thumbnail_key;
        if (! $this->storage->copyFile($media->disk, $media->object_key, $media->disk, $reviewedObjectKey, $media->mime_type)) {
            return false;
        }

        $thumbnailDisk = (string) config('media.thumbnail_disk');
        $reviewedThumbnailKey = null;
        if ($media->thumbnail_key !== null) {
            $reviewedThumbnailKey = $this->reviewedThumbnailKey($media);
            if (! $this->storage->copyFile($thumbnailDisk, $media->thumbnail_key, $thumbnailDisk, $reviewedThumbnailKey, 'image/jpeg')) {
                $this->storage->deleteFile($media->disk, $reviewedObjectKey);

                return false;
            }
        }

        if ($oldReviewedObjectKey !== null && $oldReviewedObjectKey !== $reviewedObjectKey) {
            $this->storage->deleteFile($media->disk, $oldReviewedObjectKey);
        }
        if ($oldReviewedThumbnailKey !== null && $oldReviewedThumbnailKey !== $reviewedThumbnailKey) {
            $this->storage->deleteFile($thumbnailDisk, $oldReviewedThumbnailKey);
        }

        $media->reviewed_object_key = $reviewedObjectKey;
        $media->reviewed_thumbnail_key = $reviewedThumbnailKey;
        $media->hls_content_id = null;
        $media->hls_checked_at = null;

        return true;
    }

    private function reviewedObjectKey(Media $media): string
    {
        $extension = pathinfo($media->object_key, PATHINFO_EXTENSION) ?: 'bin';

        return MediaObjectKeys::reviewedOriginal($media->type, (int) $media->user_id, $media->ulid, $extension);
    }

    private function reviewedThumbnailKey(Media $media): string
    {
        return MediaObjectKeys::reviewedThumbnail($media->ulid);
    }
}
