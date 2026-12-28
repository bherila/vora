<?php

namespace App\Services;

use App\Models\MediaObject;
use App\Support\LengthBoundS3Signature;
use App\Support\SignedUrlWindow;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;

/**
 * Stateless wrapper around S3-compatible (R2) filesystem disks providing
 * presigned upload URLs, signed view/download URLs, and object operations.
 * The disk is passed per call so the service can be injected and mocked.
 * Bucket names come from the disk config, never from code.
 */
class FileStorageService
{
    protected function storage(string $disk): Filesystem
    {
        return Storage::disk($disk);
    }

    protected function bucket(string $disk): string
    {
        $bucket = config("filesystems.disks.{$disk}.bucket");

        if (empty($bucket)) {
            throw new \RuntimeException("Bucket is not configured for disk [{$disk}].");
        }

        return $bucket;
    }

    protected function s3Client(string $disk): S3Client
    {
        $storage = $this->storage($disk);

        if (! $storage instanceof AwsS3V3Adapter) {
            throw new \RuntimeException("Disk [{$disk}] does not support S3 object operations.");
        }

        return $storage->getClient();
    }

    /**
     * Generate a presigned URL the browser can PUT a file to directly, avoiding
     * server upload size limits. The content type and exact byte length are
     * signed, so storage rejects a body of any other size; the client must
     * send exactly the returned headers (the browser sets Content-Length
     * itself from the body).
     *
     * With $sha256Hex the digest is signed too, as `x-amz-checksum-sha256`:
     * storage then refuses a body whose bytes hash to anything else, so the
     * stored object is exactly the one the hash names. The header is among the
     * returned headers the browser must send.
     *
     * @return array{url: string, headers: array<string, string>}
     */
    public function getSignedUploadUrl(string $disk, string $key, string $contentType, int $contentLength, int $ttlMinutes = 30, ?string $sha256Hex = null): array
    {
        MediaObject::assertWritable($key);
        $args = [
            'Key' => $key,
            'ContentType' => $contentType,
            'ContentLength' => $contentLength,
        ];
        if ($sha256Hex !== null) {
            if (preg_match('/^[0-9a-f]{64}$/', $sha256Hex) !== 1) {
                throw new \InvalidArgumentException('A signed upload checksum must be a lowercase hex SHA-256.');
            }
            $args['ChecksumSHA256'] = base64_encode((string) hex2bin($sha256Hex));
        }

        return $this->presignWithSignedLength($disk, 'PutObject', $args, $ttlMinutes);
    }

    public function createMultipartUpload(string $disk, string $key, string $contentType): string
    {
        MediaObject::assertWritable($key);
        $result = $this->s3Client($disk)->createMultipartUpload([
            'Bucket' => $this->bucket($disk),
            'Key' => $key,
            'ContentType' => $contentType,
        ]);

        $uploadId = $result->get('UploadId');
        if (! is_string($uploadId) || $uploadId === '') {
            throw new \RuntimeException('Storage did not return a multipart upload id.');
        }

        return $uploadId;
    }

    /**
     * Presigned URL for one multipart part, bound to that part's exact length.
     *
     * @return array{url: string, headers: array<string, string>}
     */
    public function getSignedMultipartUploadPartUrl(string $disk, string $key, string $uploadId, int $partNumber, int $contentLength, int $ttlMinutes = 30): array
    {
        MediaObject::assertWritable($key);

        return $this->presignWithSignedLength($disk, 'UploadPart', [
            'Key' => $key,
            'UploadId' => $uploadId,
            'PartNumber' => $partNumber,
            'ContentLength' => $contentLength,
        ], $ttlMinutes);
    }

    /**
     * Presign an upload command with Content-Length (and Content-Type) among
     * the signed headers. Mirrors S3Client::createPresignedRequest, swapping in
     * a signer that doesn't strip those headers.
     *
     * @param  array<string, mixed>  $args
     * @return array{url: string, headers: array<string, string>}
     */
    private function presignWithSignedLength(string $disk, string $operation, array $args, int $ttlMinutes): array
    {
        $client = $this->s3Client($disk);
        $command = $client->getCommand($operation, ['Bucket' => $this->bucket($disk)] + $args);
        $command->getHandlerList()->remove('signer');
        $command->getHandlerList()->remove('s3.checksum');

        $signer = new LengthBoundS3Signature('s3', (string) $client->getRegion());
        $request = $signer->presign(
            \Aws\serialize($command),
            $client->getCredentials()->wait(),
            now()->addMinutes($ttlMinutes),
        );

        // Host and Content-Length are set by the browser, never by script.
        $headers = array_filter(
            $this->flattenHeaders($request->getHeaders()),
            fn (string $name): bool => ! in_array(strtolower($name), ['host', 'content-length'], true),
            ARRAY_FILTER_USE_KEY,
        );

        return ['url' => (string) $request->getUri(), 'headers' => $headers];
    }

