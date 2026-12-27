<?php

namespace App\Services\Auth\Concerns;

use App\Models\User;
use App\Services\Auth\ProviderInvitationService;
use App\Services\Auth\ProviderInviteRules;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use Closure;
use InvalidArgumentException;

/** What inviting by email and by link share: who may act, and as whom at the provider. */
trait ActsAtProvider
{
    /**
     * Serialize link issuance with account restrictions. A visible-content ban
     * still disallows invitations, so the public visibility scope is too broad.
     */
    private function lockInviter(?int $id): User
    {
        $user = User::query()->whereKey($id)->lockForUpdate()->first();
        abort_if(! $user || $user->isBanned() || $user->isDeactivated() || ! $user->canLogin(), 403, ProviderInvitationService::noInvites());

        return $user;
    }

    /**
     * The provider names the person asking by the subject this installation is
     * bound to. An account bound elsewhere, or not at all, cannot ask.
     *
     * @throws ApplicationInvitationException
     */
    private function subject(User $actor): string
    {
        return ProviderInviteRules::subject($actor)
            ?? throw ApplicationInvitationException::for(ApplicationInvitationError::ActorNotEligible);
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
