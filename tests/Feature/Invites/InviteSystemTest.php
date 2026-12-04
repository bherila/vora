<?php

namespace Tests\Feature\Invites;

use App\Models\Invite;
use App\Models\InviteGrant;
use App\Models\User;
use App\Services\InviteService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Invite grants fund provider invitations (ProviderInvitationTest). The local
 * invite links they once funded are legacy data: nothing redeems them, and
 * `vora:revoke-local-invite-links` retires the unused ones and refunds them.
 */
class InviteSystemTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A link drawn from a grant, as the removed local link generator left it:
     * the grant's remaining balance was spent when the link was made.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function linkFrom(InviteGrant $grant, array $attributes = []): Invite
    {
        $grant->decrement('remaining');

        return Invite::factory()->create(array_merge([
            'inviter_user_id' => $grant->user_id,
            'invite_grant_id' => $grant->id,
            'expires_at' => now()->addDays(3),
        ], $attributes));
    }

    #[Test]
    public function test_issue_to_all_skips_users_barred_from_invites(): void
    {
        $admin = User::factory()->admin()->create();
        $eligible = User::factory()->approved()->create();
        $barred = User::factory()->approved()->cannotReceiveInvites()->create();

        $count = app(InviteService::class)->issueToAll(2, null, $admin);

        $this->assertGreaterThanOrEqual(2, $count); // admin + eligible (+ barred excluded)
        $this->assertSame(2, app(InviteService::class)->availableBalance($eligible));
        $this->assertSame(0, app(InviteService::class)->availableBalance($barred));
    }

    #[Test]
    public function test_unused_links_are_revoked_and_refunded_to_their_unexpired_grant_only_when_applied(): void
    {
        $inviter = User::factory()->approved()->create();
        $grant = InviteGrant::factory()->create(['user_id' => $inviter->id, 'quantity' => 3, 'remaining' => 3]);
        $unused = $this->linkFrom($grant);
        $neverExpires = $this->linkFrom($grant, ['expires_at' => null]);
        $this->assertSame(1, app(InviteService::class)->availableBalance($inviter));

        $preview = app(InviteService::class)->revokeUnusedLinks(false);

        $this->assertSame(['revoked' => 2, 'refunded' => 2], $preview);
        $this->assertNull($unused->fresh()->revoked_at);
        $this->assertSame(1, $grant->fresh()->remaining);

        $applied = app(InviteService::class)->revokeUnusedLinks(true);

        $this->assertSame(['revoked' => 2, 'refunded' => 2], $applied);
        $this->assertNotNull($unused->fresh()->revoked_at);
        $this->assertNotNull($neverExpires->fresh()->revoked_at);
        $this->assertSame(3, $grant->fresh()->remaining);
        $this->assertSame(3, app(InviteService::class)->availableBalance($inviter));

        // Running it again refunds nothing twice.
        $this->assertSame(['revoked' => 0, 'refunded' => 0], app(InviteService::class)->revokeUnusedLinks(true));
        $this->assertSame(3, $grant->fresh()->remaining);
    }

    #[Test]
    public function test_used_expired_and_revoked_links_are_left_alone_and_spent_grants_get_nothing_back(): void
    {
        $inviter = User::factory()->approved()->create();
        $grant = InviteGrant::factory()->create(['user_id' => $inviter->id, 'quantity' => 5, 'remaining' => 5]);
        $used = $this->linkFrom($grant, ['used_at' => now()->subDay(), 'invited_user_id' => User::factory()->approved()->create()->id]);
        $expired = $this->linkFrom($grant, ['expires_at' => now()->subHour()]);
        $revoked = $this->linkFrom($grant, ['revoked_at' => now()->subDay()]);

        // A link from a grant that has since expired is revoked, but its
        // invite stays spent: the grant could not be drawn on any more.
        $lapsed = InviteGrant::factory()->create(['user_id' => $inviter->id, 'quantity' => 1, 'remaining' => 1]);
        $fromLapsed = $this->linkFrom($lapsed);
        $lapsed->forceFill(['expires_at' => now()->subMinute()])->save();
        // A direct link drew on no grant at all.
        $direct = Invite::factory()->create(['inviter_user_id' => $inviter->id, 'expires_at' => now()->addDay()]);

        $this->assertSame(['revoked' => 2, 'refunded' => 0], app(InviteService::class)->revokeUnusedLinks(true));

        $this->assertNull($used->fresh()->revoked_at);
        $this->assertNull($expired->fresh()->revoked_at);
        $this->assertSame($revoked->revoked_at?->toDateTimeString(), $revoked->fresh()->revoked_at?->toDateTimeString());
        $this->assertNotNull($fromLapsed->fresh()->revoked_at);
        $this->assertNotNull($direct->fresh()->revoked_at);
        $this->assertSame(2, $grant->fresh()->remaining);
        $this->assertSame(0, $lapsed->fresh()->remaining);
    }

    #[Test]
    public function test_the_command_previews_by_default_and_applies_with_the_flag(): void
    {
        $inviter = User::factory()->approved()->create();
        $grant = InviteGrant::factory()->create(['user_id' => $inviter->id, 'quantity' => 2, 'remaining' => 2]);
        $link = $this->linkFrom($grant);

        $this->artisan('vora:revoke-local-invite-links')
            ->expectsTable(['Unused links', 'Invites refunded'], [[1, 1]])
            ->expectsOutputToContain('Preview only')
            ->assertSuccessful();
        $this->assertNull($link->fresh()->revoked_at);
        $this->assertSame(1, $grant->fresh()->remaining);

        $this->artisan('vora:revoke-local-invite-links', ['--apply' => true])
            ->expectsTable(['Unused links', 'Invites refunded'], [[1, 1]])
            ->doesntExpectOutputToContain('Preview only')
            ->assertSuccessful();
        $this->assertNotNull($link->fresh()->revoked_at);
        $this->assertSame(2, $grant->fresh()->remaining);
    }
}
