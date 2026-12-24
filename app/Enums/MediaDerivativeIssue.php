<?php

namespace App\Enums;

/**
 * Why a media item's derivative is listed by the rebuild tool and counted by
 * `media:thumbnails:check`. Each is detected from the row and at most one
 * HEAD per stored key; nothing is downloaded.
 */
enum MediaDerivativeIssue: string
{
    /** No derivative is recorded (thumbnails were best-effort at upload). */
    case Missing = 'missing';

    /** A HEIC/HEIF photo has no usable JPEG display preview. */
    case PreviewMissing = 'preview_missing';

    /** A key is recorded but its object is not in storage. */
    case ObjectMissing = 'object_missing';

    /** The stored object is empty. */
    case Empty = 'empty';

    /** The stored object is larger than the derivative's limit. */
    case Oversized = 'oversized';

    /** Approved media serves the derivative from its working key: no immutable reviewed copy. */
    case ReviewedCopyMissing = 'reviewed_copy_missing';

    public function label(): string
    {
        return match ($this) {
            self::Missing => __('Missing'),
            self::PreviewMissing => __('HEIC preview missing'),
            self::ObjectMissing => __('Object missing'),
            self::Empty => __('Empty object'),
            self::Oversized => __('Oversized'),
            self::ReviewedCopyMissing => __('No reviewed copy'),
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
