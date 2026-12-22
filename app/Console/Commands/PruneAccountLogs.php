<?php

namespace App\Console\Commands;

use App\Models\BlockAuditLog;
use App\Models\FollowRequestAuditLog;
use App\Models\PrivacyAuditLog;
use App\Support\LogRetention;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

/**
 * Applies retention to what people did with their own accounts: privacy, block and follow
 * request history. Only privacy changes record a network address and browser.
 */
class PruneAccountLogs extends Command
{
    protected $signature = 'accounts:prune-logs {--dry-run : Report what would change without changing it}';

    protected $description = 'Delete privacy, block and follow request history past its retention, and clear network details sooner';

    public function handle(): int
    {
        $keep = LogRetention::days(config('logging.account_history.retention_days'));
        $identify = LogRetention::days(config('logging.account_history.network_retention_days'));

        if ($keep !== null) {
            foreach ([
                'privacy changes' => [PrivacyAuditLog::query(), ['user_id']],
                'block changes' => [BlockAuditLog::query(), ['actor_id', 'blocker_id', 'blocked_user_id']],
                'follow request changes' => [FollowRequestAuditLog::query(), ['actor_id', 'requester_id', 'recipient_id']],
            ] as $label => [$query, $accounts]) {
                $this->apply('delete', $label, $keep, LogRetention::expired($query, $keep, $accounts), static fn (Builder $rows): int => $rows->delete());
            }
        }
        if ($identify !== null) {
            $identifying = PrivacyAuditLog::query()
                ->where(static fn (Builder $row) => $row->whereNotNull('ip_address')->orWhereNotNull('user_agent'));
            $this->apply('clear network details from', 'privacy changes', $identify, LogRetention::expired($identifying, $identify, ['user_id']),
                static fn (Builder $rows): int => $rows->toBase()->update(PrivacyAuditLog::NO_NETWORK_DETAILS));
        }

        return self::SUCCESS;
    }

    /** @param \Closure(Builder<*>): int $change */
    private function apply(string $verb, string $label, int $days, Builder $old, \Closure $change): void
    {
        $this->info($this->option('dry-run')
            ? sprintf('Would %s %d %s older than %d days.', $verb, $old->count(), $label, $days)
            : sprintf('%s: %d %s older than %d days.', ucfirst($verb), LogRetention::inBatches($old, $change), $label, $days));
    }
}
