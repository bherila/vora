<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Services\Auth\AgeEligibility;
use Illuminate\Database\Eloquent\Builder;

/**
 * The account rules that Users, Manage attendees and the Event form share:
 * who can be approved, who can be added to a restricted Event, who is waiting
 * for approval, and how an admin searches for an account. Each screen keeps
 * its own presentation; none keeps its own version of these rules.
 */
class AttendeeAccess
{
    public const ACCOUNT_UNAVAILABLE = 'account_unavailable';

    public const EMAIL_VERIFICATION = 'email_verification';

    public const NOT_APPROVED = 'not_approved';

    public function __construct(private readonly AgeEligibility $age) {}

    /**
     * Why the account cannot be approved now, or null when it can. A disabled,
     * deactivated, banned or deleted account is never approved: approving does
     * not turn an account back on, so an admin enables it first.
     */
    public function approvalBlocker(User $user): ?string
    {
        return match (true) {
            $user->trashed() || ! $user->isActive() || $user->isBanned() => self::ACCOUNT_UNAVAILABLE,
            ! $user->hasVerifiedEmail() => self::EMAIL_VERIFICATION,
            default => $this->age->reason($user),
        };
    }

    /**
     * Why the account cannot be added to a restricted Event, or null when it
     * can. Removing someone from an Event is always allowed.
     */
    public function membershipBlocker(User $user): ?string
    {
        return $this->approvalBlocker($user) ?? ($user->isApproved() ? null : self::NOT_APPROVED);
    }

    /** What an admin sees when approving, or adding to an Event, is refused for this reason. */
    public function message(string $reason): string
    {
        return match ($reason) {
            self::ACCOUNT_UNAVAILABLE => __('This account is disabled, deactivated or banned. Enable it first.'),
            self::EMAIL_VERIFICATION => __('This person must verify their email first.'),
            self::NOT_APPROVED => __('Approve this account first.'),
            'minimum_age' => __('This person doesn’t meet the minimum age.'),
            'verification_required' => __('Verify this person’s age first.'),
            default => __('This account isn’t eligible.'),
        };
    }

    /**
     * Accounts waiting for an admin to approve them: never approved, and not
     * disabled, deactivated or banned. Every list or count of pending accounts
     * uses this, so a count and the list it links to always agree.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function pending(Builder $query): Builder
    {
        return $query->whereNull('users.approved_at')->active()->whereNull('users.banned_at');
    }

    /**
     * Accounts whose appeal waits for an answer, for the Appeals queue and its
     * list. An account still waiting for approval is left to that queue until
     * then, so it is never in both.
     *
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function appealing(Builder $query): Builder
    {
        return $query->appealWaiting()->whereNotIn('users.id', $this->pending(User::query())->select('users.id'));
    }

    /**
     * Literal, case-insensitive substring search over name, display name and
     * email, or only the given columns. '%' and '_' match themselves, and accents are kept: "cafe" does
     * not find "café".
     *
     * @param  Builder<User>  $query
     * @param  list<'name'|'display_name'|'email'>  $columns
     * @return Builder<User>
     */
    public function search(Builder $query, string $search, array $columns = ['name', 'display_name', 'email']): Builder
    {
        $search = trim($search);
        if ($search === '') {
            return $query;
        }
        $pattern = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], mb_strtolower($search, 'UTF-8')).'%';
        $driver = $query->getConnection()->getDriverName();
        // SQLite's built-in LOWER only handles ASCII. Our connector adds a
        // separate Unicode-aware function without changing other SQL users.
        $lower = $driver === 'sqlite' ? 'vora_unicode_lower' : 'LOWER';
        // MySQL's default collation also folds accents. Compare the
        // case-folded text with a binary collation instead.
        $collation = in_array($driver, ['mysql', 'mariadb'], true) ? ' COLLATE utf8mb4_bin' : '';

        return $query->where(function (Builder $users) use ($columns, $lower, $collation, $pattern): void {
            foreach ($columns as $column) {
                $users->orWhereRaw("{$lower}(users.{$column}){$collation} LIKE ? ESCAPE '!'", [$pattern]);
            }
        });
    }
}
