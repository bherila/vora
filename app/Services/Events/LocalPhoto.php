<?php

namespace App\Services\Events;

use App\Enums\MediaDerivativeKind;
use App\Support\Blockhash;
use GdImage;
use RuntimeException;

/**
 * What the browser's upload client derives from a photo before it asks for an
 * upload URL (resources/js/media/uploadMediaFile.ts), computed on the host from
 * a local JPEG or PNG for events:import-photos: the SHA-256, a JPEG thumbnail at
 * most 480 px on its long edge, a display copy at most 2048 px unless the photo
 * is already that small (MediaDerivativeKind::expects()), the perceptual hash,
 * the upright dimensions, the EXIF summary flags and the capture time.
 */
final class LocalPhoto
{
    public const MIME_TYPES = ['image/jpeg', 'image/png'];

    private const THUMBNAIL_MAX_EDGE = 480;

    private const THUMBNAIL_QUALITY = 78;

    private const DISPLAY_QUALITY = 82;

    private const HASH_MAX_EDGE = 256;

    /**
     * @param  array{width: int, height: int, has_gps: bool, has_capture_time: bool, has_camera: bool}  $metadata
     */
    private function __construct(
        public readonly string $path,
        public readonly string $mimeType,
        public readonly int $size,
        public readonly string $fileHash,
        public readonly string $thumbnail,
        public readonly string $perceptualHash,
        public readonly array $metadata,
        public readonly ?string $capturedAt,
        public readonly ?string $display = null,
    ) {}

    public static function mimeType(string $path): ?string
    {
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);

