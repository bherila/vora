<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Models\Media;
use App\Services\FileStorageService;

/**
 * Bridges the app to the out-of-band image-hashing worker's results, mirroring
 * {@see HlsService} for video. For every photo object the worker writes a
 * mapping at `image-mappings/<object-key>.json` containing a PDQ perceptual
 * hash (256-bit, 64 hex chars) plus its quality score. The app reads that
 * mapping, caches the hash on the row, and flags per-owner near-duplicates.
 *
 * The worker computes hashes only — all duplicate decisioning stays in the app.
 * Approved media resolve from the immutable reviewed copy, not the
 * client-overwritable upload key.
 */
class PdqImageService
{
    /** Re-check interval for a not-yet-hashed photo's mapping. */
    private const RECHECK_AFTER_MINUTES = 2;

    /**
     * Re-check interval for a hashed photo whose border is not measured yet:
     * the worker measures earlier images as its sweep reaches them.
     */
    public const BORDER_RECHECK_AFTER_MINUTES = 60;

    public function __construct(
        private readonly FileStorageService $storage,
        private readonly MediaDuplicateService $duplicates,
    ) {}

    private function disk(): string
    {
        return (string) config('media.pdq_disk', 'hls');
    }

    /**
     * Whether the PDQ results disk has a bucket configured. The disk defaults to
     * `hls`, whose bucket is optional — in a deployment that has photos but has
     * not enabled HLS/PDQ, touching it would fail. When unconfigured there can be
     * no mappings anyway, so every PDQ operation is a safe no-op.
     */
    public function diskConfigured(): bool
    {
        return (string) config('filesystems.disks.'.$this->disk().'.bucket', '') !== '';
    }

    /**
     * MEDIA_PHOTO_BORDERS: "off", "detect" or "on"; anything else is "off".
     */
    public static function photoBorderMode(): string
    {
        $mode = strtolower(trim((string) config('media.photo_borders', 'off')));

        return in_array($mode, ['detect', 'on'], true) ? $mode : 'off';
    }

    /**
     * Resolve whether a PDQ hash exists for this photo, caching it on the row.
     * Cheap and idempotent: returns immediately once known, otherwise looks up
     * the mapping at most once per RECHECK_AFTER_MINUTES. Flags a per-owner
     * near-duplicate the first time a hash is resolved.
     */
    public function ensureResolved(Media $photo): bool
    {
        if ($photo->type !== MediaType::Photo) {
            return false;
        }

        if ($photo->pdq_hash !== null) {
            return true;
        }

        if (! $this->isRecheckDue($photo) || ! $this->diskConfigured()) {
            return false;
        }

        $mapping = $this->readMapping($photo->playbackObjectKey());
        $hash = $mapping === null ? null : $this->parsePdqHash($mapping);

        $photo->pdq_checked_at = now();
        if ($hash !== null) {
            $photo->pdq_hash = $hash;
            // The same mapping carries the border when the worker measured it.
            $border = self::photoBorderMode() === 'off' ? null : $this->parseBorder($mapping);
            if ($border !== null) {
                $this->applyBorder($photo, $border, $mapping);
                $photo->photo_border_checked_at = now();
            }
        }
        $photo->saveQuietly();

        if ($hash !== null) {
            $this->duplicates->flagPdqDuplicate($photo);
        }

        return $hash !== null;
    }

