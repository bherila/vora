<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Models\Media;
use Illuminate\Support\LazyCollection;

/**
 * Operator checks never resolve or refresh a media row. Read directly from
 * the bucket to test even a just-rotated key, without touching the cache.
 */
final class HlsInspection
{
    private const MANIFEST_LIMIT = 2 * 1024 * 1024;

    private const SEGMENT_LIMIT = 32 * 1024 * 1024;

    public function __construct(private readonly HlsService $hls, private readonly HlsKeys $keys) {}

    /** @return LazyCollection<int, Media> */
    public function sample(string $limit, ?string $ulid = null): LazyCollection
    {
        if (! ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 500) {
            throw new \InvalidArgumentException('Use --limit between 1 and 500.');
        }

        return Media::withTrashed()->where('type', MediaType::Video)->whereNotNull('hls_content_id')
            ->when($ulid !== null, fn ($query) => $query->where('ulid', $ulid))
            ->orderByDesc('id')->limit((int) $limit)->cursor();
    }

    /** @return array{method: string, kek?: string, dk?: string} */
    public function metadata(Media $media): array
    {
        $json = $this->keys->read($media->hls_content_id, 'metadata.json', self::MANIFEST_LIMIT);
        $data = json_decode((string) $json, true);
        if (! is_array($data)) {
            return ['method' => 'unreadable'];
        }
        if (! array_key_exists('encryption', $data)) {
            return ['method' => 'unknown'];
        }
        $info = $data['encryption'];
        if (($info['method'] ?? null) === 'NONE') {
            return ['method' => 'plain'];
        }
        if (($info['method'] ?? null) === 'AES-128'
            && is_string($info['kek'] ?? null) && preg_match(HlsKeys::KEK_ID, $info['kek'])
            && is_string($info['dk'] ?? null) && preg_match(HlsKeys::DATA_ID, $info['dk'])) {
            return ['method' => 'encrypted', 'kek' => $info['kek'], 'dk' => $info['dk']];
        }

        return ['method' => 'unreadable'];
    }

    /** @return array<string, bool> rendition playlist => verified */
    public function verify(Media $media): array
    {
        $master = $this->keys->read($media->hls_content_id, 'master.m3u8', self::MANIFEST_LIMIT);
        if ($master === null || ! str_starts_with($master, '#EXTM3U')) {
            return [];
        }
        $results = [];
        foreach (explode("\n", $master) as $line) {
            $path = trim($line);
            if ($path === '' || str_starts_with($path, '#')) {
                continue;
            }
            if (count($results) >= 16 || ! $this->hls->isSafeRelativePath($path) || ! $this->hls->isManifestPath($path)
                || strlen($path) > 255 || isset($results[$path])) {
                return [];
            }
            $results[$path] = $this->verifyRendition($media, $path);
        }

        return $results;
    }

    private function verifyRendition(Media $media, string $path): bool
    {
        $playlist = $this->keys->read($media->hls_content_id, $path, self::MANIFEST_LIMIT);
        if ($playlist === null || ! str_starts_with($playlist, '#EXTM3U')) {
            return false;
        }
        $prefix = dirname($path).'/';
        $key = $iv = $init = null;
        foreach (explode("\n", $playlist) as $line) {
            $line = trim($line);
            if (str_starts_with($line, '#EXT-X-KEY:')) {
                if ($init !== null || $key !== null
                    || ! preg_match('/^#EXT-X-KEY:METHOD=AES-128,URI="([^"]+)",IV=0x([a-fA-F0-9]{32})$/D', $line, $match)
                    || ($dkId = $this->hls->keyId($prefix.$match[1])) === null) {
                    return false;
                }
                $iv = hex2bin($match[2]);
                $key = $this->hls->dataKey($media, $dkId, readOnly: true);
                if ($key === null) {
                    return false;
                }
            } elseif (preg_match('/^#EXT-X-MAP:URI="([^"]+)"/', $line, $match)) {
                $init = $match[1];
            } elseif ($line !== '' && ! str_starts_with($line, '#')) {
                return $init !== null && $key !== null
                    && $this->hasBox($media, $prefix.$init, $key, $iv, 'ftyp')
                    && $this->hasBox($media, $prefix.$line, $key, $iv, 'moof');
            }
        }

        return false;
    }

    /** ffmpeg may place styp and sidx ahead of moof. Walk top-level boxes only. */
    private function hasBox(Media $media, string $path, #[\SensitiveParameter] string $key, string $iv, string $type): bool
    {
        if (! $this->hls->isSafeRelativePath($path) || ! preg_match('/\.(mp4|m4s)$/D', $path)) {
            return false;
        }
        $ciphertext = $this->keys->read($media->hls_content_id, $path, self::SEGMENT_LIMIT);
        if ($ciphertext === null) {
            return false;
        }
        $bytes = openssl_decrypt($ciphertext, 'aes-128-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($bytes === false) {
            return false;
        }
        $length = strlen($bytes);
        for ($pos = 0; $pos + 8 <= $length; $pos += $size) {
            $size = unpack('N', $bytes, $pos)[1];
            if ($size < 8 || $pos + $size > $length) {
                return false;
            }
            if (substr($bytes, $pos + 4, 4) === $type) {
                return true;
            }
        }

        return false;
    }
}
