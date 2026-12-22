<?php

namespace Tests\Feature\Events;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Enums\RestrictionCapability;
use App\Models\Block;
use App\Models\Event;
use App\Models\EventMediaPin;
use App\Models\Media;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EventPinsTest extends TestCase
{
    use RefreshDatabase;

    private const LIMIT = 'An event can have 6 pins. Unpin one first.';

    private const STALE = 'The pins changed. Check for updates and try again.';

    private User $admin;

    private User $owner;

    private User $guest;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.library' => true, 'instance.modules.favorites' => true]);
        $this->admin = User::factory()->admin()->create();
        $this->owner = User::factory()->approved()->create();
        $this->guest = User::factory()->approved()->create();
        $this->event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/photo');
        });
    }

    /** @param array<string, mixed> $attributes */
    private function photo(array $attributes = []): Media
    {
        return Media::factory()->for($this->owner)->approved()->preparedForReview()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false,
            'announce_on_approval' => false, ...$attributes,
        ]);
    }

    /** @return list<Media> */
    private function photos(int $count): array
    {
        return array_map(fn (): Media => $this->photo(), range(1, $count));
    }

    private function url(?Event $event = null): string
    {
        return '/api/events/'.($event ?? $this->event)->ulid.'/pins';
    }

    /** @param list<Media> $files */
    private function change(string $action, array $files, ?User $as = null): TestResponse
    {
        return $this->actingAs($as ?? $this->admin)->postJson('/api/admin/events/'.$this->event->ulid.'/pins',
            ['action' => $action, 'files' => array_map(fn (Media $media): string => $media->ulid, $files)]);
    }

    /** @param list<Media> $expected */
    private function assertPins(array $expected, User $viewer, ?Event $event = null): void
    {
        $this->assertListed($expected, $this->actingAs($viewer)->getJson($this->url($event))->assertOk());
    }

    /** @param list<Media> $expected */
    private function assertListed(array $expected, TestResponse $response): void
    {
        $response->assertOk()->assertJsonPath('success', true);
        $this->assertSame(array_map(fn (Media $media): string => $media->ulid, $expected), array_column($response->json('data'), 'ulid'));
    }

    public function test_an_organizer_pins_in_the_given_order_and_attendees_see_the_same_items_as_in_the_gallery(): void
    {
        [$first, $second, $third] = $this->photos(3);
        $video = Media::factory()->video()->for($this->owner)->approved()->preparedForReview()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false, 'announce_on_approval' => false]);
        $this->assertPins([], $this->guest);

        $this->assertListed([$video, $second], $this->change('pin', [$video, $second]));
        $this->assertListed([$video, $second, $first], $this->change('pin', [$second, $first]));
        $this->assertPins([$video, $second, $first], $this->guest);
        $this->assertSame([$this->admin->id], EventMediaPin::query()->distinct()->pluck('pinned_by')->all());

        // The gallery still lists everything, in its own order, as the same payload.
        $this->travelTo(now()->startOfSecond());
        $gallery = $this->actingAs($this->guest)->getJson('/api/events/media?event_ulid='.$this->event->ulid)->assertJsonCount(4, 'data')->json('data');
        $gallery = array_column($gallery, null, 'ulid');
        $this->assertSame([true, true, false, true], array_map(fn (Media $media): bool => $gallery[$media->ulid]['pinned'], [$first, $second, $third, $video]));
        foreach ($this->getJson($this->url())->json('data') as $item) {
            $this->assertEquals($gallery[$item['ulid']], $item);
        }
    }

    public function test_unpinning_is_idempotent_and_ignores_files_that_are_not_pinned_here(): void
    {
        [$first, $second] = $this->photos(2);
        $this->change('pin', [$first, $second])->assertOk();

        $this->assertListed([$second], $this->change('unpin', [$first]));
        $this->assertListed([$second], $this->change('unpin', [$first]));

        // Another Event's pin on the same request path stays.
        $other = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $elsewhere = $this->photo(['event_id' => $other->id]);
        $this->actingAs($this->admin)->postJson('/api/admin/events/'.$other->ulid.'/pins', ['action' => 'pin', 'files' => [$elsewhere->ulid]])->assertOk();
        $this->assertListed([$second], $this->change('unpin', [$elsewhere]));
        $this->assertPins([$elsewhere], $this->guest, $other);
    }

    public function test_reordering_needs_exactly_the_pins_the_organizer_sees(): void
    {
        [$first, $second, $third, $loose] = $this->photos(4);
        $this->change('pin', [$first, $second, $third])->assertOk();

        $this->assertListed([$third, $first, $second], $this->change('reorder', [$third, $first, $second]));
        foreach ([[$first, $second], [$first, $second, $third, $loose], [$first, $second, $loose]] as $files) {
            $this->change('reorder', $files)->assertConflict()->assertJsonPath('message', self::STALE);
        }
        $this->assertPins([$third, $first, $second], $this->guest);
    }

    public function test_an_event_holds_six_pins_and_a_refused_request_changes_nothing(): void
    {
        $photos = $this->photos(8);
        $this->change('pin', array_slice($photos, 0, 7))->assertUnprocessable()->assertJsonPath('message', self::LIMIT);
        $this->assertDatabaseCount('event_media_pins', 0);
        $this->change('pin', array_slice($photos, 0, 5))->assertOk();
        $this->change('pin', array_slice($photos, 5, 2))->assertUnprocessable()->assertJsonPath('message', self::LIMIT);
        $this->assertPins(array_slice($photos, 0, 5), $this->guest);

        // The sixth fits; repeating files that are already pinned is not "beyond".
        $this->change('pin', array_slice($photos, 0, 6))->assertOk()->assertJsonCount(6, 'data');
        $this->change('pin', array_slice($photos, 0, 6))->assertOk()->assertJsonCount(6, 'data');
        $this->change('pin', [$photos[6]])->assertUnprocessable()->assertJsonPath('message', self::LIMIT);

        $this->change('unpin', [$photos[0]])->assertOk();
        $this->assertListed([...array_slice($photos, 1, 5), $photos[6]], $this->change('pin', [$photos[6]]));
    }

    public function test_only_published_media_of_this_event_can_be_pinned(): void
    {
        $other = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $good = $this->photo();
        $deleted = $this->photo();
        $deleted->delete();
        $refused = [
            'pending review' => $this->photo(['moderation_status' => ModerationStatus::Pending]),
            'rejected' => $this->photo(['moderation_status' => ModerationStatus::Rejected]),
            'unfinished' => $this->photo(['upload_status' => 'pending']),
            'another event' => $this->photo(['event_id' => $other->id]),
            'gallery media' => Media::factory()->for($this->owner)->approved()->create(),
            'deleted' => $deleted,
        ];
        foreach ($refused as $why => $media) {
            $message = $this->change('pin', [$good, $media])->assertUnprocessable()->json('message');
            $this->assertSame('Only published photos and videos in this event can be pinned.', $message, $why);
        }
        $this->actingAs($this->admin)->postJson('/api/admin/events/'.$this->event->ulid.'/pins', ['action' => 'pin', 'files' => [(string) Str::ulid()]])->assertUnprocessable();
        $this->assertDatabaseCount('event_media_pins', 0);
    }

    public function test_only_admins_change_pins_and_only_people_with_access_read_them(): void
    {
        $photo = $this->photo();
        foreach ([$this->owner, $this->guest] as $user) {
            $this->change('pin', [$photo], as: $user)->assertForbidden();
        }
        $this->change('pin', [$photo])->assertOk();
        $this->change('unpin', [$photo], as: $this->owner)->assertForbidden();
        $this->assertPins([$photo], $this->owner);

        // A hidden Event answers exactly as a missing one.
        $this->event->update(['visibility' => 'specific']);
        $this->event->members()->sync([$this->owner->id]);
        $this->assertPins([$photo], $this->owner);
        $hidden = $this->actingAs($this->guest)->getJson($this->url())->assertNotFound()->json('message');
        $this->assertSame($hidden, $this->getJson('/api/events/'.Str::ulid().'/pins')->assertNotFound()->json('message'));
        $this->change('pin', [$photo], as: $this->guest)->assertNotFound();
    }

    public function test_signed_out_visitors_and_disabled_events_get_nothing(): void
    {
        $this->getJson($this->url())->assertUnauthorized();
        config(['instance.modules.events' => false]);
        $this->actingAs($this->admin)->getJson($this->url())->assertNotFound();
    }

    public function test_what_a_person_hid_leaves_their_pinned_section_and_nobody_elses(): void
    {
        [$first, $second, $third] = $this->photos(3);
        $this->change('pin', [$first, $second, $third])->assertOk();
        $hide = fn (User $viewer, Media $media): string => $this->actingAs($viewer)
            ->postJson('/api/hidden-items', ['media' => $media->ulid, 'scope' => 'photo'])->assertCreated()->json('data.ulid');

        $set = $hide($this->guest, $second);
        $this->assertPins([$first, $third], $this->guest);
        $this->assertPins([$first, $second, $third], $this->owner);
        $this->assertPins([$first, $second, $third], $this->admin);
        $this->actingAs($this->guest)->deleteJson("/api/hidden-items/{$set}")->assertOk();
        $this->assertPins([$first, $second, $third], $this->guest);

        // An organizer arranges the pins they see; the one they hid keeps its place, and can still be unpinned.
        $hide($this->admin, $second);
        $this->assertListed([$third, $first], $this->change('reorder', [$third, $first]));
        $this->assertPins([$third, $second, $first], $this->guest);
        $this->change('reorder', [$first, $second, $third])->assertConflict();
        $this->actingAs($this->admin)->getJson("/api/events/media/{$second->ulid}")->assertOk()
            ->assertJsonPath('data.pinned', true)->assertJsonPath('data.viewer_hidden.whole_photo', true);
        $this->change('unpin', [$second])->assertOk();
        $this->assertPins([$third, $first], $this->guest);
    }

    public function test_a_viewer_who_cannot_see_an_item_is_not_told_that_it_is_pinned(): void
    {
        $hidden = $this->photo();
        $shown = $this->photo(['user_id' => User::factory()->approved()->create()->id]);
        $this->change('pin', [$hidden, $shown])->assertOk();
        Block::create(['blocker_id' => $this->owner->id, 'blocked_user_id' => $this->guest->id]);

        $this->assertPins([$shown], $this->guest);
        $this->assertPins([$hidden, $shown], User::factory()->approved()->create());

        $restricted = User::factory()->approved()->create();
        UserRestriction::create(['user_id' => $restricted->id, 'capability' => RestrictionCapability::MediaView, 'reason' => 'Test']);
        $this->assertPins([], $restricted);
    }

    public function test_a_pin_under_review_shows_to_nobody_and_gives_up_its_place_when_it_is_needed(): void
    {
        [$first, $second, $third, $fourth, $fifth, $sixth, $seventh] = $this->photos(7);
        $this->change('pin', [$first, $second, $third, $fourth, $fifth, $sixth])->assertOk();
        $second->forceFill(['moderation_status' => ModerationStatus::Pending])->save();

        // Not to the admin who can open it for review, nor to its uploader.
        foreach ([$this->admin, $this->owner, $this->guest] as $viewer) {
            $this->assertPins([$first, $third, $fourth, $fifth, $sixth], $viewer);
        }
        // Reordering what shows leaves the hidden pin in its place.
        $this->assertListed([$third, $first, $fourth, $fifth, $sixth], $this->change('reorder', [$third, $first, $fourth, $fifth, $sixth]));
        $second->forceFill(['moderation_status' => ModerationStatus::Approved])->save();
        $this->assertPins([$third, $second, $first, $fourth, $fifth, $sixth], $this->guest);

        // While it is hidden the organizer sees five, so a sixth fits and takes its place.
        $second->forceFill(['moderation_status' => ModerationStatus::Pending])->save();
        $this->assertListed([$third, $first, $fourth, $fifth, $sixth, $seventh], $this->change('pin', [$seventh]));
        $second->forceFill(['moderation_status' => ModerationStatus::Approved])->save();
        $this->assertPins([$third, $first, $fourth, $fifth, $sixth, $seventh], $this->guest);
    }

    public function test_an_ineligible_pin_can_still_be_unpinned(): void
    {
        $photo = $this->photo();
        $this->change('pin', [$photo])->assertOk();
        $photo->forceFill(['moderation_status' => ModerationStatus::Rejected])->save();

        $this->assertListed([], $this->change('unpin', [$photo]));
        $photo->forceFill(['moderation_status' => ModerationStatus::Approved])->save();
        $this->assertPins([], $this->guest);
    }

    public function test_an_organizer_who_may_not_view_media_cannot_replace_pins_that_others_see(): void
    {
        $photos = $this->photos(6);
        $this->change('pin', $photos)->assertOk();
        $restricted = User::factory()->admin()->create();
        UserRestriction::create(['user_id' => $restricted->id, 'capability' => RestrictionCapability::MediaView, 'reason' => 'Test']);

        $this->change('pin', [$this->photo(['user_id' => $restricted->id])], as: $restricted)->assertUnprocessable()->assertJsonPath('message', self::LIMIT);
        $this->assertPins($photos, $this->guest);
    }

    public function test_deleting_media_ends_its_pin_for_good(): void
    {
        [$deleted, $kept] = $this->photos(2);
        $this->change('pin', [$deleted, $kept])->assertOk();

        $deleted->delete();
        $this->assertDatabaseMissing('event_media_pins', ['media_id' => $deleted->id]);
        $this->assertPins([$kept], $this->guest);
        $deleted->restore();
        $this->assertPins([$kept], $this->guest);
        $this->getJson('/api/events/media/'.$deleted->ulid)->assertOk()->assertJsonPath('data.pinned', false);
    }

    public function test_moving_media_to_another_event_ends_its_pin_even_after_it_moves_back(): void
    {
        [$moved, $kept] = $this->photos(2);
        $this->change('pin', [$moved, $kept])->assertOk();
        $other = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $move = function (Event $from, Event $to) use ($moved): void {
            $body = ['action' => 'move', 'event' => $from->ulid, 'destination' => $to->ulid, 'files' => [$moved->ulid]];
            $token = $this->actingAs($this->admin)->postJson('/api/events/media/organize', $body)->assertOk()->json('data.confirmation');
            $this->postJson('/api/events/media/organize', $body + ['confirmation' => $token])->assertOk();
            $this->assertSame($to->id, $moved->fresh()->event_id);
        };

        $move($this->event, $other);
        $this->assertPins([], $this->guest, $other);
        $this->assertPins([$kept], $this->guest);
        $this->getJson('/api/events/media/'.$moved->ulid)->assertOk()->assertJsonPath('data.pinned', false);
        $move($other, $this->event);
        $this->assertPins([$kept], $this->guest);
        $this->assertDatabaseCount('event_media_pins', 1);
    }

    public function test_a_pin_follows_the_upload_it_was_put_on_when_versions_are_grouped_and_separated(): void
    {
        [$pinned, $cover] = $this->photos(2);
        $this->change('pin', [$pinned])->assertOk();
        $organize = function (array $body): void {
            $body += ['event' => $this->event->ulid];
            $token = $this->actingAs($this->admin)->postJson('/api/events/media/organize', $body)->assertOk()->json('data.confirmation');
            $this->postJson('/api/events/media/organize', $body + ['confirmation' => $token])->assertOk();
        };

        $organize(['action' => 'group', 'files' => [$pinned->ulid, $cover->ulid], 'cover' => $cover->ulid]);
        $this->assertPins([$pinned], $this->guest);
        $this->getJson($this->url())->assertJsonPath('data.0.photo_versions.preferred_ulid', $cover->ulid)->assertJsonPath('data.0.photo_versions.is_preferred', false);
        $this->getJson('/api/events/media')->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $cover->ulid)->assertJsonPath('data.0.pinned', false);
        $versions = array_column($this->getJson('/api/events/media/'.$cover->ulid.'/variants')->assertOk()->json('data'), 'pinned', 'ulid');
        $this->assertEquals([$cover->ulid => false, $pinned->ulid => true], $versions);

        $organize(['action' => 'separate', 'files' => [$pinned->ulid]]);
        $this->assertPins([$pinned], $this->guest);
        $this->getJson('/api/events/media')->assertJsonCount(2, 'data');
    }

    public function test_the_pinned_flag_is_on_the_item_and_costs_one_query_for_a_page(): void
    {
        [$pinned, $plain] = $this->photos(2);
        $this->change('pin', [$pinned])->assertOk();
        $this->actingAs($this->guest)->getJson('/api/events/media/'.$pinned->ulid)->assertOk()->assertJsonPath('data.pinned', true);
        $this->getJson('/api/events/media/'.$plain->ulid)->assertOk()->assertJsonPath('data.pinned', false);

        $count = function (string $url): array {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($url)->assertOk();
            DB::disableQueryLog();
            $queries = array_column(DB::getQueryLog(), 'query');

            return [count($queries), count(array_filter($queries, fn (string $sql): bool => str_contains($sql, 'event_media_pins')))];
        };
        // Settings are read once per process here; warm them before counting.
        $count('/api/events/media');
        $count($this->url());
        [$gallery, $flags] = $count('/api/events/media');
        [$pins] = $count($this->url());
        $this->assertSame(1, $flags);
        $this->change('pin', $this->photos(5))->assertOk();
        $this->actingAs($this->guest);
        $this->assertSame([$gallery, 1], $count('/api/events/media'));
        $this->assertSame($pins, $count($this->url())[0]);
    }

    public function test_deleting_the_organizer_or_the_upload_leaves_no_broken_pin(): void
    {
        $photo = $this->photo();
        $second = User::factory()->admin()->create();
        $this->change('pin', [$photo], as: $second)->assertOk();
        $second->forceDelete();
        $this->assertDatabaseHas('event_media_pins', ['media_id' => $photo->id, 'pinned_by' => null]);
        $this->assertPins([$photo], $this->guest);
        $photo->forceDelete();
        $this->assertDatabaseCount('event_media_pins', 0);
    }

    public function test_the_request_is_bounded(): void
    {
        $ulid = $this->photo()->ulid;
        $many = array_map(fn (): string => (string) Str::ulid(), range(1, 51));
        $refused = [
            [['files' => [$ulid]], 'action'],
            [['action' => 'move', 'files' => [$ulid]], 'action'],
            [['action' => 'pin'], 'files'],
            [['action' => 'pin', 'files' => []], 'files'],
            [['action' => 'pin', 'files' => $many], 'files'],
            [['action' => 'pin', 'files' => ['a' => $ulid]], 'files'],
            [['action' => 'pin', 'files' => ['nope']], 'files.0'],
            [['action' => 'pin', 'files' => [$ulid, strtolower($ulid)]], 'files.0'],
        ];
        $this->actingAs($this->admin);
        foreach ($refused as [$body, $field]) {
            $this->postJson('/api/admin/events/'.$this->event->ulid.'/pins', $body)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->postJson('/api/admin/events/'.$this->event->ulid.'/pins', ['action' => 'pin', 'files' => [strtolower($ulid)]])
            ->assertOk()->assertJsonPath('data.0.ulid', $ulid);
    }
}
