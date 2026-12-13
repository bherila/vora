<?php

namespace App\Services\Auth;

use App\Models\ProviderInvitation;
use App\Models\User;
use App\Services\InviteService;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationConflict;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\InviteAuthority;
use BWH\Auth\OAuth\Invitations\IssuedInvitation;
use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Asks the identity provider to invite people to this installation, under
 * provider sign-in. The provider sends the email and admits the person to this
 * installation's sign-in client; their first sign-in creates an approved
 * account here. Who may invite is decided here (administrators, and anyone
 * spending an invite from a balance an administrator issued) unless the
 * provider's invite rules are on and in force ({@see ProviderInviteRules}).
 */
class ProviderInvitationService
{
    public const NO_INVITES = 'You have no invites available. An administrator can issue you more.';

    public function __construct(
        private readonly ApplicationInvitations $provider,
        private readonly InviteService $invites,
        private readonly ProviderInviteRules $rules,
    ) {}

    /**
     * Under the provider's invite rules, whatever the provider says; otherwise administrators,
     * and anyone with invites left from a balance an administrator issued here.
     */
    public function canInvite(User $user): bool
    {
        if (($authority = $this->providerAuthority($user)) !== false) {
            return $authority?->allowed ?? false;
        }

        return $user->isAdmin() || $this->invites->availableBalance($user) > 0;
    }

    /**
     * How many invitations the person has left: the provider's count while its invite rules are
     * in force, otherwise this installation's balance (administrators: no limit). Null is no limit.
     */
    public function remaining(User $user): ?int
    {
        if (($authority = $this->providerAuthority($user)) !== false) {
            return $authority === null ? 0 : ($authority->allowed ? $authority->remaining : 0);
        }

        return $user->isAdmin() ? null : $this->invites->availableBalance($user);
    }

    /**
     * The provider's answer while its invite rules are in force for this application; null when
     * they are switched on here but it could not answer; false when this installation decides.
     */
    private function providerAuthority(User $user, bool $fresh = false): InviteAuthority|false|null
    {
        if (! ProviderInviteRules::enabled()) {
            return false;
        }
        $authority = $this->rules->authority($user, $fresh);

        return $authority !== null && ! $authority->inForce ? false : $authority;
    }

    /** Whether to offer the Invites page: to invite, or to follow invitations already sent. */
    public function hasInvitesPage(User $user): bool
    {
        return $this->canInvite($user) || ProviderInvitation::query()->where('inviter_user_id', $user->id)->exists();
    }

    public function canManage(User $user, ProviderInvitation $invitation): bool
    {
        return $user->isAdmin() || $invitation->inviter_user_id === $user->id;
    }

    /**
     * Serialize link issuance with account restrictions. A visible-content ban
     * still disallows invitations, so the public visibility scope is too broad.
     */
    private function lockInviter(?int $id): User
    {
        $user = User::query()->whereKey($id)->lockForUpdate()->first();
        abort_if(! $user || $user->isBanned() || $user->isDeactivated() || ! $user->canLogin(), 403, self::NO_INVITES);

        return $user;
    }

    /**
     * Run inside the account change's transaction, before removing any data.
     * Pending rows include expired but resendable links. A matching sign-in
     * email is only a courtesy acceptance, so check live links in that state
     * with the provider too. Its revoke operation is idempotent across retries.
     */
    public function revokeForRestriction(User $inviter): void
    {
        $locked = User::withTrashed()->whereKey($inviter->id)->lockForUpdate()->firstOrFail();
        $links = ProviderInvitation::query()
            ->where('inviter_user_id', $locked->id)
            ->where('oauth_provider', SignIn::provider())
            ->where(fn ($q) => $q->where('status', ProviderInvitation::PENDING)
                ->orWhere(fn ($q) => $q->whereIn('status', [ProviderInvitation::ACCEPTED, ProviderInvitation::CLOSED])
                    ->where('expires_at', '>', now())))
            ->orderBy('id')->lockForUpdate()->get();
        if ($links->isEmpty()) {
            return;
        }

        $actor = auth()->user();
        $actor = $actor instanceof User && $actor->isAdmin() ? $actor : $locked;
        foreach ($links as $link) {
            try {
                $this->revoke($actor, $link);
            } catch (ApplicationInvitationException $failure) {
                if ($failure->error === ApplicationInvitationError::InvitationAccepted) {
                    continue;
                }

                abort(503, 'The provider could not confirm invitation revocation. The account change was not applied. Please retry.');
            }
        }
        $this->rules->forget($locked);
    }

