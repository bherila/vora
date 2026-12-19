<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Models\Character;
use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * /upload is the one full-page uploader for every destination: the profile,
 * an Event the viewer can see, or the viewer's Library and own collections.
 * The query picks where it starts; the retired /events/upload and
 * /library/upload pages redirect to it with the same destination.
 */
class MediaUploadPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function initialData(TestResponse $response): array
    {
        $this->assertSame(1, preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches));

        /** @var array<string, mixed> $data */
        $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function upload(TestResponse $response): array
    {
        /** @var array<string, mixed> $upload */
        $upload = $this->initialData($response->assertOk())['upload'];

        return $upload;
    }

    public function test_upload_page_hydrates_the_owner_upload_context(): void
    {
        config(['instance.modules.events' => false, 'instance.modules.library' => false]);
        $owner = User::factory()->approved()->create(['last_media_interest_ids' => [4, 2]]);
        $granted = User::factory()->approved()->create();
        $private = Character::factory()->for($owner)->audience(Audience::SpecificPeople)->create(['display_name' => 'Kira']);
        $private->audienceMembers()->create(['user_id' => $granted->id]);
        Character::factory()->for($owner)->audience(Audience::Followers)->create(['display_name' => 'Ash']);
        Character::factory()->create(['display_name' => 'Someone else']);

        $response = $this->actingAs($owner)->get('/upload')->assertOk();
        $response->assertSee('id="media-upload"', false);

        $upload = $this->upload($response);
        $this->assertSame(['kind' => 'profile'], $upload['destination']);
        $this->assertNull($upload['events']);
        $this->assertNull($upload['collections']);
        $context = $upload['profile'];
        $this->assertSame([4, 2], $context['last_interest_ids']);
        $this->assertSame(['Ash', 'Kira'], array_column($context['characters'], 'display_name'));
        $this->assertSame('followers', $context['characters'][0]['audience']);
        $this->assertSame([], $context['characters'][0]['audience_user_ids']);
        $this->assertSame([$granted->id], $context['characters'][1]['audience_user_ids']);
        $this->assertSame($this->upload($this->get('/upload?to=profile')), $upload);
    }

    public function test_profile_hydrates_the_same_context_for_its_bulk_edit(): void
    {
        $owner = User::factory()->approved()->create(['last_media_interest_ids' => [7]]);
        Character::factory()->for($owner)->create(['display_name' => 'Kira']);

        $me = $this->initialData($this->actingAs($owner)->get('/me')->assertOk())['profileMedia'];
        $page = $this->upload($this->actingAs($owner)->get('/upload'))['profile'];

        $this->assertSame($page, $me);
    }

    public function test_profile_uploads_require_the_profiles_module_and_the_page_needs_some_destination(): void
    {
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false, 'instance.modules.events' => false, 'instance.modules.library' => false]);
        $user = User::factory()->approved()->create(['library_enabled' => true]);

        $this->actingAs($user)->get('/upload')->assertNotFound();
        $this->get('/upload?to=profile')->assertNotFound();

        // Without profiles, the page starts on the first destination the deployment offers, with nothing chosen.
        config(['instance.modules.library' => true]);
        $upload = $this->upload($this->get('/upload'));
        $this->assertSame(['kind' => 'collection', 'ulid' => null], $upload['destination']);
        $this->assertNull($upload['profile']);
        $this->get('/upload?to=profile')->assertNotFound();

        config(['instance.modules.events' => true]);
        $this->assertSame(['kind' => 'event', 'ulid' => null], $this->upload($this->get('/upload'))['destination']);
    }

    public function test_event_destination_only_offers_visible_events_without_needing_profiles(): void
    {
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false, 'instance.modules.events' => true, 'instance.modules.library' => false]);
        User::factory()->admin()->create(['id' => 100]);
        $user = User::factory()->approved()->create(['event_uploads_auto_approved' => true]);
        $event = Event::create(['name' => 'Welcome', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $event->members()->attach($user);
        $hidden = Event::create(['name' => 'Hidden', 'visibility' => 'specific', 'timezone' => 'UTC']);

        $upload = $this->upload($this->actingAs($user)->get('/upload?event='.$event->ulid));
        $this->assertSame(['kind' => 'event', 'ulid' => $event->ulid], $upload['destination']);
        $this->assertSame([['ulid' => $event->ulid, 'name' => 'Welcome', 'visibility' => 'specific', 'capture_window' => null]], $upload['events']);
        $this->assertFalse($upload['event_uploads_require_review']);
        $this->assertNull($upload['profile']);
        $this->assertNull($upload['collections']);

        // An event the viewer cannot see is ignored, as is anything else in its
        // place: never replaced by the one the viewer can see.
        foreach (['?event='.$hidden->ulid, '?event=not-a-ulid', '?event[]=x'] as $query) {
            $this->assertSame(['kind' => 'event', 'ulid' => null], $this->upload($this->get('/upload'.$query))['destination'], $query);
        }
        // With none named, the only event the viewer can see is the one to choose.
        $this->assertSame(['kind' => 'event', 'ulid' => $event->ulid], $this->upload($this->get('/upload?to=event'))['destination']);

        $user->forceFill(['event_uploads_auto_approved' => false])->save();
        $this->assertTrue($this->upload($this->get('/upload?to=event'))['event_uploads_require_review']);

        config(['instance.modules.events' => false]);
        $this->get('/upload?event='.$event->ulid)->assertNotFound();
        $this->get('/upload?to=event')->assertNotFound();
    }

    public function test_events_are_offered_alongside_the_profile(): void
    {
        config(['instance.modules.galleries' => true, 'instance.modules.following' => true, 'instance.modules.events' => true]);
        User::factory()->admin()->create(['id' => 100]);
        $user = User::factory()->approved()->create();
        $everyone = Event::create(['name' => 'Open house', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        Event::create(['name' => 'Hidden', 'visibility' => 'specific', 'timezone' => 'UTC']);

        $upload = $this->upload($this->actingAs($user)->get('/upload'));
        $this->assertSame(['kind' => 'profile'], $upload['destination']);
        $this->assertSame([$everyone->ulid], array_column($upload['events'], 'ulid'));
        $this->assertNotNull($upload['profile']);
    }

    public function test_collection_destination_requires_storage_and_an_owned_collection(): void
    {
        config(['instance.profile' => 'vora', 'instance.modules.galleries' => false, 'instance.modules.following' => false, 'instance.modules.events' => false, 'instance.modules.library' => true]);
        $owner = User::factory()->approved()->create(['library_enabled' => true]);
        $recipient = User::factory()->approved()->create(['library_enabled' => true]);
        $family = $owner->libraryCollections()->create(['name' => 'Family']);
        $family->members()->attach($recipient);
        $owner->libraryCollections()->create(['name' => 'Archive']);
        $recipient->libraryCollections()->create(['name' => 'Not yours']);
        $url = '/upload?collection='.$family->ulid;

        $upload = $this->upload($this->actingAs($owner)->get($url));
        $this->assertSame(['kind' => 'collection', 'ulid' => $family->ulid], $upload['destination']);
        $this->assertSame([['name' => 'Archive', 'shared' => false], ['name' => 'Family', 'shared' => true]],
            array_map(fn (array $collection): array => ['name' => $collection['name'], 'shared' => $collection['shared']], $upload['collections']));
        $this->assertNull($upload['profile']);
        $this->assertNull($upload['events']);
        // Opened on the Library with nothing chosen: a collection, or the Library
        // itself, must be picked. The Library outside any collection is its own choice.
        $this->assertSame(['kind' => 'collection', 'ulid' => null], $this->upload($this->get('/upload?to=library'))['destination']);
        $this->assertSame(['kind' => 'library'], $this->upload($this->get('/upload?to=my-library'))['destination']);
        $this->assertSame(['kind' => 'collection', 'ulid' => $family->ulid], $this->upload($this->get($url.'&to=my-library'))['destination']);
        $this->get('/upload?collection[]=invalid')->assertNotFound();
        $this->get('/upload?collection=not-a-ulid')->assertNotFound();

        $this->actingAs($recipient)->get($url)->assertNotFound();
        $this->assertSame(['Not yours'], array_column($this->upload($this->get('/upload'))['collections'], 'name'));

        $this->actingAs(User::factory()->approved()->create(['library_enabled' => false]));
        $this->get('/upload?to=library')->assertForbidden();
        $this->get('/upload?to=my-library')->assertForbidden();
        config(['instance.modules.library' => false]);
        $this->actingAs($owner)->get($url)->assertNotFound();
        $this->get('/upload?to=library')->assertNotFound();
        $this->get('/upload?to=my-library')->assertNotFound();
    }

    public function test_retired_upload_pages_redirect_to_the_same_destination(): void
    {
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        $user = User::factory()->approved()->create(['library_enabled' => true]);
        $collection = $user->libraryCollections()->create(['name' => 'Family']);
        $event = Event::create(['name' => 'Welcome', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $this->actingAs($user);

        $this->get('/events/upload')->assertRedirect(route('media.upload', ['to' => 'event']));
        $this->get('/events/upload?event_ulid='.$event->ulid.'&from=%2Fattendees&shared=1')
            ->assertRedirect(route('media.upload', ['event' => $event->ulid, 'from' => '/attendees', 'shared' => '1']));
        $this->get('/library/upload')->assertRedirect(route('media.upload', ['to' => 'library']));
        $this->get('/library/upload?collection='.$collection->ulid.'&from=%2Flibrary%3Fsection%3Dall')
            ->assertRedirect(route('media.upload', ['collection' => $collection->ulid, 'from' => '/library?section=all']));

        // Installed share-target workers still open the gallery with this flag,
        // on the viewer's only event; with two, nothing is chosen.
        $this->get('/events?shared=1')->assertRedirect(route('media.upload', ['to' => 'event', 'shared' => 1]));
        $this->assertSame(['kind' => 'event', 'ulid' => $event->ulid], $this->upload($this->get('/upload?to=event&shared=1'))['destination']);
        Event::create(['name' => 'Dinner', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $this->assertSame(['kind' => 'event', 'ulid' => null], $this->upload($this->get('/upload?to=event&shared=1'))['destination']);

        // The retired pages stay behind their modules.
        config(['instance.modules.events' => false, 'instance.modules.library' => false]);
        $this->get('/events/upload')->assertNotFound();
        $this->get('/library/upload')->assertNotFound();
    }

    public function test_the_only_visible_event_is_chosen_without_changing_who_sees_the_files(): void
    {
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false, 'instance.modules.events' => true, 'instance.modules.library' => true]);
        User::factory()->admin()->create(['id' => 100]);
        $guest = User::factory()->approved()->create(['library_enabled' => true]);
        $wedding = Event::create(['name' => 'Wedding', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $wedding->members()->attach($guest);
        $other = Event::create(['name' => 'Another wedding', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $this->actingAs($guest);

        // A site with no profiles opens on Events; one visible event needs no picker.
        $upload = $this->upload($this->get('/upload'));
        $this->assertSame(['kind' => 'event', 'ulid' => $wedding->ulid], $upload['destination']);
        $this->assertSame([['ulid' => $wedding->ulid, 'name' => 'Wedding', 'visibility' => 'specific', 'capture_window' => null]], $upload['events']);
        // The Library stays a choice, and opening on it never picks the event.
        $this->assertSame([], $upload['collections']);
        $this->assertSame(['kind' => 'collection', 'ulid' => null], $this->upload($this->get('/upload?to=library'))['destination']);
        $this->assertSame(['kind' => 'event', 'ulid' => null], $this->upload($this->get('/upload?event='.$other->ulid))['destination']);
        // Opening the page grants nothing.
        $this->assertFalse($other->members()->whereKey($guest->id)->exists());

        // A second visible event brings the choice back.
        $other->members()->attach($guest);
        $this->assertSame(['kind' => 'event', 'ulid' => null], $this->upload($this->get('/upload'))['destination']);
        $this->assertSame(['kind' => 'event', 'ulid' => null], $this->upload($this->get('/upload?to=event'))['destination']);
    }

    public function test_signed_out_visitors_cannot_open_the_upload_page(): void
    {
        $this->get('/upload')->assertRedirect();
    }
}