        return in_array($mime, self::MIME_TYPES, true) ? $mime : null;
    }

    public static function hash(string $path): string
    {
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new RuntimeException('The file could not be read.');
        }

        return $hash;
    }

    private static function decode(string $path, string $mimeType): GdImage
    {
        // GD allocates the decoded raster before fit() can scale it.
        $dimensions = @getimagesize($path);
        if ($dimensions === false || $dimensions[0] < 1 || $dimensions[1] < 1
            || max($dimensions[0], $dimensions[1]) > 16_384
            || $dimensions[0] > intdiv(32_000_000, $dimensions[1])) {
            throw new RuntimeException('Unsupported image dimensions. Resize to at most 32 megapixels and 16384 pixels per edge.');
        }
        $image = $mimeType === 'image/png' ? @imagecreatefrompng($path) : @imagecreatefromjpeg($path);
        if (! $image instanceof GdImage) {
            throw new RuntimeException('The image could not be decoded.');
        }

        return $image;
    }

    /** @return array{version_hash:string, version_width:int, version_height:int} */
    public static function fingerprint(string $path, string $mimeType): array
    {
        $image = self::decode($path, $mimeType);
        $orientation = $mimeType === 'image/jpeg' ? (int) ((@exif_read_data($path) ?: [])['Orientation'] ?? 1) : 1;
        $swap = $orientation >= 5 && $orientation <= 8;
        $sample = self::upright(self::fit($image, self::HASH_MAX_EDGE), $orientation);

        return [
            'version_hash' => Blockhash::canonical(self::sums($sample), imagesx($sample), imagesy($sample)),
            'version_width' => $swap ? imagesy($image) : imagesx($image),
            'version_height' => $swap ? imagesx($image) : imagesy($image),
        ];
    }

    /** @return array{rgb: string, jpeg: ?string} */
    public static function comparison(string $path, ?MediaDerivativeKind $kind): array
    {
        $mime = self::mimeType($path);
        if ($mime === null) {
            throw new RuntimeException('Image format cannot be compared.');
        }
        $image = self::decode($path, $mime);
        $orientation = $mime === 'image/jpeg' ? (int) ((@exif_read_data($path) ?: [])['Orientation'] ?? 1) : 1;
        $sample = self::upright(self::fit($image, 64), $orientation);
        $rgb = pack('nn', imagesx($sample), imagesy($sample));
        for ($y = 0; $y < imagesy($sample); $y++) {
            for ($x = 0; $x < imagesx($sample); $x++) {
                $rgb .= substr(pack('N', imagecolorat($sample, $x, $y)), 1);
            }
        }
        if ($kind === null) {
            return ['rgb' => $rgb, 'jpeg' => null];
        }

        // Render from exactly the pixels compared, so a browser-supplied
        // derivative cannot substitute a different image or transfer EXIF.
        $thumb = $kind === MediaDerivativeKind::Thumbnail;
        $output = self::upright(self::fit($image, $thumb ? self::THUMBNAIL_MAX_EDGE : MediaDerivativeKind::DISPLAY_MAX_EDGE), $orientation);
        ob_start();
        try {
            $ok = imagejpeg($output, null, $thumb ? self::THUMBNAIL_QUALITY : self::DISPLAY_QUALITY);
            $jpeg = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return ['rgb' => $rgb, 'jpeg' => $ok && is_string($jpeg) && $jpeg !== '' ? $jpeg : null];
    }

    public static function read(string $path, string $mimeType, ?string $fileHash = null): self
    {
        $size = filesize($path);
        if ($size === false) {
            throw new RuntimeException('The file size could not be read.');
        }
        $image = self::decode($path, $mimeType);
        $exif = $mimeType === 'image/jpeg' ? (@exif_read_data($path) ?: []) : [];
        $orientation = (int) ($exif['Orientation'] ?? 1);

        $width = imagesx($image);
        $height = imagesy($image);
        // Scale before turning upright: rotating the small copies is cheaper and
        // gives the same pixels as rotating the original.
        $thumbnail = self::upright(self::fit($image, self::THUMBNAIL_MAX_EDGE), $orientation);
        $hashImage = self::upright(self::fit($image, self::HASH_MAX_EDGE), $orientation);
        $displayBytes = null;
        if (max($width, $height) > MediaDerivativeKind::DISPLAY_MAX_EDGE || $size >= MediaDerivativeKind::DISPLAY_SKIP_BELOW_BYTES) {
            $display = self::upright(self::fit($image, MediaDerivativeKind::DISPLAY_MAX_EDGE), $orientation);
            ob_start();
            imagejpeg($display, null, self::DISPLAY_QUALITY);
            $displayBytes = (string) ob_get_clean();
            unset($display);
        }
        unset($image);

        ob_start();
        imagejpeg($thumbnail, null, self::THUMBNAIL_QUALITY);
        $thumbnailBytes = (string) ob_get_clean();

        $swap = $orientation >= 5 && $orientation <= 8;
        $capture = $exif['DateTimeOriginal'] ?? $exif['DateTimeDigitized'] ?? null;
        $offset = isset($exif['DateTimeOriginal']) ? ($exif['OffsetTimeOriginal'] ?? null) : ($exif['OffsetTimeDigitized'] ?? null);

        return new self(
            path: $path,
            mimeType: $mimeType,
            size: $size,
            fileHash: $fileHash ?? self::hash($path),
            thumbnail: $thumbnailBytes,
            perceptualHash: Blockhash::canonical(self::sums($hashImage), imagesx($hashImage), imagesy($hashImage)),
            metadata: [
                'width' => $swap ? $height : $width,
                'height' => $swap ? $width : $height,
                'has_gps' => isset($exif['GPSLatitude'], $exif['GPSLongitude']),
                'has_capture_time' => self::hasText($capture),
                'has_camera' => self::hasText($exif['Make'] ?? null) || self::hasText($exif['Model'] ?? null),
            ],
            capturedAt: self::captureTime($capture, $offset),
            display: $displayBytes === '' ? null : $displayBytes,
        );
    }

    /**
     * The same wall-clock string, plus offset when recorded, that the browser's
     * exifCaptureTime() sends (resources/js/media/photoMetadata.ts).
     */
    public static function captureTime(mixed $value, mixed $offset): ?string
    {
        if (! is_string($value) || preg_match('/^(\d{4})[:-](\d{2})[:-](\d{2})[ T](\d{2}):(\d{2}):(\d{2})/', trim($value), $m) !== 1) {
            return null;
        }
        $wallClock = "{$m[1]}-{$m[2]}-{$m[3]}T{$m[4]}:{$m[5]}:{$m[6]}";

        return is_string($offset) && preg_match('/^[+-]\d{2}:\d{2}$/', trim($offset)) === 1 ? $wallClock.trim($offset) : $wallClock;
    }

    private static function hasText(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private static function fit(GdImage $source, int $maxEdge): GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        if ($width <= $maxEdge && $height <= $maxEdge) {
            [$targetWidth, $targetHeight] = [$width, $height];
        } elseif ($width >= $height) {
            [$targetWidth, $targetHeight] = [$maxEdge, max(1, (int) round($height / $width * $maxEdge))];
        } else {
            [$targetWidth, $targetHeight] = [max(1, (int) round($width / $height * $maxEdge)), $maxEdge];
        }
        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        // Flatten transparency onto white, as the JPEG thumbnail will be.
        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $target;
    }

    /** Apply the EXIF orientation, as browsers do when they decode a photo. */
    private static function upright(GdImage $image, int $orientation): GdImage
    {
        if (in_array($orientation, [2, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        } elseif (in_array($orientation, [4, 5], true)) {
            imageflip($image, IMG_FLIP_VERTICAL);
        }
        $angle = match ($orientation) {
            3 => 180,
            5, 6, 7 => 270,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);
        if (! $rotated instanceof GdImage) {
            throw new RuntimeException('The image could not be rotated upright.');
        }

        return $rotated;
    }

    /** @return list<int> */
    private static function sums(GdImage $image): array
    {
        $sums = [];
        $width = imagesx($image);
        $height = imagesy($image);
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $rgb = imagecolorat($image, $x, $y);
                $sums[] = (($rgb >> 16) & 0xFF) + (($rgb >> 8) & 0xFF) + ($rgb & 0xFF);
            }
        }

        return $sums;
    }
}
