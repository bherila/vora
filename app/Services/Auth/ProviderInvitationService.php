<?php

namespace App\Services\Auth;

use App\Models\InviteLink;
use App\Models\ProviderInvitation;
use App\Models\User;
use App\Services\Auth\Concerns\ActsAtProvider;
use App\Services\InviteService;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationConflict;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationNotFound;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\InvitationStatus;
use BWH\Auth\OAuth\Invitations\InviteAuthority;
use BWH\Auth\OAuth\Invitations\IssuedInvitation;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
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
    use ActsAtProvider;

    public static function noInvites(): string
    {
        return __('You have no invites available. An administrator can issue you more.');
    }

    /** How long after its link lapses an invitation is still worth asking about. */
    public const STATUS_CHECK_DAYS = 30;

    public function __construct(
        private readonly ApplicationInvitations $provider,
        private readonly InviteService $invites,
        private readonly ProviderInviteRules $rules,
        private readonly InviteLinkService $links,
        private readonly ApplicationAdministrators $administrators,
        private readonly InvitedAdministrators $invitedAdministrators,
    ) {}

    /** The route throttle counts submissions. A confirmed batch also spends one action per recipient. */
    public function reserveBrowserActions(User $actor, int $count = 1): void
    {
        $key = 'provider-invitation-actions:'.$actor->id;
        abort_if(RateLimiter::remaining($key, 20) < $count || RateLimiter::increment($key, 60, $count) > 20,
            429, __('Limit of 20 invitation actions per minute. Wait a minute before requesting a new review.'));
    }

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
        return $this->canInvite($user) || ProviderInvitation::query()->where('inviter_user_id', $user->id)->exists()
            || InviteLink::query()->where('inviter_user_id', $user->id)->exists();
    }

    public function canManage(User $user, ProviderInvitation $invitation): bool
    {
        return $user->isAdmin() || $invitation->inviter_user_id === $user->id;
    }

    /**
     * Run inside the account change's transaction, before removing any data.
     * A matching sign-in email is only a courtesy acceptance. Even the local
     * expiry can be stale after a status update on older MariaDB releases.
     * Let the provider confirm retirement regardless of the local clock.
     * Its revoke operation is idempotent across retries.
     */
    public function revokeForRestriction(User $inviter): void
    {
        $locked = User::withTrashed()->whereKey($inviter->id)->lockForUpdate()->firstOrFail();
        $this->links->cancelForRestriction($locked);
        $links = ProviderInvitation::query()
            ->where('inviter_user_id', $locked->id)
            ->where('oauth_provider', SignIn::provider())
            ->whereIn('status', [ProviderInvitation::PENDING, ProviderInvitation::ACCEPTED, ProviderInvitation::CLOSED])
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

                abort(503, __('The provider could not confirm invitation revocation. The account change was not applied. Please retry.'));
            }
        }
        $this->rules->forget($locked);
    }

    /**
     * Invite an address. Under the provider's invite rules the provider decides and spends the
     * person's allowance. Otherwise anyone but an administrator spends one invite here, and
     * only once the provider has created the invitation.
     *
     * With `$admin`, which only an eligible administrator may ask for, whoever accepts becomes an
     * administrator here when they join ({@see InvitedAdministrators}). Nothing is asked of the
     * provider, which only admits them. An earlier invitation's choice is never carried over.
     *
     * @return array{0: ProviderInvitation, 1: IssuedInvitation}
     *
     * @throws HttpException (403) when the actor has no invites available, or may not ask for `$admin`
     * @throws ApplicationInvitationException
     */
    public function create(User $actor, string $email, bool $admin = false): array
    {
        $subject = $this->subject($actor);
        // Asked fresh: whether this installation spends a balance must not rest on a minute-old answer.
        $authority = $this->providerAuthority($actor, fresh: true);
        if ($authority === null) {
            throw ApplicationInvitationException::for(ApplicationInvitationError::Unavailable);
        }
        if ($authority !== false && ! $authority->allowed) {
            abort(403, self::noInvites());
        }
        $atProvider = $authority !== false;

        return DB::transaction(function () use ($actor, $subject, $email, $admin, $atProvider): array {
            $actor = $this->lockInviter($actor->id);
            abort_if($admin && ! $this->administrators->eligible($actor), 403, self::administratorsOnly());
            abort_if($this->subject($actor) !== $subject, 403, self::noInvites());
            $grant = null;
            if (! $atProvider && ! $actor->isAdmin()) {
                // Held until the invitation is recorded, so concurrent requests
                // cannot spend the same invite twice.
                $grant = $this->invites->lockNextGrant($actor);
                abort_if($grant === null, 403, self::noInvites());
            }

            try {
                $issued = $this->call(fn (): IssuedInvitation => $this->provider->create($subject, $email));
            } finally {
                $this->rules->forget($actor);
            }
            $grant?->decrement('remaining');

            // The provider replaced this installation's pending invitation to the address.
            ProviderInvitation::query()->pendingTo(SignIn::provider(), $email)->update(ProviderInvitation::reaching(ProviderInvitation::SUPERSEDED));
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
            if ($admin) {
                $this->invitedAdministrators->choose($actor, $invitation, true);
            }

            return [$invitation, $issued];
        });
    }

    /**
     * Turn on or off whether whoever accepts a pending invitation becomes an administrator here.
     * Sends nothing and leaves the link alone. The provider is asked first, so an invitation
     * someone has just accepted is refused. One accepted right after that answer keeps the choice
     * made here, and it is acted on when they join.
     *
     * @throws HttpException (403) when the actor is not an eligible administrator, (409) when the invitation is over
     * @throws ApplicationInvitationException
     */
    public function chooseAdministrator(User $actor, ProviderInvitation $invitation, bool $admin): void
    {
        $subject = $this->subject($actor);
        try {
            $status = $this->call(fn (): InvitationStatus => $this->provider->status($subject, $invitation->provider_invitation_id));
        } catch (ApplicationInvitationNotFound $refused) {
            if ($refused->error === ApplicationInvitationError::InvitationNotFound) {
                $this->recordCheck($invitation, ProviderInvitation::CLOSED);
            }
            throw $refused;
        }
        $this->recordAnswer($invitation, $status);
        abort_if($status->status === 'accepted', 409, self::alreadyAccepted());
        abort_unless($status->status === 'pending', 409, __('This invitation is no longer pending.'));

        DB::transaction(function () use ($actor, $invitation, $admin): void {
            $actor = $this->administrators->lockDirectory($actor->id, null)->firstWhere('id', $actor->id);
            abort_unless($actor !== null && $this->administrators->eligible($actor), 403, self::administratorsOnly());
            $current = ProviderInvitation::query()->lockForUpdate()->findOrFail($invitation->id);
            abort_if($current->status === ProviderInvitation::ACCEPTED, 409, self::alreadyAccepted());
            abort_unless($current->status === ProviderInvitation::PENDING && $current->oauth_provider === SignIn::provider()
                && $current->expires_at->isFuture(), 409, __('This invitation is no longer pending.'));
            $this->invitedAdministrators->choose($actor, $current, $admin);
        });
    }

    public static function administratorsOnly(): string
    {
        return __('Only an administrator can invite someone as an administrator.');
    }

    private static function alreadyAccepted(): string
    {
        return __('This invitation was already accepted. Change their administrator role in Admin → Users once they have joined.');
    }

    /**
     * Send a pending or expired invitation again, with a new link and expiry. An administrator
     * choice made on it stays.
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
                    && $this->canManage($actor, $current), 409, __('This invitation is no longer pending.'));
                $issued = $this->call(fn (): IssuedInvitation => $this->provider->resend($subject, $current->provider_invitation_id));
                $current->update(['expires_at' => $issued->expiresAt, 'email_sent' => $issued->emailSent]);

                return $issued;
            });
        } catch (ApplicationInvitationConflict|ApplicationInvitationNotFound $refused) {
            $this->recordRefusal($subject, $invitation, $refused->error);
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
            $this->recordRefusal($subject, $invitation, $refused->error);
            throw $refused;
        }

        $this->write($invitation, ProviderInvitation::REVOKED);
    }

    /**
     * The provider would not resend or revoke an invitation. It says "no longer pending" both for
     * one that was accepted and for one that ended, so with an administrator choice still to act
     * on, ask which. If it cannot say, the invitation stays as it is for the scheduled check.
     */
    private function recordRefusal(string $subject, ProviderInvitation $invitation, ApplicationInvitationError $error): void
    {
        $invitation->refresh();
        $known = [ApplicationInvitationError::InvitationAccepted, ApplicationInvitationError::InvitationNotFound];
        if (! in_array($error, $known, true) && ProviderInvitation::query()->awaitingAdministrator()->whereKey($invitation->id)->exists()) {
            try {
                $this->recordAnswer($invitation, $this->call(fn (): InvitationStatus => $this->provider->status($subject, $invitation->provider_invitation_id)));
            } catch (ApplicationInvitationException $failure) {
                Log::warning('The provider did not report an invitation\'s status.', ['invitation_id' => $invitation->id, 'error' => $failure->error->value]);
            }
            $invitation->refresh();

            return;
        }

        $this->write($invitation, $error === ApplicationInvitationError::InvitationAccepted ? ProviderInvitation::ACCEPTED : ProviderInvitation::CLOSED);
    }

    /** Written by query: this copy may predate a choice another administrator just made. */
    private function write(ProviderInvitation $invitation, string $status): void
    {
        ProviderInvitation::query()->whereKey($invitation->id)->update(ProviderInvitation::reaching($status));
        $invitation->refresh();
    }

    /**
     * Ask the provider how pending invitations stand now, least recently asked first, and record
     * what it says: accepted, revoked, or still pending with its current expiry. Without this an
     * accepted invitation stays "pending" here and then reads as expired, because the provider
     * only reports acceptance when it is asked. Invitations whose link lapsed more than
     * {@see STATUS_CHECK_DAYS} days ago are left alone.
     *
     * An accepted invitation is asked about too while an administrator choice on it has not been
     * acted on, because the person who accepted has not joined yet.
     *
     * @return array{checked: int, changed: int}
     *
     * @throws ApplicationInvitationException when the provider cannot answer; the run stops there
     */
    public function refreshStatuses(int $limit = 100): array
    {
        $pending = ProviderInvitation::query()
            ->where('oauth_provider', SignIn::provider())
            ->where(fn ($open) => $open->where('status', ProviderInvitation::PENDING)->orWhere(fn ($waiting) => $waiting->awaitingAdministrator()))
            ->where('expires_at', '>', now()->subDays(self::STATUS_CHECK_DAYS))
            ->with('inviter')
            ->orderByRaw('status_checked_at IS NOT NULL')->orderBy('status_checked_at')->orderBy('id')
            ->limit($limit)->get();
        $asker = $this->statusAsker();
        $checked = $changed = 0;
        foreach ($pending as $invitation) {
            $actor = $asker($invitation);
            if ($actor === null) {
                Log::warning('No bound account can ask the provider about an invitation.', ['invitation_id' => $invitation->id]);
                $this->recordCheck($invitation);

                continue;
            }
            try {
                $status = $this->call(fn (): InvitationStatus => $this->provider->status($actor, $invitation->provider_invitation_id));
                $changed += $this->recordAnswer($invitation, $status) ? 1 : 0;
            } catch (ApplicationInvitationException $failure) {
                if ($failure->error === ApplicationInvitationError::InvitationNotFound) {
                    // The provider no longer has it to report on.
                    $changed += $this->recordCheck($invitation, ProviderInvitation::CLOSED) ? 1 : 0;
                    $checked++;

                    continue;
                }
                // Only a refusal about who is asking is particular to this invitation; anything
                // else (unavailable, rate limited, misconfigured) would refuse the rest too.
                if (! in_array($failure->error, [ApplicationInvitationError::ActorNotEligible, ApplicationInvitationError::SubjectNotFound], true)) {
                    throw $failure;
                }
                // The asking account can no longer act at the provider: ask again on a later run.
                Log::warning('The provider did not report an invitation\'s status.', ['invitation_id' => $invitation->id, 'error' => $failure->error->value]);
                $this->recordCheck($invitation);
            }
            $checked++;
        }

        return ['checked' => $checked, 'changed' => $changed];
    }

    /**
     * Someone is signing in with this address: act now on any administrator choice waiting on an
     * invitation to it, so they have the right on their first visit. The address only picks what
     * to ask the provider about. Its answer names who accepted, and only that account can be
     * given anything. If it cannot answer, the scheduled check does this later.
     *
     * @return bool whether anyone became an administrator
     */
    public function settleAdministratorChoices(string $email): bool
    {
        $waiting = ProviderInvitation::query()->awaitingAdministrator()
            ->where('oauth_provider', SignIn::provider())
            ->whereRaw('lower(email) = ?', [mb_strtolower($email)])
            ->with('inviter')->latest('id')->limit(5)->get();
        $asker = $this->statusAsker();
        $granted = false;
        foreach ($waiting as $invitation) {
            $actor = $asker($invitation);
            if ($actor === null) {
                continue;
            }
            try {
                $status = $this->call(fn (): InvitationStatus => $this->provider->status($actor, $invitation->provider_invitation_id));
                $this->recordAnswer($invitation, $status);
                $granted = $granted || ProviderInvitation::query()->whereKey($invitation->id)->value('admin_outcome') === ProviderInvitation::ADMIN_GRANTED;
            } catch (ApplicationInvitationException $failure) {
                Log::warning('An administrator choice on an invitation could not be checked at sign-in.', ['invitation_id' => $invitation->id, 'error' => $failure->error->value]);
            }
        }

        return $granted;
    }

    /**
     * Whom to ask the provider as: the inviter, or a bound administrator when they can no longer act.
     *
     * @return Closure(ProviderInvitation): ?string
     */
    private function statusAsker(): Closure
    {
        $fallback = null;
        $fallbackChecked = false;

        return function (ProviderInvitation $invitation) use (&$fallback, &$fallbackChecked): ?string {
            $actor = $this->statusActor($invitation->inviter);
            if ($actor === null && ! $fallbackChecked) {
                $fallback = User::query()->where(fn ($admins) => $admins->where('is_admin', true)->orWhere('id', 1))
                    ->where('oauth_provider', SignIn::provider())
                    ->where('is_disabled', false)->where('oauth_subject', '!=', '')
                    ->orderBy('id')->value('oauth_subject');
                $fallbackChecked = true;
            }

            return $actor ?? $fallback;
        };
    }

    /** Record the provider's answer, and act on an administrator choice if it says who accepted. */
    private function recordAnswer(ProviderInvitation $invitation, InvitationStatus $status): bool
    {
        $changed = $this->recordStatus($invitation, $status);
        // Null from a provider that does not say who accepted: nobody is given anything.
        if ($status->status === 'accepted' && $status->acceptedBy !== null) {
            $this->invitedAdministrators->settle($invitation, $status->acceptedBy);
        }

        return $changed;
    }

    /** Record the provider's answer. Returns whether the invitation's status changed. */
    private function recordStatus(ProviderInvitation $invitation, InvitationStatus $status): bool
    {
        if ($status->id !== $invitation->provider_invitation_id) {
            throw ApplicationInvitationException::for(ApplicationInvitationError::InvalidResponse);
        }
        $local = match ($status->status) {
            'accepted' => ProviderInvitation::ACCEPTED,
            'revoked' => ProviderInvitation::REVOKED,
            // Still open, or lapsed: the expiry the provider holds says which.
            default => ProviderInvitation::PENDING,
        };

        return $this->recordCheck($invitation, $local, Carbon::instance($status->expiresAt));
    }

    /** Record only the revision we asked about. A resend keeps the
     * status pending but replaces the expiry. Never hold a lock during HTTP.
     */
    private function recordCheck(ProviderInvitation $invitation, ?string $status = null, ?Carbon $expiresAt = null): bool
    {
        $status ??= $invitation->status;
        $updated = ProviderInvitation::query()
            ->whereKey($invitation->id)
            ->where('status', $invitation->status)
            ->where('expires_at', $invitation->getRawOriginal('expires_at'))
            ->update([
                ...ProviderInvitation::reaching($status),
                'status_checked_at' => now(),
                ...($expiresAt === null ? [] : ['expires_at' => $expiresAt]),
            ]);

        return $updated === 1 && $status !== $invitation->status;
    }

    /** The subject to ask as, if this account can still act at the provider. */
    private function statusActor(?User $user): ?string
    {
        if ($user === null || $user->trashed() || ! $user->canLogin() || $user->oauth_provider !== SignIn::provider()
            || ! is_string($user->oauth_subject) || $user->oauth_subject === '') {
            return null;
        }

        return $user->oauth_subject;
    }
}
