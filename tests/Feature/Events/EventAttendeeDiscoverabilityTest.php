<?php

namespace Tests\Feature\Events;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Models\Block;
use App\Models\Event;
use App\Models\Favorite;
use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * One installation can host several weddings. A guest discovers only the
 * attendees of Events they share; see EventAttendeeDirectory.
 */
class EventAttendeeDiscoverabilityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // A full installation: Events beside Feed, People and Follows.
        config(['instance.modules.events' => true, 'instance.modules.library' => true, 'instance.modules.galleries' => true,
            'instance.modules.following' => true, 'instance.modules.feed' => true, 'instance.modules.explore' => true,
            'instance.modules.favorites' => true]);
        Notification::fake();
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        // Exercise the admin flag rather than the user-id-1 bypass.
        $this->admin = User::factory()->admin()->create(['id' => 100, 'display_name' => 'Organizer']);
    }

    private function guest(string $name): User
    {
        return User::factory()->approved()->create(['display_name' => $name, 'library_enabled' => true]);
    }

    /** @param list<User> $guests */
    private function wedding(string $name, array $guests, string $visibility = 'specific'): Event
    {
        $event = Event::create(['name' => $name, 'visibility' => $visibility, 'timezone' => 'UTC']);
        $event->members()->attach(array_map(fn (User $guest): int => $guest->id, $guests));

        return $event;
    }

    private function photo(User $owner, Event $event): Media
    {
        $media = Media::factory()->for($owner)->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'audience' => Audience::Everyone,
            'discoverable' => false, 'size_bytes' => 8, 'reviewed_object_key' => 'reviewed/'.uniqid().'.jpg',
        ]);
        Storage::disk($media->disk)->put($media->object_key, 'original');
        Storage::disk($media->disk)->put($media->reviewed_object_key, 'reviewed');

        return $media;
    }

    /** @return list<int> */
    private function directory(User $viewer): array
    {
        return array_column($this->actingAs($viewer)->getJson('/api/events/attendees')->assertOk()->json('data'), 'id');
    }

    /** @param list<User> $expected */
    private function assertDirectory(User $viewer, array $expected): void
    {
        $ids = array_map(fn (User $user): int => $user->id, $expected);
        sort($ids);
        $actual = $this->directory($viewer);
        sort($actual);
        $this->assertSame($ids, $actual);
    }

    public function test_overlapping_weddings_share_only_their_common_guests(): void
    {
        $aOnly = $this->guest('Ada');
        $bOnly = $this->guest('Bea');
        $shared = $this->guest('Cy');
        $this->wedding('Wedding A', [$aOnly, $shared]);
        $this->wedding('Wedding B', [$bOnly, $shared]);

        $this->assertDirectory($shared, [$aOnly, $bOnly, $shared]);
        $this->assertDirectory($aOnly, [$aOnly, $shared]);
        $this->assertDirectory($bOnly, [$bOnly, $shared]);
        $this->actingAs($aOnly)->get('/attendees/'.$shared->id)->assertOk();
        $this->get('/attendees/'.$bOnly->id)->assertNotFound();
        $this->actingAs($shared)->get('/attendees/'.$bOnly->id)->assertOk();
    }

    public function test_disjoint_weddings_cannot_discover_each_other(): void
    {
        $a1 = $this->guest('Ada');
        $a2 = $this->guest('Abe');
        $b1 = $this->guest('Bea');
        $b2 = $this->guest('Bo');
        $nobody = $this->guest('Nadia');
        $this->wedding('Wedding A', [$a1, $a2]);
        $this->wedding('Wedding B', [$b1, $b2]);

        $this->assertDirectory($a1, [$a1, $a2]);
        $this->assertDirectory($b2, [$b1, $b2]);
        // An account with no Event finds only itself.
        $this->assertDirectory($nobody, [$nobody]);
        $this->actingAs($a1)->get('/attendees/'.$a1->id)->assertOk();
    }

    public function test_site_admin_is_listed_only_at_the_wedding_they_attend(): void
    {
        $ada = $this->guest('Ada');
        $bea = $this->guest('Bea');
        $this->wedding('Wedding A', [$ada, $this->admin]);
        $this->wedding('Wedding B', [$bea]);
        $this->assertDirectory($ada, [$ada, $this->admin]);
        $this->assertDirectory($bea, [$bea]);
        $this->actingAs($ada)->get('/attendees/'.$this->admin->id)->assertOk();
        $this->actingAs($bea)->get('/attendees/'.$this->admin->id)->assertNotFound();
        $this->assertDirectory($this->admin, [$ada, $bea, $this->admin]);
    }

    public function test_an_event_for_everyone_keeps_the_community_wide_directory(): void
    {
        $a1 = $this->guest('Ada');
        $b1 = $this->guest('Bea');
        $nobody = $this->guest('Nadia');
        $pending = User::factory()->create(['display_name' => 'Pending']);
        $this->wedding('Wedding A', [$a1]);
        $this->wedding('Wedding B', [$b1]);
        $this->wedding('Open house', [], 'everyone');

        $this->assertDirectory($a1, [$a1, $b1, $nobody, $this->admin]);
        $this->assertDirectory($nobody, [$a1, $b1, $nobody, $this->admin]);
        $this->assertNotContains($pending->id, $this->directory($b1));
    }

    public function test_blocking_hides_attendees_in_both_directions_even_when_they_share_an_event(): void
    {
        $blocker = $this->guest('Ada');
        $blocked = $this->guest('Abe');
        $other = $this->guest('Al');
        $this->wedding('Wedding A', [$blocker, $blocked, $other]);
        Block::create(['blocker_id' => $blocker->id, 'blocked_user_id' => $blocked->id]);

        $this->assertDirectory($blocker, [$blocker, $other]);
        $this->assertDirectory($blocked, [$blocked, $other]);
        $this->actingAs($blocker)->get('/attendees/'.$blocked->id)->assertNotFound();
        $this->actingAs($blocked)->get('/attendees/'.$blocker->id)->assertNotFound();
    }

    public function test_admins_keep_their_organizer_access_and_see_every_events_attendees(): void
    {
        $a1 = $this->guest('Ada');
        $b1 = $this->guest('Bea');
        $nobody = $this->guest('Zzyxqa'); // Random names and addresses of others never match the search below.
        $wedding = $this->wedding('Wedding A', [$a1]);
        $this->wedding('Wedding B', [$b1]);

        // Admins can view every Event, so they discover everyone with an Event.
        $this->assertDirectory($this->admin, [$a1, $b1, $this->admin]);
        // Organizer surfaces still list every account, with or without an Event.
        $organizer = array_column($this->actingAs($this->admin)->getJson('/api/admin/events/attendees')->assertOk()->json('data'), 'id');
        $this->assertContains($nobody->id, $organizer);
        $this->assertContains($b1->id, $organizer);
        $form = $this->get('/events/'.$wedding->ulid.'/edit')->assertOk()->viewData('initialData')['eventForm']['attendees'];
        $this->assertContains($nobody->id, array_column($form, 'id'));
        $this->assertContains($b1->id, array_column($form, 'id'));
        $this->getJson('/api/admin/events/attendees?search=Zzyxqa')->assertOk()->assertJsonPath('data.0.id', $nobody->id);
    }

    public function test_an_undiscoverable_attendee_answers_as_a_missing_one(): void
    {
        $viewer = $this->guest('Ada');
        $former = $this->guest('Fern');
        $bOnly = $this->guest('Bea');
        $weddingA = $this->wedding('Wedding A', [$viewer, $former]);
        $weddingB = $this->wedding('Wedding B', [$bOnly]);
        $photo = $this->photo($former, $weddingA);
        $this->photo($bOnly, $weddingB);
        Favorite::create(['user_id' => $former->id, 'favoritable_type' => $photo->getMorphClass(), 'favoritable_id' => $photo->id]);
        $this->actingAs($viewer)->getJson('/api/events/media?attendee_id='.$former->id)->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/events/media?favorites_of='.$former->id)->assertOk()->assertJsonCount(1, 'data');
        // Fern leaves Wedding A. Her photo stays in its gallery, but Ada can no
        // longer find her, by name or by id.
        $weddingA->members()->detach($former->id);
        $this->getJson('/api/events/media')->assertOk()->assertJsonCount(1, 'data');
        $missing = User::query()->max('id') + 1;

        foreach ([$former->id, $bOnly->id, $this->admin->id] as $hidden) {
            $this->assertSameResponse($this->get('/attendees/'.$hidden), $this->get('/attendees/'.$missing), 404);
            $this->assertSameResponse($this->getJson('/api/events/media?attendee_id='.$hidden), $this->getJson('/api/events/media?attendee_id='.$missing), 200);
            $this->assertSameResponse($this->getJson('/api/events/media?favorites_of='.$hidden), $this->getJson('/api/events/media?favorites_of='.$missing), 200);
        }
        $this->getJson('/api/events/media?attendee_id='.$missing)->assertJsonCount(0, 'data');
        // Her own uploads stay hers to filter.
        config(['filesystems.disks.photos.bucket' => 'photos-test']);
        $this->actingAs($former)->getJson('/api/events/media?attendee_id='.$former->id)->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_featured_curators_are_named_only_to_people_who_can_discover_them(): void
    {
        $a1 = $this->guest('Ada');
        $b1 = $this->guest('Bea');
        $this->wedding('Wedding A', [$a1, $this->admin]);
        $this->wedding('Wedding B', [$b1]);
        app(EventSettings::class)->setFeaturedCuratorIds([$b1->id, $this->admin->id]);

        $this->actingAs($a1)->getJson('/api/events/settings')->assertOk()->assertJsonCount(1, 'data.featured_curators')
            ->assertJsonPath('data.featured_curators.0.id', $this->admin->id);
        $this->actingAs($b1)->getJson('/api/events/settings')->assertOk()->assertJsonCount(1, 'data.featured_curators')
            ->assertJsonPath('data.featured_curators.0.id', $b1->id);
        // The curator editor saves back the organizer's whole list.
        $this->actingAs($this->admin)->getJson('/api/events/settings')->assertOk()->assertJsonCount(2, 'data.featured_curators');
    }

    public function test_library_recipients_must_be_discoverable_while_existing_grants_survive(): void
    {
        // An Event installation: no personal galleries, so Library recipients
        // come from the Attendees directory.
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false,
            'instance.modules.feed' => false, 'instance.modules.explore' => false]);
        $owner = $this->guest('Ada');
        $shared = $this->guest('Cy');
        $former = $this->guest('Fern');
        $bOnly = $this->guest('Bea');
        $weddingA = $this->wedding('Wedding A', [$owner, $shared, $former]);
        $this->wedding('Wedding B', [$bOnly, $shared]);
        $item = $owner->libraryItems()->create(['source' => 'note', 'title' => 'Toast', 'body' => 'Cheers']);
        $collection = $owner->libraryCollections()->create(['name' => 'Speeches']);
        $this->actingAs($owner)->putJson('/api/library/items/'.$item->ulid.'/sharing', ['user_ids' => [$former->id]])->assertOk();
        $this->putJson('/api/library/collections/'.$collection->ulid.'/sharing', ['user_ids' => [$former->id]])->assertOk();

        // Fern leaves the only Event Ada and she shared.
        $weddingA->members()->detach($former->id);
        $this->assertNotContains($former->id, $this->directory($owner));
        $missing = User::query()->max('id') + 1;
        foreach (['items/'.$item->ulid, 'collections/'.$collection->ulid] as $target) {
            // A new recipient Ada cannot discover is refused, as a missing id is.
            $hidden = $this->actingAs($owner)->putJson('/api/library/'.$target.'/sharing', ['user_ids' => [$bOnly->id]])->assertUnprocessable();
            $unknown = $this->putJson('/api/library/'.$target.'/sharing', ['user_ids' => [$missing]])->assertUnprocessable();
            $this->assertSame($unknown->json(), $hidden->json());
            $admin = $this->putJson('/api/library/'.$target.'/sharing', ['user_ids' => [$this->admin->id]])->assertUnprocessable();
            $this->assertSame($unknown->json(), $admin->json());
            // Re-saving keeps Fern and adds a guest Ada can discover.
            $this->putJson('/api/library/'.$target.'/sharing', ['user_ids' => [$former->id, $shared->id]])->assertOk();
        }
        $item->refresh();
        $this->assertEqualsCanonicalizing([$former->id, $shared->id], $item->members()->pluck('users.id')->all());
        $this->assertEqualsCanonicalizing([$former->id, $shared->id], $collection->members()->pluck('users.id')->all());
        // The existing grant still gives access.
        $this->actingAs($former)->getJson('/api/library/items/'.$item->ulid)->assertOk();
        $this->assertContains($collection->ulid, array_column($this->getJson('/api/library/collections')->assertOk()->json('data'), 'ulid'));
        // Once removed, Fern cannot be added back while Ada cannot discover her.
        $this->actingAs($owner)->putJson('/api/library/items/'.$item->ulid.'/sharing', ['user_ids' => [$shared->id]])->assertOk();
        $this->putJson('/api/library/items/'.$item->ulid.'/sharing', ['user_ids' => [$former->id, $shared->id]])->assertUnprocessable();
        $this->actingAs($former)->getJson('/api/library/items/'.$item->ulid)->assertNotFound();
        $this->assertTrue(LibraryItem::query()->whereKey($item->id)->exists());
    }

    public function test_people_directory_galleries_and_their_library_sharing_are_unchanged(): void
    {
        $a1 = $this->guest('Ada');
        $b1 = $this->guest('Bea');
        $this->wedding('Wedding A', [$a1]);
        $this->wedding('Wedding B', [$b1]);
        $this->assertNotContains($b1->id, $this->directory($a1));

        // The community People directory and personal galleries keep their own rules.
        $this->actingAs($a1)->getJson('/api/users')->assertOk()->assertJsonFragment(['id' => $b1->id]);
        $this->getJson('/api/users/'.$b1->id)->assertOk();
        $this->getJson('/api/users/'.$b1->id.'/media')->assertOk();
        // With galleries on, Library recipients come from the People directory.
        $item = $a1->libraryItems()->create(['source' => 'note', 'title' => 'Toast', 'body' => 'Cheers']);
        $this->putJson('/api/library/items/'.$item->ulid.'/sharing', ['user_ids' => [$b1->id]])->assertOk();
        // Sharing an Event does not open the People directory when it is off.
        config(['instance.modules.galleries' => false]);
        $this->getJson('/api/users')->assertNotFound();
    }

    private function assertSameResponse(TestResponse $hidden, TestResponse $missing, int $status): void
    {
        $hidden->assertStatus($status);
        $missing->assertStatus($status);
        $this->assertSame($missing->getContent(), $hidden->getContent());
    }
}
