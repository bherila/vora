<?php

namespace App\Support;

use App\Models\User;
use BWH\Auth\Console\AnonymizeAuthAuditLogCommand;
use BWH\Auth\Console\PruneAuthAuditLogCommand;
use BWH\AuthManager\Console\Commands\PruneAuditLog;
use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Services\OffboxAuditExport;
use BWH\AuthManager\Services\RecoveryHighWater;
use Closure;
use Illuminate\Console\Command;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** What the log pruning commands share. */
final class LogRetention
{
    private const int BATCH = 5000;

    /**
     * A retention setting in days, or null to keep. Only a whole number, 1 or more, turns it on:
     * a blank `.env` line cast to an integer would read as "older than 0 days", every row.
     */
    public static function days(mixed $value): ?int
    {
        return is_int($value) || is_string($value)
            ? (filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) ?: null)
            : null;
    }

    /**
     * Rows older than $days, except those naming an account under a legal hold.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows
     * @param  list<string>  $accountColumns
     * @return Builder<TModel>
     */
    public static function expired(Builder $rows, int $days, array $accountColumns): Builder
    {
        $rows->where('created_at', '<', now()->subDays($days));
        foreach ($accountColumns as $column) {
            // NOT IN alone would also keep rows whose account is gone (null).
            $rows->where(static fn (Builder $row) => $row->whereNull($column)->orWhereNotIn($column, self::heldAccounts()->select('id')));
        }

        return $rows;
    }

    /**
     * Serialize hold changes and log cleanup across processes. The unique settings key gives
     * us a stable row even when no user is held. An upsert takes the exclusive lock before
     * the first read and keeps it until the outermost transaction commits or rolls back.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function withHoldLock(Closure $work): mixed
    {
        return DB::transaction(static function () use ($work) {
            DB::table('settings')->upsert(['key' => 'auth_audit_hold_lock', 'value' => '1'], ['key'], ['value']);

            return $work();
        });
    }

    public static function runAuditCleanup(PruneAuthAuditLogCommand|AnonymizeAuthAuditLogCommand $job): int
    {
        return self::unlessHeld($job, static fn (): int => $job->handle());
    }

    /**
     * The embedded provider prunes its own sign-in log on its own connection. Holds and their
     * lock are vora's, so those are read on the host's connection around the provider's work.
     *
     * In SQLite both connections open one file, which has a single write lock. Holding it on the
     * host's connection would lock the provider out, so there the provider's connection takes it.
     * A hold placed meanwhile waits for it all the same.
     */
    public static function runProviderAuditCleanup(PruneAuditLog $job, Container $app): int
    {
        $context = $app->make(EmbeddedContext::class);

        // The provider enters its context when a command starts, but Laravel does not announce
        // that in every process. Outside it, this would prune vora's own log.
        return $context->run(static function () use ($job, $app, $context): int {
            $provider = DB::getDefaultConnection();

            $prune = static fn (): int => DB::usingConnection($provider, static fn (): int => $job->handle(
                $app->make(OffboxAuditExport::class),
                $app->make(RecoveryHighWater::class),
            ));
            $own = DB::connection($provider);
            $host = DB::connection($context->hostConnection());

            return DB::usingConnection($context->hostConnection(), static fn (): int => $own->getDriverName() === 'sqlite' && $own->getDatabaseName() === $host->getDatabaseName()
                ? $own->transaction(static function () use ($own, $job, $prune): int {
                    // Deletes nothing. The transaction only gets the write lock with its first write.
                    $own->table((string) config('bherila-auth.audit.table'))->whereRaw('1 = 0')->delete();

                    return self::pauseForHold($job) ?? $prune();
                })
                : self::unlessHeld($job, $prune));
        });
    }

    /** @param  Closure(): int  $cleanup */
    private static function unlessHeld(Command $job, Closure $cleanup): int
    {
        return self::withHoldLock(static function () use ($job, $cleanup): int {
            // A caller of Artisan::call may already have a repeatable-read snapshot
            // from before the hold committed. Only nested runs need a locking read.
            // Scheduled runs take their first snapshot after acquiring the guard,
            // avoiding a shared lock on the entire users table during cleanup.
            return self::pauseForHold($job, lock: DB::transactionLevel() > 1) ?? $cleanup();
        });
    }

    /** The exit code when an account is under a legal hold, or null to go on. */
    private static function pauseForHold(Command $job, bool $lock = false): ?int
    {
        if (self::heldAccounts()->when($lock, static fn (Builder $holds) => $holds->sharedLock())->first(['id']) === null) {
            return null;
        }
        $job->info('Auth audit cleanup paused for a legal hold.');

        return $job::SUCCESS;
    }

    /** @return Builder<User> */
    public static function heldAccounts(): Builder
    {
        return User::withTrashed()->whereNotNull('legal_hold_at');
    }

    /**
     * Small batches keep each statement short on a busy table. Each is chosen and changed under
     * the hold lock, so a hold placed meanwhile waits for one batch and protects the rest.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $rows  must stop matching a row once $change has run on it
     * @param  Closure(Builder<TModel>): int  $change
     */
    public static function inBatches(Builder $rows, Closure $change): int
    {
        $changed = 0;
        do {
            $found = self::withHoldLock(static function () use ($rows, $change, &$changed): int {
                $ids = (clone $rows)->limit(self::BATCH)->pluck('id')->all();
                $changed += $ids === [] ? 0 : $change($rows->getModel()->newQuery()->whereKey($ids));

                return count($ids);
            });
        } while ($found === self::BATCH);

        return $changed;
    }
}
