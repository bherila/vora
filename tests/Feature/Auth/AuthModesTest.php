<?php

namespace Tests\Feature\Auth;

use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\ProviderLoginController;
use App\Http\Middleware\RequireProviderAccount;
use App\Models\User;
use App\Providers\AppServiceProvider;
use App\Services\Auth\SignIn;
use BWH\Auth\Http\Controllers\SignInLinkController;
use BWH\AuthManager\Providers\EmbeddedServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

/**
 * The seams between vora's two auth modes, external and embedded
 * (docs/auth-modes.md): which mode is accepted, which controller serves each
 * sign-in route, and what sign-out does. Local sign-in was removed; the OAuth
 * flow itself is covered by ProviderSignInTest.
 */
class AuthModesTest extends TestCase
{
    use RefreshDatabase;

    /** @return array<string, array{string}> */
    public static function modes(): array
    {
        return ['external' => ['provider'], 'embedded' => ['embedded']];
    }

    #[DataProvider('modes')]
    public function test_the_configured_mode_boots(string $mode): void
    {
        config(['auth.sign_in' => $mode]);

        $this->assertSame($mode, SignIn::mode());
    }

    /** @return array<string, array{mixed}> */
    public static function unsupportedModes(): array
    {
        return ['unset' => [null], 'empty' => [''], 'removed local mode' => ['local'], 'unknown' => ['unknown-mode'], 'not a string' => [true]];
    }

    #[DataProvider('unsupportedModes')]
    public function test_a_missing_or_unsupported_mode_fails_clearly_instead_of_falling_back(mixed $value): void
    {
        config(['auth.sign_in' => $value]);

        try {
            SignIn::mode();
            $this->fail('An unsupported sign-in mode must not be accepted.');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('Set AUTH_SIGN_IN to "provider"', $refused->getMessage());
            $this->assertStringContainsString('Local sign-in was removed', $refused->getMessage());
        }
    }

    public function test_an_unconfigured_installation_refuses_web_requests_but_not_artisan(): void
    {
        config(['auth.sign_in' => null]);
        $console = new \ReflectionProperty($this->app, 'isRunningInConsole');

        // Artisan stays usable so the operator can fix the configuration.
        (new AppServiceProvider($this->app))->boot();

        $console->setValue($this->app, false);
        try {
            (new AppServiceProvider($this->app))->boot();
            $this->fail('A web request must not be served without a sign-in mode.');
        } catch (RuntimeException $refused) {
            $this->assertStringContainsString('Set AUTH_SIGN_IN', $refused->getMessage());
        } finally {
            $console->setValue($this->app, true);
        }
    }

    #[DataProvider('modes')]
    public function test_sign_in_routes_resolve_to_the_right_controllers(string $mode): void
    {
        config(['auth.sign_in' => $mode]);

        $this->assertSame(LoginController::class.'@show', Route::getRoutes()->match(request()->create('/login'))->getActionName());
        $this->assertSame(ProviderLoginController::class.'@callback', Route::getRoutes()->match(request()->create('/oauth/callback'))->getActionName());
        $this->assertSame(ProviderLoginController::class.'@logout', Route::getRoutes()->match(request()->create('/logout', 'POST'))->getActionName());
        $this->assertSame(SignInLinkController::class.'@consume', Route::getRoutes()->match(request()->create('/api/auth/sign-in-link/'.str_repeat('a', 43), 'POST'))->getActionName());
    }

    public function test_external_login_redirects_to_the_provider_and_serves_no_local_credential_pages(): void
    {
        config([
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'client-1',
            'bherila-auth.oauth_client.client_secret' => 'secret-1',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);

        $location = (string) $this->get('/login')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith('https://id.example.test/oauth/authorize?', $location);

        $this->post('/login', ['email' => 'a@example.test', 'password' => 'secret'])->assertStatus(405);
        foreach (['/register', '/forgot-password', '/reset-password/token', '/login/two-factor/token', '/request-invitation', '/i/00000000-0000-0000-0000-000000000000', '/user/invites'] as $page) {
            $this->get($page)->assertNotFound();
        }
        foreach (['/api/auth/login', '/api/auth/register', '/api/waitlist', '/api/auth/confirm-password', '/api/auth/two-factor/verify', '/api/auth/forgot-password', '/api/change-password', '/api/invites'] as $endpoint) {
            $this->postJson($endpoint)->assertNotFound();
        }
    }

    public function test_external_logout_hands_the_provider_session_to_the_provider(): void
    {
        config([
            'bherila-auth.oauth_client.provider' => 'example',
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'client-1',
            'bherila-auth.oauth_client.client_secret' => 'secret-1',
        ]);
        $user = User::factory()->approved()->create(['oauth_provider' => 'example', 'oauth_subject' => '42']);

        $response = $this->actingAs($user)
            ->withSession([RequireProviderAccount::SESSION_KEY => ['example', '42']])
            ->postJson('/logout')->assertOk();

        $this->assertGuest();
        $this->assertStringStartsWith('https://id.example.test/oauth/end-session?', (string) $response->json('redirect'));
    }

    public function test_an_unbound_session_ends_at_the_next_request(): void
    {
        $user = User::factory()->approved()->create();

        $this->actingAsUnbound($user)->getJson('/api/account/storage')->assertUnauthorized();

        $this->assertGuest();
        $this->assertNull($user->fresh()->oauth_subject);
    }

    public function test_the_provider_is_not_mounted_in_external_mode(): void
    {
        $this->assertFalse(app()->providerIsLoaded(EmbeddedServiceProvider::class));
        $this->get('/auth/login')->assertNotFound();
        $this->post('/auth/oauth/token')->assertNotFound();
        $this->assertNull(config('auth.guards.auth-manager'));
    }
}
