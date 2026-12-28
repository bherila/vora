<?php

namespace App\Services\Auth;

use App\Models\ProviderInvitation;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * An administrator's choice that whoever accepts an invitation becomes an administrator here.
 *
 * The provider admits people and carries no roles, so the choice stays on this installation's own
 * invitation record. It is acted on once, for the account bound to the provider subject the
 * provider says accepted that exact invitation. An email address never decides it: an account's
 * address can change hands, its subject cannot (docs/provider-invites.md).
 */
final readonly class InvitedAdministrators
{
    public function __construct(private ApplicationAdministrators $administrators) {}

    /**
     * Turn the choice on or off. Call inside a transaction that holds the actor's and the
     * invitation's rows, after checking that the actor is an eligible administrator.
     */
    public function choose(User $actor, ProviderInvitation $invitation, bool $admin): void
    {
        $requestedBy = $admin ? $actor->id : null;
        $previous = $invitation->admin_requested_by_user_id;
        if ($previous === $requestedBy) {
            return;
        }
        $invitation->forceFill(['admin_requested_by_user_id' => $requestedBy])->save();
        $this->administrators->auditInvitationChoice(request(), $actor, $invitation, $previous !== null);
    }

    /**
     * The provider says `$acceptedBy` accepted this invitation: act on the choice, once. Nothing
     * happens until that person has an account here. Returns whether they became an administrator now.
     */
    public function settle(ProviderInvitation $invitation, string $acceptedBy): bool
    {
        if ($invitation->admin_requested_by_user_id === null) {
            return false;
        }
        $account = $this->account($invitation->oauth_provider, $acceptedBy);
        if ($account === null) {
            return false;
        }

        return DB::transaction(function () use ($invitation, $account, $acceptedBy): bool {
            // The same order as every other role change: people first, then the invitation.
            $directory = $this->administrators->lockDirectory($invitation->admin_requested_by_user_id, $account->id);
            $locked = ProviderInvitation::query()->awaitingAdministrator()->whereKey($invitation->id)->lockForUpdate()->first();
            $target = $directory->firstWhere('id', $account->id);
            if ($locked === null || $target === null || ! $this->boundTo($target, $locked->oauth_provider, $acceptedBy)) {
                return false;
            }

            // Whoever asked for it last. Anyone eligible is in the directory, so a change of
            // administrator since the first read is seen here too.
            $actor = $directory->firstWhere('id', $locked->admin_requested_by_user_id);
            $refusal = match (true) {
                $target->trashed() || ! $target->canLogin() || $target->isBanned() || $target->isDeactivated() || ! $target->isApproved() => 'account_restricted',
                $target->isAdmin() => null,
                $actor === null || ! $this->administrators->canChange($actor, $target, $directory) => 'administrator_not_eligible',
                default => null,
            };
            $grants = $refusal === null && ! $target->isAdmin();
            $locked->forceFill([
                'status' => ProviderInvitation::ACCEPTED,
                'admin_outcome' => $refusal === null ? ProviderInvitation::ADMIN_GRANTED : ProviderInvitation::ADMIN_DECLINED,
            ])->save();
            if ($grants) {
                $target->forceFill(['is_admin' => true])->saveOrFail();
                $this->administrators->auditInvitedChange($locked, $actor, $target);
            } elseif ($refusal !== null) {
                $this->administrators->auditInvitationRefusal($locked, $actor, $target, $refusal);
            }

            return $grants;
        });
    }

    private function account(string $provider, string $subject): ?User
    {
        // SQL collations may fold case; a subject is compared byte for byte.
        return User::withTrashed()->where('oauth_provider', $provider)->where('oauth_subject', $subject)->get()
            ->first(fn (User $user): bool => $this->boundTo($user, $provider, $subject));
    }

    private function boundTo(User $user, string $provider, string $subject): bool
    {
        return $user->oauth_provider === $provider && $user->oauth_subject === $subject;
    }
}
