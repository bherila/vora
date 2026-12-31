<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireProviderAccount;
use App\Mcp\UploadConnection;
use App\Models\MailDelivery;
use App\Models\User;
use App\Services\Auth\SignIn;
use App\Services\Auth\VoraAuthUserPolicy;
use BWH\Auth\Contracts\AuthUserPolicy;
use BWH\Auth\Http\Controllers\TwoFactorController;
use BWH\Auth\Mail\TwoFactorLoginMail;
use BWH\Auth\Models\TwoFactorAttempt;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationClient;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Models\RegisteredApplication;
use BWH\AuthManager\Models\User as ProviderUser;
use BWH\AuthManager\Services\Invitations\AccessInvitationService;
use BWH\AuthManager\Services\Invitations\RequestingClient;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\Support\EmbeddedAuthTestCase;

class EmbeddedAuthTest extends EmbeddedAuthTestCase
{
    public function test_embedded_invitation_reports_reject_even_a_site_admin_invitation_connection(): void
    {
        $request = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list'];
        $this->postJson('/auth/api/mcp/invitations', $request)->assertUnauthorized();

        $admin = User::factory()->admin()->create(['oauth_provider' => SignIn::provider(), 'oauth_subject' => '100']);
        $token = app(UploadConnection::class)->connect($admin, invitations: true);
        $this->actingAs($admin)->postJson('/auth/api/mcp/invitations', $request, [
            'Authorization' => 'Bearer '.$token,
        ])->assertUnauthorized();
    }

    public function test_an_app_admission_denial_returns_to_the_embedded_launcher_without_ending_the_provider_session(): void
    {
        [$provider, $client, $secret] = $this->grantedClient();
        config(['session.driver' => 'database', 'bherila-auth.oauth_client.provider' => 'embedded-test',
            'bherila-auth.oauth_client.client_id' => (string) $client->getKey(),
            'bherila-auth.oauth_client.client_secret' => $secret,
            'application-registry.default_application' => 'synthetic-app',
            'auth-manager-embedded.overlay.application-registry.default_application' => 'synthetic-app']);
        app(EmbeddedContext::class)->run(function () use ($client): void {
            RegisteredApplication::create(['key' => 'synthetic-app', 'name' => 'Synthetic application',
                'launch_url' => self::ORIGIN.'/login', 'enabled' => true])->clients()->attach($client->getKey());
        });
        $subject = (string) $provider->getKey();
        User::factory()->approved()->create(['email' => $provider->email,
            'oauth_provider' => 'embedded-test', 'oauth_subject' => $subject, 'is_disabled' => true]);
        $page = $this->get('/auth/login')->assertOk();
        $providerCookie = $page->getCookie('auth_manager_session');
        $this->assertNotNull($providerCookie);
        $signedIn = $this->freshRequest()->withCookie('auth_manager_session', (string) $providerCookie->getValue())
            ->post('/auth/login', ['email' => $provider->email, 'password' => self::PASSWORD])->assertRedirect(self::ORIGIN.'/auth');
        $providerCookie = $signedIn->getCookie('auth_manager_session');
        $this->assertNotNull($providerCookie);
        $providerSession = (string) $providerCookie->getValue();
        $this->freshRequest()->withCookie('auth_manager_session', $providerSession)
            ->get('/auth')->assertRedirect(self::ORIGIN.'/login');
        $start = $this->freshRequest()->get('/login')->assertRedirectContains(self::ORIGIN.'/auth/oauth/authorize?');
        $hostCookie = $start->getCookie((string) config('session.cookie'));
        $this->assertNotNull($hostCookie);
        parse_str((string) parse_url((string) $start->headers->get('Location'), PHP_URL_QUERY), $query);
        Http::fake([
            self::ORIGIN.'/auth/oauth/token' => Http::response(['access_token' => 'synthetic-access-token']),
            self::ORIGIN.'/auth/api/oauth/user' => Http::response(['sub' => $subject, 'name' => 'Synthetic User',
                'email' => $provider->email, 'email_verified' => true, 'credential_version' => 1]),
        ]);
        $denied = $this->freshRequest()->withCookie((string) config('session.cookie'), (string) $hostCookie->getValue())
            ->get('/oauth/callback?'.http_build_query(['state' => $query['state'], 'code' => 'synthetic-code']))
            ->assertRedirect(self::ORIGIN.'/auth/applications?access_denied=1');
        $this->assertGuest('web');
        $this->assertSame(1, User::count());
        $this->assertNull($denied->getCookie('auth_manager_session'));
        $this->freshRequest()->withCookie('auth_manager_session', $providerSession)
            ->get('/auth/applications?access_denied=1')->assertOk()
            ->assertSee('That application is not available to this account.')
            ->assertSee('href="'.self::ORIGIN.'/login"', false);
        $this->assertAuthenticatedAs($provider, 'auth-manager');
        $this->assertGuest('web');
    }

