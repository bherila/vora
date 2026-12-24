<?php

namespace App\Services\Media;

use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use Closure;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipStream\CompressionMethod;
use ZipStream\Stream\CallbackStreamWrapper;
use ZipStream\ZipStream;

class BulkDownloadArchive
{
    public const MAX_FILES = 50;

    public const MAX_BYTES = 2 * 1024 * 1024 * 1024;

    public const MAX_SECONDS = 1800;

    public function __construct(private readonly BulkTransferSelection $selection, private readonly FileStorageService $storage) {}

    /** @param list<string> $ulids @return list<array<string, mixed>> */
    public function preflight(User $user, string $source, array $ulids): array
    {
        abort_unless(count($ulids) > 0 && count($ulids) <= self::MAX_FILES, 422, __('Select between 1 and 50 files.'));
        $items = $this->selection->resolve($user, $source, $ulids);
        $entries = [];
        $bytes = 0;
        foreach ($items as $item) {
            $media = $item instanceof LibraryItem ? $item->media : $item;
            abort_unless($media instanceof Media && $media->isReady(), 404, __('Not found.'));
            if (isset($entries[$media->id])) {
                continue;
            }
            // A Live Photo is one item with two files: the still and its clip,
            // named alike so Photos can import them as a Live Photo again.
            $parts = ['original' => [$media->disk, $media->playbackObjectKey()]];
            if ($media->hasLiveClip()) {
                $parts['live'] = [(string) $media->live_disk, (string) $media->livePlaybackObjectKey()];
            }
            foreach ($parts as $part => [$disk, $key]) {
                $size = $this->storage->getFileSize($disk, $key);
                abort_unless($size !== null && $size > 0, 404, __('Not found.'));
                $bytes += $size;
                if ($bytes > self::MAX_BYTES) {
                    throw ValidationException::withMessages(['ulids' => __('ZIP downloads are limited to 50 files and 2 GiB total. Download larger videos individually.')]);
                }
                // Verify GET access to every original before returning a streamed
                // response. Keep at most one resource open and never read its body.
                $stream = $this->storage->readStream($disk, $key);
                abort_unless(is_resource($stream), 404, __('Not found.'));
                fclose($stream);
                $entries[$part === 'original' ? $media->id : $media->id.':live'] = [
                    'reference' => $item->ulid, 'media_id' => $media->id, 'part' => $part, 'disk' => $disk, 'key' => $key,
                    'size' => $size, 'name' => $this->filename($user, $media, $part), 'date' => $media->created_at?->toDateTimeImmutable(),
                ];
            }
        }

        return array_values($entries);
    }

