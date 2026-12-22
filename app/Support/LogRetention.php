<?php

namespace App\Support;

use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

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

    /** @return Builder<User> */
    public static function heldAccounts(): Builder
    {
        return User::withTrashed()->whereNotNull('legal_hold_at');
    }

    /**
     * Small batches keep each statement short on a busy table.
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
            $ids = (clone $rows)->limit(self::BATCH)->pluck('id')->all();
            $changed += $ids === [] ? 0 : $change($rows->getModel()->newQuery()->whereKey($ids));
        } while (count($ids) === self::BATCH);

        return $changed;
    }
}