    public function test_the_shared_two_factor_controller_finishes_provider_password_and_code_login_only_in_its_guard(): void
    {
        config(['auth-manager.sign_in.code_after_password' => true]);
        Mail::fake();
        [$provider] = $this->grantedClient();
        $host = User::factory()->approved()->create(['email' => $provider->email]);
        $this->assertInstanceOf(VoraAuthUserPolicy::class, app(AuthUserPolicy::class));
        // Laravel can resolve a credential controller before EnterEmbeddedContext
        // runs. Keep that exact instance to exercise its host-resolved policy.
        $this->app->instance(TwoFactorController::class, app(TwoFactorController::class));
        $page = $this->get('/auth/login')->assertOk();
        $session = $page->getCookie('auth_manager_session');
        $this->assertNotNull($session);

        $challenge = $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())
            ->post('/auth/login', ['email' => $provider->email, 'password' => self::PASSWORD])
            ->assertRedirect(self::ORIGIN.'/auth/login');

        $this->assertGuest('auth-manager');
        $this->assertGuest('web');
        $attempt = app(EmbeddedContext::class)->run(fn () => TwoFactorAttempt::sole());
        $this->assertSame($provider->getKey(), $attempt->user_id);
        Mail::assertSent(TwoFactorLoginMail::class, fn (TwoFactorLoginMail $mail): bool => $mail->hasTo($provider->email)
            && str_starts_with($mail->confirmUrl, self::ORIGIN.'/auth/api/auth/two-factor/'));
        $session = $challenge->getCookie('auth_manager_session');
        $this->assertNotNull($session);
        $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())->get('/auth/login')
            ->assertOk()->assertSee('data-attempt-token="'.$attempt->token.'"', false);

        $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())
            ->postJson('/auth/api/auth/two-factor/verify', [
                'attempt_token' => $attempt->token,
                'code' => $attempt->code === '000000' ? '000001' : '000000',
            ])->assertStatus(422);
        $this->assertGuest('auth-manager');
        $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())
            ->postJson('/auth/api/auth/two-factor/verify', ['attempt_token' => $attempt->token, 'code' => $attempt->code])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('redirect', '/auth');

        $this->assertAuthenticatedAs($provider, 'auth-manager');
        $this->assertGuest('web');
        $this->assertTrue(app(EmbeddedContext::class)->run(fn () => $attempt->fresh()->is_used));
        $this->assertNull($host->fresh()->last_login_at);
    }

    public function test_the_host_policy_accepts_provider_credentials_only_inside_the_active_embedded_context(): void
    {
        [$provider] = $this->grantedClient();
        $policy = app(AuthUserPolicy::class);
        $request = Request::create(self::ORIGIN.'/auth/login');

        $this->assertFalse($policy->canLogin($provider, $request));
        $this->assertFalse($policy->canPasskeyLogin($provider, $request));
        app(EmbeddedContext::class)->run(function () use ($policy, $provider, $request): void {
            $this->assertTrue($policy->canLogin($provider, $request));
            $this->assertTrue($policy->canPasskeyLogin($provider, $request));
            $provider->forceFill(['disabled_at' => now()]);
            $this->assertFalse($policy->canLogin($provider, $request));
            $this->assertFalse($policy->canPasskeyLogin($provider, $request));
            $provider->forceFill(['disabled_at' => null, 'deleted_at' => now()]);
            $this->assertFalse($policy->canLogin($provider, $request));
            $this->assertFalse($policy->canPasskeyLogin($provider, $request));
        });
        $this->assertFalse($policy->canLogin($provider, $request));
        $this->assertFalse($policy->canPasskeyLogin($provider, $request));
    }

    public function test_invitations_use_the_real_client_and_sign_the_mounted_endpoint_audience(): void
    {
        config([
            'bherila-auth.oauth_client.provider' => 'embedded-test',
            'bherila-auth.oauth_client.client_id' => 'vora-client',
            'bherila-auth.oauth_client.client_secret' => 'client-secret',
            'bherila-auth.application_invitations.key_id' => 'invitation-test-key',
            'bherila-auth.application_invitations.private_key_path' => $this->keysDirectory.'/oauth-private.key',
        ]);
        $endpoint = self::ORIGIN.'/auth/api/application-invitations';
        Http::preventStrayRequests();
        Http::fake([
            self::ORIGIN.'/auth/oauth/token' => Http::response([
                'access_token' => 'invitation-token', 'token_type' => 'Bearer',
                'expires_in' => 300, 'scope' => 'invitations:admit',
            ]),
            $endpoint => Http::response(['invitation' => [
                'id' => 12, 'status' => 'pending', 'expires_at' => now()->addDay()->format('Y-m-d\TH:i:s\Z'),
                'link' => self::ORIGIN.'/auth/invitations/accept/test-link', 'email_sent' => true,
            ]], 201),
        ]);
        $this->assertInstanceOf(ApplicationInvitationClient::class, app(ApplicationInvitations::class));
        $admin = User::factory()->admin()->create(['oauth_provider' => 'embedded-test', 'oauth_subject' => '42']);

        $this->actingAs($admin)->withSession([RequireProviderAccount::SESSION_KEY => ['embedded-test', '42']])
            ->postJson('/api/invitations', ['email' => 'guest@example.test'])->assertCreated();

        Http::assertSent(fn (ClientRequest $request): bool => $request->url() === self::ORIGIN.'/auth/oauth/token'
            && $request['grant_type'] === 'client_credentials' && $request['scope'] === 'invitations:admit');
        Http::assertSent(function (ClientRequest $request) use ($endpoint): bool {
            if ($request->url() !== $endpoint) {
                return false;
            }
            $this->assertSame('Bearer invitation-token', $request->header('Authorization')[0]);
            [$header, $payload, $signature] = explode('.', $request->header('Actor-Assertion')[0]);
            $claims = json_decode(base64_decode(strtr($payload, '-_', '+/')), true, flags: JSON_THROW_ON_ERROR);
            $this->assertSame($endpoint, $claims['aud']);
            $this->assertSame('42', $claims['sub']);
            $this->assertSame('vora-client', $claims['iss']);
            $this->assertSame(hash('sha256', $request->body()), $claims['body_sha256']);
            $this->assertSame(1, openssl_verify($header.'.'.$payload, base64_decode(strtr($signature, '-_', '+/')),
                file_get_contents($this->keysDirectory.'/oauth-public.key'), OPENSSL_ALGO_SHA256));

            return true;
        });
        Http::assertSentCount(2);
        $this->assertDatabaseHas('provider_invitations', ['provider_invitation_id' => 12, 'inviter_user_id' => $admin->id]);
    }

    /**
     * The person who sent an invitation has its link, and an administrator may have made it an
     * administrator's. The link alone must not let the sender, or an account they make, accept it.
     */
    public function test_an_invitation_link_is_no_use_to_the_person_who_sent_it(): void
    {
        config(['auth-manager-embedded.overlay.application-invitations.applications' => ['vora']]);
        [$inviter, $client] = $this->grantedClient('member@example.test');
        [$path, $id] = app(EmbeddedContext::class)->run(function () use ($inviter, $client): array {
            $client->forceFill(['grant_types' => [...$client->grant_types, 'client_credentials']])->save();
            $application = RegisteredApplication::query()->create(['key' => 'vora', 'name' => 'Vora', 'enabled' => true, 'launch_url' => self::ORIGIN.'/login']);
            $application->clients()->sync([$client->getKey()]);
            $issued = app(AccessInvitationService::class)->create(Request::create('/', 'POST'), $inviter, $application,
                'guest@example.test', [], new RequestingClient((string) $client->getKey()));

            return ['/auth'.Str::after((string) parse_url($issued->link, PHP_URL_PATH), '/auth'), $issued->invitation->getKey()];
        });
        $acceptedBy = fn () => DB::connection('auth-manager')->table('access_invitations')->where('id', $id)->value('accepted_user_id');
        $account = ['name' => 'Guest', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $as = function (string $email): static {
            $session = $this->freshRequest()->post('/auth/login', ['email' => $email, 'password' => self::PASSWORD])->assertRedirect()->getCookie('auth_manager_session');
            $this->assertNotNull($session);

            return $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue());
        };

        // Signed in as themselves, and signed out without the code emailed to the invited address.
        $as('member@example.test')->post($path.'/accept', $account)->assertRedirect(self::ORIGIN.$path);
        $this->freshRequest()->post($path.'/accept', $account)->assertRedirect();
        $this->freshRequest()->post($path.'/accept', [...$account, 'code' => '000000'])->assertRedirect(self::ORIGIN.$path);
        $this->assertNull($acceptedBy());
        $this->assertDatabaseMissing('users', ['email' => 'guest@example.test'], 'auth-manager');

        // The same holds once the invited address has an account, which alone can accept.
        $guest = app(EmbeddedContext::class)->run(fn (): ProviderUser => ProviderUser::factory()->create([
            'email' => 'guest@example.test', 'password' => self::PASSWORD, 'user_role' => 'user',
        ]));
        $as('member@example.test')->post($path.'/accept')->assertRedirect(self::ORIGIN.$path);
        $this->assertNull($acceptedBy());
        $as('guest@example.test')->post($path.'/accept')->assertRedirect(self::ORIGIN.'/auth/invitations/accepted');
        $this->assertSame((int) $guest->getKey(), (int) $acceptedBy());
    }

    public function test_provider_mail_uses_the_shared_transport_without_entering_the_host_delivery_log(): void
    {
        Exceptions::fake();
        [$provider] = $this->grantedClient();
        $host = User::factory()->approved()->create(['email' => $provider->email]);

        app(EmbeddedContext::class)->run(fn () => Mail::raw('Provider message', fn ($mail) => $mail->to($provider->email)->subject('Provider message')));
        $this->assertSame(0, MailDelivery::count());
        Exceptions::assertNothingReported();

        Mail::raw('Host message', fn ($mail) => $mail->to($host->email)->subject('Host message'));
        $this->assertSame($host->id, MailDelivery::sole()->user_id);
        Exceptions::assertNothingReported();
    }

    public function test_the_mounted_provider_leaves_host_routes_and_credential_pages_separate(): void
    {
        $connection = DB::getDefaultConnection();
        config(['bherila-auth.oauth_client.client_id' => 'vora-client', 'bherila-auth.oauth_client.client_secret' => 'secret']);

        $this->assertSame('embedded', SignIn::mode());
        $this->assertSame(self::ORIGIN.'/auth', config('bherila-auth.oauth_client.base_url'));
        $this->assertSame('/login', route('login', absolute: false));
        $this->assertSame('/auth/login', route('auth-manager.login', absolute: false));
        $this->assertStringStartsWith(self::ORIGIN.'/auth/oauth/authorize?', (string) $this->get('/login')->assertRedirect()->headers->get('Location'));
        $this->get('/auth/login')->assertOk()->assertSee('action="'.self::ORIGIN.'/auth/login"', false);
        $this->get('/register')->assertNotFound();
        $this->post('/login', ['email' => 'person@example.test', 'password' => self::PASSWORD])->assertMethodNotAllowed();
        $this->post('/oauth/token')->assertNotFound();
        $this->get('/privacy')->assertOk();
        $this->assertSame('web', auth()->getDefaultDriver());
        $this->assertSame($connection, DB::getDefaultConnection());
    }

    public function test_provider_sessions_and_auth_events_do_not_authenticate_or_update_host_accounts(): void
    {
        [$provider] = $this->grantedClient();
        $host = User::factory()->approved()->create(['email' => $provider->email]);
        $page = $this->get('/auth/login')->assertOk();
        $session = $page->getCookie('auth_manager_session');
        $this->assertNotNull($session);
        $this->assertSame('/auth', $session->getPath());
        $this->assertNull($session->getDomain());
        $this->assertNull($page->getCookie((string) config('session.cookie')));
        $this->assertNull($page->getCookie('XSRF-TOKEN'));

        $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())
            ->post('/auth/login', ['email' => $provider->email, 'password' => self::PASSWORD])
            ->assertRedirect(self::ORIGIN.'/auth');

        $this->assertGuest('web');
        $this->assertNull($host->fresh()->last_login_at);
        $this->assertSame(1, User::count());
        $this->assertTrue(Schema::hasTable('auth_manager_users'));
        $this->assertTrue(Schema::hasTable('auth_manager_oauth_clients'));
        $this->assertTrue(Schema::hasColumn('auth_manager_application_invite_codes', 'generated'));
        $this->assertFalse(Schema::hasTable('application_invite_codes'));
        $this->assertFalse(Schema::hasTable('oauth_clients'));
        $this->assertSame([$provider->email], DB::table('auth_manager_users')->pluck('email')->all());
    }

    public function test_provider_password_login_uses_its_own_csrf_token(): void
    {
        [$provider] = $this->grantedClient();
        $page = $this->get('/auth/login')->assertOk();
        $session = $page->getCookie('auth_manager_session');
        $this->assertNotNull($session);
        preg_match('~<meta name="csrf-token" content="([^"]+)">~', (string) $page->getContent(), $match);
        $this->assertNotEmpty($match[1] ?? null);

        $this->app['env'] = 'production';
        try {
            $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())
                ->post('/auth/login', ['email' => $provider->email, 'password' => self::PASSWORD])->assertStatus(419);
            $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())
                ->post('/auth/login', ['email' => $provider->email, 'password' => self::PASSWORD, '_token' => $match[1]])
                ->assertRedirect(self::ORIGIN.'/auth');
        } finally {
            $this->app['env'] = 'testing';
        }
    }

    public function test_authorization_code_pkce_and_identity_use_real_provider_endpoints(): void
    {
        [$provider, $client, $secret] = $this->grantedClient();
        $verifier = Str::random(64);
        $query = [
            'client_id' => (string) $client->getKey(),
            'redirect_uri' => self::ORIGIN.'/oauth/callback',
            'response_type' => 'code', 'scope' => 'identity:read', 'state' => 'host-state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ];
        ksort($query);
        $authorize = '/auth/oauth/authorize?'.http_build_query($query);
        $guest = $this->get($authorize)->assertRedirect(self::ORIGIN.'/auth/login');
        $session = $guest->getCookie('auth_manager_session');
        $this->assertNotNull($session);
        $signedIn = $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())
            ->post('/auth/login', ['email' => $provider->email, 'password' => self::PASSWORD])->assertRedirect(self::ORIGIN.$authorize);
        $session = $signedIn->getCookie('auth_manager_session');
        $this->assertNotNull($session);
        $approved = $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())->get($authorize)->assertRedirect();
        parse_str((string) parse_url((string) $approved->headers->get('Location'), PHP_URL_QUERY), $response);
        $this->assertSame('host-state', $response['state'] ?? null);
        $this->assertNotEmpty($response['code'] ?? null);
        $parameters = [
            'grant_type' => 'authorization_code', 'client_id' => (string) $client->getKey(),
            'client_secret' => $secret, 'redirect_uri' => self::ORIGIN.'/oauth/callback',
            'code' => $response['code'], 'code_verifier' => $verifier,
        ];
        $token = $this->freshRequest()->post('/auth/oauth/token', $parameters)->assertOk()->json('access_token');
        $this->assertIsString($token);
        $this->freshRequest()->withToken($token)->getJson('/auth/api/oauth/user')->assertOk()
            ->assertJsonPath('sub', (string) $provider->getKey())->assertJsonPath('email', $provider->email);
        $this->freshRequest()->post('/auth/oauth/token', $parameters)->assertStatus(400);
        $this->assertGuest('web');
        $this->assertSame(0, User::count());
    }

    public function test_disabled_and_deleted_provider_accounts_cannot_start_a_session(): void
    {
        [$provider] = $this->grantedClient();
        app(EmbeddedContext::class)->run(fn () => ProviderUser::whereKey($provider->getKey())->update(['disabled_at' => now()]));
        $page = $this->get('/auth/login');
        $session = $page->getCookie('auth_manager_session');
        $this->assertNotNull($session);
        $refused = $this->freshRequest()->from(self::ORIGIN.'/auth/login')->withCookie('auth_manager_session', (string) $session->getValue())
            ->post('/auth/login', ['email' => $provider->email, 'password' => self::PASSWORD])->assertRedirect(self::ORIGIN.'/auth/login');
        $this->assertGuest('auth-manager');
        $session = $refused->getCookie('auth_manager_session');
        $this->assertNotNull($session);
        $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())
            ->get('/auth/login')->assertSee('Your account is disabled.');

        app(EmbeddedContext::class)->run(fn () => ProviderUser::whereKey($provider->getKey())->delete());
        $page = $this->freshRequest()->get('/auth/login');
        $session = $page->getCookie('auth_manager_session');
        $this->assertNotNull($session);
        $refused = $this->freshRequest()->from(self::ORIGIN.'/auth/login')->withCookie('auth_manager_session', (string) $session->getValue())
            ->post('/auth/login', ['email' => $provider->email, 'password' => self::PASSWORD])->assertRedirect(self::ORIGIN.'/auth/login');
        $this->assertGuest('auth-manager');
        $this->assertSame(0, User::count());
    }
}
