<?php

namespace App\Services\Auth;

use App\Models\User;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInviteAllowances;
use BWH\Auth\OAuth\Invitations\InviteAllowance;
use BWH\Auth\OAuth\Invitations\InviteAuthority;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * The identity provider's invite rules for this installation (docs/provider-invites.md): who may
 * invite and how many invitations each person has left, kept in the provider's access list for
 * this application instead of in invite_grants. Switched on by VORA_PROVIDER_INVITE_RULES. While
 * the provider's list sets no invite rules, its answers say so (`inForce` false) and this
 * installation keeps deciding as before.
 */
class ProviderInviteRules
{
    /** @var array<int, int>|false|null subjects' allowances by account id, once read; false when they could not be */
    private array|false|null $allowances = null;

    public function __construct(
        private readonly ApplicationInvitations $invitations,
        private readonly ApplicationInviteAllowances $provider,
    ) {}

    public static function enabled(): bool
    {
        return (bool) config('provider-invites.rules');
    }

    /**
     * Whether the provider lets this person invite now, and how many they have left. Reused for a
     * minute unless `$fresh`. Null when they are not bound to the provider, or it did not answer.
     */
    public function authority(User $user, bool $fresh = false): ?InviteAuthority
    {
        $subject = self::subject($user);
        if ($subject === null) {
            return null;
        }
        $key = self::cacheKey($user);
        if (! $fresh && ($cached = Cache::get($key)) instanceof InviteAuthority) {
            return $cached;
        }

        try {
            $authority = $this->invitations->authority($subject);
        } catch (ApplicationInvitationException $failed) {
            Log::warning('The provider could not say whether a person may invite.', ['user_id' => $user->id, 'error' => $failed->error->value]);

            return null;
        } catch (InvalidArgumentException) {
            return null;
        }
        Cache::put($key, $authority, (int) config('provider-invites.authority_cache_seconds', 60));

        return $authority;
    }

    /** A missing response must never give permission to issue a local balance. */
    public function inForce(User $admin, bool $fresh = false): ?bool
    {
        return self::enabled() ? $this->authority($admin, $fresh)?->inForce : false;
    }

    public function useProviderForIssue(User $admin): bool
    {
        $active = $this->inForce($admin, fresh: true);
        abort_if($active === null, 503, __('The identity provider could not confirm the invite rules.'));

        return $active;
    }

    public function forget(User $user): void
    {
        Cache::forget(self::cacheKey($user));
    }

    /**
     * Add invitations to a person's allowance at the provider, as an administrator. The expiry
     * given, or none, covers their whole balance.
     *
     * @throws ApplicationInvitationException
     * @throws InvalidArgumentException when either account is not bound to the provider
     */
    public function give(User $admin, User $holder, int $quantity, ?CarbonInterface $expiresAt): InviteAllowance
    {
        $actor = self::subject($admin) ?? throw new InvalidArgumentException('The administrator is not bound to the provider.');
        $subject = self::subject($holder) ?? throw new InvalidArgumentException('The account is not bound to the provider.');

        // A delayed job or migration must not credit an inactive allowance.
        if (! $this->inForce($admin, fresh: true)) {
            throw ApplicationInvitationException::for(ApplicationInvitationError::Unavailable);
        }
        $allowance = $this->provider->setAllowance($actor, $subject, $quantity, $expiresAt?->toDateTimeImmutable(), add: true);
        $this->forget($holder);
        $this->allowances = null;

        return $allowance;
    }

    /**
     * Everyone's invitations left at the provider, by account id (an expired allowance counts
     * none), as an administrator sees them. Null when the provider could not be read.
     *
     * @return array<int, int>|null
     */
    public function balances(User $admin): ?array
    {
        if ($this->allowances !== null) {
            return $this->allowances === false ? null : $this->allowances;
        }
        $actor = self::subject($admin);
        if ($actor === null) {
            return null;
        }

        try {
            $list = $this->provider->allowances($actor);
        } catch (ApplicationInvitationException $failed) {
            Log::warning('The provider\'s invite allowances could not be read.', ['error' => $failed->error->value]);
            $this->allowances = false;

            return null;
        }

        $remaining = [];
        foreach ($list->allowances as $allowance) {
            $remaining[$allowance->subject] = $allowance->expired ? 0 : $allowance->remaining;
        }
        $ids = User::withTrashed()->where('oauth_provider', SignIn::provider())
            ->whereIn('oauth_subject', array_keys($remaining))->pluck('id', 'oauth_subject');

        $this->allowances = [];
        foreach ($ids as $subject => $id) {
            $this->allowances[(int) $id] = $remaining[(string) $subject];
        }

        return $this->allowances;
    }

    /** The subject the provider knows this account by, or null when it is bound elsewhere or not at all. */
    public static function subject(User $user): ?string
    {
        return $user->oauth_provider === SignIn::provider() && is_string($user->oauth_subject) && $user->oauth_subject !== ''
            ? $user->oauth_subject
            : null;
    }

    private static function cacheKey(User $user): string
    {
        return 'provider-invite-authority:'.$user->id;
    }
}