    /**
     * Resolve a hashed photo's border (MEDIA_PHOTO_BORDERS), caching it on the
     * row. Reads the mapping at most once per BORDER_RECHECK_AFTER_MINUTES
     * until the worker has measured the image. Returns whether it is known.
     */
    public function ensureBorderResolved(Media $photo): bool
    {
        if ($photo->type !== MediaType::Photo || self::photoBorderMode() === 'off') {
            return false;
        }
        // A border with a crop is read again until the worker has hashed the
        // picture inside it, which it does on its next sweep for an image it
        // measured before it hashed borders.
        if ($photo->photo_border !== null && ! $photo->border_pdq_pending) {
            return true;
        }
        if (($photo->photo_border_checked_at !== null
                && $photo->photo_border_checked_at->gte(now()->subMinutes(self::BORDER_RECHECK_AFTER_MINUTES)))
            || ! $this->diskConfigured()) {
            return false;
        }

        $mapping = $this->readMapping($photo->playbackObjectKey());
        $border = $mapping === null ? null : $this->parseBorder($mapping);

        $photo->photo_border_checked_at = now();
        $hadPictureHash = $photo->border_pdq_hash !== null;
        if ($border !== null && $mapping !== null) {
            $this->applyBorder($photo, $border, $mapping);
        }
        $photo->saveQuietly();

        // A picture hash that arrives after the photo's own hash can find a
        // duplicate the photo's own hash missed.
        if (! $hadPictureHash && $photo->border_pdq_hash !== null && $photo->pdq_hash !== null) {
            $this->duplicates->flagPdqDuplicate($photo);
        }

        return $photo->photo_border !== null && ! $photo->border_pdq_pending;
    }

    /**
     * Store a parsed border, the share of the image its crop keeps, and the
     * worker's PDQ hash of the picture inside it. A crop without that hash (and without the worker's pdqError) is
     * marked pending, so the sweep reads the mapping again.
     *
     * @param  array{crop: array<string, float>|null}  $border
     * @param  array<string, mixed>  $mapping
     */
    private function applyBorder(Media $photo, array $border, array $mapping): void
    {
        $photo->photo_border = $border;
        $photo->border_pdq_hash = null;
        $photo->border_pdq_pending = false;
        $photo->photo_border_kept = null;
        if ($border['crop'] === null) {
            return;
        }
        // The share of the image the crop keeps, for listing the boldest
        // crops first in admin review.
        $photo->photo_border_kept = round($border['crop']['width'] * $border['crop']['height'], 6);
        $measured = is_array($mapping['border'] ?? null) ? $mapping['border'] : [];
        $photo->border_pdq_hash = $this->normalizePdqHash($measured['pdqHash'] ?? null);
        $photo->border_pdq_pending = $photo->border_pdq_hash === null
            && ! (is_string($measured['pdqError'] ?? null) && $measured['pdqError'] !== '');
    }

    /**
     * The picture inside a photo's border as fractions of the upright image,
     * or null when there is none (or it is not measured yet, or borders are
     * off).
     *
     * aspect_ratio is the cropped picture's width / height.
     *
     * @return array{x: float, y: float, width: float, height: float, aspect_ratio: float}|null
     */
    public static function borderCrop(Media $photo): ?array
    {
        if ($photo->type !== MediaType::Photo || self::photoBorderMode() === 'off') {
            return null;
        }
        $border = is_array($photo->photo_border) ? $photo->photo_border : [];
        $crop = $border['crop'] ?? null;
        if (! is_array($crop) || ! is_numeric($border['aspect_ratio'] ?? null)
            || ! self::previewFits((float) ($crop['width'] ?? 0), (float) ($crop['height'] ?? 0), (float) $border['aspect_ratio'])) {
            return null;
        }

        return [
            'x' => (float) $crop['x'], 'y' => (float) $crop['y'],
            'width' => (float) $crop['width'], 'height' => (float) $crop['height'],
            'aspect_ratio' => (float) $border['aspect_ratio'],
        ];
    }

    /**
     * The crop photos are shown with: borderCrop() when MEDIA_PHOTO_BORDERS
     * is "on" and no admin chose to show this photo whole, otherwise null
     * (the whole image is shown).
     *
     * @return array{x: float, y: float, width: float, height: float, aspect_ratio: float}|null
     */
    public static function displayCrop(Media $photo): ?array
    {
        if (self::photoBorderMode() !== 'on' || $photo->photo_border_ignored_at !== null) {
            return null;
        }

        return self::borderCrop($photo);
    }

    /**
     * Permanent-delete cleanup: the worker's mapping is row-private and can
     * always go. There is no content-addressed output tree to GC (the worker
     * only stores a hash), so unlike HLS there is nothing shared to reference.
     */
    public function deleteMapping(Media $photo): void
    {
        if ($photo->type !== MediaType::Photo || ! $this->diskConfigured()) {
            return;
        }

        $disk = $this->disk();
        $keys = array_values(array_unique(array_filter([
            $photo->object_key,
            $photo->reviewed_object_key,
        ])));

        foreach ($keys as $sourceKey) {
            app(MediaObjectService::class)->discard($disk, 'image-mappings/'.$sourceKey.'.json');
        }
    }

