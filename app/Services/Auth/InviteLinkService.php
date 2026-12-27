<?php

namespace App\Services\Auth;

use App\Models\InviteLink;
use App\Models\User;
use App\Services\Auth\Concerns\ActsAtProvider;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInviteLinks;
use BWH\Auth\OAuth\Invitations\CreatedInviteLink;
use BWH\Auth\OAuth\Invitations\StoredInviteLinks;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use SensitiveParameter;

/**
 * Links people make here to invite one person each (docs/provider-invites.md, "Invite links"). The
 * identity provider owns them: it decides who may make one, spends the invite and gives it back,
 * and admits whoever uses it. vora keeps an encrypted copy so the person who made it can copy it
 * again, and shows the page the link opens.
 *
 * They need the provider's invite rules on and in force here, since only the provider can count
 * and return an invite spent on one.
 */
class InviteLinkService
{
    use ActsAtProvider;

    public function __construct(
        private readonly ApplicationInviteLinks $provider,
        private readonly StoredInviteLinks $stored,
        private readonly ProviderInviteRules $rules,
    ) {}

    /** Whether links can be offered to this person at all, invites left or not. */
    public function available(User $user): bool
    {
        return $this->rules->inForce($user) === true;
    }

    /** @throws ApplicationInvitationException */
    public function create(User $actor): InviteLink
    {
        $subject = $this->subject($actor);
        $inForce = $this->rules->inForce($actor, fresh: true);
        if ($inForce === null) {
            throw ApplicationInvitationException::for(ApplicationInvitationError::Unavailable);
        }
        abort_unless($inForce, 403, __('Invite links are not turned on for this site.'));

        return DB::transaction(function () use ($actor, $subject): InviteLink {
            $actor = $this->lockInviter($actor->id);
            abort_if($this->subject($actor) !== $subject, 403, ProviderInvitationService::noInvites());
            try {
                $made = $this->call(fn (): CreatedInviteLink => $this->provider->createLink($subject));
            } finally {
                $this->rules->forget($actor);
            }

            return InviteLink::keepInviteLink($made, ['oauth_provider' => SignIn::provider(), 'inviter_user_id' => $actor->id]);
        });
    }

    /**
     * Cancel a link. The provider lets only the person who made it do that, so it is asked as
     * them, also when an administrator cancels it here. One used meanwhile stays used.
     *
     * @throws ApplicationInvitationException
     */
    public function cancel(InviteLink $link): void
    {
        $inviter = User::withTrashed()->findOrFail($link->inviter_user_id);
        $this->call(fn (): string => $this->stored->cancel($link, $this->subject($inviter)));
        $this->rules->forget($inviter);
    }

    /**
     * Cancel every link of an account being restricted or removed, inside that change's
     * transaction. If the provider cannot confirm it, the change does not happen.
     */
    public function cancelForRestriction(User $inviter): void
    {
        $links = InviteLink::query()->activeInviteLinks()->where('inviter_user_id', $inviter->id)
            ->where('oauth_provider', SignIn::provider())->orderBy('id')->lockForUpdate()->get();
        foreach ($links as $link) {
            try {
                $this->cancel($link);
            } catch (ApplicationInvitationException $failure) {
                // Someone who cannot sign in at the provider has no working links there.
                if ($failure->error === ApplicationInvitationError::ActorNotEligible) {
                    $link->recordInviteLinkStatus(InviteLink::REVOKED);

                    continue;
                }

                abort(503, __('The provider could not confirm invitation revocation. The account change was not applied. Please retry.'));
            }
        }
    }

    /** The link this code opens, while it can be used and its inviter is in good standing. */
    public function usable(#[SensitiveParameter] string $code): ?InviteLink
    {
        $link = InviteLink::query()->usableInviteCode($code)->where('oauth_provider', SignIn::provider())->with('inviter')->first();
        $inviter = $link?->inviter;

        return $link?->provider_url !== null && $inviter !== null && $inviter->canLogin() && ! $inviter->isBanned() && ! $inviter->isDeactivated()
            ? $link : null;
    }

    /** Bring this person's links up to date for their own page, at most once a minute. */
    public function refreshFor(User $user): void
    {
        if (! InviteLink::query()->activeInviteLinks()->where('inviter_user_id', $user->id)->exists()
            || ! Cache::add('invite-links-refreshed:'.$user->id, true, 60)) {
            return;
        }
        try {
            $this->refreshInviter($user);
        } catch (ApplicationInvitationException $failure) {
            Log::warning('The provider did not report a person\'s invite links.', ['user_id' => $user->id, 'error' => $failure->error->value]);
        }
    }

    /**
     * Ask the provider about every active link, a person at a time, least recently asked first.
     *
     * @return array{checked: int, changed: int}
     *
     * @throws ApplicationInvitationException when the provider cannot answer; the run stops there
     */
    public function refresh(int $limit = 100): array
    {
        $inviters = InviteLink::query()->activeInviteLinks()->where('oauth_provider', SignIn::provider())
            ->groupBy('inviter_user_id')->orderByRaw('MIN(status_checked_at)')->limit($limit)->pluck('inviter_user_id');
        $checked = $changed = 0;
        foreach ($inviters as $id) {
            $inviter = User::withTrashed()->find($id);
            if (! $inviter instanceof User) {
                continue;
            }
            try {
                $changed += $this->refreshInviter($inviter);
            } catch (ApplicationInvitationException $failure) {
                // Only a refusal about this person is particular to them.
                if ($failure->error !== ApplicationInvitationError::ActorNotEligible) {
                    throw $failure;
                }
                InviteLink::query()->activeInviteLinks()->where('inviter_user_id', $id)->update(['status_checked_at' => now()]);
            }
            $checked++;
        }

        return ['checked' => $checked, 'changed' => $changed];
    }

    /** @throws ApplicationInvitationException */
    private function refreshInviter(User $inviter): int
    {
        $asked = InviteLink::query()->activeInviteLinks()->where('inviter_user_id', $inviter->id)
            ->where('oauth_provider', SignIn::provider())->get();
        $subject = $this->subject($inviter);

        return $this->call(fn (): int => $this->stored->refresh($subject, $asked));
    }
}
