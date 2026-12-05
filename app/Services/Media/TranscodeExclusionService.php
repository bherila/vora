<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Services\FileStorageService;

/**
 * Marks a video's original upload for the transcoder to skip: a rejected
 * video's, or (once, before the transcoder is narrowed to review copies) the
 * original of every video reviewed from a copy; see ExcludeReviewedOriginals.
 * The marker is an object in the upload (source) bucket at
 * `<transcode_exclude_prefix>/<object key>.json`; the transcoder lists those
 * markers once per pass, stops processing the marked source, and its
 * reference-counted cleanup treats it as deleted, reclaiming output no other
 * live source uses. The original itself is kept (retention rules decide when
 * it goes). Only the original is marked: rejection deletes the review copy,
 * and a later approval publishes a fresh copy under the same review key,
 * which must stay processable.
 */
class TranscodeExclusionService
{
    public function __construct(private readonly FileStorageService $storage) {}

    public function enabled(): bool
    {
        return $this->prefix() !== '';
    }

    public function markerKey(Media $media): ?string
    {
        if (! $this->enabled()) {
            return null;
        }

        return $this->prefix().'/'.ltrim($media->object_key, '/').'.json';
    }

    /**
     * Write the marker; true once it is stored. Idempotent. The reason is only
     * recorded in the marker for operators; the transcoder ignores its body.
     */
    public function exclude(Media $media, string $reason = 'rejected'): bool
    {
        $key = $this->markerKey($media);
        if ($key === null) {
            return false;
        }

        return $this->storage->putString($media->disk, $key, (string) json_encode([
            'reason' => $reason,
            'excludedAt' => now()->toIso8601String(),
        ]), 'application/json');
    }

    /** Remove the marker (when the original itself is purged). */
    public function forget(Media $media): void
    {
        $key = $this->markerKey($media);
        if ($key !== null) {
            $this->storage->deleteFile($media->disk, $key);
        }
    }

    private function prefix(): string
    {
        return trim((string) config('media.transcode_exclude_prefix', ''), '/');
    }
}
