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
 * /upload is the full-page profile uploader. It hydrates the same upload
 * context /me gives the dialog: the owner's personas with the privacy each
 * passes on, and the interests from the last upload.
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

    public function test_upload_page_hydrates_the_owner_upload_context(): void
    {
        $owner = User::factory()->approved()->create(['last_media_interest_ids' => [4, 2]]);
        $granted = User::factory()->approved()->create();
        $private = Character::factory()->for($owner)->audience(Audience::SpecificPeople)->create(['display_name' => 'Kira']);
        $private->audienceMembers()->create(['user_id' => $granted->id]);
        Character::factory()->for($owner)->audience(Audience::Followers)->create(['display_name' => 'Ash']);
        Character::factory()->create(['display_name' => 'Someone else']);

        $response = $this->actingAs($owner)->get('/upload')->assertOk();
        $response->assertSee('id="media-upload"', false);

        $context = $this->initialData($response)['mediaUpload'];

        $this->assertSame([4, 2], $context['last_interest_ids']);
        $this->assertSame(['Ash', 'Kira'], array_column($context['characters'], 'display_name'));
        $this->assertSame('followers', $context['characters'][0]['audience']);
        $this->assertSame([], $context['characters'][0]['audience_user_ids']);
        $this->assertSame([$granted->id], $context['characters'][1]['audience_user_ids']);
    }

    public function test_profile_hydrates_the_same_context_for_the_dialog(): void
    {
        $owner = User::factory()->approved()->create(['last_media_interest_ids' => [7]]);
        Character::factory()->for($owner)->create(['display_name' => 'Kira']);

        $me = $this->initialData($this->actingAs($owner)->get('/me')->assertOk())['profileMedia'];
        $page = $this->initialData($this->actingAs($owner)->get('/upload')->assertOk())['mediaUpload'];

        $this->assertSame($page, $me);
    }

    public function test_upload_page_requires_the_profiles_module(): void
    {
        config(['instance.modules.profiles' => false]);
        $this->actingAs(User::factory()->approved()->create())->get('/upload')->assertNotFound();
    }

    public function test_event_upload_page_only_offers_visible_events_without_needing_profiles(): void
    {
        config(['instance.modules.profiles' => false, 'instance.modules.events' => true]);
        User::factory()->admin()->create(['id' => 100]);
        $user = User::factory()->approved()->create(['event_uploads_auto_approved' => true]);
        $event = Event::create(['name' => 'Welcome', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $event->members()->attach($user);
        Event::create(['name' => 'Hidden', 'visibility' => 'specific', 'timezone' => 'UTC']);

        $this->actingAs($user)->get('/events?shared=1')->assertRedirect('/events/upload?shared=1');
        $data = $this->initialData($this->get('/events/upload')->assertOk());
        $this->assertSame([['ulid' => $event->ulid, 'name' => 'Welcome', 'visibility' => 'specific']], $data['eventUpload']['events']);
        $this->assertFalse($data['eventUpload']['uploads_require_review']);
        $this->assertArrayNotHasKey('mediaUpload', $data);

        config(['instance.modules.events' => false]);
        $this->get('/events/upload')->assertNotFound();
    }

    public function test_library_upload_page_requires_storage_and_an_owned_destination(): void
    {
        config(['instance.profile' => 'vora', 'instance.modules.profiles' => false, 'instance.modules.library' => true]);
        $owner = User::factory()->approved()->create(['library_enabled' => true]);
        $recipient = User::factory()->approved()->create(['library_enabled' => true]);
        $collection = $owner->libraryCollections()->create(['name' => 'Family']);
        $collection->members()->attach($recipient);
        $url = '/library/upload?collection='.$collection->ulid;

        $data = $this->initialData($this->actingAs($owner)->get($url)->assertOk());
        $this->assertSame(['collection' => ['ulid' => $collection->ulid, 'name' => 'Family'], 'shared' => true], $data['libraryUpload']);
        $this->assertArrayNotHasKey('mediaUpload', $data);
        $this->assertNull($this->initialData($this->get('/library/upload')->assertOk())['libraryUpload']['collection']);
        $this->get('/library/upload?collection[]=invalid')->assertNotFound();
        $this->actingAs($recipient)->get($url)->assertNotFound();
        $this->actingAs(User::factory()->approved()->create(['library_enabled' => false]))->get('/library/upload')->assertForbidden();
        config(['instance.modules.library' => false]);
        $this->actingAs($owner)->get($url)->assertNotFound();
    }

    public function test_signed_out_visitors_cannot_open_the_upload_page(): void
    {
        $this->get('/upload')->assertRedirect();
    }
}
