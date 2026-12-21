<?php

namespace App\Console\Commands;

use App\Models\MediaAccessEvent;
use App\Models\MediaPlaybackAuditLog;
use App\Support\LogRetention;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Deletes who-did-what records past their retention: media access events
 * (names, for admins) and the playback security trail (with IP addresses).
 * Per-item daily counts hold no personal data and are kept.
 */
class PruneMediaAccessLogs extends Command
{
    protected $signature = 'media:prune-access-logs {--dry-run : Report what would be deleted without deleting}';

    protected $description = 'Delete media access events and playback audit logs past their retention';

    public function handle(): int
    {
        $targets = [
            'media access events' => [MediaAccessEvent::query(), 'media.access_log.retention_days'],
            'playback audit logs' => [MediaPlaybackAuditLog::query(), 'media.access_log.playback_audit_retention_days'],
        ];
        foreach ($targets as $label => [$query, $setting]) {
            $days = LogRetention::days(config($setting));
            if ($days === null) {
                $this->info("Keeping all {$label}: {$setting} is off.");

                continue;
            }
            $old = LogRetention::expired($query, $days, ['user_id']);
            if ($this->option('dry-run')) {
                $this->info(sprintf('Would delete %d %s older than %d days.', $old->count(), $label, $days));

                continue;
            }
            $deleted = LogRetention::inBatches($old, static fn (Builder $rows): int => $rows->delete());
            $this->info(sprintf('Deleted %d %s older than %d days.', $deleted, $label, $days));
        }

        return self::SUCCESS;
    }
}
