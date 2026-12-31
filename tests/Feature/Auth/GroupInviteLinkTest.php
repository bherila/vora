<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireProviderAccount;
use App\Models\User;
use BWH\Auth\OAuth\Invitations\InviteAuthority;
use BWH\Auth\Testing\FakeApplicationInvitations;
use BWH\Auth\Testing\FakeApplicationInviteCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GroupInviteLinkTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/admin/group-invite-links';

    private FakeApplicationInviteCodes $codes;

    protected function setUp(): void
    {
        parent::setUp();
        config(['auth.sign_in' => 'provider', 'provider-invites.rules' => true, 'bherila-auth.oauth_client.provider' => 'example', 'bherila-auth.oauth_client.base_url' => 'https://id.example.test']);
        $this->travelTo('2027-01-02 12:00:00');
        FakeApplicationInvitations::swap()->withAuthority('75', new InviteAuthority(true, true));
        $this->codes = FakeApplicationInviteCodes::swap(defaultAllowance: 500);
        User::factory()->create(['id' => 1]);
    }

    private function signIn(bool $admin = true): User
    {
        $factory = User::factory()->approved();
        $user = ($admin ? $factory->admin() : $factory)->create(['oauth_provider' => 'example', 'oauth_subject' => '75']);
        $this->actingAs($user)->withSession([RequireProviderAccount::SESSION_KEY => ['example', '75']]);

        return $user;
    }

    public function test_member_cannot_list_create_or_revoke_even_with_a_valid_form(): void
    {
        $this->signIn(false);
        $this->getJson(self::URL)->assertForbidden();
        $this->postJson(self::URL, ['max_uses' => 5])->assertForbidden();
        $this->postJson(self::URL.'/1/revoke')->assertForbidden();
        $this->codes->assertNothingRequested();
    }

    public function test_a_group_link_grants_only_site_access_and_returns_its_address_once(): void
    {
        $this->signIn();
        $this->codes->createCode('75', 25, label: 'Guest link: Private', payload: ['event' => 'private']);
        $this->codes->createCode('75', 25, label: 'Unrelated');
        $made = $this->postJson(self::URL, ['max_uses' => 8, 'label' => 'Neighbors'])->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.link.max_uses', 8)
            ->assertJsonPath('data.link.label', 'Neighbors')->assertJsonPath('data.link.status', 'active');
        $code = $this->codes->codes('75')[0];
        $this->assertSame(492, $this->codes->allowances('75')->allowances[0]->remaining);
        $this->assertNull($code->payload);
        $this->assertSame(now()->addDays(30)->getTimestamp(), $code->expiresAt?->getTimestamp());
        $this->assertStringStartsWith('https://id.example.test/codes?code=', $made->json('data.url'));
        $this->getJson(self::URL)->assertOk()->assertJsonCount(1, 'data.links')->assertJsonMissingPath('data.links.0.url')
            ->assertJsonMissingPath('data.links.0.hint')->assertDontSee('FAKE')->assertDontSee('Private')->assertDontSee('Unrelated');
        foreach ([1, 2] as $id) {
            $this->postJson(self::URL."/$id/revoke")->assertNotFound();
        }
        $this->assertCount(0, $this->codes->calls('revokeCode'));
        $this->postJson(self::URL.'/3/revoke')->assertOk()->assertJsonPath('data.link.status', 'revoked');
        $this->getJson(self::URL)->assertJsonPath('data.links.0.status', 'revoked');
        $this->assertSame(500, $this->codes->allowances('75')->allowances[0]->remaining);
    }

    public function test_reservations_never_fall_back_to_unmetered_codes(): void
    {
        $this->signIn();
        $this->codes = FakeApplicationInviteCodes::swap(defaultAllowance: 1);
        $this->postJson(self::URL, ['max_uses' => 2])->assertForbidden();
        $this->assertCount(0, $this->codes->calls('createCode'));
        config(['provider-invites.rules' => false]);
        $this->postJson(self::URL, ['max_uses' => 1])->assertForbidden();
        $this->assertCount(1, $this->codes->calls('reserveCode'));
    }

    public function test_embedded_group_links_require_an_explicit_opt_in(): void
    {
        $this->signIn();
        config(['auth.sign_in' => 'embedded']);
        $this->getJson(self::URL)->assertNotFound();
        $this->postJson(self::URL, ['max_uses' => 1])->assertNotFound();
        $this->postJson(self::URL.'/1/revoke')->assertNotFound();
        $this->codes->assertNothingRequested();

        config(['provider-invites.group_links' => true, 'bherila-auth.oauth_client.base_url' => 'https://app.example.test/auth']);
        $link = $this->postJson(self::URL, ['max_uses' => 2])->assertCreated();
        $this->assertStringStartsWith('https://app.example.test/auth/codes?code=', $link->json('data.url'));
        $this->assertCount(1, $this->codes->calls('reserveCode'));
    }

    public function test_custom_lifetime_and_limits_are_checked_and_access_is_rechecked(): void
    {
        $user = $this->signIn();
        foreach ([['max_uses' => 0], ['max_uses' => 501], ['expires_in_days' => 0], ['expires_in_days' => 91], ['grants_admin' => true], ['payload' => ['event' => 'other']]] as $bad) {
            $this->postJson(self::URL, $bad + ['max_uses' => 2])->assertUnprocessable();
        }
        $this->codes->assertNothingRequested();
        $this->postJson(self::URL, ['max_uses' => 500, 'expires_in_days' => 1])->assertCreated();
        $this->travel(25)->hours();
        $this->getJson(self::URL)->assertJsonPath('data.links.0.status', 'expired');
        User::whereKey($user->id)->update(['is_admin' => false]);
        $this->postJson(self::URL, ['max_uses' => 5])->assertForbidden();
        $this->assertCount(1, $this->codes->calls('reserveCode'));
    }
}