    /**
     * @param  list<array{part_number: int, etag: string}>  $parts
     */
    public function completeMultipartUpload(string $disk, string $key, string $uploadId, array $parts): bool
    {
        MediaObject::assertWritable($key);
        $completed = collect($parts)
            ->sortBy('part_number')
            ->map(fn (array $part): array => [
                'PartNumber' => $part['part_number'],
                'ETag' => $part['etag'],
            ])
            ->values()
            ->all();

        $this->s3Client($disk)->completeMultipartUpload([
            'Bucket' => $this->bucket($disk),
            'Key' => $key,
            'UploadId' => $uploadId,
            'MultipartUpload' => ['Parts' => $completed],
        ]);

        return true;
    }

    public function abortMultipartUpload(string $disk, string $key, string $uploadId): bool
    {
        try {
            $this->s3Client($disk)->abortMultipartUpload([
                'Bucket' => $this->bucket($disk),
                'Key' => $key,
                'UploadId' => $uploadId,
            ]);
        } catch (S3Exception $error) {
            // An earlier abort survives a database rollback, for example when
            // discarding the next draft or starting a replacement session fails.
            if ($error->getAwsErrorCode() !== 'NoSuchUpload') {
                throw $error;
            }
        }

        return true;
    }

    public function copyFile(string $sourceDisk, string $sourceKey, string $targetDisk, string $targetKey, ?string $contentType = null): bool
    {
        MediaObject::assertWritable($targetKey);

        return $this->copy($sourceDisk, $sourceKey, $targetDisk, $targetKey, $contentType);
    }

    /** The verification worker holds a lock on its freshly reserved staging object. */
    public function copyOriginalOnce(string $sourceKey, MediaObject $target, string $contentType): bool
    {
        if (! str_starts_with($target->key, MediaObject::VERIFIED_PREFIX)
            || $target->kind !== 'original' || $target->sha256 !== null || $target->delete_after === null
            || $target->retired_at !== null || $target->put_until !== null
            || $this->storage($target->disk)->exists($target->key)) {
            throw new \LogicException('Expected a fresh verified object key.');
        }

        $storage = $this->storage($target->disk);

        return $storage instanceof AwsS3V3Adapter
            ? $this->copy($target->disk, $sourceKey, $target->disk, $target->key, $contentType)
            : $storage->copy($sourceKey, $target->key);
    }

    private function copy(string $sourceDisk, string $sourceKey, string $targetDisk, string $targetKey, ?string $contentType): bool
    {
        $source = $this->storage($sourceDisk);
        $target = $this->storage($targetDisk);

        if ($source instanceof AwsS3V3Adapter && $target instanceof AwsS3V3Adapter) {
            $options = [
                'Bucket' => $this->bucket($targetDisk),
                'Key' => $targetKey,
                'CopySource' => $this->bucket($sourceDisk).'/'.$sourceKey,
            ];

            if ($contentType !== null) {
                $options['ContentType'] = $contentType;
                $options['MetadataDirective'] = 'REPLACE';
            }

            $target->getClient()->copyObject($options);

            return true;
        }

        if (! $source->exists($sourceKey)) {
            return false;
        }

        return $target->put($targetKey, $source->get($sourceKey));
    }

    /**
     * Signed URL for viewing an object inline in the browser (img/video src).
     */
    public function getSignedViewUrl(string $disk, string $key, int $ttlMinutes = 60, ?string $contentType = null, bool $stable = false): string
    {
        if ($stable) {
            $window = SignedUrlWindow::at(now()->getTimestamp(), min(10_080, max(1, $ttlMinutes)) * 60);

            return $this->getStableViewUrl(
                $disk, $key, $window['signed_at'], $window['expires_at'],
                $contentType ?? 'application/octet-stream',
                'private, max-age='.($window['expires_at'] - $window['signed_at']),
            );
        }

        $options = [
            'Bucket' => $this->bucket($disk),
            'ResponseContentDisposition' => 'inline',
        ];

        if ($contentType !== null) {
            $options['ResponseContentType'] = $contentType;
        }

        return $this->storage($disk)->temporaryUrl($key, now()->addMinutes($ttlMinutes), $options);
    }

    /** Whether the disk can hand a browser a presigned URL for its objects. */
    public function providesDirectUrls(string $disk): bool
    {
        return $this->storage($disk) instanceof AwsS3V3Adapter;
    }

    /**
     * Presigned inline GET URL signed as of $signedAt rather than now, so every
     * request in the same time bucket gets the identical URL and the browser
     * can reuse the bytes it cached for it. The SigV4 presigner takes the
     * signing time as its `start_time` option; the URL is valid from then until
     * $expiresAt. Storage answers with the given Content-Type and
     * Cache-Control (`response-*` overrides).
     */
    public function getStableViewUrl(string $disk, string $key, int $signedAt, int $expiresAt, string $contentType, string $cacheControl): string
    {
        return $this->storage($disk)->temporaryUrl($key, Carbon::createFromTimestamp($expiresAt), [
            'Bucket' => $this->bucket($disk),
            'ResponseContentDisposition' => 'inline',
            'ResponseContentType' => $contentType,
            'ResponseCacheControl' => $cacheControl,
            'start_time' => $signedAt,
        ]);
    }

