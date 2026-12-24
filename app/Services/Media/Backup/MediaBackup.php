<?php

namespace App\Services\Media\Backup;

use App\Models\MediaObject;
use Aws\Exception\AwsException;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\Utils;
use Throwable;

/**
 * One backup run: write the list of uploads, then copy every stored file that
 * has no verified copy yet. A run deletes nothing, and writes a file again only
 * when its copy is missing, damaged or was never verified.
 */
final class MediaBackup
{
    /** A list is written when it changed, and at least this often. */
    private const LIST_EVERY_HOURS = 24;

    /** Give up on this run after so many failures in a row. */
    private const MAX_CONSECUTIVE_FAILURES = 5;

    public function __construct(
        private readonly BackupMonitor $monitor,
        private readonly StoredUploads $uploads,
    ) {}

    /**
     * @return array{copied: int, copied_bytes: int, already_safe: int, remaining: int, missing: int, listed: ?int, failures: list<string>}
     */
    public function run(int $maxMinutes): array
    {
        $deadline = now()->addMinutes($maxMinutes);
        $backup = BackupBucket::open((string) config('media.backup.disk'));
        $result = ['copied' => 0, 'copied_bytes' => 0, 'already_safe' => 0, 'remaining' => 0, 'missing' => 0, 'listed' => null, 'failures' => []];

        // The list first: it is small, and every run should have it even if
        // the files take several runs to catch up.
        try {
            $result['listed'] = $this->backUpList($backup);
        } catch (Throwable $e) {
            $result['failures'][] = 'List of uploads: '.BackupException::describe($e);
        }

        $receipts = $copies = [];
        foreach ($backup->list(BackupLayout::RECEIPTS) as $name => $_) {
            $receipts[$name] = true;
        }
        foreach ($backup->list(BackupLayout::MEDIA) as $name => $object) {
            $copies[$name] = $object['size'];
        }
        $wanted = $this->uploads->keys();
        if ($wanted === [] && ($unexplained = $this->uploads->neverDeleted($this->originals(array_keys($receipts)))) > 0) {
            $result['failures'][] = "The database lists no uploads, but the backup has {$unexplained} file(s) that were never deleted here. Check that it is the right database and has not been emptied.";
        }

        $sources = $queue = $missing = [];
        foreach ($wanted as $disk => $keys) {
            $sources[$disk] = BackupBucket::open($disk);
            $present = $this->uploads->present($sources[$disk], $keys);
            $missing[$disk] = array_diff_key($keys, $present);
            foreach ($present as $key => $object) {
                $key = (string) $key;
                $copyId = BackupLayout::copyId($object['etag'], $object['size']);
                if (isset($receipts[BackupLayout::receipt($disk, $key, $copyId)])
                    && ($copies[BackupLayout::media($disk, $key, $copyId)] ?? null) === $object['size']) {
                    $result['already_safe']++;
                } else {
                    $queue[] = [$disk, $key, $object];
                }
            }
        }
        $result['missing'] = $this->alertMissing($missing);
        unset($receipts, $copies, $wanted, $missing);

        // Smallest first, so a huge video cannot hold up the rest. Files that
        // failed before go last, the longest untried of them first, so a few
        // bad ones cannot use up every run.
        $queued = [];
        foreach ($queue as [$disk, $key]) {
            $queued["{$disk}/{$key}"] = true;
        }
        $failed = array_intersect_key($this->monitor->failedFiles(), $queued);
        unset($queued);
        usort($queue, fn (array $a, array $b): int => [$failed["{$a[0]}/{$a[1]}"] ?? 0, $a[2]['size']] <=> [$failed["{$b[0]}/{$b[1]}"] ?? 0, $b[2]['size']]);
        $result['remaining'] = count($queue);
        $consecutiveFailures = 0;

        foreach ($queue as [$disk, $key, $object]) {
            try {
                if ($this->copy($sources[$disk], $backup, $disk, $key, $object)) {
                    $result['copied']++;
                    $result['copied_bytes'] += $object['size'];
                }
                $result['remaining']--;
                $consecutiveFailures = 0;
                unset($failed["{$disk}/{$key}"]);
            } catch (Throwable $e) {
                // 412: replaced since it was listed. The next run copies it.
                if (! $e instanceof AwsException || $e->getStatusCode() !== 412) {
                    $result['failures'][] = "{$disk}/{$key}: ".BackupException::describe($e);
                    $failed["{$disk}/{$key}"] = now()->getTimestamp();
                    if (++$consecutiveFailures >= self::MAX_CONSECUTIVE_FAILURES) {
                        break;
                    }
                }
            }

            if (now()->gte($deadline)) {
                break;
            }
        }

        $this->monitor->rememberFailedFiles($failed);
        if ($result['failures'] === [] && $result['remaining'] === 0) {
            $this->monitor->recordSuccess();
        }

        return $result;
    }

