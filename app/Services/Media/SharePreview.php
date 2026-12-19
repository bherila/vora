<?php

namespace App\Services\Media;

use App\Enums\MediaDerivativeKind;
use App\Models\Media;
use App\Services\FileStorageService;
use Illuminate\Support\Str;

final class SharePreview
{
    private const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(private readonly FileStorageService $storage) {}

    /** A hint for view statistics only. All requests have the same access checks and limits. */
    public static function isUnfurler(?string $agent): bool
    {
        return Str::contains((string) $agent, [
            'Slackbot', 'facebookexternalhit', 'Twitterbot', 'WhatsApp', 'Discordbot',
            'TelegramBot', 'com.apple.messages', 'LinkedInBot', 'SkypeUriPreview', 'TeamsPreview',
        ], ignoreCase: true);
    }

    /** Re-encode only a bounded thumbnail or poster. Never send original bytes or metadata. */
    public function jpeg(Media $media): ?string
    {
        $key = $media->playbackThumbnailKey();
        if (! $key || ! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return null;
        }

        $stream = $this->storage->readStream(MediaDerivativeKind::Thumbnail->disk(), $key);
        if (! is_resource($stream)) {
            return null;
        }
        try {
            $bytes = stream_get_contents($stream, self::MAX_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if ($bytes === false || strlen($bytes) > self::MAX_BYTES) {
            return null;
        }

        $size = @getimagesizefromstring($bytes);
        if ($size === false || ! in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
            || min($size[0], $size[1]) < 1 || max($size[0], $size[1]) > MediaDerivativeKind::THUMBNAIL_MAX_EDGE) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            return null;
        }

        $crop = PdqImageService::displayCrop($media);
        if ($crop !== null) {
            // Round the two edges independently to avoid an extra border pixel.
            $x = (int) round($crop['x'] * $size[0]);
            $y = (int) round($crop['y'] * $size[1]);
            $right = (int) round(($crop['x'] + $crop['width']) * $size[0]);
            $bottom = (int) round(($crop['y'] + $crop['height']) * $size[1]);
            if ($x < 0 || $y < 0 || $right > $size[0] || $bottom > $size[1] || $right <= $x || $bottom <= $y) {
                return null;
            }
            $image = imagecrop($image, ['x' => $x, 'y' => $y, 'width' => $right - $x, 'height' => $bottom - $y]);
            if ($image === false) {
                return null;
            }
        }

        ob_start();
        try {
            return imagejpeg($image, null, 90) ? (ob_get_contents() ?: null) : null;
        } finally {
            ob_end_clean();
        }
    }
}
