<?php

namespace App\Enums;

use App\Models\Media;
use App\Services\Media\MediaObjectKeys;
use App\Support\HeifPhoto;

/**
 * A derivative of a media original that the browser generates and the admin
 * derivative rebuild tool (docs/media/thumbnail-rebuild.md) can regenerate.
 *
 * Only the thumbnail slot exists today. It holds the 480px JPEG thumbnail of a
 * photo, or the ≤2048px JPEG display preview of a HEIC/HEIF photo. A later
 * display-size copy becomes another case here, with its own columns, keys,
 * limits and browser method; the scan, rebuild and verification code reads
 * everything it needs from this enum.
 */
enum MediaDerivativeKind: string
{
    case Thumbnail = 'thumbnail';

    /** Longest edge of a thumbnail (resources/js/media/imageProcessing.ts). */
    public const THUMBNAIL_MAX_EDGE = 480;

    /** Storage content type of every derivative. */
    public const CONTENT_TYPE = 'image/jpeg';

    public function label(): string
    {
        return match ($this) {
            self::Thumbnail => 'Thumbnail',
        };
    }

    public function disk(): string
    {
        return match ($this) {
            self::Thumbnail => (string) config('media.thumbnail_disk'),
        };
    }

    public function maxBytes(): int
    {
        return match ($this) {
            self::Thumbnail => (int) config('media.thumbnail.max_bytes'),
        };
    }

    /** The media column holding the working (uploader-written) derivative. */
    public function workingColumn(): string
    {
        return match ($this) {
            self::Thumbnail => 'thumbnail_key',
        };
    }

    /** The media column holding the immutable copy made on approval. */
    public function reviewedColumn(): string
    {
        return match ($this) {
            self::Thumbnail => 'reviewed_thumbnail_key',
        };
    }

    /**
     * How the browser builds this derivative for the media, or null when it
     * cannot: video posters need a decodable, seekable video, which the
     * browser cannot be relied on to get (see the docs).
     */
    public function browserMethod(Media $media): ?string
    {
        if ($media->type !== MediaType::Photo) {
            return null;
        }

        return match ($this) {
            self::Thumbnail => $media->requiresPhotoPreview() ? 'heif_preview' : 'photo_thumbnail',
        };
    }

    /** Longest edge, in pixels, the uploaded derivative may have. */
    public function maxEdge(Media $media): int
    {
        return match ($this) {
            self::Thumbnail => $media->requiresPhotoPreview() ? HeifPhoto::PREVIEW_MAX_EDGE : self::THUMBNAIL_MAX_EDGE,
        };
    }

    /** A new working key, distinct from every earlier one so cached URLs change. */
    public function workingKey(Media $media, string $unique): string
    {
        return match ($this) {
            self::Thumbnail => MediaObjectKeys::rebuiltThumbnail($media->ulid, $unique),
        };
    }

    public function reviewedKey(Media $media, string $unique): string
    {
        return match ($this) {
            self::Thumbnail => MediaObjectKeys::rebuiltReviewedThumbnail($media->ulid, $unique),
        };
    }

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $c): string => $c->value, self::cases());
    }
}
