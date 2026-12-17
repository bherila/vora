<?php

namespace App\Services\Media;

use App\Services\FileStorageService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use SensitiveParameter;

final class HlsKeys
{
    public const KEK_ID = '/^[a-z0-9]{1,16}$/D';

    public const DATA_ID = '/^[a-f0-9]{16}$/D';

    public function __construct(private readonly FileStorageService $storage) {}

    /** @return array<string, string> KEK id to canonical base64 */
    public static function parse(#[SensitiveParameter] mixed $setting): array
    {
        if ($setting === '') {
            return [];
        }
        $keys = [];
        foreach (explode(',', is_string($setting) ? $setting : '') as $pair) {
            [$id, $encoded] = array_pad(explode(':', $pair, 2), 2, null);
            if (! preg_match(self::KEK_ID, $id) || isset($keys[$id]) || self::decode($encoded, 32) === null) {
                throw new InvalidArgumentException('HLS_KEKS requires unique lowercase alphanumeric IDs (1–16 characters) and base64-encoded 32-byte keys.');
            }
            $keys[$id] = $encoded;
        }

        return $keys;
    }

    private static function decode(#[SensitiveParameter] mixed $encoded, int $size): ?string
    {
        $bytes = is_string($encoded) ? base64_decode($encoded, true) : false;

        return is_string($bytes) && strlen($bytes) === $size && base64_encode($bytes) === $encoded ? $bytes : null;
    }

    /** Fetch only bounded objects. The bucket may contain malformed or incomplete output. */
    public function read(string $contentId, string $path, int $limit): ?string
    {
        if (! preg_match('/^[a-z][a-z0-9]{0,15}:[A-Za-z0-9._-]{1,128}$/D', $contentId)) {
            return null;
        }

        $stream = $this->storage->readStream(config('media.hls_disk'), "by-id/{$contentId}/{$path}");
        if (! is_resource($stream)) {
            return null;
        }
        try {
            $bytes = stream_get_contents($stream, $limit + 1);

            return is_string($bytes) && strlen($bytes) <= $limit ? $bytes : null;
        } finally {
            fclose($stream);
        }
    }

    /** Operator checks read the actual object and never populate or consult application caches. */
    public function unwrap(string $contentId, string $dkId, bool $readOnly = false, ?string $expectedKek = null): ?string
    {
        if (! preg_match(self::DATA_ID, $dkId)) {
            return null;
        }
        $cacheKey = 'hls-wrapped:'.hash('sha256', $contentId.'|'.$dkId);
        $cached = $readOnly ? null : Cache::get($cacheKey);
        $json = $cached ?? $this->read($contentId, "keys/{$dkId}.json", 4096);
        $envelope = json_decode((string) $json, true, 4);
        $kekId = $envelope['kek'] ?? null;
        $validId = is_string($kekId) && preg_match(self::KEK_ID, $kekId);
        $kek = $validId ? self::decode(config('media.hls_keks')[$kekId] ?? null, 32) : null;
        $nonce = self::decode($envelope['nonce'] ?? null, 12);
        $sealed = self::decode($envelope['ct'] ?? null, 32);
        if ($kek !== null && $nonce !== null && $sealed !== null
            && ($envelope['v'] ?? null) === 1 && ($envelope['alg'] ?? null) === 'A256GCM'
            && ($expectedKek === null || $kekId === $expectedKek)) {
            $key = openssl_decrypt(substr($sealed, 0, 16), 'aes-256-gcm', $kek, OPENSSL_RAW_DATA, $nonce,
                substr($sealed, 16), $contentId.'|'.$dkId);
            if (is_string($key) && strlen($key) === 16) {
                if (! $readOnly && $cached === null) {
                    Cache::put($cacheKey, $json, 60);
                }

                return $key;
            }
        }

        // A KEK rotation may have replaced the envelope during its cache lifetime.
        if ($cached !== null) {
            Cache::forget($cacheKey);

            $fresh = $this->unwrap($contentId, $dkId, true);
            if ($fresh !== null) {
                return $fresh;
            }
        }
        $label = $validId ? $kekId : 'unknown';
        if (! $readOnly && Cache::add('hls-key-failure:'.hash('sha256', $contentId.'|'.$label), true, now()->addDay())) {
            Log::error('HLS data key unavailable.', ['content_id' => $contentId, 'kek_id' => $label]);
        }

        return null;
    }
}