    /**
     * Signed URL that forces a download with the given filename.
     */
    public function getSignedDownloadUrl(string $disk, string $key, string $downloadFilename, int $ttlMinutes = 60): string
    {
        return $this->storage($disk)->temporaryUrl(
            $key,
            now()->addMinutes($ttlMinutes),
            [
                'Bucket' => $this->bucket($disk),
                'ResponseContentDisposition' => 'attachment; filename="'.addslashes($downloadFilename).'"',
            ],
        );
    }

    public function uploadFile(string $disk, UploadedFile $file, string $key): bool
    {
        MediaObject::assertWritable($key);

        return $this->storage($disk)->putFileAs(dirname($key), $file, basename($key)) !== false;
    }

    public function get(string $disk, string $key): ?string
    {
        $storage = $this->storage($disk);

        return $storage->exists($key) ? $storage->get($key) : null;
    }

    /**
     * @return resource|null
     */
    public function readStream(string $disk, string $key)
    {
        try {
            $stream = $this->storage($disk)->readStream($key);
        } catch (\Throwable) {
            return null;
        }

        return is_resource($stream) ? $stream : null;
    }

    /**
     * Write a small object from memory.
     */
    public function putString(string $disk, string $key, string $contents, string $contentType): bool
    {
        MediaObject::assertWritable($key);

        return $this->storage($disk)->put($key, $contents, ['ContentType' => $contentType]);
    }

    public function deleteFile(string $disk, string $key): bool
    {
        return $this->storage($disk)->delete($key);
    }

    public function deleteDirectory(string $disk, string $prefix): bool
    {
        return $this->storage($disk)->deleteDirectory($prefix);
    }

    /** Last-modified time as a Unix timestamp, or null when the object is missing. */
    public function lastModified(string $disk, string $key): ?int
    {
        try {
            return $this->storage($disk)->exists($key) ? $this->storage($disk)->lastModified($key) : null;
        } catch (\Exception) {
            return null;
        }
    }

    public function fileExists(string $disk, string $key): bool
    {
        return $this->storage($disk)->exists($key);
    }

    /**
     * Size, last-modified time and storage ETag of an object, from a single
     * HEAD on S3-compatible disks, or null when the object is missing or
     * unreadable. Other disks (local and faked ones) report an MD5 checksum in
     * place of the ETag, so callers can compare copies the same way.
     *
     * @return array{size: int, last_modified: ?int, etag: ?string}|null
     */
    public function objectMetadata(string $disk, string $key): ?array
    {
        $storage = $this->storage($disk);

        try {
            if ($storage instanceof AwsS3V3Adapter) {
                $attributes = $storage->getAdapter()->fileSize($key);
                $etag = $attributes->extraMetadata()['ETag'] ?? null;

                return [
                    'size' => (int) $attributes->fileSize(),
                    'last_modified' => $attributes->lastModified(),
                    'etag' => is_string($etag) && trim($etag, '"') !== '' ? trim($etag, '"') : null,
                ];
            }

            if (! $storage->exists($key)) {
                return null;
            }
            $checksum = $storage instanceof FilesystemAdapter ? $storage->checksum($key) : false;

            return [
                'size' => $storage->size($key),
                'last_modified' => $storage->lastModified($key),
                'etag' => is_string($checksum) ? $checksum : null,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Up to $limit objects under a prefix, in the disk's own order. A page of
     * results costs one request, and pages past the limit are never asked for.
     *
     * @return list<array{key: string, size: int, last_modified: ?int}>
     *
     * @throws FilesystemException when the disk cannot be listed
     */
    public function listObjects(string $disk, string $prefix, int $limit): array
    {
        $storage = $this->storage($disk);
        if (! $storage instanceof FilesystemAdapter) {
            throw new \RuntimeException("Disk [{$disk}] cannot be listed.");
        }

        $objects = [];
        foreach ($storage->getDriver()->listContents(rtrim($prefix, '/'), true) as $item) {
            if (count($objects) >= $limit) {
                break;
            }
            if ($item instanceof FileAttributes) {
                $objects[] = ['key' => $item->path(), 'size' => (int) $item->fileSize(), 'last_modified' => $item->lastModified()];
            }
        }

        return $objects;
    }

    public function getFileSize(string $disk, string $key): ?int
    {
        try {
            return $this->storage($disk)->size($key);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param  array<string, list<string>|string>  $headers
     * @return array<string, string>
     */
    private function flattenHeaders(array $headers): array
    {
        $flat = [];
        foreach ($headers as $name => $value) {
            $flat[$name] = is_array($value) ? implode(', ', $value) : $value;
        }

        return $flat;
    }
}
