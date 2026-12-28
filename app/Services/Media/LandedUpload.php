<?php

namespace App\Services\Media;

use App\Models\Media;

/**
 * What storage held for one upload when completion looked, read before any
 * lock is taken ({@see MediaUploadService::completeUpload()}). It answers only
 * for the keys it was read from: matches() says whether the locked row still
 * names them.
 */
final readonly class LandedUpload
{
    /** @var array<string, ?string> */
    private array $keys;

    /**
     * @param  array{0: int, 1: int}|null  $displayDimensions  Null unless the display copy is a JPEG within the limits
     * @param  bool  $heifStill  Whether an original that needs a JPEG preview starts like a HEIC/HEIF still
     * @param  array{content_id: ?string, duration_seconds: ?float}|null  $liveClip  Null when missing, too large or unreadable
     */
    public function __construct(
        Media $media,
        public bool $exists,
        public ?int $size = null,
        public ?int $liveSize = null,
        public ?array $displayDimensions = null,
        public bool $heifStill = false,
        public ?int $thumbnailSize = null,
        public ?array $liveClip = null,
        public ?string $stillContentId = null,
    ) {
        $this->keys = self::keysOf($media);
    }

    public function matches(Media $locked): bool
    {
        return $this->keys === self::keysOf($locked);
    }

    /** @return array<string, ?string> */
    private static function keysOf(Media $media): array
    {
        return $media->only(['disk', 'object_key', 'display_key', 'thumbnail_key', 'live_disk', 'live_object_key']);
    }
}
