<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireProviderAccount;
use App\Jobs\IssueProviderInviteAllowance;
use App\Models\InviteGrant;
use App\Models\ProviderInvitation;
use App\Models\User;
use App\Services\Admin\AdminActivityLog;
use App\Services\Auth\InviteLineage;
use App\Services\Auth\ProviderInviteRules;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\InviteAuthority;
use BWH\Auth\Testing\FakeApplicationInvitations;
use BWH\Auth\Testing\FakeApplicationInviteCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/** The identity provider's invite rules and admissions (docs/provider-invites.md). */
class ProviderInviteRulesTest extends TestCase
{
    use RefreshDatabase;

    private FakeApplicationInvitations $provider;

    private FakeApplicationInviteCodes $allowances;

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
        $this->provider = FakeApplicationInvitations::swap();
        $this->provider->withAuthority('5', new InviteAuthority(true, true));
        $this->allowances = FakeApplicationInviteCodes::swap();
        // Account 1 is always an administrator; keep it out of the way.
        User::factory()->create(['id' => 1]);
    }

    private function signedIn(User $user): static
    {
        return $this->actingAs($user)->withSession([RequireProviderAccount::SESSION_KEY => [$user->oauth_provider, $user->oauth_subject]]);
    }

    private function bound(string $subject, bool $admin = false): User
    {
        $factory = User::factory()->approved();

        return ($admin ? $factory->admin() : $factory)->create(['oauth_provider' => 'example', 'oauth_subject' => $subject]);
    }

    private static function admission(int $id, string $subject, ?string $invitedBy): array
    {
        return ['id' => $id, 'subject' => $subject, 'source' => $invitedBy === null ? 'group' : 'invitation', 'invited_by' => $invitedBy,
            'admitted_at' => '2026-12-03T10:00:00+00:00', 'payload' => null];
    }

    /** @param list<array<string, mixed>> $admissions */
    private static function admissions(array $admissions, ?int $nextAfter = null): array
    {
        return ['contract_version' => 1, 'application' => 'vora', 'admissions' => $admissions, 'next_after' => $nextAfter];
    }

    public function test_a_person_is_linked_to_whoever_the_provider_says_invited_them(): void
    {
        $inviter = $this->bound('7');
        $invitee = $this->bound('8');
        Http::fake(['https://id.example.test/api/reconciliation/admissions*' => Http::response(self::admissions([self::admission(3, '8', '7')]))]);

        $this->assertTrue(app(InviteLineage::class)->linkFromAdmission($invitee));

        $this->assertSame($inviter->id, $invitee->fresh()->invited_by_user_id);
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'subject=8'));
    }

    public function test_only_the_first_inviter_counts(): void
    {
        $first = $this->bound('6');
        $this->bound('7');
        $invitee = $this->bound('8');
        $invitee->forceFill(['invited_by_user_id' => $first->id])->save();
        Http::fake(['*' => Http::response(self::admissions([self::admission(3, '8', '7')]))]);

        app(InviteLineage::class)->linkFromAdmission($invitee);

        $this->assertSame($first->id, $invitee->fresh()->invited_by_user_id);
        Http::assertNothingSent();
    }

    public function test_an_edge_that_would_close_a_cycle_is_refused(): void
    {
        $a = $this->bound('7');
        $b = $this->bound('8');
        $b->forceFill(['invited_by_user_id' => $a->id])->save();

        $this->assertFalse(app(InviteLineage::class)->link($a, $b));
        $this->assertFalse(app(InviteLineage::class)->link($a, $a));
        $this->assertNull($a->fresh()->invited_by_user_id);
    }

    public function test_an_unreadable_admission_never_stops_anything(): void
    {
        $invitee = $this->bound('8');
        Http::fake(['*' => Http::response('', 500)]);

        $this->assertFalse(app(InviteLineage::class)->linkFromAdmission($invitee));
        $this->assertNull($invitee->fresh()->invited_by_user_id);
    }

    public function test_the_feed_links_everyone_whose_inviter_is_here_and_moves_on(): void
    {
        $inviter = $this->bound('7');
        $invitee = $this->bound('8');
        $orphan = $this->bound('9');
        Http::fake(['*' => Http::sequence()
            ->push(self::admissions([self::admission(3, '7', null), self::admission(4, '8', '7'), self::admission(5, '9', '404')]))
            ->push(self::admissions([]))]);

        $this->artisan('vora:sync-invite-lineage')->assertSuccessful();
        $this->artisan('vora:sync-invite-lineage')->assertSuccessful();

        $this->assertSame($inviter->id, $invitee->fresh()->invited_by_user_id);
        $this->assertNull($inviter->fresh()->invited_by_user_id);
        $this->assertNull($orphan->fresh()->invited_by_user_id);
        $this->assertSame(5, Cache::get(InviteLineage::CURSOR_KEY));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'after=5'));
    }

    public function test_the_admin_tree_shows_provider_edges(): void
    {
        $admin = $this->bound('5', admin: true);
        $inviter = $this->bound('7');
        $invitee = $this->bound('8');
        $invitee->forceFill(['invited_by_user_id' => $inviter->id])->save();

        $users = collect($this->signedIn($admin)->getJson('/api/admin/invites')->assertOk()->json('data.users'))->keyBy('id');

        $this->assertSame($inviter->id, $users[$invitee->id]['referrer_user_id']);
        $this->assertTrue($this->signedIn($admin)->getJson('/api/admin/invites')->json('data.settings.provider_invite_rules'));
    }

    public function test_under_the_providers_rules_a_member_invites_from_their_allowance_there(): void
    {
        $member = $this->bound('8');
        $this->provider->withAuthority('8', new InviteAuthority(true, true, null, 2));

        $this->signedIn($member)->getJson('/api/invitations')->assertOk()->assertJsonPath('data.balance', 2);
        $this->signedIn($member)->postJson('/api/invitations', ['email' => 'friend@example.test'])->assertCreated();

        $this->provider->assertCreated('friend@example.test', actor: '8');
        $this->assertNull(ProviderInvitation::query()->sole()->invite_grant_id);
    }

    public function test_under_the_providers_rules_a_local_balance_is_neither_needed_nor_spent(): void
    {
        $member = $this->bound('8');
        $grant = InviteGrant::create(['user_id' => $member->id, 'quantity' => 3, 'remaining' => 3]);
        $this->provider->withAuthority('8', new InviteAuthority(true, false, ApplicationInvitationError::InviteAllowanceSpent, 0));

        $this->signedIn($member)->postJson('/api/invitations', ['email' => 'friend@example.test'])
            ->assertForbidden()->assertJsonPath('message', 'You have no invites available. An administrator can issue you more.');

        $this->provider->assertNotCreated();
        $this->assertSame(3, $grant->fresh()->remaining);
    }

    public function test_a_cached_local_decision_cannot_replace_a_failed_fresh_lookup(): void
    {
        $member = $this->bound('8');
        $grant = InviteGrant::create(['user_id' => $member->id, 'quantity' => 1, 'remaining' => 1]);
        $client = $this->mock(ApplicationInvitations::class);
        $client->shouldReceive('authority')->with('8')->once()->andReturn(InviteAuthority::notInForce());
        $client->shouldReceive('authority')->with('8')->once()->andThrow(ApplicationInvitationException::for(ApplicationInvitationError::Unavailable));
        $client->shouldNotReceive('create');

        $this->signedIn($member)->getJson('/api/invitations')->assertOk()->assertJsonPath('data.balance', 1);
        $this->signedIn($member)->postJson('/api/invitations', ['email' => 'friend@example.test'])->assertStatus(503);
        $this->assertSame(1, $grant->fresh()->remaining);
        $this->assertDatabaseCount('provider_invitations', 0);
    }

    public function test_a_fresh_provider_refusal_overrides_a_cached_allowance(): void
    {
        $member = $this->bound('8');
        $this->provider->withAuthority('8', new InviteAuthority(true, true, null, 1));
        $this->signedIn($member)->getJson('/api/invitations')->assertOk()->assertJsonPath('data.balance', 1);
        $this->provider->withAuthority('8', new InviteAuthority(true, false, ApplicationInvitationError::InviteAllowanceSpent, 0));
        $this->signedIn($member)->postJson('/api/invitations', ['email' => 'friend@example.test'])->assertForbidden();
        $this->provider->assertNotCreated();
    }

    public function test_while_the_providers_list_sets_no_invite_rules_balances_here_still_decide(): void
    {
        $member = $this->bound('8');
        $grant = InviteGrant::create(['user_id' => $member->id, 'quantity' => 1, 'remaining' => 1]);

        $this->signedIn($member)->postJson('/api/invitations', ['email' => 'friend@example.test'])->assertCreated();
        $this->signedIn($member)->postJson('/api/invitations', ['email' => 'other@example.test'])->assertForbidden();

        $this->assertSame(0, $grant->fresh()->remaining);
    }

    public function test_lineage_and_invite_rules_can_be_enabled_independently(): void
    {
        config(['provider-invites.rules' => false, 'provider-invites.lineage' => true]);
        $this->assertTrue(InviteLineage::enabled());
        $this->assertFalse(ProviderInviteRules::enabled());
        config(['provider-invites.rules' => true, 'provider-invites.lineage' => false]);
        $this->assertFalse(InviteLineage::enabled());
        $this->assertTrue(ProviderInviteRules::enabled());
    }

    public function test_without_an_active_provider_rule_the_admin_pages_issue_and_report_spendable_local_grants(): void
    {
        Queue::fake();
        $admin = $this->bound('5', admin: true);
        $member = $this->bound('8');
        $this->provider->withAuthority('5', InviteAuthority::notInForce());
        $this->signedIn($admin)->postJson("/api/admin/users/{$member->id}/invites", ['quantity' => 3])->assertOk();
        $this->signedIn($admin)->postJson('/api/admin/invites/issue', ['quantity' => 2])->assertOk();
        $page = $this->signedIn($admin)->getJson('/api/admin/invites')->assertOk()
            ->assertJsonPath('data.settings.provider_invite_rules', false);
        $this->assertSame(5, collect($page->json('data.users'))->keyBy('id')[$member->id]['balance']);
        Queue::assertNotPushed(IssueProviderInviteAllowance::class);
        (new IssueProviderInviteAllowance($member->id, $admin->id, 4, null))->handle(app(ProviderInviteRules::class));
        $this->assertSame([], $this->allowances->calls('setAllowance'));
        $this->signedIn($member)->getJson('/api/invitations')->assertOk()->assertJsonPath('data.balance', 5);
    }

    public function test_an_administrator_adds_invites_to_a_persons_allowance_at_the_provider(): void
    {
        $admin = $this->bound('5', admin: true);
        $member = $this->bound('8');
        $this->allowances->setAllowance('5', '8', 2);

        $this->signedIn($admin)->postJson("/api/admin/users/{$member->id}/invites", ['quantity' => 3, 'expires_in_days' => 30])
            ->assertOk();

        $allowance = $this->allowances->allowances('5')->allowances[0];
        $this->assertSame(['8', 5], [$allowance->subject, $allowance->remaining]);
        $this->assertNotNull($allowance->expiresAt);
        $this->assertSame(0, InviteGrant::query()->count());
    }

    public function test_someone_not_bound_to_the_provider_cannot_be_given_an_allowance(): void
    {
        $admin = $this->bound('5', admin: true);
        $local = User::factory()->approved()->create();

        $this->signedIn($admin)->postJson("/api/admin/users/{$local->id}/invites", ['quantity' => 3])->assertStatus(422);
        $this->assertSame([], $this->allowances->calls('setAllowance'));
    }

    public function test_issuing_to_everyone_is_queued_and_paced(): void
    {
        Queue::fake();
        $admin = $this->bound('5', admin: true);
        foreach (range(10, 41) as $subject) {
            $this->bound((string) $subject);
        }
        User::factory()->approved()->create(['can_receive_invites' => false, 'oauth_provider' => 'example', 'oauth_subject' => '99']);
        User::factory()->approved()->create();

        // The confirmation's count matches who is queued: not the account never bound to the provider.
        $this->signedIn($admin)->getJson('/api/admin/invites')->assertOk()->assertJsonPath('data.issue_to_all_recipients', 33);
        $this->signedIn($admin)->postJson('/api/admin/invites/issue', ['quantity' => 2])->assertOk();

        // The administrator and the 32 members; not the one barred from receiving invites.
        Queue::assertPushed(IssueProviderInviteAllowance::class, 33);
        Queue::assertPushed(IssueProviderInviteAllowance::class, fn (IssueProviderInviteAllowance $job): bool => $job->delay !== null);
        $record = AuthAuditLog::query()->where('event', AdminActivityLog::INVITES_ISSUED_TO_ALL)->sole();
        $this->assertSame($admin->id, $record->acting_user_id);
        $this->assertSame(['quantity' => 2, 'expires_in_days' => null, 'recipients' => 33, 'at_provider' => true], $record->metadata['admin']);
    }

    public function test_nothing_is_queued_for_everyone_when_it_cannot_be_recorded(): void
    {
        Queue::fake();
        $admin = $this->bound('5', admin: true);
        $this->bound('8');
        AuthAuditLog::creating(static fn (): bool => false);
        $this->withoutExceptionHandling();
        try {
            $this->signedIn($admin)->postJson('/api/admin/invites/issue', ['quantity' => 2]);
            $this->fail('Unrecorded invites must not be queued.');
        } catch (\RuntimeException $failure) {
            $this->assertSame('Admin activity was not recorded.', $failure->getMessage());
        } finally {
            AuthAuditLog::flushEventListeners();
        }

        Queue::assertNotPushed(IssueProviderInviteAllowance::class);
    }

    public function test_an_issue_job_adds_to_the_allowance(): void
    {
        $admin = $this->bound('5', admin: true);
        $member = $this->bound('8');

        (new IssueProviderInviteAllowance($member->id, $admin->id, 4, null))->handle(app(ProviderInviteRules::class));

        $this->assertSame(4, $this->allowances->allowances('5')->allowances[0]->remaining);
    }

    public function test_balances_move_to_the_provider_once(): void
    {
        $admin = $this->bound('5', admin: true);
        $member = $this->bound('8');
        $local = User::factory()->approved()->create();
        InviteGrant::create(['user_id' => $member->id, 'quantity' => 2, 'remaining' => 2, 'expires_at' => now()->addDays(10)]);
        InviteGrant::create(['user_id' => $member->id, 'quantity' => 1, 'remaining' => 1, 'expires_at' => now()->addDays(20)]);
        $kept = InviteGrant::create(['user_id' => $local->id, 'quantity' => 1, 'remaining' => 1]);

        $this->artisan('vora:move-invite-balances-to-provider', ['--actor' => $admin->id])->assertSuccessful();
        $this->assertSame([], $this->allowances->calls('setAllowance'));

        $this->artisan('vora:move-invite-balances-to-provider', ['--actor' => $admin->id, '--apply' => true, '--pace' => 0])->assertSuccessful();

        $allowance = $this->allowances->allowances('5')->allowances[0];
        $this->assertSame(['8', 3], [$allowance->subject, $allowance->remaining]);
        $this->assertSame(now()->addDays(20)->toDateString(), $allowance->expiresAt?->format('Y-m-d'));
        $this->assertSame(0, (int) InviteGrant::query()->where('user_id', $member->id)->sum('remaining'));
        $this->assertSame(1, $kept->fresh()->remaining);
    }
}
