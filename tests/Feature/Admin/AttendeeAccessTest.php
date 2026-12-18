<?php

namespace Tests\Feature\Admin;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Users, Manage attendees and the Event form apply one set of account rules
 * (App\Services\Admin\AttendeeAccess). Each test checks that the screens agree.
 */
class AttendeeAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true]);
        $this->admin = User::factory()->admin()->create();
    }

    public function test_every_pending_list_and_count_agrees_and_leaves_out_accounts_that_cannot_be_approved(): void
    {
        $waiting = User::factory()->pendingApproval()->create(['display_name' => 'Waiting']);
        $unverified = User::factory()->pendingApproval()->unverified()->create(['display_name' => 'Unverified']);
        User::factory()->pendingApproval()->disabled()->create();
        User::factory()->pendingApproval()->create(['deactivated_at' => now()]);
        User::factory()->pendingApproval()->create(['banned_at' => now(), 'ban_hides_content' => false]);
        User::factory()->pendingApproval()->create()->delete();
        $expected = [$waiting->id, $unverified->id];

        $this->assertEqualsCanonicalizing($expected, User::query()->pendingApproval()->pluck('id')->all());
        $users = $this->actingAs($this->admin)->getJson('/api/admin/users?status=pending')->assertOk()
            ->assertJsonPath('counts.pending', 2);
        $this->assertEqualsCanonicalizing($expected, array_column($users->json('data'), 'id'));
        $organizer = $this->getJson('/api/admin/events/attendees?status=pending')->assertOk();
        $this->assertEqualsCanonicalizing($expected, array_column($organizer->json('data'), 'id'));
    }

    public function test_approval_uses_one_rule_on_both_screens_and_never_turns_an_account_back_on(): void
    {
        $disabled = User::factory()->pendingApproval()->disabled()->create(['display_name' => 'Disabled guest']);
        $young = User::factory()->pendingApproval()->create(['display_name' => 'Young guest', 'birth_date' => today()->subYears(5)]);
        $ready = User::factory()->pendingApproval()->create(['display_name' => 'Ready guest']);
        $this->actingAs($this->admin);

        foreach ([[$disabled, 'account_unavailable'], [$young, 'minimum_age'], [$ready, null]] as [$user, $reason]) {
            $this->getJson('/api/admin/users/'.$user->id)->assertOk()->assertJsonPath('data.approval_blocker', $reason);
            $this->getJson('/api/admin/events/attendees?search='.urlencode($user->display_name))->assertOk()
                ->assertJsonPath('data.0.blocked_reason', $reason)->assertJsonPath('data.0.can_approve', $reason === null);
        }

        $this->postJson('/api/admin/users/'.$disabled->id.'/approve')->assertUnprocessable()
            ->assertJsonPath('reason', 'account_unavailable');
        $this->assertNull($disabled->refresh()->approved_at);
        $this->assertTrue($disabled->is_disabled);
        $this->postJson('/api/admin/users/'.$young->id.'/approve')->assertUnprocessable()->assertJsonPath('reason', 'minimum_age');
        $this->assertNull($young->refresh()->approved_at);

        $this->postJson('/api/admin/users/'.$ready->id.'/approve')->assertOk()
            ->assertJsonPath('data.is_approved', true)->assertJsonPath('data.approval_blocker', null);
        $this->assertFalse($ready->refresh()->is_disabled);
    }

    public function test_manage_attendees_search_matches_the_users_page(): void
    {
        $target = User::factory()->approved()->create(['name' => 'Real Name', 'display_name' => 'Literal 100%_guest', 'email' => 'target@example.test']);
        User::factory()->approved()->create(['display_name' => 'Literal 1000 guest']);
        $this->actingAs($this->admin);

        foreach (['100%_', 'REAL NAME', 'TARGET@EXAMPLE'] as $search) {
            $query = http_build_query(['search' => $search]);
            $this->getJson('/api/admin/events/attendees?'.$query)->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id);
            $this->getJson('/api/admin/users?'.$query)->assertOk()
                ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $target->id);
        }
    }

    public function test_the_event_form_and_manage_attendees_refuse_the_same_people_but_allow_removal(): void
    {
        $guest = User::factory()->approved()->create(['display_name' => 'Guest']);
        $banned = User::factory()->banned()->create(['display_name' => 'Banned, content visible']);
        $young = User::factory()->approved()->create(['display_name' => 'Too young', 'birth_date' => today()->subYears(5)]);
        $unverified = User::factory()->approved()->unverified()->create(['display_name' => 'Unverified']);
        $this->actingAs($this->admin);

        foreach ([$banned, $young, $unverified] as $ineligible) {
            $this->postJson('/api/admin/events', $this->event([$guest->id, $ineligible->id]))->assertUnprocessable();
        }
        $this->assertSame(0, Event::query()->count());
        $picker = array_column($this->formAttendees($this->get('/events/new')->assertOk()), 'id');
        $this->assertContains($guest->id, $picker);
        foreach ([$banned, $young, $unverified] as $ineligible) {
            $this->assertNotContains($ineligible->id, $picker);
        }

        // Someone already on the guest list stays visible in the form, the
        // Event can still be saved with them, and they can be removed.
        $ulid = $this->postJson('/api/admin/events', $this->event([$guest->id]))->assertCreated()->json('data.ulid');
        $event = Event::query()->where('ulid', $ulid)->firstOrFail();
        $event->members()->attach($young->id);
        $this->assertContains($young->id, array_column($this->formAttendees($this->get('/events/'.$ulid.'/edit')->assertOk()), 'id'));
        $this->patchJson('/api/admin/events/'.$ulid, ['name' => 'Renamed', 'member_ids' => [$guest->id, $young->id]])->assertOk();
        $this->patchJson('/api/admin/events/'.$ulid, ['member_ids' => [$guest->id]])->assertOk()
            ->assertJsonPath('data.member_ids', [$guest->id]);

        $guest->forceFill(['is_disabled' => true])->save();
        $this->patchJson('/api/admin/events/'.$ulid, ['member_ids' => [$guest->id]])->assertOk();
        $this->patchJson('/api/admin/events/'.$ulid, ['member_ids' => []])->assertOk();
        $this->patchJson('/api/admin/events/'.$ulid, ['member_ids' => [$guest->id]])->assertUnprocessable();
        $guest->forceFill(['is_disabled' => false])->save();

        // Manage attendees applies the same rule to the same people.
        foreach ([$banned, $young, $unverified] as $ineligible) {
            $this->putJson('/api/admin/events/attendees/'.$ineligible->id.'/access', ['event_ulids' => [$ulid]])->assertUnprocessable();
        }
        $event->members()->attach($young->id);
        $this->putJson('/api/admin/events/attendees/'.$young->id.'/access', ['event_ulids' => []])->assertOk();
        $this->assertFalse($event->members()->whereKey($young->id)->exists());
        $this->putJson('/api/admin/events/attendees/'.$guest->id.'/access', ['event_ulids' => [$ulid]])->assertOk();
    }

    /** @param list<int> $memberIds
     * @return array<string, mixed>
     */
    private function event(array $memberIds): array
    {
        return ['name' => 'Rehearsal dinner', 'visibility' => 'specific', 'timezone' => 'UTC', 'member_ids' => $memberIds];
    }

    /** @return list<array{id: int, display_name: string}> */
    private function formAttendees(TestResponse $response): array
    {
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches, 'initial-data script not found');

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['eventForm']['attendees'];
    }
}
