<?php

namespace App\Console\Commands;

use App\Enums\MediaPurpose;
use App\Models\Character;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaDerivativeRebuildService;
use App\Services\Media\MediaService;
use App\Services\Media\VideoMomentService;
use Aws\S3\Exception\S3Exception;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Garbage-collects abandoned uploads: media rows left in `upload_status =
 * pending` past a grace window (the client created the record but never
 * completed the upload). Any object that did land in storage for such a row is
 * deleted too, then the row is removed.
 *
 * Also collects orphaned profile-picture media — ready avatars that no user or
 * character references any more (e.g. replaced or removed before synchronous
 * cleanup existed). Soft-deleted (not purged) owners still count as references,
 * so their avatars survive until the account is purged or restored.
 *
 * Also closes admin derivative rebuilds left unfinished, deleting the
 * object each uploaded.
 *
 * Truly orphaned objects with no row at all (e.g. a row deleted before its PUT
 * finished) are best handled by a short R2 lifecycle rule on the upload prefix;
 * see docs/media/storage-and-buckets.md.
 */
class PruneOrphanMedia extends Command
{
    protected $signature = 'media:prune-orphans {--hours=24 : Age in hours after which a still-pending upload is pruned} {--dry-run : Report what would be pruned without deleting}';

    protected $description = 'Prune media rows whose upload was never completed, and orphaned profile pictures (and any stray objects they left behind).';

    public function handle(FileStorageService $storage, MediaService $mediaService, VideoMomentService $moments, MediaDerivativeRebuildService $rebuilds): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $dryRun = (bool) $this->option('dry-run');
        $cutoff = now()->subHours($hours);
        $thumbnailDisk = (string) config('media.thumbnail_disk');

        // A shorter manual prune interval must still outlast the upload URL.
        $pendingCutoff = now()->subMinutes(max(60 * $hours, (int) config('media.upload_url_ttl', 30) + 1));
        $stale = Media::withTrashed()
            ->where('upload_status', 'pending')
            ->where('created_at', '<', $pendingCutoff)
            ->get();

        $failed = 0;
        $objectsDeleted = 0;
        $pendingPruned = $dryRun ? $stale->count() : 0;
        foreach ($stale as $media) {
            if ($dryRun) {
                $this->line("would prune pending media #{$media->id} ({$media->disk}/{$media->object_key})");

                if ($media->multipart_upload_id !== null) {
                    $this->line('  and abort incomplete multipart upload '.$media->multipart_upload_id);
                }

                if ($media->thumbnail_key !== null) {
                    $this->line("  and thumbnail ({$thumbnailDisk}/{$media->thumbnail_key})");
                }
                if ($media->display_key !== null) {
                    $this->line("  and display copy ({$thumbnailDisk}/{$media->display_key})");
                }

                continue;
            }

            try {
                $objectsDeleted += DB::transaction(function () use ($media, $storage, $thumbnailDisk, $pendingCutoff, &$pendingPruned): int {
                    // Re-check after locking: completion and a subsequent Save may
                    // have happened since the stale-upload listing was fetched.
                    $media = Media::withTrashed()->whereKey($media->id)->lockForUpdate()->first();
                    if (! $media instanceof Media || $media->upload_status !== 'pending' || $media->created_at >= $pendingCutoff) {
                        return 0;
                    }
                    if ($media->multipart_upload_id !== null) {
                        try {
                            $storage->abortMultipartUpload($media->disk, $media->object_key, $media->multipart_upload_id);
                        } catch (S3Exception $error) {
                            // A previous abort survives rollback of a failed object deletion.
                            if ($error->getAwsErrorCode() !== 'NoSuchUpload') {
                                throw $error;
                            }
                        }
                    }
                    $deleted = 0;
                    if ($storage->fileExists($media->disk, $media->object_key)) {
                        if (! $storage->deleteFile($media->disk, $media->object_key)) {
                            throw new \RuntimeException('Stale upload cleanup failed. Keeping the reservation for retry.');
                        }
                        $deleted++;
                    }
                    foreach (array_filter([$media->thumbnail_key, $media->display_key]) as $derivativeKey) {
                        if ($storage->fileExists($thumbnailDisk, $derivativeKey)) {
                            if (! $storage->deleteFile($thumbnailDisk, $derivativeKey)) {
                                throw new \RuntimeException('Stale upload cleanup failed. Keeping the reservation for retry.');
                            }
                            $deleted++;
                        }
                    }
                    if ($media->live_disk !== null && $media->live_object_key !== null && $storage->fileExists($media->live_disk, $media->live_object_key)) {
                        if (! $storage->deleteFile($media->live_disk, $media->live_object_key)) {
                            throw new \RuntimeException('Stale upload cleanup failed. Keeping the reservation for retry.');
                        }
                        $deleted++;
                    }
                    $media->forceDelete();
                    $pendingPruned++;

                    return $deleted;
                });
            } catch (\Throwable $exception) {
                $failed++;
                $this->error("Pending media #{$media->id} retained for retry (".get_class($exception).').');
            }
        }

        // Orphaned ready profile pictures: referenced by no (live or soft-deleted)
        // user or character. The pending pass above already covers incomplete ones.
        $orphanedAvatars = Media::query()
            ->where('purpose', MediaPurpose::ProfilePicture->value)
            ->where('upload_status', 'ready')
            ->where('created_at', '<', $cutoff)
            ->whereNotIn('id', User::withTrashed()->whereNotNull('profile_picture_media_id')->select('profile_picture_media_id'))
            ->whereNotIn('id', Character::withTrashed()->whereNotNull('profile_picture_media_id')->select('profile_picture_media_id'))
            ->get();

        foreach ($orphanedAvatars as $media) {
            if ($dryRun) {
                $this->line("would prune orphaned profile picture #{$media->id} ({$media->disk}/{$media->object_key})");

                continue;
            }

            $mediaService->delete($media);
        }

        // Moment captures whose browser upload never completed. The moment
        // itself stays; it just never gets a provisional image.
        if (! $dryRun) {
            $capturesPruned = $moments->pruneAbandonedProvisionals($cutoff);
            if ($capturesPruned > 0) {
                $this->info("Pruned {$capturesPruned} abandoned moment capture(s).");
            }
        }

        // Admin derivative rebuilds never completed: their uploaded object
        // is deleted and the rebuild closed (docs/media/thumbnail-rebuild.md).
        $rebuildsClosed = $rebuilds->pruneAbandoned($cutoff, $dryRun);
        if ($rebuildsClosed > 0) {
            $this->info(($dryRun ? 'Would close' : 'Closed')." {$rebuildsClosed} abandoned derivative rebuild(s).");
        }

        $verb = $dryRun ? 'Would prune' : 'Pruned';
        $this->info("{$verb} {$pendingPruned} abandoned upload(s) and {$orphanedAvatars->count()} orphaned profile picture(s); removed {$objectsDeleted} stray object(s).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
