<?php

namespace App\Support;

use App\Models\Media;
use Illuminate\Database\Eloquent\Builder;

/**
 * 4K and high-frame-rate badges for a video's original file. One definition
 * for the badges, the gallery filters and the download label:
 *
 * - 4K: both sides of the display size are at least 2160 px, so a portrait
 *   2160×3840 phone clip counts and a 3840×1600 cinema crop does not;
 * - high frame rate: at least 48 fps (47.952, i.e. 48000/1001, included).
 */
final class VideoQuality
{
    public const UHD_SHORT_EDGE = 2160;

    public const HIGH_FRAME_RATE_FPS = 47.9;

    public const FILTERS = ['4k', 'hfr'];

    /** The rate of a "num/den" frame rate, or null. */
    public static function fps(?string $rate): ?float
    {
        if ($rate === null || preg_match('/^([1-9]\d{0,6})\/([1-9]\d{0,6})$/', $rate, $m) !== 1) {
            return null;
        }
        $fps = (int) $m[1] / (int) $m[2];

        return $fps > 0 && $fps < 10_000 ? round($fps, 3) : null;
    }

    /**
     * @return array{width: int|null, height: int|null, fps: int|null, uhd: bool, high_frame_rate: bool}|null
     */
    public static function payload(Media $media): ?array
    {
        if (! $media->type->isVideo() || ($media->video_width === null && $media->video_fps === null)) {
            return null;
        }
        $width = $media->video_width;
        $height = $media->video_height;
        $fps = $media->video_fps === null ? null : (float) $media->video_fps;

        return [
            'width' => $width, 'height' => $height,
            'fps' => $fps === null ? null : (int) round($fps),
            'uhd' => $width !== null && $height !== null && min($width, $height) >= self::UHD_SHORT_EDGE,
            'high_frame_rate' => $fps !== null && $fps >= self::HIGH_FRAME_RATE_FPS,
        ];
    }

    /**
     * @param  Builder<Media>  $query
     * @return Builder<Media>
     */
    public static function filter(Builder $query, string $filter): Builder
    {
        return match ($filter) {
            '4k' => $query->where('media.video_width', '>=', self::UHD_SHORT_EDGE)->where('media.video_height', '>=', self::UHD_SHORT_EDGE),
            'hfr' => $query->where('media.video_fps', '>=', self::HIGH_FRAME_RATE_FPS),
            default => $query,
        };
    }
}
