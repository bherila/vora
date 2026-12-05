<?php

namespace Tests\Feature\Auth;

use BWH\AuthManager\Embedded\EmbeddedContext;
use BWH\AuthManager\Models\RegisteredApplication;
use Tests\Support\EmbeddedAuthTestCase;

/**
 * The mounted provider's own pages: drawn in vora's colours, and not a dead end
 * for a member who signs in there directly.
 */
class EmbeddedProviderPagesTest extends EmbeddedAuthTestCase
{
    public function test_the_sign_in_page_loads_vora_theme(): void
    {
        $this->get('/auth/login')->assertOk()
            ->assertSee('href="/auth/branding/theme-v1.css"', false);

        $css = $this->get('/auth/branding/theme-v1.css')->assertOk();
        $this->assertStringStartsWith('text/css', (string) $css->headers->get('Content-Type'));
        $this->assertStringContainsString('--primary: 240 5.9% 10%;', (string) file_get_contents($css->baseResponse->getFile()->getPathname()));
    }

    public function test_a_member_signing_in_at_the_provider_goes_on_to_vora(): void
    {
        [$provider, $client] = $this->grantedClient();
        app(EmbeddedContext::class)->run(function () use ($client): void {
            RegisteredApplication::create(['key' => 'vora', 'name' => 'Vora',
                'launch_url' => self::ORIGIN.'/login', 'enabled' => true])->clients()->attach($client->getKey());
        });

        $page = $this->get('/auth/login')->assertOk();
        $cookie = $page->getCookie('auth_manager_session');
        $this->assertNotNull($cookie);
        $signedIn = $this->freshRequest()->withCookie('auth_manager_session', (string) $cookie->getValue())
            ->post('/auth/login', ['email' => $provider->email, 'password' => self::PASSWORD])
            ->assertRedirect(self::ORIGIN.'/auth');
        $session = $signedIn->getCookie('auth_manager_session');
        $this->assertNotNull($session);

        $this->freshRequest()->withCookie('auth_manager_session', (string) $session->getValue())
            ->get('/auth')->assertRedirect(self::ORIGIN.'/login');
    }

    public function test_a_finished_password_reset_continues_into_vora(): void
    {
        $this->assertSame('/login', config('auth-manager-embedded.overlay.bherila-auth.password_resets.redirect_after_reset'));
    }
}
