<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use BWH\Auth\Http\Controllers\SignInLinkController;
use BWH\Auth\SignInLinks\SignInLinks;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\Support\EmbeddedAuthTestCase;

/**
 * Embedded mode turns the package's own routes off, so routes/sign-in-links.php
 * registers the link routes: a link the command prints must still work.
 */
class EmbeddedSignInLinkAccessTest extends EmbeddedAuthTestCase
{
    public function test_a_link_signs_an_administrator_in_to_the_host_and_never_the_mounted_provider(): void
    {
        Http::preventStrayRequests();
        $this->assertFalse(config('bherila-auth.routes.enabled'));
        $path = '/api/auth/sign-in-link/'.str_repeat('a', 43);
        $this->assertSame(SignInLinkController::class.'@consume', Route::getRoutes()->match(request()->create($path, 'POST'))->getActionName());

        $administrator = User::factory()->admin()->create(['oauth_provider' => null, 'oauth_subject' => null]);
        $issued = app(SignInLinks::class)->issue($administrator, 'Provider outage drill', 10, 'operator');
        $this->assertStringStartsWith(self::ORIGIN.'/api/auth/sign-in-link/', $issued->url());
        $path = (string) parse_url($issued->url(), PHP_URL_PATH);

        $this->get($path)->assertOk();
        $this->post($path)->assertRedirect();
        $this->assertAuthenticatedAs($administrator, 'web');
        $this->assertGuest('auth-manager');
        $this->getJson('/api/admin/invites')->assertOk();

        $this->postJson('/logout')->assertOk();
        $this->assertGuest('web');
        Http::assertNothingSent();
    }
}
