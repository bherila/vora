<?php

namespace App\Support;

/**
 * Reads the identifier an Apple Live Photo's two halves share, so the server
 * can verify a pairing the browser made. The still carries it in Apple's
 * MakerNote (tag 0x0011), the clip in its QuickTime metadata under
 * com.apple.quicktime.content.identifier. Mirrors resources/js/media/livePhoto.ts.
 */
final class LivePhoto
{
    /** Live clips are about 1.5–3 s; a longer clip is an ordinary video. */
    public const MAX_CLIP_SECONDS = 5;

    /** Allow for container rounding when checking the duration. */
    private const DURATION_TOLERANCE_SECONDS = 0.5;

    /** A Live clip is a few MB, even at 4K. */
    public const MAX_CLIP_BYTES = 32 * 1024 * 1024;

    /** How much of the still is searched for its MakerNote: Exif sits near the start. */
    public const STILL_SCAN_BYTES = 16 * 1024 * 1024;

    public const CLIP_MIME_TYPES = ['video/quicktime'];

    private const CONTENT_ID_KEY = 'com.apple.quicktime.content.identifier';

    private const APPLE_MAKER_NOTE = "Apple iOS\0";

    private const MAX_BOXES = 64;

    public static function normalizeContentId(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = strtoupper(trim(rtrim($value, "\0")));

        return preg_match('/^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/', $value) === 1 ? $value : null;
    }

    public static function isShortEnough(?float $seconds): bool
    {
        return $seconds !== null && $seconds > 0 && $seconds <= self::MAX_CLIP_SECONDS + self::DURATION_TOLERANCE_SECONDS;
    }

    /**
     * The still's identifier: the first Apple MakerNote in the bytes. Its IFD
     * offsets count from the MakerNote's own start, so it parses on its own
     * wherever the container (JPEG or HEIC) put the Exif block.
     */
    public static function stillContentId(string $bytes): ?string
    {
        $at = strpos($bytes, self::APPLE_MAKER_NOTE);
        if ($at === false) {
            return null;
        }
        $note = substr($bytes, $at, 64 * 1024);
        if (strlen($note) < 16) {
            return null;
        }
        $order = substr($note, 12, 2);
        if ($order !== 'MM' && $order !== 'II') {
            return null;
        }
        $u16 = static fn (int $offset): int => unpack($order === 'MM' ? 'n' : 'v', substr($note, $offset, 2))[1];
        $u32 = static fn (int $offset): int => unpack($order === 'MM' ? 'N' : 'V', substr($note, $offset, 4))[1];
        $count = $u16(14);
        for ($i = 0; $i < $count; $i++) {
            $entry = 16 + $i * 12;
            if ($entry + 12 > strlen($note)) {
                return null;
            }
            if ($u16($entry) !== 0x0011) {
                continue;
            }
            $length = $u32($entry + 4);
            if ($u16($entry + 2) !== 2 || $length === 0) {
                return null;
            }
            $start = $length <= 4 ? $entry + 8 : $u32($entry + 8);
            if ($start + $length > strlen($note)) {
                return null;
            }

            return self::normalizeContentId(substr($note, $start, $length));
        }

        return null;
    }

    /**
     * The clip's identifier and duration from a QuickTime/MP4 file read
     * through $read(offset, length), which returns at most length bytes.
     * Only box headers and the moov box are read.
     *
     * @param  callable(int, int): string  $read
     * @return array{content_id: ?string, duration_seconds: ?float}|null null when it is not a movie
     */
    public static function clipInfo(callable $read, int $size): ?array
    {
        $at = 0;
        for ($index = 0; $index < self::MAX_BOXES && $at + 8 <= $size; $index++) {
            $header = $read($at, 16);
            if (strlen($header) < 8) {
                return null;
            }
            [$boxSize, $type, $headerSize] = self::boxHeader($header, $size - $at);
            if ($boxSize === null) {
                return null;
            }
            if ($type === 'moov') {
                if ($boxSize > 4 * 1024 * 1024) {
                    return null;
                }
                $moov = $read($at, $boxSize);
                if (strlen($moov) !== $boxSize) {
                    return null;
                }

                return self::parseMoov($moov, $headerSize);
            }
            $at += $boxSize;
        }

        return null;
    }

