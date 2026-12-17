<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One physical key. The locator indexes long, case-sensitive storage names
 * even under MariaDB's case-insensitive default collation. It is NOT a digest
 * of the contents. Only the verification worker can supply sha256.
 */
final class MediaObject extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['sidecars' => 'array'];
    }

    // key column => [foreign key, disk column (null = thumbnail disk), kind]
    public const SLOTS = [
        'object_key' => ['original_object_id', 'disk', 'original'],
        'reviewed_object_key' => ['reviewed_object_id', 'disk', 'reviewed'],
        'thumbnail_key' => ['thumbnail_object_id', null, 'thumbnail'],
        'reviewed_thumbnail_key' => ['reviewed_thumbnail_object_id', null, 'thumbnail'],
        'display_key' => ['display_object_id', null, 'display'],
        'reviewed_display_key' => ['reviewed_display_object_id', null, 'display'],
        'live_object_key' => ['live_object_id', 'live_disk', 'live_clip'],
        'live_reviewed_object_key' => ['live_reviewed_object_id', 'live_disk', 'live_clip'],
    ];

    public const VERIFIED_PREFIX = 'verified-media/';

    public static function locator(string $disk, string $key): string
    {
        return hash('sha256', $disk."\0".$key);
    }

    public static function assertWritable(string $key): void
    {
        if (str_starts_with(ltrim($key, '/'), self::VERIFIED_PREFIX)) {
            throw new \LogicException('Verified media keys are immutable.');
        }
    }

    public function shareable(): bool
    {
        return str_starts_with($this->key, self::VERIFIED_PREFIX)
            && preg_match('/^[0-9a-f]{64}$/D', (string) $this->sha256) === 1
            && $this->taken_down_at === null && $this->put_until === null && $this->retired_at === null && $this->delete_after === null;
    }

    /** @return array<string, array{string,string,string,?int}> */
    public static function slots(object $row): array
    {
        $objects = [];
        foreach (self::SLOTS as $column => [$fk, $disk, $kind]) {
            if (($row->$column ?? '') === '') {
                continue;
            }
            $size = match ($column) {
                'object_key', 'reviewed_object_key' => $row->size_bytes ?? null,
                'live_object_key', 'live_reviewed_object_key' => $row->live_size_bytes ?? null,
                default => null,
            };
            $objects[$fk] = [$disk === null ? config('media.thumbnail_disk') : $row->$disk, $row->$column, $kind, $size];
        }

        return $objects;
    }
}
