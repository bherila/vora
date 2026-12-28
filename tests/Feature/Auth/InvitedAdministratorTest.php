<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireProviderAccount;
use App\Models\InviteGrant;
use App\Models\ProviderInvitation;
use App\Models\User;
use App\Services\Auth\ProviderInvitationService;
use BWH\Auth\Models\AuthAuditLog;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\InvitationStatus;
use BWH\Auth\OAuth\Invitations\InviteAuthority;
use BWH\Auth\Testing\FakeApplicationInvitations;
use BWH\Auth\Testing\FakeApplicationInviteLinks;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * An administrator can choose that whoever accepts an invitation becomes an administrator. The
 * right goes, once, to the provider subject that accepted that exact invitation.
 */
class InvitedAdministratorTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER_URL = 'https://id.example.test';

    private const ADDRESS = 'guest@example.test';

    private FakeApplicationInvitations $provider;

    private User $admin;

    /** @var array<string, mixed> who signs in at the provider next */
    private array $identity = ['email_verified' => true, 'sub' => 'guest1', 'name' => 'Example Guest', 'email' => self::ADDRESS, 'credential_version' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'auth.sign_in' => 'provider',
            'bherila-auth.oauth_client.provider' => 'example',
            'bherila-auth.oauth_client.base_url' => self::PROVIDER_URL,
            'bherila-auth.oauth_client.client_id' => 'client-1',
            'bherila-auth.oauth_client.client_secret' => 'secret-1',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);
        Http::fake([
            self::PROVIDER_URL.'/oauth/token' => fn () => Http::response(['access_token' => 'access-1', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            self::PROVIDER_URL.'/api/oauth/user' => fn () => Http::response($this->identity),
        ]);
        $this->provider = FakeApplicationInvitations::swap();
        // Account 1 is always an administrator; keep it out of the way.
        User::factory()->create(['id' => 1]);
        $this->admin = $this->bound('admin7', admin: true);
    }

    private function bound(string $subject, bool $admin = false): User
    {
        $factory = User::factory()->approved();

        return ($admin ? $factory->admin() : $factory)->create(['oauth_provider' => 'example', 'oauth_subject' => $subject]);
    }

    private function as(User $user): static
    {
        $this->flushSession();

        return $this->actingAs($user)->withSession([RequireProviderAccount::SESSION_KEY => [$user->oauth_provider, $user->oauth_subject]]);
    }

    /** @param array<string, mixed> $body */
    private function invite(User $inviter, array $body = ['grants_admin' => true]): ProviderInvitation
    {
        $id = $this->as($inviter)->postJson('/api/invitations', ['email' => self::ADDRESS, ...$body])->assertCreated()->json('data.invitation.id');

        return ProviderInvitation::query()->findOrFail($id);
    }

    private function choose(User $actor, ProviderInvitation $invitation, bool $admin): TestResponse
    {
        return $this->as($actor)->patchJson("/api/invitations/{$invitation->id}/administrator", ['grants_admin' => $admin]);
    }

    /** The whole provider round trip, as a fresh visitor. */
    private function signIn(string $subject = 'guest1', string $email = self::ADDRESS): User
    {
        auth()->logout();
        $this->flushSession();
        $this->identity = [...$this->identity, 'sub' => $subject, 'email' => $email];
        parse_str((string) parse_url((string) $this->get('/login')->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);
        $this->get('/oauth/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]))->assertRedirect();

        return User::query()->where('oauth_subject', $subject)->sole();
    }

    private function refreshStatuses(): void
    {
        $this->artisan('vora:refresh-invitation-statuses')->assertSuccessful();
    }

    private function audits(string $event = 'application_admin_changed'): int
    {
        return AuthAuditLog::query()->where('event', $event)->count();
    }

    public function test_the_invited_person_is_an_administrator_on_their_first_visit(): void
    {
        $invitation = $this->invite($this->admin);
        $this->assertSame($this->admin->id, $invitation->admin_requested_by_user_id);
        $this->as($this->admin)->getJson('/api/invitations')
            ->assertJsonPath('data.can_grant_admin', true)
            ->assertJsonPath('data.invitations.0.admin_right', 'requested');
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');

        $guest = $this->signIn();

        $this->assertTrue($guest->is_admin);
        $this->assertTrue(auth()->user()->isAdmin());
        $this->getJson('/api/invitations')->assertOk()->assertJsonPath('data.is_admin', true)
            ->assertJsonPath('data.invitations.0.status', 'accepted')
            ->assertJsonPath('data.invitations.0.admin_right', 'granted');

        // Recorded as a change made by hand is, naming who chose it, without the guest's own address or browser.
        $audit = AuthAuditLog::query()->where('event', 'application_admin_changed')->sole();
        $this->assertSame([$guest->id, $this->admin->id, self::ADDRESS, true], [$audit->user_id, $audit->acting_user_id, $audit->email, $audit->succeeded]);
        $this->assertSame(['before' => ['application_admin' => false], 'after' => ['application_admin' => true], 'invitation_id' => $invitation->id], $audit->metadata);
        $this->assertNull($audit->ip_address);
        $this->assertNull($audit->user_agent);
    }

    public function test_an_invitation_without_the_choice_gives_nothing(): void
    {
        $invitation = $this->invite($this->admin, []);
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');

        $this->assertFalse($this->signIn()->isAdmin());
        $this->refreshStatuses();

        $this->assertFalse(User::query()->where('oauth_subject', 'guest1')->sole()->isAdmin());
        $this->assertSame(0, $this->audits());
        // Nothing to ask the provider about at sign-in.
        $this->provider->assertRequestCount(0, 'status');
    }

    public function test_an_ordinary_inviter_admits_a_person_without_the_right(): void
    {
        $inviter = $this->bound('member8');
        InviteGrant::create(['user_id' => $inviter->id, 'quantity' => 1, 'remaining' => 1]);
        $invitation = $this->invite($inviter, []);
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');

        $guest = $this->signIn();

        $this->assertTrue($guest->isApproved());
        $this->assertFalse($guest->isAdmin());
        $this->assertSame(ProviderInvitation::ACCEPTED, $invitation->refresh()->status);
        $this->assertNull($invitation->admin_outcome);
    }

    /** @return array<string, array{array<string, mixed>, bool}> */
    public static function ineligibleRequesters(): array
    {
        return [
            'a member with invites' => [['is_admin' => false], true],
            'a member, even to say no' => [['is_admin' => false], false],
            'an administrator with an unverified address' => [['email_verified_at' => null], true],
        ];
    }

    /** @param array<string, mixed> $state */
    #[DataProvider('ineligibleRequesters')]
    public function test_only_an_eligible_administrator_may_send_the_choice(array $state, bool $value): void
    {
        $this->admin->forceFill($state)->save();
        InviteGrant::create(['user_id' => $this->admin->id, 'quantity' => 2, 'remaining' => 2]);
        // Refused outright, not sent without the right. Under the provider's rules too, where members may invite.
        $this->provider->withAuthority('admin7', new InviteAuthority(inForce: true, allowed: true, remaining: 2));
        $this->as($this->admin)->postJson('/api/invitations', ['email' => self::ADDRESS, 'grants_admin' => $value])->assertForbidden();

        $this->provider->assertNotCreated();
        $this->assertDatabaseCount('provider_invitations', 0);
        $this->assertSame(2, InviteGrant::query()->sole()->remaining);
    }

    public function test_an_administrator_demoted_during_the_request_is_refused_before_anything_is_sent(): void
    {
        User::query()->whereKey($this->admin->id)->update(['is_admin' => false]);
        InviteGrant::create(['user_id' => $this->admin->id, 'quantity' => 1, 'remaining' => 1]);

        try {
            // This copy still says administrator.
            app(ProviderInvitationService::class)->create($this->admin, self::ADDRESS, admin: true);
            $this->fail('Authority must be rechecked under lock.');
        } catch (HttpException $refused) {
            $this->assertSame(403, $refused->getStatusCode());
        }
        $this->provider->assertNotCreated();
    }

    public function test_the_invited_address_alone_gives_nothing(): void
    {
        $invitation = $this->invite($this->admin);
        // Signed in with the invited address, admitted some other way: nobody accepted this invitation.
        $this->assertFalse($this->signIn('other2')->isAdmin());
        $this->assertSame(ProviderInvitation::PENDING, $invitation->refresh()->status);
        $this->assertNull($invitation->admin_outcome);

        // Someone else accepted it, then their address changed hands.
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');
        $this->assertFalse($this->signIn('other2')->isAdmin());
        $this->refreshStatuses();
        $this->assertFalse(User::query()->where('oauth_subject', 'other2')->sole()->isAdmin());

        // The right still reaches the person who accepted, whatever their address is now.
        $guest = $this->signIn('guest1', 'moved@example.test');
        $this->refreshStatuses();
        $this->assertTrue($guest->refresh()->isAdmin());
        $this->assertFalse(User::query()->where('oauth_subject', 'other2')->sole()->isAdmin());
        $this->assertSame(1, $this->audits());
    }

    public function test_a_subject_differing_only_in_case_is_someone_else(): void
    {
        $invitation = $this->invite($this->admin);
        $this->provider->accept($invitation->provider_invitation_id, 'GUEST1');

        $this->assertFalse($this->signIn('guest1')->isAdmin());
        $this->refreshStatuses();

        $this->assertFalse(User::query()->where('oauth_subject', 'guest1')->sole()->isAdmin());
    }

    public function test_a_provider_that_does_not_say_who_accepted_gives_nobody_the_right(): void
    {
        $invitation = $this->invite($this->admin);
        $this->provider->accept($invitation->provider_invitation_id);

        $this->assertFalse($this->signIn()->isAdmin());
        $this->assertNull($invitation->refresh()->admin_outcome);

        // Once it does say, the scheduled check acts on the choice.
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');
        $this->refreshStatuses();
        $this->assertTrue(User::query()->where('oauth_subject', 'guest1')->sole()->isAdmin());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function lostAuthority(): array
    {
        return [
            'no longer an administrator' => [['is_admin' => false]],
            'disabled' => [['is_disabled' => true]],
            'banned' => [['banned_at' => '2026-12-01 00:00:00']],
            'deactivated' => [['deactivated_at' => '2026-12-01 00:00:00']],
            'deleted' => [['deleted_at' => '2026-12-01 00:00:00']],
        ];
    }

    /** @param array<string, mixed> $state */
    #[DataProvider('lostAuthority')]
    public function test_the_person_joins_without_the_right_when_whoever_chose_it_has_lost_theirs(array $state): void
    {
        $this->bound('admin9', admin: true);
        $invitation = $this->invite($this->admin);
        User::query()->whereKey($this->admin->id)->update($state);
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');

        $guest = $this->signIn();

        $this->assertFalse($guest->isAdmin());
        $this->assertSame([ProviderInvitation::ACCEPTED, ProviderInvitation::ADMIN_DECLINED], [$invitation->refresh()->status, $invitation->admin_outcome]);
        $audit = AuthAuditLog::query()->where('event', 'invitation_admin_declined')->sole();
        $this->assertSame([$guest->id, $this->admin->id, false, 'administrator_not_eligible'],
            [$audit->user_id, $audit->acting_user_id, $audit->succeeded, $audit->reason]);

        // Decided for good: getting their own right back gives it to nobody else.
        User::withTrashed()->whereKey($this->admin->id)->update(['is_admin' => true, 'is_disabled' => false, 'banned_at' => null, 'deactivated_at' => null, 'deleted_at' => null]);
        $this->signIn();
        $this->refreshStatuses();
        $this->assertFalse($guest->refresh()->isAdmin());
        $this->assertSame(0, $this->audits());
    }

    /** @return array<string, array{string}> */
    public static function endings(): array
    {
        return ['revoked' => ['revoked'], 'superseded' => ['superseded'], 'closed by a check' => ['closed'],
            'closed by a refused resend' => ['closed-resend'], 'reported revoked' => ['reported']];
    }

    #[DataProvider('endings')]
    public function test_an_invitation_that_ended_never_gives_the_right(string $ending): void
    {
        $invitation = $this->invite($this->admin);
        match ($ending) {
            'revoked' => $this->as($this->admin)->postJson("/api/invitations/{$invitation->id}/revoke")->assertOk(),
            'superseded' => $this->invite($this->admin, []),
            'closed' => (function (): void {
                $this->provider->refuseNext('status', ApplicationInvitationError::InvitationNotFound);
                $this->refreshStatuses();
            })(),
            'closed-resend' => (function () use ($invitation): void {
                $this->provider->refuseNext('resend', ApplicationInvitationError::InvitationNotFound);
                $this->as($this->admin)->postJson("/api/invitations/{$invitation->id}/resend")->assertNotFound();
            })(),
            'reported' => (function () use ($invitation): void {
                $this->provider->revoke('admin7', $invitation->provider_invitation_id);
                $this->refreshStatuses();
            })(),
        };
        $status = $invitation->refresh()->status;
        $this->assertContains($status, [ProviderInvitation::REVOKED, ProviderInvitation::SUPERSEDED, ProviderInvitation::CLOSED]);
        $this->assertNull($invitation->admin_requested_by_user_id);

        // Even if the provider were to say it was accepted after all.
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');
        $guest = $this->signIn();
        $this->refreshStatuses();

        $this->assertFalse($guest->refresh()->isAdmin());
        $this->assertSame($status, $invitation->refresh()->status);
        $this->assertSame(0, $this->audits());
    }

    public function test_a_row_that_ended_with_a_choice_left_on_it_gives_nothing(): void
    {
        // As a write from an older copy of the row could leave it.
        foreach ([ProviderInvitation::REVOKED, ProviderInvitation::SUPERSEDED, ProviderInvitation::CLOSED] as $status) {
            $invitation = $this->invite($this->admin);
            $invitation->forceFill(['status' => $status])->save();
            $this->provider->accept($invitation->provider_invitation_id, 'guest1');
        }

        $guest = $this->signIn();
        $this->refreshStatuses();

        $this->assertFalse($guest->refresh()->isAdmin());
    }

    public function test_an_expired_invitation_gives_nothing(): void
    {
        $this->invite($this->admin);
        $this->travel(8)->days();

        $guest = $this->signIn();
        $this->refreshStatuses();

        $this->assertFalse($guest->refresh()->isAdmin());
    }

    public function test_inviting_again_without_the_choice_does_not_inherit_it_and_resending_keeps_it(): void
    {
        $first = $this->invite($this->admin);
        $this->as($this->admin)->postJson("/api/invitations/{$first->id}/resend")->assertOk()
            ->assertJsonPath('data.invitation.admin_right', 'requested');
        $this->assertSame($this->admin->id, $first->refresh()->admin_requested_by_user_id);

        $second = $this->invite($this->admin, []);
        $this->assertSame(ProviderInvitation::SUPERSEDED, $first->refresh()->status);
        $this->assertNull($second->admin_requested_by_user_id);
        $this->provider->accept($second->provider_invitation_id, 'guest1');
        $this->assertFalse($this->signIn()->isAdmin());
    }

    public function test_a_resent_invitation_still_gives_the_right(): void
    {
        $invitation = $this->invite($this->admin);
        $this->travel(8)->days();
        $this->as($this->admin)->postJson("/api/invitations/{$invitation->id}/resend")->assertOk();
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');

        $this->assertTrue($this->signIn()->isAdmin());
    }

    public function test_a_right_removed_later_is_never_given_back(): void
    {
        $invitation = $this->invite($this->admin);
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');
        $guest = $this->signIn();
        $this->as($this->admin)->patchJson("/api/admin/users/{$guest->id}", ['is_admin' => false])->assertOk();
        // As if a run had read the row before the right was given.
        $this->provider->respondNext('status', new InvitationStatus($invitation->provider_invitation_id, 'accepted', new DateTimeImmutable('+5 days'), acceptedBy: 'guest1'));

        $this->signIn();
        $this->refreshStatuses();

        $this->assertFalse($guest->refresh()->isAdmin());
        // Given once, taken away once.
        $this->assertSame(2, $this->audits());
    }

    public function test_a_check_running_during_the_sign_in_gives_the_right_once(): void
    {
        $invitation = $this->invite($this->admin);
        $accepted = new InvitationStatus($invitation->provider_invitation_id, 'accepted', $invitation->expires_at->toDateTimeImmutable(), acceptedBy: 'guest1');
        $nested = false;
        $this->mock(ApplicationInvitations::class)->shouldReceive('status')->twice()
            ->andReturnUsing(function () use (&$nested, $accepted): InvitationStatus {
                if (! $nested) {
                    $nested = true;
                    // The scheduled check asks, and finishes, while the sign-in waits for its answer;
                    // then an administrator takes the right away again.
                    $this->assertSame(1, app(ProviderInvitationService::class)->refreshStatuses()['checked']);
                    $this->assertSame(1, $this->audits());
                    User::query()->where('oauth_subject', 'guest1')->update(['is_admin' => false]);
                }

                return $accepted;
            });

        $guest = $this->signIn();

        $this->assertFalse($guest->isAdmin());
        $this->assertSame(1, $this->audits());
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function restrictedAccounts(): array
    {
        return [
            'disabled' => [['is_disabled' => true]],
            'banned' => [['banned_at' => '2026-12-01 00:00:00']],
            'banned, content kept' => [['banned_at' => '2026-12-01 00:00:00', 'ban_hides_content' => false]],
            'deactivated' => [['deactivated_at' => '2026-12-01 00:00:00']],
            'deleted' => [['deleted_at' => '2026-12-01 00:00:00']],
            'not approved' => [['approved_at' => null]],
        ];
    }

    /** @param array<string, mixed> $state */
    #[DataProvider('restrictedAccounts')]
    public function test_a_restricted_account_is_not_given_the_right(array $state): void
    {
        $guest = $this->bound('guest1');
        $invitation = $this->invite($this->admin);
        User::query()->whereKey($guest->id)->update($state);
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');

        $this->refreshStatuses();

        $guest = User::withTrashed()->findOrFail($guest->id);
        $this->assertFalse($guest->is_admin);
        $this->assertSame(ProviderInvitation::ADMIN_DECLINED, $invitation->refresh()->admin_outcome);
        $this->assertSame('account_restricted', AuthAuditLog::query()->where('event', 'invitation_admin_declined')->sole()->reason);

        // Lifting the restriction later does not bring the right with it.
        User::withTrashed()->whereKey($guest->id)->update(['is_disabled' => false, 'banned_at' => null, 'deactivated_at' => null, 'deleted_at' => null, 'approved_at' => now()]);
        $this->signIn();
        $this->refreshStatuses();
        $this->assertFalse($guest->refresh()->is_admin);
    }

    public function test_the_right_is_never_given_without_its_audit_record(): void
    {
        $invitation = $this->invite($this->admin);
        $this->bound('guest1');
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');
        AuthAuditLog::creating(fn (AuthAuditLog $audit): bool => $audit->event !== 'application_admin_changed');

        try {
            app(ProviderInvitationService::class)->refreshStatuses();
            $this->fail('A right that cannot be recorded must not be given.');
        } catch (RuntimeException) {
            $this->assertFalse(User::query()->where('oauth_subject', 'guest1')->sole()->isAdmin());
            $this->assertNull($invitation->refresh()->admin_outcome);
        }
    }

    public function test_an_unreachable_provider_does_not_stop_the_sign_in_and_the_check_gives_the_right_later(): void
    {
        $invitation = $this->invite($this->admin);
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');
        $this->provider->refuseNext('status', ApplicationInvitationError::Unavailable);

        $guest = $this->signIn();
        $this->assertFalse($guest->isAdmin());

        $this->refreshStatuses();
        $this->assertTrue($guest->refresh()->isAdmin());
    }

    public function test_someone_who_accepts_long_before_joining_still_gets_the_right(): void
    {
        $invitation = $this->invite($this->admin);
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');
        // The check learns of the acceptance before there is an account to give anything to.
        $this->refreshStatuses();
        $this->assertSame([ProviderInvitation::ACCEPTED, null], [$invitation->refresh()->status, $invitation->admin_outcome]);
        $this->assertTrue(collect(app(Schedule::class)->events())
            ->sole(fn (Event $event): bool => str_contains((string) $event->command, 'vora:refresh-invitation-statuses'))->filtersPass($this->app));

        $this->travel(90)->days();
        $this->assertTrue($this->signIn()->isAdmin());
    }

    /** @return array<string, array{string}> */
    public static function earlyMarks(): array
    {
        return ['a refused revoke' => ['revoke'], 'a refused resend' => ['resend'], 'a refused resend, provider then unreachable' => ['resend-unknown'],
            'a sign-in with the address' => ['sign-in']];
    }

    #[DataProvider('earlyMarks')]
    public function test_marking_an_invitation_accepted_early_does_not_lose_the_choice(string $path): void
    {
        $invitation = $this->invite($this->admin);
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');
        if ($path === 'sign-in') {
            // The person's own first visit, while the provider cannot say who accepted.
            $this->provider->refuseNext('status', ApplicationInvitationError::Unavailable);
            $this->signIn();
        } else {
            if ($path === 'resend-unknown') {
                $this->provider->refuseNext('status', ApplicationInvitationError::Unavailable);
            }
            $action = $path === 'revoke' ? 'revoke' : 'resend';
            $this->as($this->admin)->postJson("/api/invitations/{$invitation->id}/{$action}")->assertConflict();
            $this->assertSame($path === 'resend-unknown' ? ProviderInvitation::PENDING : ProviderInvitation::ACCEPTED, $invitation->refresh()->status);
            $this->bound('guest1');
        }
        $this->assertFalse(User::query()->where('oauth_subject', 'guest1')->sole()->isAdmin());

        $this->refreshStatuses();

        $this->assertTrue(User::query()->where('oauth_subject', 'guest1')->sole()->isAdmin());
        $this->assertSame(1, $this->audits());
    }

    public function test_the_choice_can_be_made_on_an_invitation_already_pending(): void
    {
        // A member's invitation, recorded before there was a choice.
        $inviter = $this->bound('member8');
        $issued = $this->provider->create('member8', self::ADDRESS);
        $invitation = ProviderInvitation::query()->create(['oauth_provider' => 'example', 'provider_invitation_id' => $issued->id,
            'inviter_user_id' => $inviter->id, 'email' => self::ADDRESS, 'status' => ProviderInvitation::PENDING,
            'expires_at' => $issued->expiresAt, 'email_sent' => true]);

        $expires = $invitation->refresh()->expires_at->timestamp;
        $this->choose($this->admin, $invitation, true)->assertOk()
            ->assertJsonPath('data.invitation.admin_right', 'requested')->assertJsonPath('data.invitation.status', 'pending');
        $this->assertSame($expires, $invitation->refresh()->expires_at->timestamp);

        // No email and no new link: the provider was only asked how it stands.
        $this->assertSame(['create', 'status'], array_column($this->provider->calls(), 'operation'));
        $this->assertSame($issued->link(), $this->provider->invitation($issued->id)['link']);
        $this->assertSame([$inviter->id, $this->admin->id], [$invitation->refresh()->inviter_user_id, $invitation->admin_requested_by_user_id]);
        $audit = AuthAuditLog::query()->where('event', 'invitation_admin_changed')->sole();
        $this->assertSame([null, $this->admin->id, self::ADDRESS], [$audit->user_id, $audit->acting_user_id, $audit->email]);
        $this->assertSame(['before' => ['application_admin' => false], 'after' => ['application_admin' => true], 'invitation_id' => $invitation->id], $audit->metadata);
        // The member who sent it is not shown what an administrator chose.
        $this->as($inviter)->getJson('/api/invitations')->assertJsonPath('data.can_grant_admin', false)->assertJsonPath('data.invitations.0.admin_right', null);

        $this->provider->accept($issued->id, 'guest1');
        $this->assertTrue($this->signIn()->isAdmin());
        $this->assertSame($this->admin->id, AuthAuditLog::query()->where('event', 'application_admin_changed')->sole()->acting_user_id);
    }

    public function test_the_choice_can_be_taken_back_while_pending(): void
    {
        $invitation = $this->invite($this->admin);
        $this->assertSame(1, $this->audits('invitation_admin_changed'));

        $this->choose($this->admin, $invitation, false)->assertOk()->assertJsonPath('data.invitation.admin_right', null);
        // Saying it twice changes and records nothing more.
        $this->choose($this->admin, $invitation, false)->assertOk();

        $audit = AuthAuditLog::query()->where('event', 'invitation_admin_changed')->latest('id')->firstOrFail();
        $this->assertSame(['before' => ['application_admin' => true], 'after' => ['application_admin' => false], 'invitation_id' => $invitation->id], $audit->metadata);
        $this->assertSame(2, $this->audits('invitation_admin_changed'));
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');
        $this->assertFalse($this->signIn()->isAdmin());
    }

    /** @return array<string, array{bool, bool}> */
    public static function choosers(): array
    {
        return ['the inviter lost theirs' => [true, true], 'the last to choose lost theirs' => [false, false]];
    }

    #[DataProvider('choosers')]
    public function test_whoever_chose_last_is_the_one_checked_and_named(bool $inviterLosesAuthority, bool $given): void
    {
        $second = $this->bound('admin9', admin: true);
        $invitation = $this->invite($this->admin);
        $this->choose($second, $invitation, true)->assertOk();
        $this->assertSame([$this->admin->id, $second->id], [$invitation->refresh()->inviter_user_id, $invitation->admin_requested_by_user_id]);
        $this->assertSame(2, $this->audits('invitation_admin_changed'));
        User::query()->whereKey($inviterLosesAuthority ? $this->admin->id : $second->id)->update(['is_admin' => false]);
        $this->provider->accept($invitation->provider_invitation_id, 'guest1');

        $this->assertSame($given, $this->signIn()->isAdmin());

        $event = $given ? 'application_admin_changed' : 'invitation_admin_declined';
        $this->assertSame($second->id, AuthAuditLog::query()->where('event', $event)->sole()->acting_user_id);
    }

    public function test_only_an_eligible_administrator_may_change_the_choice(): void
    {
        $inviter = $this->bound('member8');
        InviteGrant::create(['user_id' => $inviter->id, 'quantity' => 1, 'remaining' => 1]);
        $invitation = $this->invite($inviter, []);

        // Not even the person who sent the invitation.
        $this->choose($inviter, $invitation, true)->assertForbidden();
        $this->choose($this->bound('member9'), $invitation, true)->assertForbidden();
        $this->admin->forceFill(['email_verified_at' => null])->save();
        $this->as($this->admin)->patchJson("/api/invitations/{$invitation->id}/administrator", ['grants_admin' => true])->assertForbidden();

        $this->provider->assertRequestCount(0, 'status');
        $this->assertNull($invitation->refresh()->admin_requested_by_user_id);
        $this->assertSame(0, $this->audits('invitation_admin_changed'));
    }

    public function test_authority_lost_while_the_provider_answers_refuses_the_change(): void
    {
        $invitation = $this->invite($this->admin, []);
        $this->mock(ApplicationInvitations::class)->shouldReceive('status')->once()->andReturnUsing(function () use ($invitation): InvitationStatus {
            User::query()->whereKey($this->admin->id)->update(['is_admin' => false]);

            return new InvitationStatus($invitation->provider_invitation_id, 'pending', $invitation->expires_at->toDateTimeImmutable());
        });

        $this->choose($this->admin, $invitation, true)->assertForbidden();

        $this->assertNull($invitation->refresh()->admin_requested_by_user_id);
    }

    /** @return array<string, array{string}> */
    public static function overInvitations(): array
    {
        return ['accepted here' => ['accepted'], 'revoked' => ['revoked'], 'superseded' => ['superseded'], 'closed' => ['closed'], 'expired' => ['expired'],
            'accepted at the provider only' => ['provider-accepted'], 'revoked at the provider only' => ['provider-revoked'], 'unknown to the provider' => ['provider-missing']];
    }

    #[DataProvider('overInvitations')]
    public function test_the_choice_cannot_change_once_the_invitation_is_over(string $state): void
    {
        foreach ([true, false] as $admin) {
            $invitation = $this->invite($this->admin, $admin ? [] : ['grants_admin' => true]);
            $before = $this->audits('invitation_admin_changed');
            $expected = 409;
            match ($state) {
                'expired' => $this->travel(8)->days(),
                'provider-accepted' => $this->provider->accept($invitation->provider_invitation_id, 'guest1'),
                'provider-revoked' => $this->provider->revoke('admin7', $invitation->provider_invitation_id),
                'provider-missing' => [$this->provider->refuseNext('status', ApplicationInvitationError::InvitationNotFound), $expected = 404],
                default => $invitation->forceFill(['status' => $state])->save(),
            };
            $requestedBy = $invitation->admin_requested_by_user_id;

            $this->choose($this->admin, $invitation, $admin)->assertStatus($expected);

            $invitation->refresh();
            $ended = in_array($invitation->status, [ProviderInvitation::REVOKED, ProviderInvitation::CLOSED], true) && str_starts_with($state, 'provider');
            $this->assertSame($ended ? null : $requestedBy, $invitation->admin_requested_by_user_id);
            $this->assertSame($before, $this->audits('invitation_admin_changed'));
        }
    }

    public function test_accepting_right_after_the_provider_answered_keeps_the_choice_and_gives_the_right_once(): void
    {
        $invitation = $this->invite($this->admin, []);
        $expires = $invitation->expires_at->toDateTimeImmutable();
        $this->mock(ApplicationInvitations::class)->shouldReceive('status')
            // Pending when asked; accepted by the time the choice is saved.
            ->andReturn(new InvitationStatus($invitation->provider_invitation_id, 'pending', $expires),
                new InvitationStatus($invitation->provider_invitation_id, 'accepted', $expires, acceptedBy: 'guest1'));

        $this->choose($this->admin, $invitation, true)->assertOk();
        $this->assertTrue($this->signIn()->isAdmin());
        $this->refreshStatuses();

        $this->assertSame(1, $this->audits());
    }

    public function test_someone_else_signing_in_with_the_address_does_not_end_the_choice(): void
    {
        $invitation = $this->invite($this->admin);
        $this->provider->refuseNext('status', ApplicationInvitationError::Unavailable);
        $this->signIn('other2');

        // Nobody accepted it, so it is still open and the choice can still be taken back.
        $this->assertSame(ProviderInvitation::PENDING, $invitation->refresh()->status);
        $this->choose($this->admin, $invitation, false)->assertOk()->assertJsonPath('data.invitation.admin_right', null);
    }

    public function test_an_acceptance_the_provider_reports_refuses_the_change_even_if_the_record_moved(): void
    {
        $invitation = $this->invite($this->admin, []);
        $this->mock(ApplicationInvitations::class)->shouldReceive('status')->once()->andReturnUsing(function () use ($invitation): InvitationStatus {
            // Another request rewrote the expiry meanwhile, so this answer is not recorded on the row.
            ProviderInvitation::query()->whereKey($invitation->id)->update(['expires_at' => now()->addDays(3)]);

            return new InvitationStatus($invitation->provider_invitation_id, 'accepted', new DateTimeImmutable('+5 days'), acceptedBy: 'guest1');
        });

        $this->choose($this->admin, $invitation, true)->assertConflict();

        $this->assertNull($invitation->refresh()->admin_requested_by_user_id);
    }

    /** @return array<string, array{bool}> */
    public static function choices(): array
    {
        return ['turning it on' => [true], 'turning it off' => [false]];
    }

    #[DataProvider('choices')]
    public function test_someone_joining_while_the_provider_answers_refuses_the_change(bool $admin): void
    {
        $invitation = $this->invite($this->admin, $admin ? [] : ['grants_admin' => true]);
        $expires = $invitation->expires_at->toDateTimeImmutable();
        $asked = 0;
        $this->mock(ApplicationInvitations::class)->shouldReceive('status')
            ->andReturnUsing(function () use (&$asked, $invitation, $expires): InvitationStatus {
                if (++$asked === 1) {
                    // Accepted and joined between this answer and the save.
                    $this->bound('guest1');
                    $invitation->fresh()->admin_requested_by_user_id === null
                        ? ProviderInvitation::query()->whereKey($invitation->id)->update(['status' => ProviderInvitation::ACCEPTED])
                        : app(ProviderInvitationService::class)->refreshStatuses();

                    return new InvitationStatus($invitation->provider_invitation_id, 'pending', $expires);
                }

                return new InvitationStatus($invitation->provider_invitation_id, 'accepted', $expires, acceptedBy: 'guest1');
            });

        $this->choose($this->admin, $invitation, $admin)->assertConflict()
            ->assertJsonPath('message', 'This invitation was already accepted. Change their administrator role in Admin → Users once they have joined.');

        // Refused either way: it had been chosen, and was given once, or it had not been.
        $this->assertSame(! $admin, User::query()->where('oauth_subject', 'guest1')->sole()->isAdmin());
        $this->assertSame($admin ? 0 : 1, $this->audits());
    }

    public function test_an_invite_link_cannot_carry_the_choice(): void
    {
        config(['provider-invites.rules' => true]);
        FakeApplicationInviteLinks::swap();
        $this->provider->withAuthority('admin7', new InviteAuthority(inForce: true, allowed: true));

        $this->as($this->admin)->postJson('/api/invite-links', ['grants_admin' => true])->assertUnprocessable()->assertJsonValidationErrors('grants_admin');

        $this->assertDatabaseCount('invite_links', 0);
        // Without it, the link admits a person and nothing more.
        $this->as($this->admin)->postJson('/api/invite-links')->assertCreated();
        $this->assertFalse($this->signIn()->isAdmin());
    }
}
