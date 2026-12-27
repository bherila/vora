<?php

namespace Tests\Feature\Localization;

use App\Models\User;
use App\Support\Locales;
use Dom\HTMLDocument;
use Illuminate\Auth\Events\Login;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class LocaleTest extends TestCase
{
    use RefreshDatabase;

    private function page(array $headers = [], ?string $cookie = null): TestResponse
    {
        if ($cookie !== null) {
            $this->withUnencryptedCookie(Locales::COOKIE, $cookie);
        }

        return $this->get('/user/settings', $headers);
    }

    #[TestWith(['de-DE, es-MX;q=0.8, fr;q=0.5', 'es'])]
    #[TestWith(['zh-TW,zh;q=0.9', 'zh-Hant'])]
    #[TestWith(['zh-CN', 'zh-Hans'])]
    #[TestWith(['de', 'en'])]
    public function test_a_page_answers_in_the_language_the_browser_asks_for(string $header, string $expected): void
    {
        $this->actingAs(User::factory()->create());

        $this->page(['Accept-Language' => $header])->assertOk()
            ->assertSee('<html lang="'.$expected.'"', false)
            ->assertHeader('Content-Language', $expected);
    }

    public function test_a_saved_choice_wins_over_the_browser_and_an_account_wins_over_both(): void
    {
        $member = User::factory()->create();
        $spanish = ['Accept-Language' => 'es'];

        $this->actingAs($member)->page($spanish, 'fr')->assertHeader('Content-Language', 'fr');

        $member->forceFill(['locale' => 'zh_Hant'])->save();
        $this->page($spanish, 'fr')->assertHeader('Content-Language', 'zh-Hant')
            ->assertPlainCookie(Locales::COOKIE, 'zh-Hant');
        Cookie::flushQueuedCookies();
        $this->page($spanish, 'zh-Hant')->assertCookieMissing(Locales::COOKIE);
    }

    public function test_a_cookie_that_is_not_a_language_is_ignored(): void
    {
        $this->actingAs(User::factory()->create())->page(['Accept-Language' => 'fr'], '"><script>')
            ->assertHeader('Content-Language', 'fr');
    }

    public function test_a_visitor_can_choose_a_language(): void
    {
        $this->postJson('/api/locale', ['locale' => 'zh_Hans'])->assertOk()->assertJsonPath('data.locale', 'zh_Hans')
            ->assertPlainCookie(Locales::COOKIE, 'zh-Hans');

        $cookie = $this->postJson('/api/locale', ['locale' => 'es'])->getCookie(Locales::COOKIE, false);
        $this->assertNotNull($cookie);
        $this->assertSame(['/', null, false, 'lax'], [$cookie->getPath(), $cookie->getDomain(), $cookie->isHttpOnly(), $cookie->getSameSite()]);
        $this->assertGreaterThan(now()->addDays(360)->getTimestamp(), $cookie->getExpiresTime());
    }

    public function test_a_member_keeps_their_choice_on_the_account(): void
    {
        $member = User::factory()->create();

        $this->actingAs($member)->postJson('/api/locale', ['locale' => 'fr'])->assertOk();

        $this->assertSame('fr', $member->refresh()->locale);
        $this->assertSame('fr', $member->preferredLocale());
    }

    /** Someone waiting for approval still has to be able to read why. */
    public function test_an_account_that_waits_for_approval_can_change_the_language(): void
    {
        $waiting = User::factory()->pendingApproval()->create();

        $this->actingAs($waiting)->postJson('/api/locale', ['locale' => 'es'])->assertOk();

        $this->assertSame('es', $waiting->refresh()->locale);
    }

    #[TestWith(['de'])]
    #[TestWith(['zh-Hans'])]
    #[TestWith([['es']])]
    #[TestWith([null])]
    public function test_only_a_language_vora_has_can_be_chosen(mixed $locale): void
    {
        $this->postJson('/api/locale', ['locale' => $locale])->assertUnprocessable()->assertJsonValidationErrors('locale');
    }

    public function test_changing_the_language_is_limited(): void
    {
        foreach (range(1, 30) as $_) {
            $this->postJson('/api/locale', ['locale' => 'es'])->assertOk();
        }
        $this->postJson('/api/locale', ['locale' => 'es'], ['Accept-Language' => 'es'])
            ->assertTooManyRequests()->assertJsonPath('message', __('Too Many Attempts.', locale: 'es'));
    }

    public function test_signing_in_keeps_the_language_in_use_until_the_member_chooses_one(): void
    {
        $member = User::factory()->create();
        app()->setLocale('fr');
        event(new Login('web', $member, false));
        $this->assertSame('fr', $member->refresh()->locale);

        app()->setLocale('es');
        event(new Login('web', $member, false));
        $this->assertSame('fr', $member->refresh()->locale);
    }

    public function test_validation_and_framework_messages_are_translated(): void
    {
        $spanish = ['Accept-Language' => 'es'];

        $this->postJson('/api/locale', [], $spanish)->assertUnprocessable()
            ->assertJsonPath('errors.locale.0', __('validation.required', ['attribute' => trans('validation.attributes.locale', locale: 'es')], 'es'));
        $this->getJson('/api/notifications', $spanish)->assertUnauthorized()
            ->assertJsonPath('message', __('Unauthenticated.', locale: 'es'));
        $this->assertNotSame('Unauthenticated.', __('Unauthenticated.', locale: 'es'));
    }

    #[TestWith(['/user/settings'])]
    #[TestWith(['/admin'])]
    public function test_the_first_link_leads_past_the_navigation_in_the_page_language(string $path): void
    {
        $page = $this->actingAs(User::factory()->admin()->create(['locale' => 'fr']))->get($path)->assertOk();
        $document = HTMLDocument::createFromString((string) $page->getContent(), LIBXML_NOERROR);
        $link = $document->body?->firstElementChild;

        $this->assertNotNull($link);
        $this->assertSame(__('ui::ui.skip', [], 'fr'), trim($link->textContent));
        $target = $document->querySelector((string) $link->getAttribute('href'));
        $this->assertSame('-1', $target?->getAttribute('tabindex'));
    }
}
