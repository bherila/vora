<?php

namespace App\Services\Media\Backup;

use Carbon\CarbonImmutable;

/**
 * Names in the backup bucket.
 *
 *   media/<disk>/<original key>/<copy id>.<ext>   the file
 *   receipts/<disk>/<original key>/<copy id>.json written once the file is verified
 *   lists/media-<time>-<rows>-<fingerprint>.ndjson.gz
 *
 * A copy id is the original's ETag and size, so changed content under the
 * same original key gets a name of its own and both copies stay.
 */
final class BackupLayout
{
    public const MEDIA = 'media/';

    public const RECEIPTS = 'receipts/';

    public const LISTS = 'lists/';

    public static function copyId(string $etag, int $size): string
    {
        return (preg_match('/^[A-Za-z0-9-]{1,80}$/', $etag) === 1 ? $etag : hash('sha256', $etag)).'-'.$size;
    }

    public static function media(string $disk, string $key, string $copyId): string
    {
        $extension = pathinfo($key, PATHINFO_EXTENSION);

        return self::MEDIA.$disk.'/'.$key.'/'.$copyId.($extension === '' ? '' : '.'.$extension);
    }

    public static function receipt(string $disk, string $key, string $copyId): string
    {
        return self::RECEIPTS.$disk.'/'.$key.'/'.$copyId.'.json';
    }

    /**
     * The original that a file or receipt in the backup belongs to.
     *
     * @return array{disk: string, key: string, copy_id: string, size: int}|null
     */
    public static function parse(string $name): ?array
    {
        if (preg_match('#^(?:'.self::MEDIA.'|'.self::RECEIPTS.')([^/]+)/(.+)/([A-Za-z0-9-]+-(\d+))(?:\.[^/]*)?$#D', $name, $match) !== 1) {
            return null;
        }

        return ['disk' => $match[1], 'key' => $match[2], 'copy_id' => $match[3], 'size' => (int) $match[4]];
    }

    public static function list(CarbonImmutable $at, int $rows, string $fingerprint): string
    {
        return self::LISTS.'media-'.$at->utc()->format('Ymd\THis\Z')."-{$rows}-{$fingerprint}.ndjson.gz";
    }

    /** @return array{at: CarbonImmutable, rows: int, fingerprint: string}|null */
    public static function parseList(string $name): ?array
    {
        if (preg_match('#^'.self::LISTS.'media-(\d{8}T\d{6})Z-(\d+)-([0-9a-f]+)\.ndjson\.gz$#D', $name, $match) !== 1) {
            return null;
        }

        return [
            'at' => CarbonImmutable::createFromFormat('!Ymd\THis', $match[1], 'UTC'),
            'rows' => (int) $match[2],
            'fingerprint' => $match[3],
        ];
    }
}
