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

    public function set(string $key, string|int|bool|null $value): void
    {
        $stored = match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_int($value) => (string) $value,
            default => $value,
        };

        Setting::query()->updateOrCreate(['key' => $key], ['value' => $stored]);
        Cache::forget(self::CACHE_PREFIX.$key);
    }
}
