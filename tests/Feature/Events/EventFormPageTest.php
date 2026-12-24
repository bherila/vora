<?php

namespace Tests\Feature\Events;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The Create event (/events/new) and Edit event (/events/{ulid}/edit) pages
 * answer as the API they save through does: only admins, and an event the
 * viewer cannot see is the same 404 as one that does not exist.
 */
class EventFormPageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true]);
        $this->admin = User::factory()->admin()->create();
    }

    public function test_admin_create_page_hydrates_the_attendees_the_picker_may_offer(): void
    {
        $attendee = User::factory()->approved()->create(['display_name' => 'Approved attendee']);
        $pending = User::factory()->pendingApproval()->create();
        $inactive = User::factory()->approved()->create(['deactivated_at' => now()]);

        $response = $this->actingAs($this->admin)->get('/events/new')->assertOk();
        $response->assertSee('id="event-form"', false);
        $form = $this->initialData($response)['eventForm'];

        $this->assertNull($form['event']);
        $ids = array_column($form['attendees'], 'id');
        $this->assertContains($attendee->id, $ids);
        $this->assertNotContains($pending->id, $ids);
        $this->assertNotContains($inactive->id, $ids);
        // Organizers pick from every approved account, including people with
        // no Event yet, whom the Attendees directory does not list.
        $directory = array_column($this->getJson('/api/events/attendees')->assertOk()->json('data'), 'id');
        $this->assertSame([], array_diff($directory, $ids));
        $this->assertNotContains($attendee->id, $directory);
        $this->assertSame(['id' => $attendee->id, 'display_name' => 'Approved attendee'], collect($form['attendees'])->firstWhere('id', $attendee->id));
    }

    public function test_admin_edit_page_hydrates_the_event_as_the_events_list_presents_it(): void
    {
        $member = User::factory()->approved()->create();
        $event = Event::create(['name' => 'Private shower', 'visibility' => 'specific', 'timezone' => 'Europe/London', 'original_downloads' => 'owners_and_organizers']);
        $event->members()->attach($member);

        $response = $this->actingAs($this->admin)->get('/events/'.$event->ulid.'/edit')->assertOk()
            ->assertSee('<span class="ui-nav-menu-current">Edit event</span>', false);
        $listed = $this->getJson('/api/events')->assertOk()->json('data.0');
        $form = $this->initialData($response)['eventForm'];

        $this->assertSame($listed, $form['event']);
        $this->assertSame([$member->id], $form['event']['member_ids']);
        $this->assertSame('owners_and_organizers', $form['event']['original_downloads']);
        $this->assertContains($member->id, array_column($form['attendees'], 'id'));
    }

    public function test_non_admins_get_what_the_event_api_gives_them(): void
    {
        $attendee = User::factory()->approved()->create();
        $open = Event::create(['name' => 'Welcome party', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $hidden = Event::create(['name' => 'Private shower', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $member = Event::create(['name' => 'Rehearsal', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $member->members()->attach($attendee);
        $this->actingAs($attendee);

        $this->get('/events/new')->assertForbidden();
        $this->postJson('/api/admin/events', ['name' => 'Mine'])->assertForbidden();
        foreach ([$open, $member] as $visible) {
            $this->get('/events/'.$visible->ulid.'/edit')->assertForbidden();
            $this->patchJson('/api/admin/events/'.$visible->ulid, ['name' => 'Mine'])->assertForbidden();
        }
        // A hidden event and a missing one look the same, to the page as to the API.
        foreach ([$hidden->ulid, '01JZZZZZZZZZZZZZZZZZZZZZZZ'] as $ulid) {
            $this->get('/events/'.$ulid.'/edit')->assertNotFound();
            $this->patchJson('/api/admin/events/'.$ulid, ['name' => 'Mine'])->assertNotFound();
        }
    }

    public function test_unknown_event_is_not_found(): void
    {
        $this->actingAs($this->admin)->get('/events/01JZZZZZZZZZZZZZZZZZZZZZZZ/edit')->assertNotFound();
        $this->get('/events/not-an-event/edit')->assertNotFound();
    }

    public function test_signed_out_visitors_are_sent_to_sign_in(): void
    {
        $event = Event::create(['name' => 'Welcome party', 'visibility' => 'everyone', 'timezone' => 'UTC']);

        $this->get('/events/new')->assertRedirect();
        $this->get('/events/'.$event->ulid.'/edit')->assertRedirect();
        $this->assertGuest();
    }

    public function test_pages_are_not_found_when_the_event_module_is_off(): void
    {
        $event = Event::create(['name' => 'Welcome party', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        config(['instance.modules.events' => false]);

        $this->actingAs($this->admin)->get('/events/new')->assertNotFound();
        $this->get('/events/'.$event->ulid.'/edit')->assertNotFound();
    }

    /** @return array<string, mixed> */
    private function initialData(TestResponse $response): array
    {
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches, 'initial-data script not found');

        /** @var array<string, mixed> */
        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