    /**
     * @param  list<string>  $receipts
     * @return list<string> locators of the originals these belong to
     */
    private function originals(array $receipts): array
    {
        $locators = [];
        foreach ($receipts as $name) {
            if (($copy = BackupLayout::parse($name)) !== null) {
                $locators[MediaObject::locator($copy['disk'], $copy['key'])] = true;
            }
        }

        return array_keys($locators);
    }

    /**
     * @param  array{size: int, etag: string}  $listed
     * @return bool false when the original has been deleted since it was listed
     */
    private function copy(BackupBucket $source, BackupBucket $backup, string $disk, string $key, array $listed): bool
    {
        try {
            $original = $source->read($key, $listed['etag']);
        } catch (AwsException $e) {
            if ($e->getStatusCode() === 404) {
                return false;
            }

            throw $e;
        }

        if ($original['size'] !== $listed['size']) {
            throw new BackupException('Its size differs from the listing.');
        }

        $copyId = BackupLayout::copyId($listed['etag'], $listed['size']);
        $sha256 = $backup->write(
            BackupLayout::media($disk, $key, $copyId),
            $original['body'],
            $listed['size'],
            $original['content_type'],
            md5: $original['etag_is_md5'] ? $listed['etag'] : null,
        );

        $receipt = json_encode([
            'disk' => $disk,
            'key' => $key,
            'size' => $listed['size'],
            'sha256' => $sha256,
            'content_type' => $original['content_type'],
            'verified_at' => now()->toIso8601String(),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $backup->write(BackupLayout::receipt($disk, $key, $copyId), Utils::streamFor($receipt), strlen($receipt), 'application/json');

        return true;
    }

    private function backUpList(BackupBucket $backup): int
    {
        $list = $this->uploads->list();
        $earlier = array_values(array_filter(array_map(BackupLayout::parseList(...), array_keys(iterator_to_array($backup->list(BackupLayout::LISTS))))));
        // Named by time, so the storage lists them oldest first.
        $last = array_last($earlier);
        $now = CarbonImmutable::now();

        $keepDays = (int) config('media.backup.list_retention_days');
        if ($earlier !== [] && $earlier[0]['at']->lt($now->subDays($keepDays + 7))) {
            $this->monitor->alert('list-retention', "The media backup holds lists of uploads (names and emails) older than {$keepDays} days. Check the bucket's expiry rule for ".BackupLayout::LISTS.'.');
        } else {
            $this->monitor->resolve('list-retention');
        }

        // An empty list says nothing, and after a lost database it would hide
        // the one that says what the files are.
        if ($list['rows'] > 0 && ($last === null || $list['fingerprint'] !== $last['fingerprint'] || $last['at']->lt($now->subHours(self::LIST_EVERY_HOURS)))) {
            $backup->write(BackupLayout::list($now, $list['rows'], $list['fingerprint']), Utils::streamFor($list['content']), strlen($list['content']), 'application/gzip');
        }

        return $list['rows'];
    }

    /** @param array<string, array<string, true>> $missing files no listing had, by disk */
    private function alertMissing(array $missing): int
    {
        // Something deleted while the storage was being listed is not missing.
        $wanted = array_filter($missing) === [] ? [] : $this->uploads->keys();
        $count = 0;
        foreach ($missing as $disk => $keys) {
            $count += count(array_intersect_key($keys, $wanted[$disk] ?? []));
        }

        if ($count > 0) {
            $this->monitor->alert('originals-missing', "{$count} file(s) of finished uploads are not in storage. See which the backup can restore: php artisan media:backup-restore missing");
        } else {
            $this->monitor->resolve('originals-missing');
        }

        return $count;
    }
}