    /**
     * Invite an address. Under the provider's invite rules the provider decides and spends the
     * person's allowance. Otherwise anyone but an administrator spends one invite here, and
     * only once the provider has created the invitation.
     *
     * @return array{0: ProviderInvitation, 1: IssuedInvitation}
     *
     * @throws HttpException (403) when the actor has no invites available
     * @throws ApplicationInvitationException
     */
    public function create(User $actor, string $email): array
    {
        $subject = $this->subject($actor);
        // Asked fresh: whether this installation spends a balance must not rest on a minute-old answer.
        $authority = $this->providerAuthority($actor, fresh: true);
        if ($authority === null) {
            throw ApplicationInvitationException::for(ApplicationInvitationError::Unavailable);
        }
        if ($authority !== false && ! $authority->allowed) {
            abort(403, self::NO_INVITES);
        }
        $atProvider = $authority !== false;

        return DB::transaction(function () use ($actor, $subject, $email, $atProvider): array {
            $actor = $this->lockInviter($actor->id);
            abort_if($this->subject($actor) !== $subject, 403, self::NO_INVITES);
            $grant = null;
            if (! $atProvider && ! $actor->isAdmin()) {
                // Held until the invitation is recorded, so concurrent requests
                // cannot spend the same invite twice.
                $grant = $this->invites->lockNextGrant($actor);
                abort_if($grant === null, 403, self::NO_INVITES);
            }

            try {
                $issued = $this->call(fn (): IssuedInvitation => $this->provider->create($subject, $email));
            } finally {
                $this->rules->forget($actor);
            }
            $grant?->decrement('remaining');

            // The provider replaced this installation's pending invitation to the address.
            ProviderInvitation::query()->pendingTo(SignIn::provider(), $email)->update(['status' => ProviderInvitation::SUPERSEDED]);
            $invitation = ProviderInvitation::create([
                'oauth_provider' => SignIn::provider(),
                'provider_invitation_id' => $issued->id,
                'inviter_user_id' => $actor->id,
                'invite_grant_id' => $grant?->id,
                'email' => $email,
                'status' => ProviderInvitation::PENDING,
                'expires_at' => $issued->expiresAt,
                'email_sent' => $issued->emailSent,
            ]);

            return [$invitation, $issued];
        });
    }

    /**
     * Send a pending or expired invitation again, with a new link and expiry.
     *
     * @throws ApplicationInvitationException
     */
    public function resend(User $actor, ProviderInvitation $invitation): IssuedInvitation
    {
        $subject = $this->subject($actor);
        try {
            return DB::transaction(function () use ($actor, $subject, $invitation): IssuedInvitation {
                $this->lockInviter($invitation->inviter_user_id);
                $current = ProviderInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
                abort_unless($current->status === ProviderInvitation::PENDING && $current->oauth_provider === SignIn::provider()
                    && $this->canManage($actor, $current), 409, 'This invitation is no longer pending.');
                $issued = $this->call(fn (): IssuedInvitation => $this->provider->resend($subject, $current->provider_invitation_id));
                $current->update(['expires_at' => $issued->expiresAt, 'email_sent' => $issued->emailSent]);

                return $issued;
            });
        } catch (ApplicationInvitationConflict|ApplicationInvitationNotFound $refused) {
            $invitation->update(['status' => $refused->error === ApplicationInvitationError::InvitationAccepted
                ? ProviderInvitation::ACCEPTED
                : ProviderInvitation::CLOSED]);
            throw $refused;
        }
    }

    /**
     * Revoke an invitation so its link stops working. The invite it spent is not returned
     * here; under the provider's invite rules the provider returns it.
     *
     * @throws ApplicationInvitationException
     */
    public function revoke(User $actor, ProviderInvitation $invitation): void
    {
        $subject = $this->subject($actor);
        try {
            $revoked = $this->call(fn () => $this->provider->revoke($subject, $invitation->provider_invitation_id));
            if ($revoked->id !== $invitation->provider_invitation_id || $revoked->status !== 'revoked') {
                throw ApplicationInvitationException::for(ApplicationInvitationError::InvalidResponse);
            }
        } catch (ApplicationInvitationConflict|ApplicationInvitationNotFound $refused) {
            $invitation->update(['status' => $refused->error === ApplicationInvitationError::InvitationAccepted
                ? ProviderInvitation::ACCEPTED
                : ProviderInvitation::CLOSED]);
            throw $refused;
        }

        $invitation->update(['status' => ProviderInvitation::REVOKED]);
    }

    /**
     * The provider names the person asking by the subject this installation is
     * bound to. An account bound elsewhere, or not at all, cannot ask.
     *
     * @throws ApplicationInvitationException
     */
    private function subject(User $actor): string
    {
        if ($actor->oauth_provider !== SignIn::provider() || ! is_string($actor->oauth_subject) || $actor->oauth_subject === '') {
            throw ApplicationInvitationException::for(ApplicationInvitationError::ActorNotEligible);
        }

        return $actor->oauth_subject;
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $request
     * @return T
     *
     * @throws ApplicationInvitationException
     */
    private function call(Closure $request): mixed
    {
        try {
            return $request();
        } catch (InvalidArgumentException) {
            // A subject not in the provider's form cannot act at the provider.
            throw ApplicationInvitationException::for(ApplicationInvitationError::ActorNotEligible);
        }
    }
}
