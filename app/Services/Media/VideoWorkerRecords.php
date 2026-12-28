<?php

namespace App\Services\Media;

use App\Services\FileStorageService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * What the video transcoder and the image worker leave in their output buckets
 * about work that is not finished (s3-hls-transcoder's docs/INTEGRATION.md):
 *
 * - `status/<worker>.json`: whether the worker runs, and on what;
 * - `errors/<source-key>.json`: a source that failed;
 * - `cloud-jobs/<id>/`: a video being encoded in the cloud.
 *
 * Pages read the cached copy (read()) and never wait on storage. refresh()
 * reads the buckets: after the response while an administrator has Media
 * processing open, and every five minutes from the schedule. Everything it
 * does is bounded, by MAX_* and by BUDGET_SECONDS.
 *
 * @phpstan-type Worker array{state: string, updated_at: string, version: string, sweep_seconds: ?int, max_attempts: ?int, current_key: ?string, current_since: ?string}
 * @phpstan-type Failure array{attempts: int, error: string, failed_at: ?string, version: string, stamp: string}
 * @phpstan-type CloudJob array{state: 'waiting'|'encoding'|'interrupted'|'finishing', since: ?string}
 * @phpstan-type Records array{read_at: ?string, failed: bool, transcoder: ?Worker, image_worker: ?Worker, failures: array<string, Failure>, cloud: array<string, CloudJob>}
 */
class VideoWorkerRecords
{
    /** While the page is open, storage is read at most this often. */
    public const FRESH_SECONDS = 15;

    private const CACHE_KEY = 'media:video-worker-records';

    /** Stop starting new reads after this long. */
    private const BUDGET_SECONDS = 15;

    /** Failure records listed: videos deleted since keep theirs. */
    private const MAX_LISTED = 5000;

    /** Failure records read in one refresh; the next one goes on from there. */
    private const MAX_FAILURES_READ = 100;

    private const MAX_CLOUD_JOBS = 50;

    /** A larger object is not one of these records. */
    private const MAX_RECORD_BYTES = 65_536;

    private const MAX_ERROR_CHARACTERS = 2000;

    private const EMPTY = ['read_at' => null, 'failed' => false, 'transcoder' => null, 'image_worker' => null, 'failures' => [], 'cloud' => []];

    public function __construct(private readonly FileStorageService $storage) {}

    public function disk(): string
    {
        return (string) config('media.hls_disk', 'hls');
    }

    /** Whether videos are transcoded on this site at all. */
    public function configured(): bool
    {
        return (string) config('filesystems.disks.'.$this->disk().'.bucket', '') !== '';
    }

    /**
     * The records as last read. `failed` is true when that read failed, and
     * the rest is then from the last one that did not.
     *
     * @return Records
     */
    public function read(): array
    {
        $records = Cache::get(self::CACHE_KEY);

        return is_array($records) ? $records + self::EMPTY : self::EMPTY;
    }

    /** True for one caller each FRESH_SECONDS: the one that should refresh(). */
    public function claimRefresh(): bool
    {
        return $this->configured() && Cache::add(self::CACHE_KEY.':claimed', true, self::FRESH_SECONDS);
    }

    /**
     * @param  list<string>  $sourceKeys  the unfinished videos' keys: only their failures matter
     */
    public function refresh(array $sourceKeys): void
    {
        if (! $this->configured()) {
            return;
        }
        $lock = Cache::lock(self::CACHE_KEY.':lock', self::BUDGET_SECONDS * 4);
        if (! $lock->get()) {
            return;
        }
        $previous = $this->read();
        try {
            $deadline = microtime(true) + self::BUDGET_SECONDS;
            $records = [
                'read_at' => now()->toIso8601String(),
                'failed' => false,
                'transcoder' => $this->worker($this->disk(), 'transcoder'),
                'image_worker' => $this->worker((string) config('media.pdq_disk', 'hls'), 'imagehasher'),
                'failures' => $this->failures($sourceKeys, $previous['failures'], $deadline),
                'cloud' => $this->cloudJobs($deadline),
            ];
        } catch (\Throwable $e) {
            report($e);
            $records = ['failed' => true] + $previous;
        } finally {
            $lock->release();
        }
        Cache::forever(self::CACHE_KEY, $records);
    }

    /** Delete a source's failure record, so that the transcoder tries it again. */
    public function forgetFailure(string $sourceKey): void
    {
        if (! $this->configured()) {
            return;
        }
        if (! $this->storage->deleteFile($this->disk(), $this->failureKey($sourceKey))) {
            throw new \RuntimeException('The failure record could not be deleted.');
        }
        $records = $this->read();
        unset($records['failures'][$sourceKey]);
        Cache::forever(self::CACHE_KEY, $records);
    }

    private function failureKey(string $sourceKey): string
    {
        return "errors/{$sourceKey}.json";
    }

    /** @return Worker|null */
    private function worker(string $disk, string $name): ?array
    {
        if ((string) config("filesystems.disks.{$disk}.bucket", '') === '') {
            return null;
        }
        $status = $this->json($disk, "status/{$name}.json");
        $updatedAt = self::time($status['updatedAt'] ?? null);
        if ($updatedAt === null) {
            return null;
        }
        $current = is_array($status['current'] ?? null) ? $status['current'] : [];

        return [
            'state' => ($status['state'] ?? null) === 'running' ? 'running' : 'idle',
            'updated_at' => $updatedAt,
            'version' => self::text($status['encoderVersion'] ?? null, 40),
            'sweep_seconds' => self::positive($status['sweepSeconds'] ?? null),
            'max_attempts' => self::positive($status['maxAttempts'] ?? null),
            'current_key' => is_string($current['sourceKey'] ?? null) ? $current['sourceKey'] : null,
            'current_since' => self::time($current['startedAt'] ?? null),
        ];
    }

    /**
     * @param  list<string>  $sourceKeys
     * @param  array<string, Failure>  $known
     * @return array<string, Failure>
     */
    private function failures(array $sourceKeys, array $known, float $deadline): array
    {
        if ($sourceKeys === []) {
            return [];
        }
        $wanted = [];
        foreach ($sourceKeys as $sourceKey) {
            $wanted[$this->failureKey($sourceKey)] = $sourceKey;
        }

        $failures = [];
        $read = 0;
        foreach ($this->storage->listObjects($this->disk(), 'errors/', self::MAX_LISTED) as $object) {
            $sourceKey = $wanted[$object['key']] ?? null;
            if ($sourceKey === null || $object['size'] > self::MAX_RECORD_BYTES) {
                continue;
            }
            // A record is replaced at every failure, so an unchanged one is not read again.
            $stamp = $object['last_modified'].':'.$object['size'];
            $before = $known[$sourceKey] ?? null;
            if ($before !== null && ($before['stamp'] === $stamp || $read >= self::MAX_FAILURES_READ || microtime(true) >= $deadline)) {
                $failures[$sourceKey] = $before;

                continue;
            }
            if ($read >= self::MAX_FAILURES_READ || microtime(true) >= $deadline) {
                continue;
            }
            $read++;
            $record = $this->json($this->disk(), $object['key']);
            if ($record === null) {
                continue;
            }
            $failures[$sourceKey] = [
                'attempts' => self::positive($record['attempts'] ?? null) ?? 1,
                'error' => self::text($record['error'] ?? null, self::MAX_ERROR_CHARACTERS),
                'failed_at' => self::time($record['failedAt'] ?? null),
                'version' => self::text($record['encoderVersion'] ?? null, 40),
                'stamp' => $stamp,
            ];
        }

        return $failures;
    }

    /** @return array<string, CloudJob> */
    private function cloudJobs(float $deadline): array
    {
        $files = [];
        foreach ($this->storage->listObjects($this->disk(), 'cloud-jobs/', self::MAX_CLOUD_JOBS * 4) as $object) {
            if (preg_match('#^cloud-jobs/([0-9a-f]{32})/(job|claim|upload|result)\.json$#', $object['key'], $match) === 1) {
                $files[$match[1]][$match[2]] = $object['key'];
            }
        }

        $jobs = [];
        foreach ($files as $keys) {
            if (! isset($keys['job']) || microtime(true) >= $deadline) {
                continue;
            }
            $job = $this->json($this->disk(), $keys['job']);
            $sourceKey = $job['sourceKey'] ?? null;
            // A job kept with hostOnly set says that the cloud gave this video up.
            if (! is_string($sourceKey) || self::text($job['hostOnly'] ?? null, 10) !== '') {
                continue;
            }
            $since = self::time($job['dispatchedAt'] ?? null);
            if (isset($keys['result'])) {
                $jobs[$sourceKey] = ['state' => 'finishing', 'since' => $since];

                continue;
            }
            $claim = isset($keys['claim']) ? $this->json($this->disk(), $keys['claim']) : null;
            $claimedAt = self::time($claim['startedAt'] ?? null);
            // Its encoder extends this while it runs, counted from startedAt.
            $ttl = $claim['lockTtlSeconds'] ?? null;
            $jobs[$sourceKey] = ['state' => match (true) {
                $claimedAt === null => 'waiting',
                // The machine is gone. Another may take the job over, and the
                // server encodes the video if none does: it has not failed.
                is_numeric($ttl) && Carbon::parse($claimedAt)->addSeconds((int) $ttl)->isPast() => 'interrupted',
                default => 'encoding',
            }, 'since' => $claimedAt ?? $since];
        }

        return $jobs;
    }

    /** @return array<string, mixed>|null */
    private function json(string $disk, string $key): ?array
    {
        $decoded = json_decode((string) $this->storage->get($disk, $key), true);

        return is_array($decoded) ? $decoded : null;
    }

    private static function positive(mixed $value): ?int
    {
        return is_int($value) && $value > 0 && $value < 100_000_000 ? $value : null;
    }

    private static function text(mixed $value, int $characters): string
    {
        return is_string($value) ? mb_substr(mb_scrub($value), 0, $characters) : '';
    }

    private static function time(mixed $value): ?string
    {
        if (! is_string($value) || strlen($value) > 40) {
            return null;
        }
        try {
            return Carbon::parse($value)->toIso8601String();
        } catch (\Throwable) {
            return null;
        }
    }
}
