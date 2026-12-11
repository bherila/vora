<?php

namespace App\Console\Commands;

use App\Enums\MediaDerivativeIssue;
use App\Enums\MediaDerivativeKind;
use App\Enums\MediaType;
use App\Services\Media\MediaDerivativeScanner;
use Illuminate\Console\Command;

/**
 * How many media items have a missing or bad thumbnail, by reason, and how
 * many of them the admin rebuild tool can fix (docs/media/thumbnail-rebuild.md).
 * Run it before and after a rebuild pass.
 *
 * Read-only: it never writes to the database or storage. It examines at most
 * --limit rows (one HEAD per stored key each), in id order from --after, and
 * prints where to resume when it stops early. Rejected media is left out.
 */
class CheckMediaThumbnails extends Command
{
    /** Rows one run may examine, whatever --limit says. */
    public const MAX_LIMIT = 100_000;

    protected $signature = 'media:thumbnails:check
        {--limit=5000 : Rows to examine at most}
        {--after=0 : Resume after this media id}
        {--type= : Only photo or video}
        {--json : Emit machine-readable JSON}';

    protected $description = 'Count media with missing or bad thumbnails by reason (read-only)';

    public function handle(MediaDerivativeScanner $scanner): int
    {
        $type = $this->option('type');
        if ($type !== null && MediaType::tryFrom((string) $type) === null) {
            $this->error('--type must be photo or video.');

            return self::INVALID;
        }
        $type = $type === null ? null : MediaType::from((string) $type);
        $limit = max(1, min(self::MAX_LIMIT, (int) $this->option('limit')));
        $cursor = max(0, (int) $this->option('after'));
        $kind = MediaDerivativeKind::Thumbnail;

        $counts = ['examined' => 0, 'unchecked' => 0, 'with_issues' => 0, 'rebuildable' => 0];
        $byIssue = array_fill_keys(MediaDerivativeIssue::values(), 0);
        $blocked = [];
        $next = $cursor;
        while ($counts['examined'] < $limit) {
            $batch = $scanner->scan($kind, $next, min(MediaDerivativeScanner::MAX_BATCH, $limit - $counts['examined']), $type);
            $counts['examined'] += $batch['scanned'];
            $counts['unchecked'] += $batch['unchecked'];
            foreach ($batch['candidates'] as $candidate) {
                $counts['with_issues']++;
                foreach ($candidate['issues'] as $issue) {
                    $byIssue[$issue]++;
                }
                if ($candidate['rebuildable']) {
                    $counts['rebuildable']++;
                } else {
                    $blocked[$candidate['blocked_reason']] = ($blocked[$candidate['blocked_reason']] ?? 0) + 1;
                }
            }
            $next = $batch['next_cursor'];
            if ($next === null) {
                break;
            }
        }
        ksort($blocked);

        if ($this->option('json')) {
            $this->line((string) json_encode(['counts' => $counts, 'issues' => $byIssue, 'blocked' => $blocked, 'resume_after' => $next], JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->table(['Count', 'Media'], collect($counts)->map(fn (int $n, string $label): array => [str_replace('_', ' ', $label), $n])->values()->all());
        $this->table(['Reason', 'Media'], collect($byIssue)->map(fn (int $n, string $issue): array => [MediaDerivativeIssue::from($issue)->label(), $n])->values()->all());
        if ($blocked !== []) {
            $this->table(['Not rebuildable in the browser', 'Media'], collect($blocked)->map(fn (int $n, string $reason): array => [$reason, $n])->values()->all());
        }
        if ($counts['unchecked'] > 0) {
            $this->warn("{$counts['unchecked']} rows could not be checked because storage did not answer; run again.");
        }
        if ($next !== null) {
            $this->info("Stopped at --limit. Resume with --after={$next}.");
        }

        return self::SUCCESS;
    }
}
