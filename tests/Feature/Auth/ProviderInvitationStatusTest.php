<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireProviderAccount;
use App\Models\ProviderInvitation;
use App\Models\User;
use App\Services\Auth\ProviderInvitationService;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationException;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\InvitationStatus;
use BWH\Auth\Testing\FakeApplicationInvitations;
use DateTimeImmutable;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * vora learns how its invitations stand by asking the provider, so the Invites page does not show
 * an accepted invitation as expired once its link's date passes.
 */
class ProviderInvitationStatusTest extends TestCase
{
    use RefreshDatabase;

    private FakeApplicationInvitations $provider;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'auth.sign_in' => 'provider',
            'bherila-auth.oauth_client.provider' => 'example',
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'client-1',
            'bherila-auth.oauth_client.client_secret' => 'secret-1',
        ]);
        $this->provider = FakeApplicationInvitations::swap();
        // Account 1 is always an administrator; it is not bound to the provider here.
        User::factory()->create(['id' => 1]);
    }

    private function bound(string $subject, bool $admin = false): User
    {
        $factory = User::factory()->approved();

        return ($admin ? $factory->admin() : $factory)->create(['oauth_provider' => 'example', 'oauth_subject' => $subject]);
    }

    /** An invitation the provider sent for $inviter, recorded here as vora records one. */
    private function invited(User $inviter, string $email): ProviderInvitation
    {
        $issued = $this->provider->create((string) $inviter->oauth_subject, $email);

        return ProviderInvitation::query()->create([
            'oauth_provider' => 'example',
            'provider_invitation_id' => $issued->id,
            'inviter_user_id' => $inviter->id,
            'email' => $email,
            'status' => ProviderInvitation::PENDING,
            'expires_at' => $issued->expiresAt,
            'email_sent' => true,
        ]);
    }

    public function test_an_accepted_invitation_is_shown_as_accepted_after_its_link_lapses(): void
    {
        $admin = $this->bound('7', admin: true);
        $invitation = $this->invited($admin, 'guest@example.test');
        $this->provider->accept($invitation->provider_invitation_id);

        $this->artisan('vora:refresh-invitation-statuses')->assertSuccessful();

        $this->assertSame(ProviderInvitation::ACCEPTED, $invitation->refresh()->status);
        $this->assertNotNull($invitation->status_checked_at);
        $this->assertSame('7', $this->provider->calls('status')[0]['actor']);

        // Long after the link's date, the page still says accepted.
        $this->travelTo($invitation->expires_at->addDays(3));
        $this->actingAs($admin)->withSession([RequireProviderAccount::SESSION_KEY => ['example', '7']])
            ->getJson('/api/invitations')->assertOk()
            ->assertJsonPath('data.invitations.0.status', 'accepted');
    }

    public function test_the_provider_reports_revocations_and_new_expiry_dates(): void
    {
        $admin = $this->bound('7', admin: true);
        $revoked = $this->invited($admin, 'one@example.test');
        $open = $this->invited($admin, 'two@example.test');
        $this->provider->revoke('7', $revoked->provider_invitation_id);
        $later = new DateTimeImmutable('+20 days');
        $this->provider->respondNext('status', new InvitationStatus($revoked->provider_invitation_id, 'revoked', $later))
            ->respondNext('status', new InvitationStatus($open->provider_invitation_id, 'pending', $later));

        $this->assertSame(['checked' => 2, 'changed' => 1], app(ProviderInvitationService::class)->refreshStatuses());

        $this->assertSame(ProviderInvitation::REVOKED, $revoked->refresh()->status);
        $this->assertSame(ProviderInvitation::PENDING, $open->refresh()->status);
        $this->assertSame($later->getTimestamp(), $open->expires_at->getTimestamp());
    }

    public function test_an_invitation_the_provider_no_longer_has_is_closed(): void
    {
        $admin = $this->bound('7', admin: true);
        $invitation = $this->invited($admin, 'guest@example.test');
        $this->provider->refuseNext('status', ApplicationInvitationError::InvitationNotFound);

        $this->artisan('vora:refresh-invitation-statuses')->assertSuccessful();

        $this->assertSame(ProviderInvitation::CLOSED, $invitation->refresh()->status);
    }

    public function test_an_unknown_asker_does_not_close_the_invitation(): void
    {
        $admin = $this->bound('7', admin: true);
        $invitation = $this->invited($admin, 'guest@example.test');
        // The same exception class as a missing invitation, but about who asked.
        $this->provider->refuseNext('status', ApplicationInvitationError::SubjectNotFound);

        $this->artisan('vora:refresh-invitation-statuses')->assertSuccessful();

        $this->assertSame(ProviderInvitation::PENDING, $invitation->refresh()->status);
        $this->assertNotNull($invitation->status_checked_at);
    }

    public function test_an_unavailable_provider_stops_the_run_and_fails_the_command(): void
    {
        $admin = $this->bound('7', admin: true);
        $first = $this->invited($admin, 'one@example.test');
        $this->invited($admin, 'two@example.test');
        $this->provider->refuseNext('status', ApplicationInvitationError::Unavailable);

        $this->artisan('vora:refresh-invitation-statuses')
            ->expectsOutputToContain('unavailable')
            ->doesntExpectOutputToContain('one@example.test')
            ->assertFailed();

        $this->provider->assertRequestCount(1, 'status');
        $this->assertSame(ProviderInvitation::PENDING, $first->refresh()->status);
        $this->assertNull($first->status_checked_at);
    }

    public function test_least_recently_checked_go_first_within_the_limit(): void
    {
        $admin = $this->bound('7', admin: true);
        $checked = $this->invited($admin, 'one@example.test');
        $checked->forceFill(['status_checked_at' => now()->subHour()])->save();
        $never = $this->invited($admin, 'two@example.test');
        $stale = $this->invited($admin, 'three@example.test');
        $stale->forceFill(['status_checked_at' => now()->subDay()])->save();

        $this->artisan('vora:refresh-invitation-statuses', ['--limit' => 2])->assertSuccessful();

        $this->assertSame(
            [$never->provider_invitation_id, $stale->provider_invitation_id],
            array_column($this->provider->calls('status'), 'invitation_id'),
        );
    }

    public function test_long_expired_and_settled_invitations_are_not_asked_about(): void
    {
        $admin = $this->bound('7', admin: true);
        $old = $this->invited($admin, 'one@example.test');
        $old->forceFill(['expires_at' => now()->subDays(ProviderInvitationService::STATUS_CHECK_DAYS + 1)])->save();
        $this->invited($admin, 'two@example.test')->forceFill(['status' => ProviderInvitation::REVOKED])->save();

        $this->artisan('vora:refresh-invitation-statuses')->assertSuccessful();

        $this->provider->assertRequestCount(0, 'status');
    }

    public function test_an_inviter_who_cannot_act_is_replaced_by_an_administrator(): void
    {
        $admin = $this->bound('7', admin: true);
        $inviter = $this->bound('8');
        $invitation = $this->invited($inviter, 'guest@example.test');
        // No longer bound to this provider, so it cannot ask (deleting it would revoke the invitation).
        User::query()->whereKey($inviter->id)->update(['oauth_provider' => null, 'oauth_subject' => null]);

        $this->artisan('vora:refresh-invitation-statuses')->assertSuccessful();

        $this->assertSame('7', $this->provider->calls('status')[0]['actor']);
        $this->assertSame(ProviderInvitation::PENDING, $invitation->refresh()->status);
        $this->assertNotNull($invitation->status_checked_at);
    }

    public function test_a_revoke_here_is_not_overwritten_by_an_older_answer(): void
    {
        $this->assertConcurrentRevoke(false);
    }

    public function test_an_invitation_not_found_answer_does_not_overwrite_a_concurrent_revoke(): void
    {
        $this->assertConcurrentRevoke(true);
    }

    private function assertConcurrentRevoke(bool $missing): void
    {
        $admin = $this->bound('7', admin: true);
        $invitation = $this->invited($admin, 'guest@example.test');
        $this->mock(ApplicationInvitations::class)->shouldReceive('status')->once()
            ->with('7', $invitation->provider_invitation_id)
            ->andReturnUsing(function () use ($invitation, $missing): InvitationStatus {
                ProviderInvitation::query()->whereKey($invitation->id)->update(['status' => ProviderInvitation::REVOKED]);
                if ($missing) {
                    throw ApplicationInvitationException::for(ApplicationInvitationError::InvitationNotFound);
                }

                return new InvitationStatus($invitation->provider_invitation_id, 'accepted', new DateTimeImmutable('+5 days'));
            });

        $result = app(ProviderInvitationService::class)->refreshStatuses();

        $this->assertSame(ProviderInvitation::REVOKED, $invitation->refresh()->status);
        $this->assertSame(['checked' => 1, 'changed' => 0], $result);
    }

    public function test_a_refresh_does_not_undo_a_resend_that_updated_the_expiry(): void
    {
        $admin = $this->bound('7', admin: true);
        $invitation = $this->invited($admin, 'guest@example.test');
        $renewed = now()->addDays(20)->startOfSecond();
        $this->mock(ApplicationInvitations::class)->shouldReceive('status')->once()
            ->andReturnUsing(function () use ($invitation, $renewed): InvitationStatus {
                ProviderInvitation::query()->whereKey($invitation->id)->update(['expires_at' => $renewed]);

                return new InvitationStatus($invitation->provider_invitation_id, 'pending', new DateTimeImmutable('+1 day'));
            });

        app(ProviderInvitationService::class)->refreshStatuses();

        $this->assertTrue($invitation->refresh()->expires_at->equalTo($renewed));
        $this->assertSame(ProviderInvitation::PENDING, $invitation->status);
    }

    public function test_status_refresh_skips_a_disabled_admin_when_selecting_the_fallback(): void
    {
        $disabled = $this->bound('7', admin: true);
        User::query()->whereKey($disabled->id)->update(['is_disabled' => true]);
        $this->bound('8', admin: true);
        $inviter = $this->bound('9');
        $this->invited($inviter, 'guest@example.test');
        User::query()->whereKey($inviter->id)->update(['oauth_provider' => null, 'oauth_subject' => null]);

        app(ProviderInvitationService::class)->refreshStatuses();

        $this->assertSame(['8'], array_column($this->provider->calls('status'), 'actor'));
    }

    public function test_an_answer_about_another_invitation_is_refused(): void
    {
        $admin = $this->bound('7', admin: true);
        $invitation = $this->invited($admin, 'guest@example.test');
        $this->provider->respondNext('status', new InvitationStatus($invitation->provider_invitation_id + 50, 'accepted', new DateTimeImmutable('+5 days')));

        $this->expectException(ApplicationInvitationException::class);
        try {
            app(ProviderInvitationService::class)->refreshStatuses();
        } finally {
            $this->assertSame(ProviderInvitation::PENDING, $invitation->refresh()->status);
        }
    }

    public function test_the_refresh_runs_every_ten_minutes_only_while_invitations_are_pending(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->sole(fn (Event $event): bool => str_contains((string) $event->command, 'vora:refresh-invitation-statuses'));
        $this->assertSame('*/10 * * * *', $event->expression);
        $this->assertFalse($event->filtersPass($this->app));

        $this->invited($this->bound('7', admin: true), 'guest@example.test');
        $this->assertTrue($event->filtersPass($this->app));
    }
}