    private function isRecheckDue(Media $photo): bool
    {
        return $photo->pdq_checked_at === null
            || $photo->pdq_checked_at->lt(now()->subMinutes(self::RECHECK_AFTER_MINUTES));
    }

    /**
     * Read and decode the worker's mapping, or null when absent or malformed.
     *
     * @return array<string, mixed>|null
     */
    private function readMapping(string $sourceKey): ?array
    {
        $raw = $this->storage->get($this->disk(), 'image-mappings/'.$sourceKey.'.json');
        if ($raw === null) {
            return null;
        }
        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * The worker's `border`, stored as `{crop: {x, y, width, height},
     * aspect_ratio}`: the crop in fractions of the upright image and the
     * cropped picture's width / height. `{crop: null}` when the worker found no
     * border, `{crop: null, failed: true}` when it could not measure the
     * image. Null when the mapping has no usable measurement yet.
     *
     * @param  array<string, mixed>  $mapping
     * @return array{crop: array{x: float, y: float, width: float, height: float}|null, aspect_ratio?: float, failed?: true}|null
     */
    private function parseBorder(array $mapping): ?array
    {
        $border = $mapping['border'] ?? null;
        if (! is_array($border) || ! is_int($border['detectorVersion'] ?? null) || $border['detectorVersion'] < 1) {
            return null;
        }
        $crop = $border['crop'] ?? null;
        if ($crop === null) {
            // The worker records an image it could not decode as an error,
            // kept so the border report can count it.
            return is_string($border['error'] ?? null) && $border['error'] !== ''
                ? ['crop' => null, 'failed' => true]
                : ['crop' => null];
        }
        $width = $border['width'] ?? null;
        $height = $border['height'] ?? null;
        if (! is_array($crop) || ! is_int($width) || ! is_int($height) || $width <= 0 || $height <= 0) {
            return null;
        }
        foreach (['x', 'y', 'width', 'height'] as $field) {
            if (! is_int($crop[$field] ?? null)) {
                return null;
            }
        }
        if ($crop['x'] < 0 || $crop['y'] < 0 || $crop['width'] <= 0 || $crop['height'] <= 0
            || $width < $crop['x'] + $crop['width'] || $height < $crop['y'] + $crop['height']) {
            return null;
        }
        if (! self::previewFits($crop['width'] / $width, $crop['height'] / $height, $crop['width'] / $crop['height'])) {
            return null;
        }
        if ($crop['width'] === $width && $crop['height'] === $height) {
            return ['crop' => null];
        }

        return [
            'crop' => [
                'x' => round($crop['x'] / $width, 6),
                'y' => round($crop['y'] / $height, 6),
                'width' => round($crop['width'] / $width, 6),
                'height' => round($crop['height'] / $height, 6),
            ],
            // The cropped picture's width / height, for laying it out.
            'aspect_ratio' => round($crop['width'] / $crop['height'], 6),
        ];
    }

    // Bound magnification and layout for both stored and incoming measurements.
    private static function previewFits(float $width, float $height, float $aspect): bool
    {
        return $width >= 0.05 && $height >= 0.05 && $aspect >= 0.1 && $aspect <= 10;
    }

    /**
     * Return the mapping's normalized 64-char lowercase hex PDQ hash, or null
     * when it is missing or malformed.
     *
     * @param  array<string, mixed>  $mapping
     */
    private function parsePdqHash(array $mapping): ?string
    {
        return $this->normalizePdqHash($mapping['pdqHash'] ?? null);
    }

    private function normalizePdqHash(mixed $hash): ?string
    {
        if (! is_string($hash)) {
            return null;
        }

        $hash = strtolower(trim($hash));

        return preg_match('/^[0-9a-f]{64}$/', $hash) === 1 ? $hash : null;
    }
}
