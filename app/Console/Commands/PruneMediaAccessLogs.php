<?php

namespace App\Console\Commands;

use App\Models\MediaAccessEvent;
use App\Models\MediaPlaybackAuditLog;
use Illuminate\Console\Command;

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
            'media access events' => [MediaAccessEvent::query(), (int) config('media.access_log.retention_days')],
            'playback audit logs' => [MediaPlaybackAuditLog::query(), (int) config('media.access_log.playback_audit_retention_days')],
        ];
        foreach ($targets as $label => [$query, $days]) {
            $cutoff = now()->subDays(max(1, $days));
            $old = $query->where('created_at', '<', $cutoff);
            if ($this->option('dry-run')) {
                $this->info(sprintf('Would delete %d %s older than %d days.', $old->count(), $label, $days));

                continue;
            }
            $deleted = 0;
            // Small batches keep each delete short on a busy table.
            do {
                $batch = (clone $old)->limit(5000)->pluck('id');
                $deleted += $batch->isEmpty() ? 0 : $old->getModel()->newQuery()->whereKey($batch->all())->delete();
            } while ($batch->count() === 5000);
            $this->info(sprintf('Deleted %d %s older than %d days.', $deleted, $label, $days));
        }

        return self::SUCCESS;
    }
}
