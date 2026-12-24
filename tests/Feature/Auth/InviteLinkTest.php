<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireProviderAccount;
use App\Models\InviteLink;
use App\Models\User;
use App\Services\Auth\InviteLinkService;
use App\Services\Auth\ProviderInvitationService;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\InviteAuthority;
use BWH\Auth\Testing\FakeApplicationInvitations;
use BWH\Auth\Testing\FakeApplicationInviteLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Links people make to invite one person, and the page they open (docs/provider-invites.md). */
class InviteLinkTest extends TestCase
{
    use RefreshDatabase;

    private FakeApplicationInvitations $invitations;

    private FakeApplicationInviteLinks $provider;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'auth.sign_in' => 'provider',
            'provider-invites.rules' => true,
            'bherila-auth.oauth_client.provider' => 'example',
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'client-1',
            'bherila-auth.oauth_client.client_secret' => 'secret-1',
        ]);
        $this->invitations = FakeApplicationInvitations::swap();
        foreach (['7', '8', '9'] as $subject) {
            $this->invitations->withAuthority($subject, new InviteAuthority(true, true));
        }
        $this->provider = FakeApplicationInviteLinks::swap(remaining: 2);
        // Account 1 is always an administrator; keep it out of the way.
        User::factory()->create(['id' => 1]);
    }

    private function signedIn(User $user): static
    {
        return $this->actingAs($user)->withSession([RequireProviderAccount::SESSION_KEY => [$user->oauth_provider, $user->oauth_subject]]);
    }

    /** @param array<string, mixed> $attributes */
    private function bound(string $subject, bool $admin = false, array $attributes = []): User
    {
        $factory = User::factory()->approved();

        return ($admin ? $factory->admin() : $factory)->create([...$attributes, 'oauth_provider' => 'example', 'oauth_subject' => $subject]);
    }

    private function make(User $inviter): InviteLink
    {
        $id = $this->signedIn($inviter)->postJson('/api/invite-links')->assertCreated()->json('data.link.id');

        return InviteLink::query()->findOrFail($id);
    }

    /** Open a link as a visitor without an account. */
    private function open(string $code): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->flushSession()->get('/join/'.$code);
    }

    public function test_someone_makes_a_link_copies_it_again_and_it_names_them_to_a_visitor(): void
    {
        $inviter = $this->bound('8', attributes: ['display_name' => 'Avery <b>Example</b>']);

        $made = $this->signedIn($inviter)->postJson('/api/invite-links')->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.link.status', 'active');
        $url = $made->json('data.link.url');
        $link = InviteLink::query()->sole();
        $this->assertSame(route('join', ['code' => $link->code]), $url);
        $this->signedIn($inviter)->getJson('/api/invitations')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.links_available', true)->assertJsonPath('data.links.0.url', $url);

        $raw = (array) DB::table('invite_links')->sole();
        $this->assertStringNotContainsString((string) $link->code, json_encode($raw, JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('code', $link->toArray());

        $this->open(Str::lower((string) $link->code))->assertOk()
            ->assertSee('Avery <b>Example</b> invited you to')->assertDontSee('Avery <b>Example</b>', false)
            ->assertSee($link->provider_url)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertHeader('Cache-Control', 'no-store, private');
        // Opening it uses nothing up.
        $this->assertSame(InviteLink::ACTIVE, $link->fresh()->status);
        $this->assertCount(1, $this->provider->calls('createLink'));
    }

    public function test_someone_signed_in_is_not_sent_to_join_again(): void
    {
        $link = $this->make($this->bound('8'));

        $this->signedIn($this->bound('9'))->get('/join/'.$link->code)->assertOk()
            ->assertSee('You already have an account here')->assertDontSee((string) $link->provider_url);
    }

    public function test_a_link_that_is_over_does_not_say_whose_it_was(): void
    {
        $inviter = $this->bound('8', attributes: ['display_name' => 'Avery Example']);
        $cancelled = $this->make($inviter);
        $code = (string) $cancelled->code;
        $this->signedIn($inviter)->postJson("/api/invite-links/{$cancelled->id}/cancel")->assertOk()
            ->assertJsonPath('data.link.status', 'revoked')->assertJsonPath('data.link.url', null);
        $this->assertNull($cancelled->fresh()->code);
        $this->open($code)->assertNotFound()->assertSee('This invitation is over')->assertDontSee('Avery Example');

        $expiring = $this->make($inviter);
        $this->travelTo($expiring->expires_at->addMinute());
        $this->open((string) $expiring->code)->assertNotFound()->assertDontSee('Avery Example');
        $this->open('NOSUCH-LINK')->assertNotFound()->assertSee('This invitation is over');
    }

    public function test_only_its_maker_or_an_administrator_cancels_a_link_and_only_its_maker_sees_the_address(): void
    {
        $link = $this->make($this->bound('8', attributes: ['display_name' => 'Avery Example']));
        $other = $this->bound('9');
        $admin = $this->bound('7', admin: true);

        $this->signedIn($other)->postJson("/api/invite-links/{$link->id}/cancel")->assertNotFound();
        $this->signedIn($other)->getJson('/api/invitations')->assertJsonCount(0, 'data.links');
        $this->signedIn($admin)->getJson('/api/invitations')->assertJsonPath('data.links.0.url', null)
            ->assertJsonPath('data.links.0.invited_by', 'Avery Example');

        $this->signedIn($admin)->postJson("/api/invite-links/{$link->id}/cancel")->assertOk();
        // The provider lets only the person who made it cancel it.
        $this->assertSame(['8'], array_column($this->provider->calls('revokeLink'), 'actor'));
        $this->signedIn($admin)->postJson("/api/invite-links/{$link->id}/cancel")->assertStatus(409);
    }

    public function test_a_link_used_meanwhile_is_reported_as_used(): void
    {
        $inviter = $this->bound('8');
        $link = $this->make($inviter);
        $this->provider->markUsed($link->provider_link_id);

        $this->signedIn($inviter)->postJson("/api/invite-links/{$link->id}/cancel")
            ->assertStatus(409)->assertJsonPath('message', 'Someone already joined with this link.');
        $this->assertSame(InviteLink::USED, $link->fresh()->status);
        $this->assertNull($link->fresh()->provider_url);
    }

    public function test_the_schedule_and_the_page_learn_which_links_were_used(): void
    {
        $inviter = $this->bound('8');
        $first = $this->make($inviter);
        $second = $this->make($inviter);
        $this->provider->markUsed($first->provider_link_id);

        $this->artisan('vora:refresh-invitation-statuses')->assertSuccessful();
        $this->assertSame(InviteLink::USED, $first->fresh()->status);
        $this->assertSame(InviteLink::ACTIVE, $second->fresh()->status);

        $this->provider->markUsed($second->provider_link_id);
        $this->signedIn($inviter)->getJson('/api/invitations')->assertJsonPath('data.links.0.status', 'used');
        // Not asked again on every view, and nothing is left to ask about.
        $asked = count($this->provider->calls('links'));
        $this->signedIn($inviter)->getJson('/api/invitations')->assertOk();
        $this->assertCount($asked, $this->provider->calls('links'));
    }

    public function test_the_page_still_opens_when_the_provider_does_not_answer_about_links(): void
    {
        $inviter = $this->bound('8');
        $link = $this->make($inviter);
        $this->provider->refuseNext(ApplicationInvitationError::Unavailable);

        $this->signedIn($inviter)->getJson('/api/invitations')->assertOk()->assertJsonPath('data.links.0.id', $link->id);

        $this->provider->refuseNext(ApplicationInvitationError::Unavailable);
        $this->artisan('vora:refresh-invitation-statuses')->assertFailed();
    }

    public function test_someone_the_provider_no_longer_vouches_for_does_not_stop_the_others(): void
    {
        $this->make($this->bound('8'));
        $this->travel(1)->minutes();
        $used = $this->make($this->bound('9'));
        $this->provider->markUsed($used->provider_link_id)->refuseNext(ApplicationInvitationError::ActorNotEligible);

        $this->artisan('vora:refresh-invitation-statuses')->assertSuccessful();

        $this->assertSame(InviteLink::USED, $used->fresh()->status);
    }

    public function test_links_need_the_providers_rules_in_force_and_an_invite_left(): void
    {
        $inviter = $this->bound('8');
        $this->make($inviter);
        $this->make($inviter);
        $this->signedIn($inviter)->postJson('/api/invite-links')->assertForbidden();
        $this->assertSame(2, InviteLink::query()->count());

        $this->invitations->withAuthority('9', new InviteAuthority(false, true));
        $other = $this->bound('9');
        $this->signedIn($other)->getJson('/api/invitations')->assertJsonPath('data.links_available', false);
        $this->signedIn($other)->postJson('/api/invite-links')->assertForbidden();

        config(['provider-invites.rules' => false]);
        $this->signedIn($inviter)->postJson('/api/invite-links')->assertForbidden();
        $this->assertCount(3, $this->provider->calls('createLink'));
    }

    public function test_a_restricted_person_cannot_make_a_link(): void
    {
        $inviter = $this->bound('8');
        $stale = User::query()->findOrFail($inviter->id);
        $inviter->forceFill(['is_disabled' => true])->save();

        $this->expectExceptionMessage(ProviderInvitationService::noInvites());
        try {
            app(InviteLinkService::class)->create($stale);
        } finally {
            $this->assertCount(0, $this->provider->calls('createLink'));
        }
    }

    /** @return list<array{string}> */
    public static function restrictions(): array
    {
        return [['ban'], ['disable'], ['deactivate'], ['delete'], ['purge']];
    }

    #[DataProvider('restrictions')]
    public function test_restricting_someone_cancels_only_their_links(string $action): void
    {
        $admin = $this->bound('7', admin: true);
        $inviter = $this->bound('8');
        $theirs = $this->make($inviter);
        $other = $this->make($admin);

        (match ($action) {
            'ban' => $this->signedIn($admin)->postJson("/api/admin/users/{$inviter->id}/ban", ['hide_content' => false]),
            'disable' => $this->signedIn($admin)->patchJson("/api/admin/users/{$inviter->id}", ['is_disabled' => true]),
            'deactivate' => $this->signedIn($inviter)->postJson('/api/account/deactivate'),
            'delete' => $this->signedIn($inviter)->postJson('/api/account/delete'),
            'purge' => $this->signedIn($admin)->deleteJson("/api/admin/users/{$inviter->id}"),
        })->assertOk();

        $this->assertSame(['8'], array_column($this->provider->calls('revokeLink'), 'actor'));
        $this->assertContains($theirs->fresh()?->status, [InviteLink::REVOKED, null]);
        $this->assertSame(InviteLink::ACTIVE, $other->fresh()->status);
    }

    public function test_a_restriction_waits_for_the_provider_to_confirm(): void
    {
        $admin = $this->bound('7', admin: true);
        $inviter = $this->bound('8');
        $link = $this->make($inviter);
        $this->provider->refuseNext(ApplicationInvitationError::Unavailable);

        $this->signedIn($admin)->patchJson("/api/admin/users/{$inviter->id}", ['is_disabled' => true])->assertStatus(503);

        $this->assertFalse((bool) $inviter->fresh()->is_disabled);
        $this->assertSame(InviteLink::ACTIVE, $link->fresh()->status);
    }
}
