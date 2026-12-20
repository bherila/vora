<?php

namespace App\Services;

use App\Models\Invite;
use App\Models\InviteGrant;
use App\Models\User;
use App\Services\Auth\ProviderInvitationService;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Owns invite balances: admin-issued grants of invites with an admin-set
 * expiry, spent on invitations sent through the identity provider
 * ({@see ProviderInvitationService}). The single-use invite links of the
 * removed local sign-in mode remain only as data (`invites`).
 *
 * Mutations run in transactions with row locks so a balance can't be
 * over-drawn under concurrency.
 */
class InviteService
{
    /**
     * Sum of remaining invites across the user's non-expired grants.
     */
    public function availableBalance(User $user): int
    {
        return (int) $this->activeGrantsQuery($user)->sum('remaining');
    }

    /**
     * Issue (or top up) a grant of `quantity` invites to a single user. No-op
     * for users the admin has barred from receiving invites.
     */
    public function issueGrant(User $holder, int $quantity, ?CarbonInterface $expiresAt, ?User $issuedBy = null): ?InviteGrant
    {
        if ($quantity < 1 || ! $holder->can_receive_invites) {
            return null;
        }

        return InviteGrant::create([
            'user_id' => $holder->id,
            'quantity' => $quantity,
            'remaining' => $quantity,
            'expires_at' => $expiresAt,
            'issued_by_user_id' => $issuedBy?->id,
        ]);
    }

    /**
     * The accounts "issue to all" gives invites to: permitted to receive them,
     * and not deactivated, disabled or banned.
     *
     * @return Builder<User>
     */
    public function issueToAllRecipients(): Builder
    {
        return User::query()
            ->where('can_receive_invites', true)
            ->whereNull('deactivated_at')
            ->where('is_disabled', false)
            ->whereNull('banned_at');
    }

    /**
     * Issue `quantity` invites to every user permitted to receive them.
     *
     * @return int Number of users granted.
     */
    public function issueToAll(int $quantity, ?CarbonInterface $expiresAt, User $issuedBy): int
    {
        if ($quantity < 1) {
            return 0;
        }

        $count = 0;

        $this->issueToAllRecipients()
            ->chunkById(200, function ($users) use ($quantity, $expiresAt, $issuedBy, &$count): void {
                foreach ($users as $user) {
                    if ($this->issueGrant($user, $quantity, $expiresAt, $issuedBy) !== null) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    /**
     * Lock the grant the user's next invite is drawn from (soonest to expire
     * first), or null when they have none. Call inside a transaction and
     * decrement it only once the invite exists.
     */
    public function lockNextGrant(User $user): ?InviteGrant
    {
        return $this->activeGrantsQuery($user)
            ->orderByRaw('expires_at is null, expires_at asc')
            ->lockForUpdate()
            ->first();
    }

    /**
     * Revoke every invite link of the removed local sign-in mode that could still
     * have been redeemed (unused, unrevoked, unexpired) and return its invite to
     * the grant it was drawn from, so the holder can spend it on an invitation
     * through the identity provider. A link drawn from a grant that has since
     * expired is revoked without a refund, as is a grant-free waitlist link.
     * Links that already expired stay as they are. Each link is handled under a
     * lock, once: running it again finds nothing.
     *
     * @return array{revoked: int, refunded: int}
     */
    public function revokeUnusedLinks(bool $apply): array
    {
        $counts = ['revoked' => 0, 'refunded' => 0];

        Invite::query()->whereNull('used_at')->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now()))
            ->chunkById(200, function ($links) use ($apply, &$counts): void {
                foreach ($links as $link) {
                    DB::transaction(function () use ($link, $apply, &$counts): void {
                        $locked = Invite::query()->lockForUpdate()->find($link->id);
                        if ($locked === null || ! $locked->isUsable()) {
                            return;
                        }

                        $grant = $locked->invite_grant_id === null ? null
                            : InviteGrant::query()->lockForUpdate()->find($locked->invite_grant_id);
                        $refund = $grant !== null && ($grant->expires_at === null || $grant->expires_at->isFuture());
                        $counts['revoked']++;
                        $counts['refunded'] += $refund ? 1 : 0;

                        if ($apply) {
                            $locked->forceFill(['revoked_at' => Carbon::now()])->save();
                            if ($refund && $grant !== null) {
                                $grant->increment('remaining');
                            }
                        }
                    });
                }
            });

        return $counts;
    }

    /**
     * Active grants for a user: still has remaining balance and not past expiry.
     *
     * @return Builder<InviteGrant>
     */
    private function activeGrantsQuery(User $user)
    {
        return InviteGrant::query()
            ->where('user_id', $user->id)
            ->where('remaining', '>', 0)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now()));
    }
}