    /**
     * A single-pass ZIP: no temporary archive, compression buffer, or whole-file
     * read. The PSR stream caps R2 reads at 64 KiB; ZipStream/PHP also reserves
     * a fixed 16 MiB fread buffer. Directory memory is bounded by MAX_FILES.
     * The callback is injectable for bounded-read tests.
     *
     * @param  list<array<string, mixed>>  $entries
     */
    public function write(User $user, string $source, array $entries, ?Closure $emit = null): void
    {
        $emit ??= static function (string $data): void {
            if (connection_aborted()) {
                throw new RuntimeException('Download disconnected.');
            }
            echo $data;
            if (! app()->runningUnitTests()) {
                if (ob_get_level() > 0) {
                    ob_flush();
                }
                flush();
            }
        };
        $deadline = hrtime(true) + self::MAX_SECONDS * 1_000_000_000;
        $output = CallbackStreamWrapper::open(static function (string $data) use ($emit, $deadline): void {
            if (hrtime(true) > $deadline) {
                throw new RuntimeException('Download time limit reached.');
            }
            $emit($data);
        });
        $log = app(MediaAccessLog::class);
        /** @var array<int, array{finish: Closure(int, bool): void, bytes: int}> $downloads */
        $downloads = [];
        try {
            $zip = new ZipStream(
                outputStream: $output, sendHttpHeaders: false, enableZip64: true,
                defaultEnableZeroHeader: true, defaultCompressionMethod: CompressionMethod::STORE,
            );
            foreach ($entries as $entry) {
                if (hrtime(true) > $deadline) {
                    throw new RuntimeException('Download time limit reached.');
                }
                $viewer = User::findOrFail($user->id);
                abort_unless($viewer->isActive() && $viewer->isApproved(), 404, __('Not found.'));
                $item = $this->selection->resolve($viewer, $source, [$entry['reference']])->first();
                $media = $item instanceof LibraryItem ? $item->media : $item;
                $live = ($entry['part'] ?? 'original') === 'live';
                abort_unless($media instanceof Media && $media->id === $entry['media_id']
                    && ($live ? $media->live_disk : $media->disk) === $entry['disk']
                    && ($live ? $media->livePlaybackObjectKey() : $media->playbackObjectKey()) === $entry['key']
                    && $this->storage->getFileSize($entry['disk'], $entry['key']) === $entry['size'], 404, __('Not found.'));
                $resource = $this->storage->readStream($entry['disk'], $entry['key']);
                abort_unless(is_resource($resource), 404, __('Not found.'));
                $metadata = stream_get_meta_data($resource);
                if (($metadata['wrapper_type'] ?? '') === 'http' || str_contains($metadata['stream_type'] ?? '', 'socket')) {
                    stream_set_timeout($resource, 30);
                }
                $stream = new BoundedDownloadStream(Utils::streamFor($resource));
                // One download per item; a Live Photo's clip adds its bytes to the still's.
                $download = $downloads[$media->id] ??= ['finish' => $log->downloadStarted($viewer, $media, MediaAccessLog::ARCHIVE_DOWNLOAD), 'bytes' => 0];
                try {
                    $zip->addFileFromPsr7Stream(
                        fileName: $entry['name'], stream: $stream, exactSize: $entry['size'],
                        lastModificationDateTime: $entry['date'],
                    );
                    $downloads[$media->id]['bytes'] += (int) $entry['size'];
                    ($download['finish'])($downloads[$media->id]['bytes'], true);
                } finally {
                    $stream->close();
                }
            }
            $zip->finish();
        } finally {
            fclose($output);
        }
    }

    /**
     * One streamed ZIP for the selection, without the bulk ticket: a single
     * Live Photo's download, whose two files cannot be one plain response.
     *
     * @param  list<string>  $ulids
     */
    public function response(User $user, string $source, array $ulids, string $filename): StreamedResponse
    {
        $entries = $this->preflight($user, $source, $ulids);

        return response()->streamDownload(function () use ($user, $source, $entries): void {
            try {
                $this->write($user, $source, $entries);
            } catch (\Throwable) {
                // Truncate rather than append an error page to a started ZIP.
                Log::warning('Live Photo download interrupted.');
            }
        }, $filename, [
            'Content-Type' => 'application/zip', 'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff', 'X-Accel-Buffering' => 'no',
        ]);
    }

    private function filename(User $user, Media $media, string $part = 'original'): string
    {
        $extension = $media->downloadExtension();
        if ($part === 'live') {
            // The clip shares the still's name, so Photos pairs them again.
            $liveExtension = strtolower(pathinfo((string) $media->live_object_key, PATHINFO_EXTENSION)) ?: 'mov';
            $still = $this->filename($user, $media);

            return substr($still, 0, (int) strrpos($still, '.')).'.'.($liveExtension === 'mov' ? 'MOV' : $liveExtension);
        }
        if ($media->user_id !== $user->id) {
            // Shared filenames can contain names/emails intentionally excluded
            // from visitor DTOs. Do not disclose them through ZIP metadata.
            return 'media-'.$media->ulid.'.'.$extension;
        }
        $name = basename(str_replace('\\', '/', $media->original_filename));
        $name = preg_replace('/[\x00-\x1f\x7f]/u', '', $name) ?? '';
        $stem = trim(pathinfo($name, PATHINFO_FILENAME), ' .');
        $stem = $stem !== '' ? Str::limit($stem, 150, '') : 'media';
        $rawExtension = pathinfo($name, PATHINFO_EXTENSION);
        $originalExtension = strtolower($rawExtension);
        $safeExtension = $originalExtension === $extension || ($extension === 'jpg' && $originalExtension === 'jpeg')
            || ($extension === 'heic' && $originalExtension === 'heif');

        // Per-media directories avoid overwriting two identically named files.
        return $media->ulid.'/'.$stem.'.'.($safeExtension ? $rawExtension : $extension);
    }
}
