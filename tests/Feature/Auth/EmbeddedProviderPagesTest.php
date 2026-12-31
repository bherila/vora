<?php

namespace Tests\Feature\Auth;

use App\Support\SiteFeatures;
use Tests\Support\EmbeddedAuthTestCase;

/**
 * The mounted provider's own pages: drawn in vora's colours from configuration, and not a dead end
 * for a member who signs in there directly.
 */
class EmbeddedProviderPagesTest extends EmbeddedAuthTestCase
{
    public function test_the_invite_code_card_posts_to_the_mounted_provider(): void
    {
        $this->get('/auth/codes')
            ->assertOk()
            ->assertSee('data-test="invite-code-card"', false)
            ->assertSee('action="'.url('/auth/codes').'"', false)
            ->assertSeeInOrder(['id="invite-code"', 'id="invite-code-email"', 'Email me an invitation'], false);
    }

    public function test_the_sign_in_page_carries_vora_colours_inline_and_links_no_stylesheet(): void
    {
        $page = $this->get('/auth/login')->assertOk();
        $html = $page->getContent();

        $this->assertStringContainsString('--primary: 240 5.9% 10%', $html);
        $this->assertStringContainsString('--primary: 0 0% 98%', $html);
        $this->assertStringNotContainsString('theme-v1.css', $html);
        $this->assertStringNotContainsString('/auth/branding/', $html);
        $this->get('/auth/branding/theme-v1.css')->assertNotFound();
    }

    public function test_the_providers_pages_use_the_site_color(): void
    {
        $this->get('/auth/login')->assertOk()->assertSee('data-accent="rust"', false);

        foreach (['plum', 'cobalt', 'olive', 'orchid'] as $revision => $accent) {
            app(SiteFeatures::class)->save([], ['accent' => $accent], $revision);

            $this->freshRequest()->get('/auth/login')->assertOk()->assertSee('data-accent="'.$accent.'"', false);
        }
    }

    public function test_a_member_signing_in_at_the_provider_goes_on_to_vora_with_no_registered_application(): void
    {
        [$provider] = $this->grantedClient();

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
