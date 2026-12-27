<?php

namespace App\Enums;

use App\Models\Media;
use App\Services\Media\MediaObjectKeys;
use App\Support\HeifPhoto;

/**
 * A derivative of a media original that the browser generates and the admin
 * derivative rebuild tool (docs/media/thumbnail-rebuild.md) can regenerate.
 *
 * - Thumbnail: the ≤480px JPEG of a photo (a HEIC/HEIF photo included), or a
 *   video's poster. Grids, cards and previews use it.
 * - Display: the ≤2048px JPEG copy of a photo that viewers, item pages and
 *   share links show instead of the original. A HEIC/HEIF photo must have
 *   one (browsers cannot show the original); other photos skip it when the
 *   original is already small (see expects()).
 *
 * The scan, rebuild and verification code reads everything it needs from
 * this enum.
 */
enum MediaDerivativeKind: string
{
    case Thumbnail = 'thumbnail';
    case Display = 'display';

    /** Longest edge of a thumbnail (resources/js/media/imageProcessing.ts). */
    public const THUMBNAIL_MAX_EDGE = 480;

    /** Longest edge of a display copy (resources/js/media/imageProcessing.ts). */
    public const DISPLAY_MAX_EDGE = HeifPhoto::PREVIEW_MAX_EDGE;

    /**
     * A photo no larger than DISPLAY_MAX_EDGE on its longest edge and smaller
     * than this is shown as it is: the browser makes no display copy for it.
     */
    public const DISPLAY_SKIP_BELOW_BYTES = 1024 * 1024;

    /** Storage content type of every derivative. */
    public const CONTENT_TYPE = 'image/jpeg';

    public function label(): string
    {
        return match ($this) {
            self::Thumbnail => __('Thumbnail'),
            self::Display => __('Display copy'),
        };
    }

    public function disk(): string
    {
        return match ($this) {
            self::Thumbnail, self::Display => (string) config('media.thumbnail_disk'),
        };
    }

    public function maxBytes(): int
    {
        return match ($this) {
            self::Thumbnail => (int) config('media.thumbnail.max_bytes'),
            self::Display => (int) config('media.display.max_bytes'),
        };
    }

    /** The media column holding the working (uploader-written) derivative. */
    public function workingColumn(): string
    {
        return match ($this) {
            self::Thumbnail => 'thumbnail_key',
            self::Display => 'display_key',
        };
    }

    /** The media column holding the immutable copy made on approval. */
    public function reviewedColumn(): string
    {
        return match ($this) {
            self::Thumbnail => 'reviewed_thumbnail_key',
            self::Display => 'reviewed_display_key',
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
            self::Thumbnail => $media->requiresPhotoPreview() ? 'heif_thumbnail' : 'photo_thumbnail',
            self::Display => $media->requiresPhotoPreview() ? 'heif_preview' : 'photo_display',
        };
    }

    /** Longest edge, in pixels, the uploaded derivative may have. */
    public function maxEdge(Media $media): int
    {
        return match ($this) {
            self::Thumbnail => self::THUMBNAIL_MAX_EDGE,
            self::Display => self::DISPLAY_MAX_EDGE,
        };
    }

    /**
     * Whether the media should have this derivative, so that its absence is
     * a finding. Every item may have a thumbnail. A display copy is expected
     * of a HEIC/HEIF photo, and of any other still photo (not a GIF, which
     * would lose its animation) whose original is at least
     * DISPLAY_SKIP_BELOW_BYTES or known to be larger than DISPLAY_MAX_EDGE.
     */
    public function expects(Media $media): bool
    {
        if ($this === self::Thumbnail) {
            return true;
        }
        if ($media->type !== MediaType::Photo) {
            return false;
        }
        if ($media->requiresPhotoPreview()) {
            return true;
        }
        if (strtolower((string) $media->mime_type) === 'image/gif') {
            return false;
        }

        return (int) $media->size_bytes >= self::DISPLAY_SKIP_BELOW_BYTES
            || max((int) $media->photo_width, (int) $media->photo_height) > self::DISPLAY_MAX_EDGE;
    }

    /** A new working key, distinct from every earlier one so cached URLs change. */
    public function workingKey(Media $media, string $unique): string
    {
        return match ($this) {
            self::Thumbnail => MediaObjectKeys::rebuiltThumbnail($media->ulid, $unique),
            self::Display => MediaObjectKeys::rebuiltDisplay($media->ulid, $unique),
        };
    }

    public function reviewedKey(Media $media, string $unique): string
    {
        return match ($this) {
            self::Thumbnail => MediaObjectKeys::rebuiltReviewedThumbnail($media->ulid, $unique),
            self::Display => MediaObjectKeys::rebuiltReviewedDisplay($media->ulid, $unique),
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
