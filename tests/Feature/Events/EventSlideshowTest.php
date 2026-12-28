<?php

namespace Tests\Feature\Events;

use App\Enums\MediaPurpose;
use App\Enums\RestrictionCapability;
use App\Models\Block;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Models\UserRestriction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EventSlideshowTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private User $guest;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true]);
        $this->admin = User::factory()->admin()->create();
        $this->owner = User::factory()->approved()->create(['display_name' => 'Sam']);
        $this->guest = User::factory()->approved()->create();
        $this->event = Event::create(['name' => 'Wedding', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $this->event->members()->attach([$this->owner->id, $this->guest->id]);
    }

    /** @param array<string, mixed> $attributes */
    private function photo(string $approvedAt = '2026-12-01 12:00:00', array $attributes = []): Media
    {
        $photo = Media::factory()->for($this->owner)->approved()->preparedForReview()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false, ...$attributes,
        ]);
        $photo->forceFill(['moderated_at' => $approvedAt])->saveQuietly();

        return $photo;
    }

    /** @param array<string, string> $headers */
    private function feed(?User $as = null, array $headers = []): TestResponse
    {
        return $this->actingAs($as ?? $this->guest)->getJson('/api/events/'.$this->event->ulid.'/slideshow', $headers);
    }

    /** @param list<Media> $expected */
    private function assertShows(array $expected, ?User $as = null): void
    {
        $this->assertSame(array_map(fn (Media $media): string => $media->ulid, $expected),
            $this->feed($as)->assertOk()->json('data.*.ulid'));
    }

    public function test_approved_photos_are_listed_by_approval_with_the_newest_first(): void
    {
        $lateApproval = $this->photo('2026-12-01 14:00:00');
        $earlyApproval = $this->photo('2026-12-01 13:00:00');

        $this->assertShows([$lateApproval, $earlyApproval]);
        $this->feed()->assertJsonPath('data.0', [
            'ulid' => $lateApproval->ulid,
            'url' => route('media.asset', ['ulid' => $lateApproval->ulid, 'variant' => 'original'], false),
            'uploader' => 'Sam',
        ]);
    }

    public function test_the_room_never_sees_unapproved_uploads_whoever_is_signed_in(): void
    {
        $shown = $this->photo();
        foreach (['pending', 'rejected', 'hidden'] as $status) {
            $this->photo(attributes: ['moderation_status' => $status]);
        }
        $this->photo(attributes: ['upload_status' => 'pending']);

        // The uploader sees their own pending uploads in the gallery, and an
        // admin sees everyone's. Neither belongs on a shared screen.
        foreach ([$this->guest, $this->owner, $this->admin] as $viewer) {
            $this->assertShows([$shown], $viewer);
        }
    }

    public function test_it_leaves_out_videos_and_other_events(): void
    {
        $shown = $this->photo();
        $other = Event::create(['name' => 'Shower', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $this->photo(attributes: ['event_id' => $other->id]);
        $video = Media::factory()->for($this->owner)->video()->approved()->create(['purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false]);

        $this->assertNotContains($video->ulid, $this->feed()->json('data.*.ulid'));
        $this->assertShows([$shown]);
    }

    public function test_versions_of_one_photo_show_once(): void
    {
        $first = $this->photo(attributes: ['mime_type' => 'image/jpeg']);
        $this->photo(attributes: ['mime_type' => 'image/jpeg', 'photo_group_ulid' => $first->ulid]);

        $this->feed()->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_photos_the_viewer_hid_or_cannot_see_are_left_out(): void
    {
        $hidden = $this->photo();
        $shown = $this->photo();
        $this->actingAs($this->guest)->postJson('/api/hidden-items', ['media' => $hidden->ulid, 'scope' => 'version'])->assertSuccessful();
        $this->assertShows([$shown]);

        Block::create(['blocker_id' => $this->guest->id, 'blocked_user_id' => $this->owner->id]);
        $this->assertShows([]);
    }

    public function test_an_account_restricted_from_viewing_media_gets_none_of_other_peoples(): void
    {
        $photo = $this->photo();
        $this->assertShows([$photo], $this->owner);
        UserRestriction::factory()->for($this->guest)->capability(RestrictionCapability::MediaView)->create();

        $this->assertShows([]);
    }

    public function test_an_original_the_viewer_may_not_download_is_shown_from_its_thumbnail(): void
    {
        $photo = $this->photo(attributes: ['reviewed_thumbnail_key' => 'thumbnails/one.jpg', 'thumbnail_key' => 'thumbnails/one.jpg']);
        $this->event->update(['original_downloads' => 'owners_and_organizers']);

        $this->feed()->assertJsonPath('data.0.url', route('media.asset', ['ulid' => $photo->ulid, 'variant' => 'thumbnail'], false));
        $this->feed($this->owner)->assertJsonPath('data.0.url', route('media.asset', ['ulid' => $photo->ulid, 'variant' => 'original'], false));
    }

    public function test_an_unchanged_list_is_a_304_until_a_photo_is_approved_or_taken_down(): void
    {
        $photo = $this->photo();
        $etag = (string) $this->feed()->headers->get('ETag');
        $this->assertStringContainsString('private', (string) $this->feed()->headers->get('Cache-Control'));
        $this->feed(headers: ['If-None-Match' => $etag])->assertStatus(304)->assertHeader('ETag', $etag);
        // Another account's token is never accepted.
        $this->feed($this->owner, ['If-None-Match' => $etag])->assertOk();

        $this->photo('2026-12-01 15:00:00');
        $changed = (string) $this->feed(headers: ['If-None-Match' => $etag])->assertOk()->assertJsonCount(2, 'data')->headers->get('ETag');
        $photo->hideFromGalleries($this->admin, null);
        $this->feed(headers: ['If-None-Match' => $changed])->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_only_people_who_can_see_the_event_open_its_slideshow(): void
    {
        $this->photo();
        $etag = (string) $this->feed()->headers->get('ETag');
        $page = '/events/'.$this->event->ulid.'/slideshow';
        $this->actingAs($this->guest)->get($page)->assertOk()->assertSee('id="event-slideshow"', false)->assertSee('Wedding');

        $this->event->members()->detach($this->guest);
        $this->feed(headers: ['If-None-Match' => $etag])->assertNotFound();
        $this->actingAs($this->guest)->get($page)->assertNotFound();
        $this->actingAs($this->guest)->get('/events/'.Str::ulid().'/slideshow')->assertNotFound();
    }

    public function test_guests_sign_in_first_and_the_module_can_be_off(): void
    {
        $this->getJson('/api/events/'.$this->event->ulid.'/slideshow')->assertUnauthorized();
        config(['instance.modules.events' => false]);
        $this->feed($this->admin)->assertNotFound();
    }
}