    /** @return array{0: ?int, 1: string, 2: int} size, type, header size */
    private static function boxHeader(string $bytes, int $remaining): array
    {
        $size = unpack('N', substr($bytes, 0, 4))[1];
        $type = substr($bytes, 4, 4);
        $headerSize = 8;
        if ($size === 1) {
            if (strlen($bytes) < 16) {
                return [null, $type, 8];
            }
            $size = unpack('J', substr($bytes, 8, 8))[1];
            $headerSize = 16;
        } elseif ($size === 0) {
            $size = $remaining;
        }

        return $size < $headerSize || $size > $remaining ? [null, $type, $headerSize] : [$size, $type, $headerSize];
    }

    /** @return list<array{type: string, start: int, end: int}> */
    private static function children(string $bytes, int $start, int $end): array
    {
        $boxes = [];
        $at = $start;
        while ($at + 8 <= $end && count($boxes) < self::MAX_BOXES) {
            [$size, $type, $headerSize] = self::boxHeader(substr($bytes, $at, 16), $end - $at);
            if ($size === null) {
                break;
            }
            $boxes[] = ['type' => $type, 'start' => $at + $headerSize, 'end' => $at + $size];
            $at += $size;
        }

        return $boxes;
    }

    /** @return array{type: string, start: int, end: int}|null */
    private static function child(string $bytes, array $parent, string $type): ?array
    {
        foreach (self::children($bytes, $parent['start'], $parent['end']) as $box) {
            if ($box['type'] === $type) {
                return $box;
            }
        }

        return null;
    }

    /** @return array{content_id: ?string, duration_seconds: ?float} */
    private static function parseMoov(string $moov, int $headerSize): array
    {
        $root = ['type' => 'moov', 'start' => $headerSize, 'end' => strlen($moov)];
        $duration = null;
        $mvhd = self::child($moov, $root, 'mvhd');
        if ($mvhd !== null && $mvhd['end'] >= $mvhd['start'] + 4) {
            $version = ord($moov[$mvhd['start']]);
            $scaleAt = $mvhd['start'] + ($version === 1 ? 20 : 12);
            if ($scaleAt + ($version === 1 ? 12 : 8) <= $mvhd['end']) {
                $timescale = unpack('N', substr($moov, $scaleAt, 4))[1];
                $units = $version === 1 ? unpack('J', substr($moov, $scaleAt + 4, 8))[1] : unpack('N', substr($moov, $scaleAt + 4, 4))[1];
                $duration = $timescale > 0 ? (float) ($units / $timescale) : null;
            }
        }

        $contentId = null;
        $udta = self::child($moov, $root, 'udta');
        // iPhones write moov/meta; other writers use moov/udta/meta.
        foreach ([self::child($moov, $root, 'meta'), $udta === null ? null : self::child($moov, $udta, 'meta')] as $meta) {
            $value = $meta === null ? null : self::metadataValue($moov, $meta, self::CONTENT_ID_KEY);
            if ($value !== null) {
                $contentId = self::normalizeContentId($value);
                break;
            }
        }

        return ['content_id' => $contentId, 'duration_seconds' => $duration];
    }

    /** @param array{type: string, start: int, end: int} $meta */
    private static function metadataValue(string $bytes, array $meta, string $wanted): ?string
    {
        // QuickTime meta has no version field; ISO meta does.
        if (substr($bytes, $meta['start'] + 4, 4) !== 'hdlr') {
            $meta['start'] += 4;
        }
        $keys = self::child($bytes, $meta, 'keys');
        $ilst = self::child($bytes, $meta, 'ilst');
        if ($keys === null || $ilst === null || $keys['end'] < $keys['start'] + 8) {
            return null;
        }
        $count = unpack('N', substr($bytes, $keys['start'] + 4, 4))[1];
        $at = $keys['start'] + 8;
        $wantedIndex = 0;
        for ($index = 1; $index <= $count && $at + 8 <= $keys['end']; $index++) {
            $size = unpack('N', substr($bytes, $at, 4))[1];
            if ($size < 8 || $at + $size > $keys['end']) {
                return null;
            }
            if (substr($bytes, $at + 8, $size - 8) === $wanted) {
                $wantedIndex = $index;
                break;
            }
            $at += $size;
        }
        if ($wantedIndex === 0) {
            return null;
        }
        foreach (self::children($bytes, $ilst['start'], $ilst['end']) as $item) {
            if (unpack('N', $item['type'])[1] !== $wantedIndex) {
                continue;
            }
            $data = self::child($bytes, $item, 'data');
            if ($data === null || $data['end'] < $data['start'] + 8 || unpack('N', substr($bytes, $data['start'], 4))[1] !== 1) {
                return null;
            }

            return substr($bytes, $data['start'] + 8, $data['end'] - $data['start'] - 8);
        }

        return null;
    }
}
