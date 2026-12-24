<?php

namespace App\Services\Media\Backup;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Whether the backup is set up and has recently completed, and the alerts when
 * it hasn't. State is kept in small files on the `local` disk, which deploys
 * leave alone, rather than in the cache, which gets cleared. /up does not
 * report an overdue backup: deployments check it, and must not depend on this.
 */
final class BackupMonitor
{
    /** An unresolved problem is alerted again this often, not on every run. */
    private const REPEAT_ALERT_HOURS = 24;

    public function enabled(): bool
    {
        return (bool) config('media.backup.enabled');
    }

    /**
     * What stops the backup from being usable, in terms of the settings to fix.
     *
     * @return list<string>
     */
    public function configurationProblems(): array
    {
        $destination = (array) config('filesystems.disks.'.config('media.backup.disk'));
        $problems = [];

        foreach (['bucket' => 'BUCKET', 'region' => 'REGION', 'key' => 'ACCESS_KEY_ID', 'secret' => 'SECRET_ACCESS_KEY'] as $setting => $name) {
            if (blank($destination[$setting] ?? null)) {
                $problems[] = "MEDIA_BACKUP_{$name} is not set.";
            }
        }

        // The same name is refused at any endpoint: one bucket can be reached
        // through several addresses, and a second one can be named freely.
        $names = [];
        foreach ([...self::sourceDisks(), (string) config('media.hls_disk'), (string) config('media.pdq_disk')] as $disk) {
            $names[] = mb_strtolower((string) config("filesystems.disks.{$disk}.bucket"));
        }
        if (filled($destination['bucket'] ?? null) && in_array(mb_strtolower((string) $destination['bucket']), $names, true)) {
            $problems[] = 'MEDIA_BACKUP_BUCKET has the same name as one of this site\'s media buckets. Use a different bucket.';
        }

        $channel = config('media.backup.alert_channel');
        if (filled($channel) && config("logging.channels.{$channel}") === null) {
            $problems[] = 'MEDIA_BACKUP_ALERT_CHANNEL is not a channel in config/logging.php.';
        }

        return $problems;
    }

    /** Whether any original is at the backup's address, so an account problem could lose both. */
    public function sharesProviderAccount(): bool
    {
        $endpoint = fn (string $disk): string => rtrim((string) config("filesystems.disks.{$disk}.endpoint"), '/');

        return in_array($endpoint((string) config('media.backup.disk')), array_map($endpoint, self::sourceDisks()), true);
    }

    /** @return list<string> the disks uploads are stored on */
    public static function sourceDisks(): array
    {
        return array_values(array_unique([...array_values((array) config('media.disks')), (string) config('media.thumbnail_disk')]));
    }

    public function recordSuccess(): void
    {
        $this->put('last-success', now()->toIso8601String());
        $this->resolve('run');
        $this->resolve('stale');
    }

    public function lastSuccess(): ?CarbonImmutable
    {
        return $this->time('last-success');
    }

    /** @return array<string, int> when each file ("<disk>/<key>") that is still not backed up last failed */
    public function failedFiles(): array
    {
        $files = json_decode((string) Storage::disk('local')->get($this->path('failed-files')), true);

        return is_array($files) ? array_filter($files, is_int(...)) : [];
    }

    /** @param array<string, int> $files */
    public function rememberFailedFiles(array $files): void
    {
        if ($files !== [] || $this->failedFiles() !== []) {
            $this->put('failed-files', json_encode($files, JSON_THROW_ON_ERROR | JSON_FORCE_OBJECT | JSON_UNESCAPED_SLASHES));
        }
    }

    /**
     * Why the newest complete backup is too old, or null when it is recent
     * enough. Until the first success, time counts from the first check.
     */
    public function staleReason(): ?string
    {
        $last = $this->lastSuccess();
        $since = $last ?? $this->time('first-checked');
        if ($since === null) {
            $this->put('first-checked', now()->toIso8601String());

            return null;
        }

        $hours = (int) config('media.backup.max_age_hours');
        if ($since->gt(now()->subHours($hours))) {
            return null;
        }

        return $last === null
            ? "No media backup has completed in the {$hours} hours since it was turned on."
            : "No media backup has completed for {$hours} hours. The last one was at {$last->toDateTimeString()} UTC.";
    }

    /**
     * Send an alert to the default log and the configured alert channel,
     * unless the same kind went out recently and is still unresolved.
     */
    public function alert(string $kind, string $message): void
    {
        $sent = $this->time("alerted-{$kind}");
        if ($sent !== null && $sent->gt(now()->subHours(self::REPEAT_ALERT_HOURS))) {
            return;
        }

        if ($this->send($message)) {
            $this->put("alerted-{$kind}", now()->toIso8601String());
        }
    }

    /** The problem is over, so the next one of this kind alerts at once. */
    public function resolve(string $kind): void
    {
        if ($this->time("alerted-{$kind}") !== null) {
            $this->put("alerted-{$kind}", '');
        }
    }

    /** @return bool whether every channel took it (not whether anyone reads it) */
    public function send(string $message): bool
    {
        $delivered = true;
        foreach ($this->alertChannels() as $channel) {
            try {
                Log::channel($channel)->critical($message);
            } catch (Throwable $e) {
                $delivered = false;
                error_log("Media backup alert could not be sent to log channel [{$channel}]: ".class_basename($e));
            }
        }

        return $delivered;
    }

    /** @return list<string> */
    public function alertChannels(): array
    {
        return array_values(array_unique(array_filter([
            (string) config('logging.default'),
            (string) config('media.backup.alert_channel'),
        ])));
    }

    private function time(string $name): ?CarbonImmutable
    {
        try {
            $value = Storage::disk('local')->get($this->path($name));

            return blank($value) ? null : CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function put(string $name, string $value): void
    {
        if (! Storage::disk('local')->put($this->path($name), $value)) {
            throw new BackupException('Could not write the backup state under storage/app/private.');
        }
    }

    private function path(string $name): string
    {
        return "media-backup/{$name}";
    }
}
