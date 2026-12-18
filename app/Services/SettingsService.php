<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;

/**
 * Thin typed accessor over the {@see Setting} key/value table with per-key cache
 * memoization. Admin-controlled runtime settings (e.g. the minimum account age)
 * live here rather than in static config so they can change without a deploy.
 */
class SettingsService
{
    public const DEFAULT_STORAGE_LIMIT_BYTES = 'default_storage_limit_bytes';

    public const MINIMUM_AGE = 'minimum_age';

    public const AGE_VERIFICATION_REQUIRED = 'age_verification_required';

    /** Whether Explore media cards name who shared each item (off by default). */
    public const EXPLORE_SHOW_UPLOADER = 'explore_show_uploader';

    public const MAX_STORAGE_LIMIT_BYTES = 9007199254740991;

    private const CACHE_PREFIX = 'setting:';

    /** Cached for a missing row: Cache::remember treats a cached null as a miss. */
    private const ABSENT = '__setting_absent__';

    public function defaultStorageLimitBytes(): ?int
    {
        // Cache an empty sentinel for unlimited too: Cache::rememberForever
        // treats a cached null as a miss and would query settings repeatedly.
        $value = $this->get(self::DEFAULT_STORAGE_LIMIT_BYTES, '');

        return $value === null || $value === '' ? null : (int) $value;
    }

    public function minimumAge(): ?int
    {
        $value = $this->get(self::MINIMUM_AGE, '18');

        return $value === '' ? null : (int) $value;
    }

    public function ageVerificationRequired(): bool
    {
        return $this->getBool(self::AGE_VERIFICATION_REQUIRED);
    }

    public function exploreShowsUploader(): bool
    {
        return $this->getBool(self::EXPLORE_SHOW_UPLOADER);
    }

    public function setExploreShowsUploader(bool $show): void
    {
        $this->set(self::EXPLORE_SHOW_UPLOADER, $show);
    }

    public function setDefaultStorageLimitBytes(?int $bytes): void
    {
        if ($bytes !== null && ($bytes < 0 || $bytes > self::MAX_STORAGE_LIMIT_BYTES)) {
            throw new \InvalidArgumentException('Storage limits must be non-negative safe integers.');
        }
        $this->set(self::DEFAULT_STORAGE_LIMIT_BYTES, $bytes);
    }

    public function get(string $key, ?string $default = null): ?string
    {
        return Cache::rememberForever(self::CACHE_PREFIX.$key, function () use ($key, $default): ?string {
            return Setting::query()->where('key', $key)->value('value') ?? $default;
        });
    }

    public function getBool(string $key, bool $default = false): bool
    {
        $value = $this->get($key, $default ? '1' : '0');

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function getInt(string $key, int $default = 0): int
    {
        $value = $this->get($key);

        return $value === null || $value === '' ? $default : (int) $value;
    }

    /**
     * Read a value cached for at most $seconds, for settings every worker must
     * see soon after a write even if an invalidation raced a slower reader.
     */
    public function getFresh(string $key, int $seconds): ?string
    {
        $value = Cache::remember(self::CACHE_PREFIX.$key, $seconds, fn (): string => $this->getUncached($key) ?? self::ABSENT);

        return $value === self::ABSENT ? null : $value;
    }

    /** Read the stored value, bypassing the cache (for compare-and-set writers). */
    public function getUncached(string $key): ?string
    {
        return Setting::query()->where('key', $key)->value('value');
    }

    /**
     * Atomically replace $key's value only while it still holds $expected
     * (null: only while no row exists). Returns false, changing nothing, when
     * another writer got there first. Concurrent writers cannot both succeed.
     * The comparison follows the column's collation (case-insensitive on
     * MariaDB), so callers store a revision in the value to make every write
     * distinct.
     */
    public function compareAndSet(string $key, ?string $expected, string $value): bool
    {
        $now = now();
        $written = $expected === null
            ? Setting::query()->insertOrIgnore(['key' => $key, 'value' => $value, 'created_at' => $now, 'updated_at' => $now]) === 1
            : Setting::query()->where('key', $key)->where('value', $expected)->update(['value' => $value, 'updated_at' => $now]) === 1;
        // Invalidate after the write is visible, so no reader re-caches the old value.
        $this->forget($key);

        return $written;
    }

    public function forget(string $key): void
    {
        Cache::forget(self::CACHE_PREFIX.$key);
    }

    public function set(string $key, string|int|bool|null $value): void
    {
        $stored = match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            default => $value,
        };

        Setting::query()->updateOrCreate(['key' => $key], ['value' => $stored]);
        $this->forget($key);
    }
}
