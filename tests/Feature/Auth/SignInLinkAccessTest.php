<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use App\Services\Auth\SignIn;
use BWH\Auth\SignInLinks\SignInLinks;
use BWH\Auth\SignInLinks\SignInLinkSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Break-glass access: an operator on the application host issues a single-use link
 * (`php artisan bherila-auth:sign-in-link`), and the session it starts gets through
 * RequireProviderAccount without asking the provider, for administrators only.
 */
class SignInLinkAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        // Provider status checks on: a break-glass session must never make one.
        config(['bherila-auth.provider_identity.enabled' => true]);
    }

    private function administrator(array $attributes = []): User
    {
        return User::factory()->admin()->create(['oauth_provider' => SignIn::provider(), 'oauth_subject' => 'subject-admin'] + $attributes);
    }

    /** The path of a fresh link for the account. */
    private function link(User $user): string
    {
        $issued = app(SignInLinks::class)->issue($user, 'Provider outage drill', 10, 'operator');

        return (string) parse_url($issued->url(), PHP_URL_PATH);
    }

    private function signIn(User $user): string
    {
        $path = $this->link($user);
        $this->get($path)->assertOk();
        $this->assertGuest('web');
        $this->post($path)->assertRedirect();
        $this->assertAuthenticatedAs($user, 'web');
        $this->assertTrue(session()->has(SignInLinkSession::SESSION_KEY));

        return $path;
    }

    public function test_an_administrator_signs_in_while_the_provider_is_unreachable_and_signs_out_locally(): void
    {
        $administrator = $this->administrator();
        $path = $this->signIn($administrator);
        $this->assertStringStartsWith('/api/auth/sign-in-link/', $path);

        $this->getJson('/api/admin/invites')->assertOk();
        $this->postJson('/logout')->assertOk();
        $this->assertGuest('web');

        // Single use.
        $this->post($path)->assertNotFound();
        $this->assertGuest('web');
        Http::assertNothingSent();
    }

    public function test_an_unbound_administrator_can_use_a_link(): void
    {
        $administrator = User::factory()->admin()->create(['oauth_provider' => null, 'oauth_subject' => null]);
        $this->signIn($administrator);

        $this->getJson('/api/admin/invites')->assertOk();
        Http::assertNothingSent();
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function ineligibleAccounts(): array
    {
        return [
            'not an administrator' => [['is_admin' => false]],
            'disabled' => [['is_disabled' => true]],
        ];
    }

    /** @param  array<string, mixed>  $changes */
    #[DataProvider('ineligibleAccounts')]
    public function test_a_link_never_signs_in_an_account_that_is_not_an_eligible_administrator(array $changes): void
    {
        User::factory()->create(); // Account 1 is always an administrator.
        $account = $this->administrator();
        $account->forceFill($changes)->saveQuietly();
        $path = $this->link($account);

        $this->post($path)->assertNotFound();
        $this->assertGuest('web');
        // Refused links are spent: fixing the account later does not revive them.
        $account->forceFill(['is_admin' => true, 'is_disabled' => false])->saveQuietly();
        $this->post($path)->assertNotFound();
        $this->assertGuest('web');
    }

    public function test_the_session_ends_when_it_expires_or_the_feature_is_turned_off(): void
    {
        $administrator = $this->administrator();
        $this->signIn($administrator);
        $this->travel(61)->minutes();
        $this->getJson('/api/admin/invites')->assertUnauthorized();
        $this->assertGuest('web');

        $this->travelBack();
        $this->signIn($administrator);
        config(['bherila-auth.sign_in_links.enabled' => false]);
        $this->getJson('/api/admin/invites')->assertUnauthorized();
        $this->assertGuest('web');
    }

    public function test_the_marker_never_vouches_for_another_account_or_an_ordinary_unbound_session(): void
    {
        $this->signIn($this->administrator());
        $other = User::factory()->admin()->create(['oauth_provider' => null, 'oauth_subject' => null]);
        $this->actingAsUnbound($other, 'web');
        $this->getJson('/api/admin/invites')->assertUnauthorized();
        $this->assertGuest('web');

        $this->actingAsUnbound(User::factory()->admin()->create(['oauth_provider' => null, 'oauth_subject' => null]), 'web');
        $this->getJson('/api/admin/invites')->assertUnauthorized();
    }

    public function test_the_operator_command_prints_a_link_for_an_account_by_email(): void
    {
        $administrator = $this->administrator(['email' => 'operator-target@example.test']);

        $this->assertSame(0, Artisan::call('bherila-auth:sign-in-link', ['user' => $administrator->email, '--reason' => 'Provider outage drill']));
        $this->assertMatchesRegularExpression('#/api/auth/sign-in-link/[A-Za-z0-9_-]{43}#', Artisan::output());
    }
}
