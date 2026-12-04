<?php

namespace Tests\Feature\Media;

use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Exact-duplicate blocking on the event and library upload endpoints. Each is
 * scoped to its own destination: the same bytes elsewhere are not a duplicate.
 */
class DestinationDedupTest extends TestCase
{
    use RefreshDatabase;

    private const HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Storage::fake('photos');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://example.test/upload', 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://example.test/view');
        });
    }

    private function account(): User
    {
        return User::factory()->approved()->create(['library_enabled' => true]);
    }

    private function event(User $member): Event
    {
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'America/Los_Angeles']);
        $event->members()->attach($member->id);

        return $event;
    }

    /** @return array<string, mixed> */
    private function photo(): array
    {
        return ['type' => 'photo', 'filename' => 'photo.jpg', 'content_type' => 'image/jpeg', 'size' => 8, 'file_hash' => self::HASH];
    }

    private function readyMedia(User $owner, array $attributes = []): Media
    {
        return Media::factory()->for($owner)->approved()->create([
            'file_hash' => self::HASH, 'upload_status' => 'ready', ...$attributes,
        ]);
    }

    public function test_event_upload_of_bytes_already_shared_in_that_event_is_blocked(): void
    {
        $owner = $this->account();
        $event = $this->event($owner);
        $existing = $this->readyMedia($owner, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id]);

        $this->actingAs($owner)->postJson('/api/events/'.$event->ulid.'/uploads', $this->photo())
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('duplicate.ulid', $existing->ulid)
            ->assertJsonMissingPath('upload_url');

        $this->assertSame(1, Media::query()->where('user_id', $owner->id)->count());
    }

    public function test_event_duplicate_check_ignores_other_events_the_gallery_and_other_members(): void
    {
        $owner = $this->account();
        $other = $this->account();
        $event = $this->event($owner);
        $event->members()->attach($other->id);
        $elsewhere = $this->event($owner);
        $this->readyMedia($owner, ['purpose' => MediaPurpose::Event, 'event_id' => $elsewhere->id]);
        $this->readyMedia($owner);
        $this->readyMedia($other, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id]);
        // A pending (unfinished) upload of the same bytes in this event never blocks.
        $this->readyMedia($owner, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'upload_status' => 'pending']);

        $this->actingAs($owner)->postJson('/api/events/'.$event->ulid.'/uploads', $this->photo())->assertCreated();
    }

    public function test_library_upload_of_bytes_already_in_the_library_is_blocked(): void
    {
        $owner = $this->account();
        $existing = $this->readyMedia($owner, ['purpose' => MediaPurpose::Library]);
        $owner->libraryItems()->create(['media_id' => $existing->id, 'source' => 'upload']);

        $this->actingAs($owner)->postJson('/api/library/uploads', $this->photo())
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('duplicate.ulid', $existing->ulid)
            ->assertJsonMissingPath('upload_url');

        $this->assertSame(1, Media::query()->where('user_id', $owner->id)->count());
        $this->assertSame(1, $owner->libraryItems()->count());
    }

    public function test_library_duplicate_check_ignores_gallery_media_and_items_saved_from_others(): void
    {
        $owner = $this->account();
        $other = $this->account();
        // The owner's own gallery copy is not in the library.
        $this->readyMedia($owner);
        // Someone else's identical upload that the owner saved stays private to its uploader.
        $saved = $this->readyMedia($other);
        $owner->libraryItems()->create(['media_id' => $saved->id, 'source' => 'saved']);

        $this->actingAs($owner)->postJson('/api/library/uploads', $this->photo())->assertCreated();
    }
}
