<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireProviderAccount;
use App\Models\ProviderInvitation;
use App\Models\User;
use App\Services\SettingsService;
use BWH\Auth\OAuth\ProviderApplications;
use BWH\Auth\OAuth\Session\ProviderIdentityPolicy;
use BWH\Auth\OAuth\Session\ProviderIdentityStatusClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ProviderSignInTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER_URL = 'https://id.example.test';

    /** @var array<string, mixed> */
    protected array $identity = ['email_verified' => true, 'sub' => '42', 'name' => 'Avery Example', 'email' => 'avery@example.test', 'credential_version' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'auth.sign_in' => 'provider',
            'bherila-auth.oauth_client.provider' => 'example',
            'bherila-auth.oauth_client.base_url' => self::PROVIDER_URL,
            'bherila-auth.oauth_client.client_id' => 'client-1',
            'bherila-auth.oauth_client.client_secret' => 'secret-1',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);
        Http::fake([
            self::PROVIDER_URL.'/oauth/token' => fn () => Http::response(['access_token' => 'access-1', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            self::PROVIDER_URL.'/api/oauth/user' => fn () => Http::response($this->identity),
        ]);
    }

    /** Runs the provider round trip and returns the callback response. */
    private function signIn(): TestResponse
    {
        $location = (string) $this->get('/login')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::PROVIDER_URL.'/oauth/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('S256', $query['code_challenge_method']);

        return $this->get('/oauth/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]));
    }

    /** @return array<string, array{bool}> */
    public static function admissionRequestTypes(): array
    {
        return ['browser' => [false], 'json' => [true]];
    }

    #[DataProvider('admissionRequestTypes')]
    public function test_a_denied_started_login_refreshes_only_its_status_and_keeps_json_forbidden(bool $json): void
    {
        config(['bherila-auth.provider_identity.enabled' => true, 'cache.default' => 'array']);
        User::factory()->create(['email' => 'avery@example.test', 'oauth_provider' => 'example',
            'oauth_subject' => '42', 'is_disabled' => true]);
        $start = $this->get('/login')->assertRedirectContains(self::PROVIDER_URL.'/oauth/authorize?');
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
        $context = app(ProviderIdentityStatusClient::class)->context();
        $key = 'bherila_auth:provider_identity:'.$context.':'.hash('sha256', '42');
        $otherKey = 'bherila_auth:provider_identity:'.$context.':'.hash('sha256', 'other-synthetic-subject');
        $negative = ['generation' => null, 'epoch' => null, 'checked_at' => now()->getTimestamp()];
        Cache::put($key, $negative, 60);
        Cache::put($otherKey, $negative, 60);
        $this->withHeaders($json ? ['Accept' => 'application/json'] : []);
        $response = $this->withSession([ProviderApplications::SESSION_KEY => [['key' => 'synthetic']]])
            ->get('/oauth/callback?'.http_build_query(['code' => 'synthetic-code', 'state' => $query['state'],
                'redirect' => 'https://untrusted.example.test', 'subject' => 'other-synthetic-subject']));
        if ($json) {
            $response->assertForbidden();
        } else {
            $response->assertRedirect(self::PROVIDER_URL.'/applications?access_denied=1');
        }
        $response->assertSessionMissing(ProviderApplications::SESSION_KEY)->assertSessionMissing('bherila_auth.provider_session');
        $this->assertGuest();
        $this->assertNull(Cache::get($key));
        $this->assertSame($negative, Cache::get($otherKey));
        Http::assertSentCount(2);
        Http::fake([self::PROVIDER_URL.'/api/reconciliation/identity-status' => Http::response([
            'contract_version' => 1, 'active' => true, 'subject' => '42', 'credential_version' => 7])]);
        // Frozen, so a second boundary between the two clock reads cannot split them.
        $this->freezeSecond();
        $this->assertSame(now()->getTimestamp(), app(ProviderIdentityPolicy::class)->verify('42', 7));
        Http::assertSentCount(1);
    }

    public function test_an_authenticated_event_only_launch_opens_events_without_a_new_provider_flow(): void
    {
        config(['instance.modules.events' => true, 'instance.modules.feed' => false, 'instance.modules.explore' => false]);
        $this->signIn();
        $this->assertAuthenticated();
        $this->flushSession();
        $user = User::sole();

        $this->actingAs($user)->withSession([RequireProviderAccount::SESSION_KEY => ['example', '42']])
            ->get('/login')->assertRedirect('/events')
            ->assertSessionMissing('oauth.login.state')
            ->assertSessionMissing('oauth.login.code_verifier');

        $this->get('/events')->assertOk();
    }

    public function test_a_guest_launch_generates_state_and_pkce_and_keeps_the_intended_page(): void
    {
        $start = $this->withSession(['url.intended' => '/user/settings'])->get('/login');
        $start->assertRedirectContains(self::PROVIDER_URL.'/oauth/authorize?');
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
        $verifier = session('oauth.login.code_verifier');
        $this->assertIsString($verifier);
        $this->assertSame(session('oauth.login.state'), $query['state']);
        $this->assertSame('S256', $query['code_challenge_method']);
        $this->assertSame(rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='), $query['code_challenge']);

        $this->get('/oauth/callback?'.http_build_query(['state' => $query['state'], 'code' => 'synthetic-code']))
            ->assertRedirect('/user/settings');

        $this->assertAuthenticated();
        Http::assertSent(fn ($request): bool => $request->url() === self::PROVIDER_URL.'/oauth/token'
            && $request['code_verifier'] === $verifier);
    }

    public function test_a_started_launch_rejects_missing_and_mismatched_callback_state(): void
    {
        foreach ([null, 'forged-state'] as $state) {
            $this->get('/login')->assertRedirectContains(self::PROVIDER_URL.'/oauth/authorize?');
            $query = $state === null ? ['code' => 'synthetic-code'] : ['code' => 'synthetic-code', 'state' => $state];

            $this->get('/oauth/callback?'.http_build_query($query))->assertForbidden();

            $this->assertGuest();
            Http::assertNothingSent();
        }
    }

    public function test_first_sign_in_creates_a_bound_approved_account_that_records_its_birth_date_once(): void
    {
        // Administrators are exempt from the age gate, so the first lands home.
        $this->signIn()->assertRedirect('/');

        $user = User::sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame(['example', '42', 'avery@example.test', 'Avery Example'], [$user->oauth_provider, $user->oauth_subject, $user->email, $user->display_name]);
        $this->assertTrue($user->hasVerifiedEmail());
        $this->assertTrue($user->isApproved());
        // The first account administers the installation, as with local sign-up.
        $this->assertTrue($user->is_admin);

        // A later account is not an administrator, and still has no birth date.
        $this->post('/logout');
        $this->identity = ['email_verified' => true, 'sub' => '43', 'name' => 'Blake Example', 'email' => 'blake@example.test'];
        $this->signIn()->assertRedirect('/age-eligibility');
        $guest = User::where('oauth_subject', '43')->sole();
        $this->assertFalse($guest->is_admin);
        $this->get('/feed')->assertRedirect('/age-eligibility');
        $this->get('/age-eligibility')->assertOk()->assertSee('Enter your birth date.')->assertSee('at least 18 years old');

        $this->post('/age-eligibility/birth-date', ['birth_date' => today()->subYears(10)->toDateString()])
            ->assertSessionHasErrors(['birth_date' => 'You must be at least 18 years old to hold an account on this site.']);
        $this->post('/age-eligibility/birth-date', ['birth_date' => today()->subYears(30)->toDateString()])
            ->assertRedirect('/age-eligibility');
        $this->assertSame(today()->subYears(30)->toDateString(), $guest->fresh()->birth_date->toDateString());
        $this->get('/feed')->assertOk();
        // Corrections after that stay with administrators.
        $this->post('/age-eligibility/birth-date', ['birth_date' => today()->subYears(40)->toDateString()])->assertForbidden();
    }

    /** @return array<string, array{mixed}> */
    public static function unprovenEmailClaims(): array
    {
        return ['absent' => [null], 'string true' => ['true']];
    }

    #[DataProvider('unprovenEmailClaims')]
    public function test_unproven_provider_email_never_becomes_locally_verified(mixed $claim): void
    {
        if ($claim === null) {
            unset($this->identity['email_verified']);
        } else {
            $this->identity['email_verified'] = $claim;
        }
        $this->signIn()->assertRedirect(route('verification.notice'));
        $this->assertNull(User::sole()->email_verified_at);

        // Proof can later verify the same address without changing its binding.
        $this->post('/logout');
        $this->identity['email_verified'] = true;
        $this->signIn()->assertRedirect();
        $this->assertNotNull(User::sole()->email_verified_at);
        $this->post('/logout');

        // An address change without proof must not inherit verification.
        $this->identity['email'] = 'changed@example.test';
        $this->identity['email_verified'] = 'true';
        $this->signIn()->assertRedirect(route('verification.notice'));
        $this->assertSame('changed@example.test', User::sole()->email);
        $this->assertNull(User::sole()->email_verified_at);
    }

    public function test_a_site_that_only_verifies_ages_still_asks_for_the_birth_date(): void
    {
        app(SettingsService::class)->set(SettingsService::MINIMUM_AGE, '');
        app(SettingsService::class)->set(SettingsService::AGE_VERIFICATION_REQUIRED, '1');
        User::factory()->admin()->create();

        $this->signIn()->assertRedirect('/age-eligibility');
        $this->get('/age-eligibility')->assertOk()->assertSee('Enter your birth date.')
            ->assertSee('An administrator must confirm your age');
        $this->post('/age-eligibility/birth-date', ['birth_date' => '1990-05-01'])->assertRedirect('/age-eligibility');
        $this->assertSame('1990-05-01', User::where('oauth_subject', '42')->sole()->birth_date->toDateString());
    }

    public function test_an_existing_account_is_reached_only_once_an_operator_links_it(): void
    {
        $user = User::factory()->approved()->create(['email' => 'avery@example.test', 'name' => 'Avery Local', 'display_name' => 'Avery', 'force_change_pw' => true]);

        // Never linked by email: the address belongs to an unbound account.
        $this->signIn()->assertStatus(409);
        $this->assertGuest();

        $this->artisan('oauth:bind-subject', ['user' => $user->id, 'subject' => '42'])->assertSuccessful();
        // A local forced password change has nothing to change here any more.
        $this->signIn()->assertRedirect('/');
        $this->assertAuthenticatedAs($user);

        // The provider owns the address; the names stay the person's own.
        $this->post('/logout');
        $this->identity['email'] = 'avery.new@example.test';
        $this->identity['name'] = 'Avery Renamed';
        $this->signIn()->assertRedirect();
        $user->refresh();
        $this->assertSame(['avery.new@example.test', 'Avery Local', 'Avery'], [$user->email, $user->name, $user->display_name]);
        $this->assertSame(1, User::count());

        // A new address still held by another row, here a deleted account, is
        // not adopted, and does not lock the bound account out.
        $this->post('/logout');
        User::factory()->create(['email' => 'taken@example.test'])->delete();
        $this->identity['email'] = 'taken@example.test';
        $this->signIn()->assertRedirect('/');
        $this->assertAuthenticatedAs($user);
        $this->assertSame('avery.new@example.test', $user->fresh()->email);
    }

    public function test_subjects_differing_only_in_case_are_different_people(): void
    {
        User::factory()->create(['email' => 'first@example.test', 'oauth_provider' => 'example', 'oauth_subject' => 'AbC']);
        $this->identity = ['email_verified' => true, 'sub' => 'abc', 'name' => 'Second Person', 'email' => 'second@example.test'];

        $this->signIn()->assertRedirect();

        $this->assertSame('second@example.test', auth()->user()->email);
        $this->assertSame(2, User::count());
    }

    public function test_a_disabled_account_is_not_signed_in(): void
    {
        User::factory()->create(['email' => 'avery@example.test', 'oauth_provider' => 'example', 'oauth_subject' => '42', 'is_disabled' => true]);

        $this->signIn()->assertRedirect(self::PROVIDER_URL.'/applications?access_denied=1');
        $this->assertGuest();
    }

    public function test_a_deleted_bound_account_is_refused_and_keeps_its_subject_and_address(): void
    {
        $user = User::factory()->create(['email' => 'avery@example.test', 'oauth_provider' => 'example', 'oauth_subject' => '42']);
        $user->delete();

        $this->signIn()->assertRedirect(self::PROVIDER_URL.'/applications?access_denied=1');
        $this->assertGuest();
        $this->assertSame(1, User::withTrashed()->count());

        // A different person arriving with the deleted account's address is refused, not linked.
        $this->identity = ['email_verified' => true, 'sub' => '43', 'name' => 'Blake', 'email' => 'avery@example.test'];
        $this->signIn()->assertStatus(409);
        $this->assertSame(1, User::withTrashed()->count());
    }

    public function test_a_first_sign_in_accepts_the_pending_invitation_to_its_address(): void
    {
        $invitation = fn (int $id, string $email, string $status) => ProviderInvitation::create([
            'oauth_provider' => 'example', 'provider_invitation_id' => $id, 'email' => $email,
            'status' => $status, 'expires_at' => now()->addDay(), 'email_sent' => true,
        ]);
        $older = $invitation(1, 'avery@example.test', ProviderInvitation::SUPERSEDED);
        $pending = $invitation(2, 'avery@example.test', ProviderInvitation::PENDING);
        $other = $invitation(3, 'someone@example.test', ProviderInvitation::PENDING);

        $this->signIn()->assertRedirect();

        $this->assertSame(ProviderInvitation::SUPERSEDED, $older->fresh()->status);
        $this->assertSame(ProviderInvitation::ACCEPTED, $pending->fresh()->status);
        $this->assertSame(ProviderInvitation::PENDING, $other->fresh()->status);
    }

    public function test_a_refused_sign_in_accepts_no_invitation(): void
    {
        User::factory()->create(['email' => 'avery@example.test', 'oauth_provider' => 'example', 'oauth_subject' => '42', 'is_disabled' => true]);
        $pending = ProviderInvitation::create([
            'oauth_provider' => 'example', 'provider_invitation_id' => 5, 'email' => 'avery@example.test',
            'status' => ProviderInvitation::PENDING, 'expires_at' => now()->addDay(), 'email_sent' => true,
        ]);

        $this->signIn()->assertRedirect(self::PROVIDER_URL.'/applications?access_denied=1');

        $this->assertSame(ProviderInvitation::PENDING, $pending->fresh()->status);
    }

    public function test_local_credential_pages_are_not_served_and_unbound_sessions_end(): void
    {
        $this->get('/privacy')->assertOk()->assertDontSee('Sign up')->assertSee('Log in');
        foreach (['/register', '/forgot-password', '/request-invitation', '/i/abc'] as $path) {
            $this->get($path)->assertNotFound();
        }
        $this->post('/login', ['email' => 'a@example.test', 'password' => 'secret'])->assertMethodNotAllowed();

        // A session from before the switch was not made through the provider.
        $local = User::factory()->create();
        $this->actingAsUnbound($local)->getJson('/api/account/storage')->assertUnauthorized();
        $this->assertGuest();
        $this->actingAsUnbound($local)->get('/user/settings')->assertRedirect('/login');

        // Linking an account does not vouch for the password session it had.
        $bound = User::factory()->approved()->create(['oauth_provider' => 'example', 'oauth_subject' => '42']);
        $this->actingAsUnbound($bound)->get('/user/settings')->assertRedirect('/login');
        $this->assertGuest();

        $this->actingAs($bound)->withSession([RequireProviderAccount::SESSION_KEY => ['example', '42']]);
        $this->get('/privacy')->assertDontSee('Invites');
        $settings = (string) $this->get('/user/settings')->assertOk()->getContent();
        $this->assertStringContainsString('"provider_account_url":"'.self::PROVIDER_URL.'/settings"', str_replace('\\/', '/', $settings));
        $this->patchJson('/api/account', ['name' => $bound->name, 'email' => 'other@example.test'])
            ->assertForbidden()->assertJsonPath('message', 'Your email is managed by your sign-in provider.');

        // Ended before any account gate answers for it, even one it would fail.
        $ineligible = User::factory()->approved()->create(['birth_date' => null]);
        $this->actingAsUnbound($ineligible)->get('/feed')->assertRedirect('/login');
        $this->assertGuest();

        // An account bound to another provider is not this provider's either.
        $elsewhere = User::factory()->create(['oauth_provider' => 'other', 'oauth_subject' => '42']);
        $this->actingAs($elsewhere)->get('/user/settings')->assertRedirect('/login');
    }

    public function test_admins_issue_invites_for_provider_invitations_but_admit_nobody_from_a_waitlist(): void
    {
        $admin = User::factory()->admin()->create(['oauth_provider' => 'example', 'oauth_subject' => '1']);
        $member = User::factory()->approved()->create(['oauth_provider' => 'example', 'oauth_subject' => '2']);

        $this->actingAs($admin)->withSession([RequireProviderAccount::SESSION_KEY => ['example', '1']]);
        // A balance pays for invitations the provider emails (ProviderInvitationTest).
        $this->postJson("/api/admin/users/{$member->id}/invites", ['quantity' => 2])->assertOk();
        $this->assertSame(2, (int) $member->inviteGrants()->sum('remaining'));
        $this->postJson('/api/admin/waitlist/1/admit')->assertNotFound();
        $this->get('/privacy')->assertDontSee('Invitation requests');
        // The page itself stays: it also holds the age requirements.
        $this->getJson('/api/admin/invites')->assertOk();
    }

    public function test_sign_out_ends_the_provider_session_too(): void
    {
        $this->signIn();
        $this->assertAuthenticated();

        $response = $this->postJson('/logout')->assertOk();
        $this->assertGuest();
        $this->assertStringStartsWith(self::PROVIDER_URL.'/oauth/end-session?', (string) $response->json('redirect'));
    }

    public function test_an_expired_session_still_hands_browser_sign_out_to_the_provider(): void
    {
        $target = self::PROVIDER_URL.'/oauth/end-session?client_id=client-1&post_logout_redirect_uri='.urlencode(url('/'));
        $response = $this->post('/logout')->assertOk()
            ->assertSee('<meta http-equiv="refresh" content="0;url='.e($target).'">', false)
            ->assertSee('href="'.e($target).'"', false);
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));

        $this->assertGuest();
    }

    public function test_enforcement_ends_a_session_the_provider_no_longer_vouches_for(): void
    {
        config(['bherila-auth.provider_identity.enabled' => true]);
        $active = true;
        Http::fake([
            self::PROVIDER_URL.'/api/reconciliation/identity-status' => function () use (&$active) {
                return Http::response($active
                    ? ['contract_version' => 1, 'active' => true, 'subject' => '42', 'credential_version' => 1]
                    : ['contract_version' => 1, 'active' => false]);
            },
        ]);
        $this->signIn()->assertRedirect();
        $this->assertAuthenticated();
        $statusChecks = fn (): int => Http::recorded(fn ($request) => str_ends_with($request->url(), '/identity-status'))->count();
        $afterSignIn = $statusChecks();

        // Uploads send many POSTs; they share the last answer instead of each
        // spending the provider's per-client status throttle...
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/push-subscriptions', []);
        }
        $this->assertSame($afterSignIn, $statusChecks());
        // ...while an administrator's change is checked afresh.
        $this->putJson('/api/admin/app-icon/short-name', ['short_name' => 'Example'])->assertOk();
        $this->assertSame($afterSignIn + 1, $statusChecks());
        // So are changes to invitations, which can make someone an administrator.
        $this->postJson('/api/invitations', [])->assertUnprocessable();
        $this->patchJson('/api/invitations/0/administrator', [])->assertNotFound();
        $this->assertSame($afterSignIn + 3, $statusChecks());

        $active = false;
        // Within the freshness window ordinary requests share the last answer...
        $this->getJson('/api/account/storage')->assertOk();
        // ...after it, the provider is asked again and the session ends.
        $this->travel(301)->seconds();
        $this->getJson('/api/account/storage')->assertUnauthorized();
        $this->assertGuest();
    }

    public function test_recorded_cutover_enforces_revocation_even_when_the_setting_is_off(): void
    {
        config(['bherila-auth.provider_identity.enabled' => false]);
        DB::table('provider_identity_cutover')->insert([
            'id' => 1, 'provider' => 'example', 'recorded_at' => now(),
            'withdrawn_at' => null, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $active = true;
        Http::fake([
            self::PROVIDER_URL.'/api/reconciliation/identity-status' => function () use (&$active) {
                return Http::response($active
                    ? ['contract_version' => 1, 'active' => true, 'subject' => '42', 'credential_version' => 1]
                    : ['contract_version' => 1, 'active' => false]);
            },
        ]);
        $this->signIn()->assertRedirect();
        $this->assertAuthenticated();
        $active = false;
        $this->travel(301)->seconds();

        $this->getJson('/api/account/storage')->assertUnauthorized();
        $this->assertGuest();
        Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/identity-status'));
    }

    public function test_local_credential_endpoints_are_off_in_the_package_config(): void
    {
        $load = function (string $mode): array {
            putenv("AUTH_SIGN_IN={$mode}");
            try {
                return (require config_path('bherila-auth.php'))['routes'];
            } finally {
                putenv('AUTH_SIGN_IN');
            }
        };

        $provider = $load('provider');
        $this->assertSame([false, false, false, false], [$provider['passkeys'], $provider['password_resets'], $provider['change_password'], $provider['two_factor']]);
        $embedded = $load('embedded');
        $this->assertSame([false, false, false, false], [$embedded['passkeys'], $embedded['password_resets'], $embedded['change_password'], $embedded['two_factor']]);
    }
}
