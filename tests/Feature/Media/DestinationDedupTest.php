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

    public function test_batch_lookup_confirms_only_the_owners_ready_hashes_in_the_chosen_destination(): void
    {
        $owner = $this->account();
        $other = $this->account();
        $event = $this->event($owner);
        $otherEvent = $this->event($owner);
        $event->members()->attach($other->id);
        $eventHash = str_repeat('b', 64);
        $libraryHash = str_repeat('c', 64);
        $foreignHash = str_repeat('d', 64);
        $pendingHash = str_repeat('e', 64);
        $this->readyMedia($owner);
        $this->readyMedia($owner, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'file_hash' => $eventHash]);
        $library = $this->readyMedia($owner, ['purpose' => MediaPurpose::Library, 'file_hash' => $libraryHash]);
        $owner->libraryItems()->create(['media_id' => $library->id, 'source' => 'upload']);
        $foreign = $this->readyMedia($other, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'file_hash' => $foreignHash]);
        $owner->libraryItems()->create(['media_id' => $foreign->id, 'source' => 'saved']);
        $this->readyMedia($owner, ['file_hash' => $pendingHash, 'upload_status' => 'pending']);
        $payload = ['hashes' => [self::HASH, $eventHash, $libraryHash, $foreignHash, $pendingHash, $eventHash]];
        $this->actingAs($owner);
        $this->postJson('/api/events/'.$event->ulid.'/upload-duplicates', $payload)
            ->assertOk()->assertExactJson(['duplicates' => [$eventHash]]);
        $this->postJson('/api/events/'.$otherEvent->ulid.'/upload-duplicates', $payload)
            ->assertOk()->assertExactJson(['duplicates' => []]);
        $this->postJson('/api/library/upload-duplicates', $payload)
            ->assertOk()->assertExactJson(['duplicates' => [$libraryHash]]);
        $this->postJson('/api/media/upload-duplicates', ['hashes' => [self::HASH, $foreignHash, $pendingHash]])
            ->assertOk()->assertExactJson(['duplicates' => [self::HASH]]);
        $this->assertDatabaseCount('media', 5);
    }

    public function test_duplicate_lookup_rejects_inaccessible_destinations_and_bounds_hashes(): void
    {
        User::factory()->admin()->create(['id' => 100]);
        $event = $this->event($this->account());
        $this->actingAs(User::factory()->approved()->create(['library_enabled' => false]));
        $payload = ['hashes' => [self::HASH]];
        $this->postJson('/api/events/'.$event->ulid.'/upload-duplicates', $payload)->assertNotFound();
        $this->postJson('/api/library/upload-duplicates', $payload)->assertForbidden();
        foreach ([[], ['photo.jpg'], array_fill(0, 101, self::HASH)] as $invalid) {
            $this->postJson('/api/media/upload-duplicates', ['hashes' => $invalid])->assertUnprocessable();
        }
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false]);
        $this->postJson('/api/media/upload-duplicates', $payload)->assertNotFound();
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
