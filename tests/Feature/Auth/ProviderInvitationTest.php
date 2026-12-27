<?php

namespace Tests\Feature\Auth;

use App\Http\Middleware\RequireProviderAccount;
use App\Models\InviteGrant;
use App\Models\Media;
use App\Models\ProviderInvitation;
use App\Models\Report;
use App\Models\User;
use App\Services\Auth\ProviderInvitationService;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\RevokedInvitation;
use BWH\Auth\OAuth\Lifecycle\IdentityTombstone;
use BWH\Auth\OAuth\Lifecycle\IdentityTombstoneHandler;
use BWH\Auth\Testing\FakeApplicationInvitations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use PDOException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ProviderInvitationTest extends TestCase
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

    public function test_an_administrator_invites_by_email_and_sees_the_link_once(): void
    {
        $admin = $this->bound('7', admin: true);

        $response = $this->signedIn($admin)->postJson('/api/invitations', ['email' => 'guest@example.test'])
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.invitation.email', 'guest@example.test')
            ->assertJsonPath('data.invitation.status', 'pending')
            ->assertJsonPath('data.invitation.email_sent', true);
        $this->assertStringStartsWith(FakeApplicationInvitations::LINK_BASE, $response->json('data.link'));
        $this->provider->assertCreated('guest@example.test', actor: '7');

        // The link is a bearer credential: never stored, never listed again.
        $this->signedIn($admin)->getJson('/api/invitations')
            ->assertOk()
            ->assertJsonPath('data.balance', null)
            ->assertJsonPath('data.invitations.0.invited_by', $admin->display_name)
            ->assertDontSee(FakeApplicationInvitations::LINK_BASE);
        $this->assertDatabaseHas('provider_invitations', [
            'oauth_provider' => 'example', 'provider_invitation_id' => 1, 'inviter_user_id' => $admin->id, 'invite_grant_id' => null,
        ]);
    }

    public function test_others_spend_an_invite_from_their_balance_and_only_once_the_provider_accepts(): void
    {
        $guest = $this->bound('8');
        $this->signedIn($guest)->postJson('/api/invitations', ['email' => 'friend@example.test'])
            ->assertForbidden()
            ->assertJsonPath('message', 'You have no invites available. An administrator can issue you more.');
        $this->signedIn($guest)->get('/feed')->assertDontSee('/invitations');

        $grant = InviteGrant::create(['user_id' => $guest->id, 'quantity' => 1, 'remaining' => 1]);
        $this->signedIn($guest)->get('/feed')->assertSee('/invitations');

        // A refusal spends nothing.
        $this->provider->refuseNext('create', ApplicationInvitationError::RateLimited, retryAfter: 60, limit: 'actor');
        $this->signedIn($guest)->postJson('/api/invitations', ['email' => 'friend@example.test'])
            ->assertStatus(429)
            ->assertHeader('Retry-After', '60');
        $this->assertSame(1, $grant->fresh()->remaining);
        $this->assertDatabaseCount('provider_invitations', 0);

        $this->signedIn($guest)->postJson('/api/invitations', ['email' => 'friend@example.test'])->assertCreated();
        $this->assertSame(0, $grant->fresh()->remaining);
        $this->assertDatabaseHas('provider_invitations', ['inviter_user_id' => $guest->id, 'invite_grant_id' => $grant->id]);
        $this->signedIn($guest)->getJson('/api/invitations')
            ->assertJsonPath('data.balance', 0)
            ->assertJsonPath('data.invitations.0.invited_by', null);
        $this->signedIn($guest)->postJson('/api/invitations', ['email' => 'another@example.test'])->assertForbidden();
        // The page stays reachable to follow, resend or revoke what was sent.
        $this->signedIn($guest)->get('/feed')->assertSee('/invitations');
    }

    public function test_a_new_invitation_replaces_the_pending_one(): void
    {
        $admin = $this->bound('7', admin: true);
        $this->signedIn($admin)->postJson('/api/invitations', ['email' => 'Guest@Example.test'])->assertCreated();
        $this->signedIn($admin)->postJson('/api/invitations', ['email' => 'guest@example.test'])->assertCreated();

        $this->assertSame(
            [ProviderInvitation::SUPERSEDED, ProviderInvitation::PENDING],
            ProviderInvitation::orderBy('id')->pluck('status')->all(),
        );
    }

    public function test_the_sender_or_an_administrator_resends_and_revokes_pending_invitations(): void
    {
        $sender = $this->bound('8');
        $other = $this->bound('9');
        $admin = $this->bound('7', admin: true);
        InviteGrant::create(['user_id' => $sender->id, 'quantity' => 2, 'remaining' => 2]);
        $id = $this->signedIn($sender)->postJson('/api/invitations', ['email' => 'friend@example.test'])->json('data.invitation.id');

        // Someone else's invitation is not theirs to see or touch.
        $this->signedIn($other)->postJson("/api/invitations/{$id}/resend")->assertNotFound();
        $this->signedIn($other)->postJson("/api/invitations/{$id}/revoke")->assertNotFound();
        $this->signedIn($other)->getJson('/api/invitations')->assertJsonCount(0, 'data.invitations');

        $this->travel(8)->days();
        $this->signedIn($sender)->getJson('/api/invitations')->assertJsonPath('data.invitations.0.status', 'expired');
        $resent = $this->signedIn($sender)->postJson("/api/invitations/{$id}/resend")
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.invitation.status', 'pending');
        $this->assertStringStartsWith(FakeApplicationInvitations::LINK_BASE, $resent->json('data.link'));
        $this->provider->assertResent(1, actor: '8');

        $this->signedIn($admin)->postJson("/api/invitations/{$id}/revoke")->assertOk()->assertJsonPath('data.invitation.status', 'revoked');
        $this->provider->assertRevoked(1, actor: '7');
        $this->signedIn($sender)->postJson("/api/invitations/{$id}/resend")->assertStatus(409);
    }

    /** @return list<array{string}> */
    public static function restrictions(): array
    {
        return [['ban'], ['disable'], ['deactivate'], ['delete'], ['purge']];
    }

    #[DataProvider('restrictions')]
    public function test_restricting_an_inviter_retires_only_their_links(string $action): void
    {
        $admin = $this->bound('7', admin: true);
        $sender = $this->bound('8');
        InviteGrant::create(['user_id' => $sender->id, 'quantity' => 3, 'remaining' => 3]);
        $service = app(ProviderInvitationService::class);
        [$first] = $service->create($sender, 'friend@example.test');
        [$courtesy] = $service->create($sender, 'courtesy@example.test');
        // A matching sign-in email is not proof the provider consumed the link.
        // On legacy MariaDB installations a status update could also reset
        // the local expiry. Only the provider knows if this link is usable.
        $courtesy->update(['status' => ProviderInvitation::ACCEPTED, 'expires_at' => now()->subMinute()]);
        [$joined] = $service->create($sender, 'joined@example.test');
        $this->provider->accept($joined->provider_invitation_id);
        [$other] = $service->create($admin, 'other@example.test');

        (match ($action) {
            'ban' => $this->signedIn($admin)->postJson("/api/admin/users/{$sender->id}/ban", ['hide_content' => false]),
            'disable' => $this->signedIn($admin)->patchJson("/api/admin/users/{$sender->id}", ['is_disabled' => true]),
            'deactivate' => $this->signedIn($sender)->postJson('/api/account/deactivate'),
            'delete' => $this->signedIn($sender)->postJson('/api/account/delete'),
            'purge' => $this->signedIn($admin)->deleteJson("/api/admin/users/{$sender->id}"),
        })->assertOk();

        $actor = in_array($action, ['deactivate', 'delete'], true) ? '8' : '7';
        $this->provider->assertRevoked($first->provider_invitation_id, actor: $actor);
        $this->provider->assertRevoked($courtesy->provider_invitation_id, actor: $actor);
        $this->assertSame(ProviderInvitation::REVOKED, $first->fresh()->status);
        $this->assertSame(ProviderInvitation::REVOKED, $courtesy->fresh()->status);
        $this->assertSame(ProviderInvitation::ACCEPTED, $joined->fresh()->status);
        $this->assertSame(ProviderInvitation::PENDING, $other->fresh()->status);
    }

    public function test_a_provider_failure_does_not_report_a_completed_ban_or_discard_retry_state(): void
    {
        $admin = $this->bound('7', admin: true);
        $sender = $this->bound('8', admin: true);
        [$link] = app(ProviderInvitationService::class)->create($sender, 'friend@example.test');
        $this->provider->refuseNext('revoke', ApplicationInvitationError::Unavailable);

        $this->signedIn($admin)->postJson("/api/admin/users/{$sender->id}/ban")->assertStatus(503);
        $this->assertFalse($sender->fresh()->isBanned());
        $this->assertSame(ProviderInvitation::PENDING, $link->fresh()->status);
        $this->signedIn($admin)->postJson("/api/admin/users/{$sender->id}/ban")->assertOk();
        $this->provider->assertRevoked($link->provider_invitation_id);
    }

    public function test_a_failed_purge_of_a_previously_disabled_inviter_preserves_media(): void
    {
        Storage::fake('photos');
        $admin = $this->bound('7', admin: true);
        $sender = $this->bound('8', admin: true);
        [$link] = app(ProviderInvitationService::class)->create($sender, 'friend@example.test');
        // A legacy disable predates the revocation hook.
        User::whereKey($sender->id)->update(['is_disabled' => true]);
        $media = Media::factory()->for($sender)->create(['disk' => 'photos']);
        Storage::disk('photos')->put($media->object_key, 'fixture');
        $this->provider->refuseNext('revoke', ApplicationInvitationError::Unavailable);

        $this->signedIn($admin)->deleteJson("/api/admin/users/{$sender->id}")->assertStatus(503);
        $this->assertSame($sender->id, $link->fresh()->inviter_user_id);
        $this->assertModelExists($media);
        Storage::disk('photos')->assertExists($media->object_key);
    }

    public function test_suspension_checks_provider_confirmation_before_removing_reported_content(): void
    {
        $admin = $this->bound('7', admin: true);
        $sender = $this->bound('8', admin: true);
        [$link] = app(ProviderInvitationService::class)->create($sender, 'friend@example.test');
        $media = Media::factory()->for($sender)->approved()->create();
        $report = Report::factory()->targeting($media)->create(['reporter_user_id' => $admin->id]);
        $this->provider->respondNext('revoke', new RevokedInvitation($link->provider_invitation_id + 1, 'revoked'));

        $url = "/api/admin/reports/{$report->id}/act";
        $this->signedIn($admin)->postJson($url, ['action' => 'suspend_owner'])->assertStatus(503);
        $this->assertNotSoftDeleted($media);
        $this->assertFalse($sender->fresh()->isBanned());
        $this->signedIn($admin)->postJson($url, ['action' => 'suspend_owner'])->assertOk();
        $this->assertSoftDeleted($media);
        $this->provider->assertRevoked($link->provider_invitation_id, actor: '7');
    }

    public function test_provider_deletion_retires_expired_but_resendable_rows(): void
    {
        $sender = $this->bound('8', admin: true);
        [$link] = app(ProviderInvitationService::class)->create($sender, 'friend@example.test');
        $this->travel(8)->days();
        app(IdentityTombstoneHandler::class)->handle(new IdentityTombstone(
            'aaaaaaaa-0000-4000-8000-000000000001', 'example', '8',
            now()->toDateTimeImmutable(), now()->addMonth()->toDateTimeImmutable(), null,
        ));
        $this->assertSoftDeleted($sender);
        $this->provider->assertRevoked($link->provider_invitation_id, actor: '8');
    }

    public function test_a_stale_sender_cannot_issue_or_refresh_links_after_a_visible_content_ban(): void
    {
        $sender = $this->bound('8', admin: true);
        $service = app(ProviderInvitationService::class);
        [$link] = $service->create($sender, 'friend@example.test');
        $sender->fresh()->forceFill(['banned_at' => now(), 'ban_hides_content' => false])->saveOrFail();
        try {
            $service->create($sender, 'other@example.test');
            $this->fail('A stale actor must be rechecked under lock.');
        } catch (HttpException $refused) {
            $this->assertSame(403, $refused->getStatusCode());
        }
        $this->expectException(HttpException::class);
        $service->resend($this->bound('7', admin: true), $link);
    }

    public function test_an_accepted_invitation_cannot_be_revoked_and_is_shown_as_joined(): void
    {
        $admin = $this->bound('7', admin: true);
        $id = $this->signedIn($admin)->postJson('/api/invitations', ['email' => 'guest@example.test'])->json('data.invitation.id');
        $this->provider->accept(1);

        $this->signedIn($admin)->postJson("/api/invitations/{$id}/revoke")
            ->assertStatus(409)
            ->assertJsonPath('message', 'This invitation was already accepted.');
        $this->assertSame(ProviderInvitation::ACCEPTED, ProviderInvitation::sole()->status);
    }

    public function test_provider_refusals_are_explained_without_the_address(): void
    {
        $admin = $this->bound('7', admin: true);
        Log::spy();

        $this->provider->refuseNext('create', ApplicationInvitationError::InvalidRequest, errors: ['email' => ['The email must be a valid email address.']]);
        $this->signedIn($admin)->postJson('/api/invitations', ['email' => 'guest@example.test'])
            ->assertStatus(422)->assertJsonPath('message', 'The email must be a valid email address.');

        $this->provider->refuseNext('create', ApplicationInvitationError::ApplicationNotEnabled);
        $this->signedIn($admin)->postJson('/api/invitations', ['email' => 'guest@example.test'])
            ->assertStatus(503)->assertJsonPath('message', 'Invitations are not available right now. Ask an administrator to check the sign-in provider settings.');
        Log::shouldHaveReceived('warning')->once()->with('Provider invitation request failed.', ['error' => 'application_not_enabled', 'status' => 403]);

        $this->provider->refuseNext('create', ApplicationInvitationError::ActorNotEligible);
        $this->signedIn($admin)->postJson('/api/invitations', ['email' => 'guest@example.test'])->assertForbidden();

        $this->signedIn($admin)->postJson('/api/invitations', ['email' => 'not an address'])->assertUnprocessable();
        $this->assertDatabaseCount('provider_invitations', 0);
    }

    public function test_a_balance_spent_meanwhile_is_refused_and_other_failures_are_not_reported_as_one(): void
    {
        $guest = $this->bound('8');
        // Spent between the page's check and the request: nothing is sent.
        try {
            app(ProviderInvitationService::class)->create($guest, 'friend@example.test');
            $this->fail('A spent balance must be refused.');
        } catch (HttpException $refused) {
            $this->assertSame([403, ProviderInvitationService::noInvites()], [$refused->getStatusCode(), $refused->getMessage()]);
        }
        $this->provider->assertNothingRequested();

        InviteGrant::create(['user_id' => $guest->id, 'quantity' => 1, 'remaining' => 1]);
        $this->mock(ApplicationInvitations::class)->shouldReceive('create')->andThrow(new PDOException('SQLSTATE[HY000] example-detail'));
        $this->withoutExceptionHandling();
        $this->expectException(PDOException::class);
        $this->signedIn($guest)->postJson('/api/invitations', ['email' => 'friend@example.test']);
    }
}
