<?php

namespace Tests\Feature\Admin;

use App\Models\InviteGrant;
use App\Models\User;
use App\Support\RateLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Admin → Invites & signups: "Issue to all users" is confirmed against a
 * recipient count from the index and has its own tight limiter, and issuing to
 * one person (a provider call under its invite rules) has one too.
 */
class AdminInviteIssueGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_index_counts_who_issuing_to_all_would_reach(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->approved()->count(2)->create();
        User::factory()->approved()->cannotReceiveInvites()->create();
        User::factory()->approved()->create(['banned_at' => now()]);
        User::factory()->approved()->create(['deactivated_at' => now()]);
        User::factory()->approved()->create(['is_disabled' => true]);

        $this->actingAs($admin)->getJson('/api/admin/invites')->assertOk()
            ->assertJsonPath('data.issue_to_all_recipients', 3);

        // The count is the number issuing actually reaches.
        $this->actingAs($admin)->postJson('/api/admin/invites/issue', ['quantity' => 2])->assertOk()
            ->assertJsonPath('message', 'Issued 2 invite(s) to 3 user(s).');
        $this->assertSame(3, InviteGrant::query()->count());
    }

    public function test_the_index_and_its_count_are_admin_only(): void
    {
        User::factory()->admin()->create(); // Account 1 is always an administrator.
        $member = User::factory()->approved()->create();

        $this->actingAs($member)->getJson('/api/admin/invites')->assertForbidden();
    }

    public function test_issuing_to_all_is_limited_per_administrator_per_hour(): void
    {
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();

        for ($i = 0; $i < RateLimits::ADMIN_INVITES_ISSUE_ALL_PER_HOUR; $i++) {
            $this->actingAs($admin)->postJson('/api/admin/invites/issue', ['quantity' => 1])->assertOk();
        }
        $grants = InviteGrant::query()->count();

        $this->actingAs($admin)->postJson('/api/admin/invites/issue', ['quantity' => 1])
            ->assertStatus(429)
            ->assertJsonPath('message', 'Invites can be issued to everyone 3 times an hour. Try again later.');
        $this->assertSame($grants, InviteGrant::query()->count());

        // Another administrator has a bucket of their own.
        $this->actingAs($other)->postJson('/api/admin/invites/issue', ['quantity' => 1])->assertOk();

        $this->travel(61)->minutes();
        $this->actingAs($admin)->postJson('/api/admin/invites/issue', ['quantity' => 1])->assertOk();
    }

    public function test_issuing_to_one_person_is_limited_per_administrator(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->approved()->create();

        for ($i = 0; $i < RateLimits::ADMIN_USER_INVITES_PER_MINUTE; $i++) {
            $this->actingAs($admin)->postJson("/api/admin/users/{$member->id}/invites", ['quantity' => 1])->assertOk();
        }

        $this->actingAs($admin)->postJson("/api/admin/users/{$member->id}/invites", ['quantity' => 1])->assertStatus(429);
        $this->assertSame(RateLimits::ADMIN_USER_INVITES_PER_MINUTE, InviteGrant::query()->where('user_id', $member->id)->count());

        // Issuing to one person does not spend the issue-to-all budget, or the reverse.
        $this->actingAs($admin)->postJson('/api/admin/invites/issue', ['quantity' => 1])->assertOk();
    }
}
