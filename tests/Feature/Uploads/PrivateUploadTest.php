<?php

namespace Tests\Feature\Uploads;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Jobs\NotifyFollowersOfPost;
use App\Models\Event;
use App\Models\Interest;
use App\Models\Media;
use App\Models\Post;
use App\Models\PrivacyAuditLog;
use App\Models\User;
use App\Services\Chat\ChatService;
use App\Services\FileStorageService;
use App\Services\Media\AccountStorageUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Upload now, share on Submit (docs/media/upload-draft-review.md): the
 * private reserve, its destination-scoped duplicate policy, the batch an
 * upload session keeps, resume and discard, and the edits that count as
 * submitting.
 */
class PrivateUploadTest extends TestCase
{
    use RefreshDatabase;

    private const HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    protected function setUp(): void
    {
        parent::setUp();
        // The first account is the administrator; keep it out of the way.
        User::factory()->admin()->create(['id' => 100]);
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Queue::fake();
        Storage::fake('photos');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/upload', 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
    }

    private function account(array $attributes = []): User
    {
        return User::factory()->approved()->create(['library_enabled' => true, ...$attributes]);
    }

    private function event(User ...$members): Event
    {
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'America/Los_Angeles']);
        foreach ($members as $member) {
            $event->members()->attach($member->id);
        }

        return $event;
    }

    /** @param  array<string, mixed>  $overrides */
    private function reserve(User $user, array $overrides = []): TestResponse
    {
        return $this->actingAs($user)->postJson('/api/uploads', [
            'type' => 'photo', 'filename' => 'photo.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'upload_batch' => (string) Str::uuid(), 'destination' => ['kind' => 'profile'],
            ...$overrides,
        ]);
    }

    /** @param  array<string, mixed>  $attributes */
    private function ready(User $owner, array $attributes = []): Media
    {
        return Media::factory()->for($owner)->approved()->create(['file_hash' => self::HASH, ...$attributes]);
    }

    /** @return array{User, User, string} */
    private function chatParticipants(): array
    {
        config(['instance.modules.chat' => true, 'instance.modules.following' => false]);
        $a = $this->account();
        $b = $this->account();
        $this->event($a, $b);
        $this->actingAs($a)->postJson("/api/chat/requests/{$b->public_ulid}/ask")->assertOk();
        $thread = $this->actingAs($b)->postJson("/api/chat/requests/{$a->public_ulid}/accept")->assertOk()->json('data.conversation');

        return [$a, $b, $thread];
    }

    public function test_private_message_photo_is_report_only_and_a_library_copy_outlives_expiry(): void
    {
        [$a, $b, $thread] = $this->chatParticipants();
        $admin = User::findOrFail(100);
        $this->reserve($a, ['destination' => null, 'chat_conversation' => $thread])->assertSuccessful();
        $photo = Media::sole();
        Storage::disk($photo->disk)->put($photo->object_key, '12345678');
        $this->postJson("/api/media/{$photo->id}/complete")->assertOk();
        $this->assertSame('chat', $photo->fresh()->purpose->value);
        $this->assertFalse(Media::query()->inReviewQueue()->exists());
        $base = "/api/chat/conversations/$thread";
        $id = $this->postJson("$base/messages", ['photo' => $photo->ulid, 'client_message_id' => (string) Str::uuid()])->assertCreated()->json('data.id');
        $url = "/api/chat/messages/$id";
        $this->actingAs($admin)->getJson("$url/photo")->assertNotFound();
        $this->getJson(route('media.asset', ['ulid' => $photo->ulid, 'variant' => 'original']))->assertNotFound();
        $this->actingAs($b)->getJson("$url/photo")->assertNotFound();
        $this->postJson("$base/read", ['message_id' => $id])->assertOk();
        $this->get("$url/photo")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertStreamedContent('12345678');
        $this->postJson("$url/library")->assertOk();
        $this->assertDatabaseHas('library_items', ['user_id' => $b->id, 'media_id' => $photo->id, 'source' => 'saved']);
        $this->travel(13)->hours();
        $this->getJson("$url/photo")->assertNotFound();
        $this->artisan('chat:purge-expired --apply')->assertSuccessful();
        $this->assertDatabaseCount('chat_messages', 0);
        $this->assertNull(Media::withTrashed()->findOrFail($photo->id)->user_id);
        $this->getJson('/api/library/items/'.$b->libraryItems()->sole()->ulid)->assertOk()->assertJsonPath('data.available', true);
    }

    public function test_unsent_chat_uploads_release_storage_only_after_the_completion_retry_window_and_explicit_apply(): void
    {
        [$a, , $thread] = $this->chatParticipants();
        $base = "/api/chat/conversations/$thread/messages";
        $key = (string) Str::uuid();
        $this->actingAs($a)->postJson($base, ['client_message_id' => $key, 'body' => 'Earlier message'])->assertCreated();

        // One picker finishes after a conversation switch, so there is no
        // send. The second send fails and its in-memory retry is lost on reload.
        $photos = [];
        foreach (['switched', 'failed'] as $case) {
            $id = $this->reserve($a, ['destination' => null, 'chat_conversation' => $thread])->assertCreated()->json('data.id');
            $photo = Media::findOrFail($id);
            $photo->forceFill(['created_at' => now()->subDays(2)])->save();
            Storage::disk($photo->disk)->put($photo->object_key, '12345678');
            $this->postJson("/api/media/$id/complete")->assertOk();
            $photos[$case] = $photo->refresh();
        }
        $this->postJson($base, ['client_message_id' => $key, 'photo' => $photos['failed']->ulid])->assertUnprocessable();
        $usage = app(AccountStorageUsage::class);
        $this->travel(23)->hours();
        $this->artisan('chat:purge-unattached --apply')->expectsOutput('Purged 0 unattached chat uploads.')->assertSuccessful();
        $this->assertSame(16, $usage->forUser($a)['used_bytes']);

        $this->travel(2)->hours();
        $this->artisan('chat:purge-unattached')->expectsOutput('2 unattached chat uploads eligible. Use --apply to purge.')->assertSuccessful();
        $this->assertSame(16, $usage->forUser($a)['used_bytes']);
        foreach ($photos as $photo) {
            Storage::disk($photo->disk)->assertExists([$photo->object_key, $photo->reviewed_object_key]);
        }
        $this->artisan('chat:purge-unattached --apply')->expectsOutput('Purged 2 unattached chat uploads.')->assertSuccessful();
        $this->assertSame(0, $usage->forUser($a)['total_bytes']);
        $this->assertSame(0, $usage->forUser($a)['used_bytes']);
        $this->assertDatabaseCount('chat_messages', 1);
        foreach ($photos as $photo) {
            $this->assertDatabaseMissing('media', ['id' => $photo->id]);
            Storage::disk($photo->disk)->assertMissing([$photo->object_key, $photo->reviewed_object_key]);
        }
        $this->postJson($base, ['client_message_id' => (string) Str::uuid(), 'photo' => $photos['failed']->ulid])->assertNotFound();
        $this->artisan('chat:purge-unattached --apply')->expectsOutput('Purged 0 unattached chat uploads.')->assertSuccessful();
    }

    public function test_send_hold_and_library_save_after_candidate_selection_all_prevent_cleanup(): void
    {
        [$sender, $recipient] = $this->chatParticipants();
        $chat = app(ChatService::class);
        $thread = $chat->conversationBetween($sender, $recipient);
        $heldOwner = $this->account();
        $ready = ['purpose' => MediaPurpose::Chat, 'moderated_at' => now()->subDays(2), 'size_bytes' => 8];
        $sent = Media::factory()->for($sender)->approved()->preparedForReview()->create($ready);
        $held = Media::factory()->for($heldOwner)->approved()->create($ready);
        $saved = Media::factory()->for($sender)->approved()->create($ready);
        Media::factory()->for($sender)->approved()->create(['purpose' => MediaPurpose::Gallery] + $ready);
        Media::factory()->for($sender)->pendingUpload()->create($ready);

        // Interleave changes between the unlocked scan and its per-item
        // transactions. The send takes the same media lock as cleanup.
        $raced = false;
        Media::retrieved(function (Media $row) use (&$raced, $sent, $chat, $sender, $thread, $heldOwner, $recipient, $saved): void {
            if ($raced || ! $row->is($sent)) {
                return;
            }
            $raced = true;
            $chat->send($sender, $thread, (string) Str::uuid(), 'Sent', $sent->ulid);
            $heldOwner->forceFill(['legal_hold_at' => now()])->save();
            $recipient->libraryItems()->create(['media_id' => $saved->id, 'source' => 'saved']);
        });
        $this->artisan('chat:purge-unattached --apply')->expectsOutput('Purged 0 unattached chat uploads.')->assertSuccessful();
        $this->assertTrue($raced);
        $this->assertDatabaseHas('chat_messages', ['media_id' => $sent->id]);
        $this->assertDatabaseHas('library_items', ['media_id' => $saved->id]);
        $this->assertSame(8, app(AccountStorageUsage::class)->forUser($recipient)['saved_bytes']);
        $this->assertDatabaseCount('media', 5);
        // Even after its timer expires, the message owns the attachment
        // until the separate message purge checks both accounts and reports.
        DB::table('chat_messages')->where('media_id', $sent->id)->update(['expires_at' => now()->subHour()]);
        $heldOwner->forceFill(['legal_hold_at' => null])->save();
        $this->artisan('chat:purge-unattached --apply')->expectsOutput('Purged 1 unattached chat uploads.')->assertSuccessful();
        $this->assertDatabaseMissing('media', ['id' => $held->id]);
        $this->assertDatabaseCount('media', 4);
    }

    public function test_private_reservation_retry_is_bound_to_one_owner_and_payload_and_only_while_pending(): void
    {
        $owner = $this->account();
        $body = ['upload_request_id' => (string) Str::uuid(), 'upload_batch' => (string) Str::uuid(), 'destination' => null];
        $first = $this->reserve($owner, $body)->assertCreated()->json('data.id');
        $this->reserve($owner, $body)->assertCreated()->assertJsonPath('data.id', $first);
        $this->reserve($owner, $body + ['size' => 9])->assertConflict();
        $this->assertSame(1, Media::where('user_id', $owner->id)->count());
        $this->assertNotSame($first, $this->reserve($this->account(), $body)->assertCreated()->json('data.id'));
        $media = Media::findOrFail($first);
        $this->assertArrayNotHasKey('upload_request_id', $media->toArray());
        $media->update(['upload_status' => 'ready']);
        $this->reserve($owner, $body)->assertConflict();
    }

    public function test_files_can_land_before_a_destination_and_resume_stays_private_until_submit(): void
    {
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false]);
        $owner = $this->account();
        $other = $this->account();
        $event = $this->event($owner, $other);
        $batch = (string) Str::uuid();
        $choice = ['kind' => 'event', 'ulid' => $event->ulid];
        $request = ['upload_batch' => $batch, 'destination' => null];
        $response = $this->reserve($owner, $request)->assertCreated()->assertJsonPath('destination', null);
        $media = Media::query()->where('ulid', $response->json('data.ulid'))->sole();
        $media->forceFill(['upload_status' => 'ready'])->save();
        $this->assertNull($media->submitted_at);
        $this->assertFalse($media->discoverable);
        $this->getJson('/api/uploads/batches')->assertOk()->assertJsonPath('data.0.destination.kind', 'unassigned');
        $this->actingAs($other)->getJson('/api/media/by-ulid/'.$media->ulid)->assertNotFound();
        $path = "/api/uploads/batches/$batch/destination";
        $this->patchJson($path, ['destination' => $choice])->assertNotFound();
        $this->actingAs($owner)->patchJson($path, ['destination' => ['kind' => 'event', 'ulid' => $this->event($other)->ulid]])->assertNotFound();
        $this->patchJson($path, ['destination' => $choice])->assertOk();
        $this->reserve($owner, $request)->assertCreated();
        $this->getJson('/api/uploads/batches')->assertOk()->assertJsonPath('data.0.destination.ulid', $event->ulid);
        $this->assertNull($media->refresh()->event_id);
        $this->assertNull($media->submitted_at);
        $commit = ['upload_batch' => $batch, 'request_id' => (string) Str::uuid(), 'media_ulids' => [$media->ulid]];
        $this->postJson('/api/uploads/commit', $commit + ['destination' => null])->assertUnprocessable();
        $this->postJson('/api/uploads/commit', $commit + ['destination' => $choice])->assertOk();
        $this->assertSame($event->id, $media->refresh()->event_id);
        $this->assertNotNull($media->submitted_at);
    }

    public function test_unassigned_checks_only_block_own_drafts_and_submit_rechecks_final_scope(): void
    {
        $owner = $this->account();
        $this->ready($owner);
        $this->ready($this->account(), ['submitted_at' => null]);
        $check = ['hashes' => [self::HASH], 'destination' => null];
        $this->actingAs($owner)->postJson('/api/uploads/duplicates', $check)->assertOk()->assertJsonPath('duplicates', []);
        $batch = (string) Str::uuid();
        $payload = ['upload_batch' => $batch, 'destination' => null, 'file_hash' => self::HASH];
        $ulid = $this->reserve($owner, $payload)->assertCreated()->json('data.ulid');
        $media = Media::where('ulid', $ulid)->sole();
        $media->forceFill(['upload_status' => 'ready'])->save();
        $this->postJson('/api/uploads/duplicates', $check)->assertOk()->assertJsonPath('duplicates', [self::HASH]);
        $this->reserve($owner, $payload)->assertConflict();
        $this->postJson('/api/uploads/commit', ['upload_batch' => $batch, 'request_id' => (string) Str::uuid(),
            'media_ulids' => [$ulid], 'destination' => ['kind' => 'profile'], 'audience' => 'followers',
        ])->assertUnprocessable()->assertJsonValidationErrors('media_ulids.0');
        $this->assertNull($media->refresh()->submitted_at);
    }

    public function test_a_private_upload_is_only_me_unsubmitted_and_announces_nothing(): void
    {
        $owner = $this->account();
        $interest = Interest::query()->create(['name' => 'Travel']);
        $owner->forceFill(['last_media_interest_ids' => [$interest->id]])->save();
        $batch = (string) Str::uuid();

        $response = $this->reserve($owner, [
            'title' => 'Beach', 'upload_batch' => strtoupper($batch), 'audience' => 'everyone', 'discoverable' => true,
            'captured_at' => '2026-06-01T14:30:00',
            'photo_metadata' => ['width' => 4000, 'height' => 3000, 'has_capture_time' => true],
        ])->assertCreated()
            ->assertJsonPath('upload_batch', $batch)
            ->assertJsonPath('destination', ['kind' => 'profile', 'ulid' => null])
            ->assertJsonPath('data.submitted', false)
            ->assertJsonPath('data.submitted_at', null)
            ->assertJsonPath('upload_url', 'https://storage.example.test/upload');

        $media = Media::query()->where('ulid', $response->json('data.ulid'))->sole();
        $this->assertSame(MediaPurpose::Gallery, $media->purpose);
        $this->assertSame(Audience::SpecificPeople, $media->audience);
        $this->assertSame(0, $media->audienceMembers()->count());
        $this->assertFalse((bool) $media->discoverable);
        $this->assertFalse((bool) $media->announce_on_approval);
        $this->assertNull($media->character_id);
        $this->assertNull($media->submitted_at);
        $this->assertSame($batch, $media->upload_batch);
        // Kept as sent until a destination's time zone can interpret it.
        $this->assertSame('2026-06-01T14:30:00', $media->reported_captured_at);
        $this->assertNull($media->captured_at);
        $this->assertSame(4000, $media->photo_width);
        $this->assertSame([$interest->id], $owner->fresh()->last_media_interest_ids);
        $this->assertTrue(PrivacyAuditLog::query()->where('privacyable_id', $media->id)->where('action', PrivacyAuditLog::ACTION_CREATED)->exists());
        $this->assertDatabaseHas('upload_batches', ['user_id' => $owner->id, 'batch' => $batch, 'destination_kind' => 'profile']);

        $media->forceFill(['upload_status' => 'ready'])->save();
        $media->approve(User::factory()->admin()->create());
        $this->assertSame(0, Post::query()->count());
        Queue::assertNotPushed(NotifyFollowersOfPost::class);

        // "Only me" is an empty Specific-people list: the owner alone, everywhere.
        $this->actingAs($owner)->getJson('/api/media/by-ulid/'.$media->ulid)->assertOk();
        $this->getJson("/api/users/{$owner->id}/media")->assertOk()->assertJsonPath('data.0.ulid', $media->ulid);
        $viewer = $this->account();
        $this->actingAs($viewer)->getJson('/api/media/by-ulid/'.$media->ulid)->assertNotFound();
        $this->getJson("/api/users/{$owner->id}/media")->assertOk()->assertJsonCount(0, 'data');
        $this->assertStringNotContainsString($media->ulid, $this->getJson('/api/explore')->assertOk()->getContent());
        $this->assertFalse($media->fresh()->isViewableBy($viewer));
    }

    public function test_reserve_refuses_what_would_publish_and_bounds_its_input(): void
    {
        $owner = $this->account();
        $interest = Interest::query()->create(['name' => 'Travel']);
        foreach ([
            ['character_id' => 1], ['interest_ids' => [$interest->id]], ['announce' => true], ['purpose' => 'event'],
            ['upload_batch' => 'not-a-uuid'], ['upload_batch' => null], ['destination' => ['kind' => 'elsewhere']],
            ['destination' => ['kind' => 'event']], ['destination' => ['kind' => 'profile', 'ulid' => (string) Str::ulid()]],
            ['destination' => ['kind' => 'profile', 'extra' => 1]], ['captured_at' => str_repeat('1', 41)],
        ] as $invalid) {
            $this->reserve($owner, $invalid)->assertUnprocessable();
        }
        $this->assertDatabaseCount('media', 0);
    }

    public function test_reserve_refuses_destinations_the_owner_cannot_use(): void
    {
        $owner = $this->account();
        $stranger = $this->account();
        $hidden = $this->event($stranger);
        $collection = $stranger->libraryCollections()->create(['name' => 'Theirs']);

        $this->reserve($owner, ['destination' => ['kind' => 'event', 'ulid' => $hidden->ulid]])->assertNotFound();
        $this->reserve($owner, ['destination' => ['kind' => 'collection', 'ulid' => $collection->ulid]])->assertNotFound();
        $this->reserve($this->account(['library_enabled' => false]), ['destination' => ['kind' => 'collection']])->assertNotFound();
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false]);
        // A turned-off feature is refused distinctly from a hidden destination.
        $this->reserve($owner, ['destination' => ['kind' => 'profile']])->assertForbidden()
            ->assertJsonPath('code', 'destination_unavailable')->assertJsonPath('feature', 'galleries');
        $this->assertDatabaseCount('media', 0);
    }

    public function test_the_duplicate_check_follows_the_intended_destination(): void
    {
        $owner = $this->account();
        $event = $this->event($owner);
        $onProfile = $this->ready($owner, ['title' => 'On my profile']);
        $eventHash = str_repeat('b', 64);
        $inEvent = $this->ready($owner, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'file_hash' => $eventHash]);
        $draftHash = str_repeat('c', 64);
        $draft = Media::factory()->for($owner)->approved()->unsubmitted()->create(['file_hash' => $draftHash]);
        $this->ready($this->account(), ['file_hash' => str_repeat('d', 64)]);

        // Bytes on the profile can still be sent to an event.
        $this->reserve($owner, ['file_hash' => self::HASH, 'destination' => ['kind' => 'event', 'ulid' => $event->ulid]])->assertCreated();

        $this->reserve($owner, ['file_hash' => self::HASH])
            ->assertStatus(409)
            ->assertJsonPath('duplicate', ['ulid' => $onProfile->ulid, 'title' => 'On my profile', 'where' => 'profile', 'reusable' => true])
            ->assertJsonMissingPath('duplicate.id')
            ->assertJsonMissingPath('upload_url');
        $this->reserve($owner, ['file_hash' => $eventHash, 'destination' => ['kind' => 'event', 'ulid' => $event->ulid]])
            ->assertStatus(409)->assertJsonPath('duplicate.ulid', $inEvent->ulid)->assertJsonPath('duplicate.where', 'event');
        // An unsubmitted upload is a duplicate wherever the next one is meant to go.
        $this->reserve($owner, ['file_hash' => $draftHash, 'destination' => ['kind' => 'event', 'ulid' => $event->ulid]])
            ->assertStatus(409)->assertJsonPath('duplicate.ulid', $draft->ulid)->assertJsonPath('duplicate.where', 'not_submitted');
        // Another account's bytes are never a duplicate.
        $this->reserve($owner, ['file_hash' => str_repeat('d', 64)])->assertCreated();
    }

    public function test_library_duplicate_links_use_the_owners_library_item(): void
    {
        $owner = $this->account();
        $media = $this->ready($owner, ['purpose' => MediaPurpose::Library]);
        $this->account()->libraryItems()->create(['media_id' => $media->id, 'source' => 'saved']);
        $item = $owner->libraryItems()->create(['media_id' => $media->id, 'source' => 'upload']);
        $this->actingAs($owner)->postJson('/api/uploads/duplicates', [
            'hashes' => [self::HASH],
            'destination' => ['kind' => 'profile'],
        ])->assertOk()->assertJsonPath('matches.'.self::HASH.'.0.library_item_ulid', $item->ulid);
        $this->reserve($owner, ['file_hash' => self::HASH])->assertStatus(409)->assertJsonPath('duplicate.library_item_ulid', $item->ulid);
    }

    public function test_the_selection_check_names_only_the_callers_own_uploads_without_ids(): void
    {
        $owner = $this->account();
        $event = $this->event($owner);
        $onProfile = $this->ready($owner);
        $eventHash = str_repeat('b', 64);
        $inEvent = $this->ready($owner, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'file_hash' => $eventHash]);
        $trashedHash = str_repeat('c', 64);
        $this->ready($owner, ['file_hash' => $trashedHash])->delete();
        $foreignHash = str_repeat('d', 64);
        $this->ready($this->account(), ['file_hash' => $foreignHash]);

        $response = $this->actingAs($owner)->postJson('/api/uploads/duplicates', [
            'hashes' => [self::HASH, $eventHash, $trashedHash, $foreignHash],
            'destination' => ['kind' => 'event', 'ulid' => $event->ulid],
        ])->assertOk();

        $response->assertExactJson([
            'duplicates' => [$eventHash],
            'matches' => [
                self::HASH => [['ulid' => $onProfile->ulid, 'where' => 'profile', 'reusable' => false]],
                $eventHash => [['ulid' => $inEvent->ulid, 'where' => 'event', 'reusable' => true]],
            ],
        ]);
        $this->actingAs($owner)->postJson('/api/uploads/duplicates', ['hashes' => array_fill(0, 101, self::HASH), 'destination' => ['kind' => 'profile']])
            ->assertUnprocessable();
        $this->actingAs($owner)->postJson('/api/uploads/duplicates', ['hashes' => [self::HASH], 'destination' => ['kind' => 'event', 'ulid' => $this->event()->ulid]])
            ->assertNotFound();
    }

    public function test_changing_events_updates_resume_without_moving_or_reuploading_drafts(): void
    {
        $owner = $this->account();
        $batch = (string) Str::uuid();
        $first = ['kind' => 'event', 'ulid' => $this->event($owner)->ulid];
        $event = $this->event($owner);
        $second = ['kind' => 'event', 'ulid' => $event->ulid];
        $path = "/api/uploads/batches/$batch/destination";
        $reserve = ['upload_batch' => $batch, 'destination' => $first];
        $id = $this->reserve($owner, $reserve)->assertCreated()->json('data.id');
        $draft = Media::findOrFail($id);
        $draft->forceFill(['upload_status' => 'ready'])->save();
        $this->patchJson($path, ['destination' => ['kind' => 'profile']])->assertUnprocessable();
        $this->patchJson($path, ['destination' => $second])->assertOk();
        $this->reserve($owner, $reserve)->assertCreated(); // A stale reservation arrives late.
        $this->getJson('/api/uploads/batches')->assertOk()->assertJsonPath('data.0.destination.ulid', $event->ulid);
        $this->assertNull($draft->refresh()->submitted_at);
        $this->assertNull($draft->event_id);
        $this->postJson('/api/uploads/commit', [
            'upload_batch' => $batch, 'request_id' => (string) Str::uuid(),
            'media_ulids' => [$draft->ulid], 'destination' => $second,
        ])->assertOk();
        $this->patchJson($path, ['destination' => $first])->assertConflict();
        $this->assertSame($event->id, $draft->refresh()->event_id);
    }

    public function test_event_duplicate_preview_rechecks_only_own_drafts_and_own_event_media(): void
    {
        $owner = $this->account();
        $other = $this->account();
        $event = $this->event($owner, $other);
        $otherHash = str_repeat('b', 64);
        $draft = $this->ready($owner, ['submitted_at' => null]);
        $new = $this->ready($owner, ['submitted_at' => null, 'file_hash' => $otherHash]);
        $foreign = $this->ready($other, ['submitted_at' => null]);
        $inEvent = ['purpose' => MediaPurpose::Event, 'event_id' => $event->id];
        $this->ready($owner, $inEvent);
        $this->ready($other, $inEvent + ['file_hash' => $otherHash]);
        $body = ['destination' => ['kind' => 'event', 'ulid' => $event->ulid],
            'draft_ulids' => [$draft->ulid, $new->ulid, $foreign->ulid]];
        $path = '/api/uploads/duplicates';
        $this->actingAs($owner)->postJson($path, $body)->assertOk()->assertExactJson(['already_in_event' => [$draft->ulid], 'outside_window' => []]);
        $this->postJson($path, $body + ['hashes' => [self::HASH]])->assertUnprocessable();
        $this->postJson($path, ['draft_ulids' => array_fill(0, 101, $draft->ulid)] + $body)->assertUnprocessable();
        $this->postJson($path, ['destination' => ['kind' => 'profile']] + $body)->assertUnprocessable();
        $this->postJson($path, ['destination' => ['kind' => 'event', 'ulid' => $this->event($other)->ulid]] + $body)->assertNotFound();
        $this->assertNull($draft->refresh()->submitted_at);
    }

    public function test_an_upload_session_keeps_one_destination(): void
    {
        $owner = $this->account();
        $event = $this->event($owner);
        $batch = (string) Str::uuid();

        $this->reserve($owner, ['upload_batch' => $batch, 'destination' => ['kind' => 'event', 'ulid' => $event->ulid]])->assertCreated();
        $this->reserve($owner, ['upload_batch' => $batch, 'destination' => ['kind' => 'profile']])
            ->assertUnprocessable()->assertJsonValidationErrors('destination');
        $this->reserve($owner, ['upload_batch' => $batch, 'destination' => ['kind' => 'event', 'ulid' => $event->ulid]])->assertCreated();
        // A batch id belongs to its account: another account's session is its own.
        $this->reserve($this->account(), ['upload_batch' => $batch])->assertCreated();
        $this->assertDatabaseCount('upload_batches', 2);
    }

    public function test_resume_lists_sessions_with_unsubmitted_uploads_and_where_they_were_going(): void
    {
        $owner = $this->account();
        $event = $this->event($owner);
        $toEvent = (string) Str::uuid();
        $toProfile = (string) Str::uuid();
        $this->reserve($owner, ['upload_batch' => $toEvent, 'destination' => ['kind' => 'event', 'ulid' => $event->ulid]])->assertCreated();
        $this->reserve($owner, ['upload_batch' => $toEvent, 'destination' => ['kind' => 'event', 'ulid' => $event->ulid]])->assertCreated();
        $done = $this->reserve($owner, ['upload_batch' => $toProfile])->assertCreated()->json('data.ulid');
        Media::query()->where('ulid', $done)->update(['submitted_at' => now()]);

        $this->actingAs($owner)->getJson('/api/uploads/batches')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.upload_batch', $toEvent)
            ->assertJsonPath('data.0.destination', ['kind' => 'event', 'ulid' => $event->ulid, 'name' => 'Reception'])
            ->assertJsonPath('data.0.not_submitted_count', 2)
            ->assertJsonPath('data.0.pending_count', 2)
            ->assertJsonPath('data.0.submitted_count', 0);
        $this->getJson('/api/uploads/batches/'.$toEvent)->assertOk()
            ->assertJsonPath('batch.upload_batch', $toEvent)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.submitted', false);
        $this->getJson('/api/uploads/batches/'.$toProfile)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/uploads/batches/not-a-uuid')->assertNotFound();
        $this->actingAs($this->account())->getJson('/api/uploads/batches/'.$toEvent)->assertNotFound();

        // A chunk committed before the tab closed. Another owner's batch
        // with the same identifier and a deleted draft count toward neither.
        Media::factory()->for($owner)->create(['upload_batch' => $toEvent]);
        Media::factory()->for($this->account())->create(['upload_batch' => $toEvent]);
        Media::factory()->for($owner)->unsubmitted()->create(['upload_batch' => $toEvent, 'deleted_at' => now()]);
        Media::factory()->for($owner)->unsubmitted()->create(['upload_batch' => $toEvent]);
        $this->actingAs($owner)->getJson('/api/uploads/batches')->assertOk()
            ->assertJsonPath('data.0.not_submitted_count', 3)
            ->assertJsonPath('data.0.pending_count', 2)
            ->assertJsonPath('data.0.submitted_count', 1);
        $this->getJson('/api/uploads/batches/'.$toProfile)->assertOk()
            ->assertJsonPath('batch.not_submitted_count', 0)
            ->assertJsonPath('batch.submitted_count', 1);

        // An event the owner can no longer see is not named.
        $event->members()->detach($owner->id);
        $this->actingAs($owner)->getJson('/api/uploads/batches')->assertOk()
            ->assertJsonPath('data.0.destination', ['kind' => 'event', 'ulid' => null, 'name' => null]);
    }

    public function test_batch_distinguishes_a_removed_tile_from_an_explicit_discard(): void
    {
        $owner = $this->account();
        $other = $this->account();
        $batch = (string) Str::uuid();
        $url = '/api/uploads/batches/'.$batch;
        $this->reserve($other, ['upload_batch' => $batch])->assertCreated();
        $this->reserve($owner, ['upload_batch' => $batch])->assertCreated();
        $id = Media::where('user_id', $owner->id)->sole()->id;
        $this->deleteJson('/api/uploads/unsubmitted', ['upload_batch' => $batch, 'media_ids' => [$id]])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('batch.not_submitted_count', 0)->assertJsonPath('batch.discarded', false);
        $this->deleteJson('/api/uploads/unsubmitted', ['upload_batch' => $batch])->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('batch.discarded', true);
        $this->reserve($owner, ['upload_batch' => $batch])->assertConflict();
        $this->actingAs($other)->getJson($url)->assertOk()->assertJsonPath('batch.discarded', false);
        $this->deleteJson('/api/uploads/unsubmitted')->assertOk();
        $this->getJson($url)->assertOk()->assertJsonPath('batch.discarded', true);
    }

    public function test_a_discard_arriving_before_the_first_reservation_stops_that_batch_only(): void
    {
        $owner = $this->account();
        $payload = ['upload_batch' => (string) Str::uuid()];
        $this->actingAs($owner)->deleteJson('/api/uploads/unsubmitted', $payload)->assertOk()->assertJsonPath('deleted_count', 0);
        $this->reserve($owner, $payload)->assertConflict();
        $this->assertDatabaseCount('media', 0);
        $this->reserve($owner)->assertCreated();
        $this->reserve($this->account(), $payload)->assertCreated();
    }

    public function test_discard_removes_only_unsubmitted_uploads_of_the_chosen_batch(): void
    {
        $owner = $this->account();
        $first = (string) Str::uuid();
        $second = (string) Str::uuid();
        $draft = fn (string $batch, ?User $user = null): Media => Media::factory()->for($user ?? $owner)->unsubmitted()->create(['upload_batch' => $batch]);
        $a1 = $draft($first);
        $a2 = $draft($first);
        $b1 = $draft($second);
        $submittedInBatch = Media::factory()->for($owner)->create(['upload_batch' => $first]);
        $legacy = Media::factory()->for($owner)->create();
        $foreign = $draft($first, $this->account());

        $this->actingAs($owner)->deleteJson('/api/uploads/unsubmitted', ['upload_batch' => strtoupper($first)])->assertOk()
            ->assertJsonPath('deleted_count', 2)->assertJsonPath('remaining', 0);
        $this->assertSoftDeleted($a1);
        $this->assertSoftDeleted($a2);
        $this->assertNotSoftDeleted($b1);

        $this->deleteJson('/api/uploads/unsubmitted')->assertOk()->assertJsonPath('deleted_count', 1)->assertJsonPath('remaining', 0);
        $this->assertSoftDeleted($b1);
        $this->assertNotSoftDeleted($submittedInBatch);
        $this->assertNotSoftDeleted($legacy);
        $this->assertNotSoftDeleted($foreign);
        $this->deleteJson('/api/uploads/unsubmitted', ['upload_batch' => 'nope'])->assertUnprocessable();
    }

    public function test_tile_discard_requires_its_batch_and_ignores_a_submit_from_another_tab(): void
    {
        $owner = $this->account();
        $batch = (string) Str::uuid();
        $make = fn () => Media::factory()->for($owner)->unsubmitted()->create(['upload_batch' => $batch]);
        $item = $make();
        $other = $make();
        $this->actingAs($owner)->deleteJson('/api/uploads/unsubmitted', ['media_id' => $item->id])->assertUnprocessable();
        $this->deleteJson('/api/uploads/unsubmitted', ['upload_batch' => null])->assertUnprocessable();
        $this->deleteJson('/api/uploads/unsubmitted', ['upload_batch' => (string) Str::uuid(), 'media_id' => $item->id])->assertJsonPath('deleted_count', 0);
        $this->patchJson('/api/media/'.$item->id, ['audience' => 'followers'])->assertOk();
        $this->deleteJson('/api/uploads/unsubmitted', ['upload_batch' => $batch, 'media_id' => $item->id])->assertJsonPath('deleted_count', 0);
        $this->assertNotSoftDeleted($item);
        $this->assertNotSoftDeleted($other);
        $this->deleteJson('/api/uploads/unsubmitted', ['upload_batch' => $batch, 'media_id' => $other->id])->assertJsonPath('deleted_count', 1);
        $this->assertSoftDeleted($other);
    }

    public function test_selected_tiles_are_bounded_and_scoped_to_unsubmitted_media_in_one_batch(): void
    {
        $owner = $this->account();
        $batch = (string) Str::uuid();
        [$first, $second, $keep] = Media::factory()->count(3)->for($owner)->unsubmitted()->create(['upload_batch' => $batch]);
        $other = Media::factory()->for($owner)->unsubmitted()->create(['upload_batch' => (string) Str::uuid()]);
        $submitted = Media::factory()->for($owner)->create(['upload_batch' => $batch]);
        $url = '/api/uploads/unsubmitted';
        $this->actingAs($owner)->deleteJson($url, ['media_ids' => [$first->id]])->assertUnprocessable();
        foreach ([[], range(1, 101), [$first->id, $first->id]] as $invalid) {
            $this->deleteJson($url, ['upload_batch' => $batch, 'media_ids' => $invalid])->assertUnprocessable();
        }
        $this->deleteJson($url, [
            'upload_batch' => $batch,
            'media_ids' => [$first->id, $second->id, $other->id, $submitted->id],
        ])->assertOk()->assertJsonPath('deleted_count', 2);
        $this->assertSoftDeleted($first);
        $this->assertSoftDeleted($second);
        $this->assertNotSoftDeleted($keep);
        $this->assertNotSoftDeleted($other);
        $this->assertNotSoftDeleted($submitted);
    }

    public function test_discard_count_includes_filtered_out_uploads_and_is_separate_from_review(): void
    {
        $owner = $this->account();
        Media::factory()->for($owner)->unsubmitted()->create(['title' => 'Visible']);
        Media::factory()->for($owner)->unsubmitted()->create(['title' => 'Other']);
        Media::factory()->for($this->account())->unsubmitted()->create();
        $this->actingAs($owner)->getJson('/api/media?sharing_counts=1&q=Visible')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.sharing_counts.not_submitted', 2)
            ->assertJsonPath('meta.sharing_counts.in_review', 0);
        $this->getJson('/api/media?review=in_review')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_existing_media_counts_as_submitted_and_direct_uploads_are_submitted_when_created(): void
    {
        $owner = $this->account();
        $migration = require database_path('migrations/2026_12_17_010000_add_submitted_at_to_media.php');
        $migration->down();
        $created = now()->subYear()->startOfSecond();
        $legacyId = DB::table('media')->insertGetId([
            ...collect(Media::factory()->for($owner)->raw())->except(['user_id'])->map(fn ($value) => $value instanceof \BackedEnum ? $value->value : $value)->all(),
            'user_id' => $owner->id, 'created_at' => $created, 'updated_at' => $created,
        ]);
        $migration->up();
        $this->assertEquals($created, Media::query()->findOrFail($legacyId)->submitted_at);

        $this->assertNotNull(Media::factory()->for($owner)->create()->submitted_at);
        $direct = $this->actingAs($owner)->postJson('/api/media', [
            'type' => 'photo', 'filename' => 'direct.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'audience' => 'everyone', 'file_hash' => str_repeat('e', 64),
        ])->assertCreated()->assertJsonPath('data.submitted', true);
        $this->assertNotNull(Media::query()->where('ulid', $direct->json('data.ulid'))->value('submitted_at'));
        $event = $this->event($owner);
        $this->postJson('/api/events/'.$event->ulid.'/uploads', [
            'type' => 'photo', 'filename' => 'event.jpg', 'content_type' => 'image/jpeg', 'size' => 8, 'file_hash' => str_repeat('f', 64),
        ])->assertCreated();
        $this->assertSame(0, Media::query()->whereNull('submitted_at')->count());
    }

    public function test_the_owner_keeps_their_uploads_on_an_event_only_instance(): void
    {
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false]);
        $owner = $this->account();
        $event = $this->event($owner);
        $ulid = $this->reserve($owner, ['destination' => ['kind' => 'event', 'ulid' => $event->ulid]])->assertCreated()->json('data.ulid');
        $media = Media::query()->where('ulid', $ulid)->sole();
        $media->forceFill(['upload_status' => 'ready'])->save();
        $legacy = Media::factory()->for($owner)->approved()->create();

        $this->actingAs($owner)->getJson('/api/media')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/media?submitted=not_submitted')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $ulid);
        $this->getJson('/api/media/by-ulid/'.$ulid)->assertOk();
        $this->getJson('/api/media/by-ulid/'.$legacy->ulid)->assertOk();
        $this->actingAs($this->account())->getJson('/api/media/by-ulid/'.$legacy->ulid)->assertNotFound();
        $this->actingAs($owner)->deleteJson('/api/media/'.$legacy->id)->assertOk();
        $this->deleteJson('/api/uploads/unsubmitted')->assertOk()->assertJsonPath('deleted_count', 1);
        $this->assertSoftDeleted($media);
    }

    public function test_widening_privacy_by_an_edit_submits_without_announcing(): void
    {
        $owner = $this->account();
        $item = Media::factory()->for($owner)->unsubmitted()->create();
        $item->approve(User::query()->findOrFail(100));
        $this->assertSame(0, Post::query()->count());

        $this->actingAs($owner)->patchJson('/api/media/'.$item->id, ['title' => 'Renamed'])->assertOk()->assertJsonPath('data.submitted', false);
        $this->patchJson('/api/media/'.$item->id, ['audience' => 'specific', 'audience_user_ids' => []])->assertOk();
        $this->assertNull($item->fresh()->submitted_at);

        $this->patchJson('/api/media/'.$item->id, ['audience' => 'followers'])->assertOk()->assertJsonPath('data.submitted', true);
        $this->assertNotNull($item->fresh()->submitted_at);
        $this->assertTrue(PrivacyAuditLog::query()->where('privacyable_id', $item->id)->where('action', PrivacyAuditLog::ACTION_UPDATED)->where('new_audience', 'followers')->exists());

        $first = Media::factory()->for($owner)->approved()->unsubmitted()->create();
        $second = Media::factory()->for($owner)->approved()->unsubmitted()->create();
        $this->patchJson('/api/media/bulk', ['media_ids' => [$first->id, $second->id], 'action' => 'set_privacy', 'audience' => 'everyone', 'discoverable' => true])->assertOk();
        $this->assertNotNull($first->fresh()->submitted_at);
        $this->assertNotNull($second->fresh()->submitted_at);
        $this->assertSame(2, PrivacyAuditLog::query()->whereIn('privacyable_id', [$first->id, $second->id])->where('new_audience', 'everyone')->count());

        // Edits never announce.
        $this->assertSame(0, Post::query()->count());
        Queue::assertNotPushed(NotifyFollowersOfPost::class);
    }

    public function test_a_public_share_link_submits_an_unsubmitted_upload(): void
    {
        $owner = $this->account(['share_links_enabled' => true]);
        $item = Media::factory()->for($owner)->approved()->unsubmitted()->create();

        $this->actingAs($owner)->postJson("/api/media/by-ulid/{$item->ulid}/share-links", ['expires_in_days' => 7])->assertCreated();

        $item->refresh();
        $this->assertNotNull($item->submitted_at);
        $this->assertDatabaseHas('privacy_audit_logs', ['privacyable_id' => $item->id, 'user_id' => $owner->id, 'action' => PrivacyAuditLog::ACTION_SHARE_LINK]);
        $this->assertSame(Audience::SpecificPeople, $item->audience);
        $this->assertSame(0, Post::query()->count());
    }
}
