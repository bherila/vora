<?php

namespace App\Http\Controllers\Auth;

use App\Http\Middleware\RequireProviderAccount;
use App\Models\ProviderInvitation;
use App\Models\RefusedSignIn;
use App\Models\User;
use App\Services\Auth\InviteLineage;
use App\Services\Auth\ProviderAccounts;
use App\Services\Auth\ProviderInvitationService;
use App\Services\Events\EventJoining;
use App\Services\Events\GuestLinks;
use BWH\Auth\Contracts\AuthUserPolicy;
use BWH\Auth\Http\Controllers\RelyingPartyLoginController;
use BWH\Auth\OAuth\Login\ApplicationAccessDenied;
use BWH\Auth\OAuth\Login\RelyingPartyAccounts;
use BWH\Auth\OAuth\OAuthIdentity;
use BWH\Auth\OAuth\Session\ProviderBinding;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign-in and sign-out through the installation's identity provider, external
 * or embedded. The provider checks credentials; this application still
 * decides, through AuthUserPolicy, whether the account may proceed and where
 * it lands. The account rules are {@see ProviderAccounts}.
 *
 * `logout` ends a break-glass session locally: it has no provider session (the
 * package's signsOutLocallyOnly()).
 */
class ProviderLoginController extends RelyingPartyLoginController
{
    protected function accounts(): RelyingPartyAccounts
    {
        return app(ProviderAccounts::class);
    }

    protected function landingUrl(Request $request, Authenticatable $account): string
    {
        return app(AuthUserPolicy::class)->redirectAfterLogin($account, $request);
    }

    /**
     * Reached only for an identity whose account an administrator purged:
     * every other unknown subject gets a new account. Nothing was written.
     */
    protected function unknownIdentityResponse(Request $request, OAuthIdentity $identity): Response
    {
        if (! RefusedSignIn::refuses($identity->provider, $identity->subject, ...$identity->formerSubjects)) {
            return parent::unknownIdentityResponse($request, $identity);
        }

        return app(ApplicationAccessDenied::class)->respond($request,
            __('An administrator removed your account here. Ask an administrator to allow you to sign in again.'),
            new ProviderBinding($identity->provider, $identity->subject));
    }

    protected function disabledAccountResponse(Request $request, Authenticatable $account): Response
    {
        return app(ApplicationAccessDenied::class)->forAccount($request, $account instanceof User && $account->trashed()
            ? __('This account has been deleted.')
            : __('Your account here has been disabled.'), $account);
    }

    protected function afterSignIn(Request $request, Authenticatable $account, OAuthIdentity $identity): void
    {
        if (! $account instanceof User) {
            return;
        }

        // The binding this session signed in through; RequireProviderAccount ends any other.
        $request->session()->put(RequireProviderAccount::SESSION_KEY, [$account->oauth_provider, $account->oauth_subject]);

        // Shown to whoever invited the address. The provider admits by link, not
        // address, so this is a courtesy and grants nothing. One that would make its
        // recipient an administrator waits for the provider to say who accepted it.
        ProviderInvitation::query()->pendingTo($identity->provider, $identity->email)
            ->whereNull('admin_requested_by_user_id')->update(['status' => ProviderInvitation::ACCEPTED]);
        if (app(ProviderInvitationService::class)->settleAdministratorChoices($identity->email)) {
            $account->refresh();
        }

        // Whoever the provider says invited them becomes their parent in the invite tree. A
        // provider outage never stops the sign-in: the scheduled read catches up.
        if (InviteLineage::enabled()) {
            app(InviteLineage::class)->linkFromAdmission($account);
        }

        // Someone who signed up with an Event's guest link opens that Event next.
        $event = app(GuestLinks::class)->claim($account);
        if ($event !== null) {
            app(EventJoining::class)->remember($request, $event->ulid);
            // A page they were sent to log in from earlier would win over the Event.
            $request->session()->forget('url.intended');
        }
    }

    protected function afterSignOutUrl(Request $request): string
    {
        return route('home');
    }

    /**
     * A script caller cannot follow a redirect to the provider's origin, so it
     * gets the destination as JSON (see resources/js/auth/logout.ts).
     */
    protected function logoutResponse(Request $request, RedirectResponse $redirect): Response
    {
        return $request->expectsJson()
            ? response()->json(['redirect' => $redirect->getTargetUrl()])
            : parent::logoutResponse($request, $redirect);
    }
}
