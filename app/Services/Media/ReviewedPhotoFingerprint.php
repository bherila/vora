<?php

namespace App\Services\Media;

use App\Enums\MediaType;
use App\Models\Media;
use App\Services\Events\LocalPhoto;
use App\Services\FileStorageService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/** Read only the immutable reviewed original, outside all requests and locks. */
final class ReviewedPhotoFingerprint
{
    public function __construct(private readonly FileStorageService $storage) {}

    public function verify(Media $media): void
    {
        $key = $media->reviewed_object_key;
        if ($key === null) {
            return;
        }
        $facts = $this->measure($media, $key);
        DB::transaction(function () use ($media, $key, $facts): void {
            $current = Media::query()->whereKey($media->id)->lockForUpdate()->first();
            if ($current === null || $current->reviewed_object_key !== $key || $current->disk !== $media->disk || $current->version_sha256 !== null) {
                return;
            }
            $current->forceFill(['version_attempted_at' => now(), ...$facts])->save();
        });
    }

    /** @return array<string, mixed> */
    private function measure(Media $media, string $key): array
    {
        return $this->read($media, $key, static function (string $path): array {
            $facts = ['version_sha256' => LocalPhoto::hash($path)];
            $mime = LocalPhoto::mimeType($path);
            if ($mime !== null && extension_loaded('gd')) {
                try {
                    $facts += LocalPhoto::fingerprint($path, $mime);
                } catch (RuntimeException) {
                    // Outside the bounded decoder's limits. Exact matches only.
                }
            }

            return $facts;
        }) ?? [];
    }

    /** @template T
     * @param  callable(string): T  $consume
     * @return T|null
     */
    public function read(Media $media, string $key, callable $consume): mixed
    {
        $stream = $this->storage->readStream($media->disk, $key);
        if (! is_resource($stream)) {
            return null;
        }
        $temporary = tmpfile();
        try {
            if ($temporary === false) {
                return null;
            }
            $limit = MediaType::Photo->maxBytes();
            $size = stream_copy_to_stream($stream, $temporary, $limit + 1);
            if ($size === false || $size < 1 || $size > $limit || $size !== (int) $media->size_bytes) {
                return null;
            }
            $path = stream_get_meta_data($temporary)['uri'];

            return $consume($path);
        } finally {
            fclose($stream);
            if (is_resource($temporary)) {
                fclose($temporary);
            }
        }
    }
}
