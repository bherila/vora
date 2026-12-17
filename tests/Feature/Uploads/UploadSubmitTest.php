<?php

namespace Tests\Feature\Uploads;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Jobs\NotifyFollowersOfPost;
use App\Models\Character;
use App\Models\Event;
use App\Models\Interest;
use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\Post;
use App\Models\PrivacyAuditLog;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Submit (POST /api/uploads/commit): all or nothing, idempotent per call,
 * one feed update per upload batch, and the destination rules of
 * docs/media/upload-draft-review.md.
 */
class UploadSubmitTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    private string $batch;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['id' => 100]);
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Queue::fake();
        Storage::fake('photos');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/upload', 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
        $this->owner = User::factory()->approved()->create(['library_enabled' => true]);
        $this->batch = (string) Str::uuid();
    }

    /** @param  array<string, mixed>  $attributes */
    private function draft(array $attributes = [], ?User $owner = null): Media
    {
        return Media::factory()->for($owner ?? $this->owner)->approved()->unsubmitted()->create([
            'upload_batch' => $this->batch, 'file_hash' => bin2hex(random_bytes(32)), ...$attributes,
        ]);
    }

    private function event(): Event
    {
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'America/Los_Angeles']);
        $event->members()->attach($this->owner->id);

        return $event;
    }

    /**
     * @param  iterable<Media>  $media
     * @param  array<string, mixed>  $overrides
     */
    private function submit(iterable $media, array $overrides = [], ?string $requestId = null): TestResponse
    {
        return $this->actingAs($this->owner)->postJson('/api/uploads/commit', [
            'request_id' => $requestId ?? (string) Str::uuid(),
            'upload_batch' => $this->batch,
            'destination' => ['kind' => 'profile'],
            'audience' => 'followers',
            'discoverable' => true,
            'media_ulids' => collect($media)->pluck('ulid')->values()->all(),
            ...$overrides,
        ]);
    }

    public function test_submit_to_the_profile_applies_its_privacy_and_announces_the_batch_once(): void
    {
        $interest = Interest::query()->create(['name' => 'Travel']);
        $items = collect(range(1, 3))->map(fn () => $this->draft());

        $this->submit($items, ['interest_ids' => [$interest->id]])->assertOk()
            ->assertJsonPath('data.upload_batch', $this->batch)
            ->assertJsonPath('data.destination', ['kind' => 'profile', 'ulid' => null])
            ->assertJsonPath('data.results', $items->map(fn (Media $item) => ['ulid' => $item->ulid, 'status' => 'submitted'])->all());

        foreach ($items as $item) {
            $item->refresh();
            $this->assertSame(Audience::Followers, $item->audience);
            $this->assertTrue((bool) $item->discoverable);
            $this->assertTrue((bool) $item->announce_on_approval);
            $this->assertNotNull($item->submitted_at);
            $this->assertSame([$interest->id], $item->interests()->pluck('interests.id')->all());
            $this->assertTrue(PrivacyAuditLog::query()->where('privacyable_id', $item->id)->where('new_audience', 'followers')->exists());
        }
        $post = Post::query()->withCount('attachments')->sole();
        $this->assertSame(3, $post->attachments_count);
        Queue::assertPushed(NotifyFollowersOfPost::class, 1);
        $this->assertSame([$interest->id], $this->owner->fresh()->last_media_interest_ids);
        $this->assertDatabaseHas('upload_batches', ['user_id' => $this->owner->id, 'batch' => $this->batch, 'destination_kind' => 'profile']);
    }

    public function test_a_batch_submitted_in_several_calls_is_announced_once(): void
    {
        $items = collect(range(1, 101))->map(fn () => $this->draft());

        $this->submit($items->take(100))->assertOk();
        $this->submit($items->slice(100))->assertOk();

        $post = Post::query()->withCount('attachments')->sole();
        $this->assertSame(101, $post->attachments_count);
        Queue::assertPushed(NotifyFollowersOfPost::class, 1);
        $this->submit($items->take(101))->assertUnprocessable()->assertJsonValidationErrors('media_ulids');
    }

    public function test_each_call_replays_its_own_result_and_never_applies_twice(): void
    {
        $chunks = collect(range(1, 3))->map(fn () => [$this->draft(), $this->draft()]);
        $ids = $chunks->map(fn () => (string) Str::uuid());
        $first = $this->submit($chunks[0], requestId: $ids[0])->assertOk()->json('data');
        $middle = $this->submit($chunks[1], requestId: $ids[1])->assertOk()->json('data');
        $this->submit($chunks[2], requestId: $ids[2])->assertOk();
        $audits = PrivacyAuditLog::query()->count();

        // Retrying the middle chunk replays that chunk's result.
        $this->assertSame($middle, $this->submit($chunks[1], requestId: $ids[1])->assertOk()->json('data'));
        $this->assertSame($first, $this->submit($chunks[0], requestId: strtoupper($ids[0]))->assertOk()->json('data'));
        $this->assertSame($audits, PrivacyAuditLog::query()->count());
        $this->assertSame(1, Post::query()->count());
        // A request id is for one Submit only.
        $this->submit($chunks[2], requestId: $ids[1])->assertUnprocessable()->assertJsonValidationErrors('request_id');
        // The same files again under a new request id are already there.
        $this->submit($chunks[1])->assertOk()->assertJsonPath('data.results.0.status', 'unchanged');
    }

    public function test_a_refused_call_changes_nothing_and_can_be_retried_as_sent(): void
    {
        $ready = $this->draft();
        $uploading = $this->draft(['upload_status' => 'pending']);
        $foreign = $this->draft([], User::factory()->approved()->create());
        $requestId = (string) Str::uuid();

        $this->submit([$ready, $foreign])->assertUnprocessable()->assertJsonValidationErrors('media_ulids.1');
        $this->submit([$ready, $uploading], requestId: $requestId)->assertUnprocessable()->assertJsonValidationErrors('media_ulids.1');
        $this->assertNull($ready->fresh()->submitted_at);
        $this->assertSame(Audience::SpecificPeople, $ready->fresh()->audience);
        $this->assertSame(0, Post::query()->count());

        $uploading->forceFill(['upload_status' => 'ready'])->save();
        $this->submit([$ready, $uploading], requestId: $requestId)->assertOk()
            ->assertJsonPath('data.results.0.status', 'submitted')->assertJsonPath('data.results.1.status', 'submitted');
    }

    public function test_mariadb_locks_the_owner_then_event_then_media_in_order(): void
    {
        if (DB::connection()->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('MariaDB CI checks the locking reads.');
        }
        $event = $this->event();
        $first = $this->draft();
        $second = $this->draft();
        $locks = [];
        DB::listen(function ($query) use (&$locks): void {
            if (preg_match('/from `(users|events|media)` .*for update/i', $query->sql, $match)) {
                $locks[$match[1]] ??= $query->sql;
            }
        });
        $this->actingAs($this->owner)->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $this->batch,
            'destination' => ['kind' => 'event', 'ulid' => $event->ulid],
            'media_ulids' => [$second->ulid, $first->ulid],
        ])->assertOk();
        $this->assertSame(['users', 'events', 'media'], array_keys($locks));
        $this->assertStringContainsString('order by `id` asc', $locks['media']);
    }

    public function test_a_private_persona_upload_cannot_be_adopted_under_another_identity(): void
    {
        $persona = Character::factory()->for($this->owner)->create(['is_linked' => false, 'audience' => Audience::SpecificPeople]);
        $draft = $this->draft(['character_id' => $persona->id]);
        $this->submit([$draft])->assertUnprocessable()->assertJsonValidationErrors('media_ulids.0');
        $this->assertNull($draft->fresh()->submitted_at);
    }

    public function test_submit_to_an_event_makes_event_media_read_in_the_event_time_zone(): void
    {
        $event = $this->event();
        $this->owner->forceFill(['uploads_auto_approved' => true, 'email_verified_at' => now()])->save();
        // Approved by the gallery exemption: Event review applies again.
        $exempted = $this->draft(['reported_captured_at' => '2026-06-01T14:30:00', 'moderated_by_user_id' => null]);
        // Approved by an administrator: it stays approved.
        $reviewed = $this->draft(['moderated_by_user_id' => $this->admin->id]);
        $interest = Interest::query()->create(['name' => 'Travel']);
        $exempted->interests()->attach($interest->id);

        $this->submit([$exempted, $reviewed], ['destination' => ['kind' => 'event', 'ulid' => $event->ulid], 'audience' => null, 'discoverable' => null])
            ->assertUnprocessable()->assertJsonValidationErrors(['audience', 'discoverable']);
        $this->actingAs($this->owner)->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $this->batch,
            'destination' => ['kind' => 'event', 'ulid' => $event->ulid],
            'media_ulids' => [$exempted->ulid, $reviewed->ulid],
        ])->assertOk()->assertJsonPath('data.destination', ['kind' => 'event', 'ulid' => $event->ulid]);

        $exempted->refresh();
        $this->assertSame(MediaPurpose::Event, $exempted->purpose);
        $this->assertSame($event->id, $exempted->event_id);
        $this->assertSame(Audience::Everyone, $exempted->audience);
        $this->assertFalse((bool) $exempted->discoverable);
        $this->assertFalse((bool) $exempted->announce_on_approval);
        $this->assertNotNull($exempted->submitted_at);
        $this->assertSame('2026-06-01 21:30:00', $exempted->captured_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(0, $exempted->interests()->count());
        $this->assertSame(ModerationStatus::Pending, $exempted->moderation_status);
        $this->assertSame(ModerationStatus::Approved, $reviewed->fresh()->moderation_status);
        $this->assertSame(0, Post::query()->count());
    }

    public function test_the_event_exemption_approves_after_submit_commits(): void
    {
        $event = $this->event();
        $this->owner->forceFill(['event_uploads_auto_approved' => true, 'email_verified_at' => now()])->save();
        $item = $this->draft(['moderation_status' => ModerationStatus::Pending]);
        Storage::disk($item->disk)->put($item->object_key, 'original bytes');

        $this->actingAs($this->owner)->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $this->batch,
            'destination' => ['kind' => 'event', 'ulid' => $event->ulid], 'media_ulids' => [$item->ulid],
        ])->assertOk();

        $this->assertSame(ModerationStatus::Approved, $item->fresh()->moderation_status);
        $this->assertSame('original bytes', Storage::disk('photos')->get($item->fresh()->reviewed_object_key));
    }

    public function test_an_event_refuses_what_it_cannot_take(): void
    {
        $event = $this->event();
        $toEvent = fn (array $media): TestResponse => $this->actingAs($this->owner)->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $this->batch,
            'destination' => ['kind' => 'event', 'ulid' => $event->ulid],
            'media_ulids' => array_map(fn (Media $item) => $item->ulid, $media),
        ]);
        $hash = str_repeat('a', 64);
        Media::factory()->for($this->owner)->approved()->create(['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'file_hash' => $hash]);
        $duplicate = $this->draft(['file_hash' => $hash]);
        $discussed = $this->draft();
        $discussed->forceFill(['canonical_post_id' => Post::factory()->for($this->owner)->create()->id])->saveQuietly();
        $saved = $this->draft();
        User::factory()->approved()->create()->libraryItems()->create(['media_id' => $saved->id, 'source' => 'saved']);
        $committed = Media::factory()->for($this->owner)->approved()->create();
        $fine = $this->draft();

        $toEvent([$fine, $duplicate, $discussed, $saved, $committed])->assertUnprocessable()
            ->assertJsonValidationErrors(['media_ulids.1', 'media_ulids.2', 'media_ulids.3', 'media_ulids.4'])
            ->assertJsonMissingValidationErrors('media_ulids.0');
        $this->assertSame(MediaPurpose::Gallery, $fine->fresh()->purpose);

        // The event's ACL is checked again at Submit.
        $event->members()->detach($this->owner->id);
        $toEvent([$fine])->assertNotFound();
        $this->assertSame(MediaPurpose::Gallery, $fine->fresh()->purpose);
    }

    public function test_submit_to_the_library_keeps_the_upload_only_me(): void
    {
        $mine = $this->draft();
        $collection = $this->owner->libraryCollections()->create(['name' => 'Trip']);
        $collection->members()->attach(User::factory()->approved()->create());
        $toLibrary = fn (array $media, array $destination): TestResponse => $this->actingAs($this->owner)->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $this->batch, 'destination' => $destination,
            'media_ulids' => array_map(fn (Media $item) => $item->ulid, $media),
        ]);

        $toLibrary([$mine], ['kind' => 'collection'])->assertOk()->assertJsonPath('data.results.0.status', 'submitted');
        $this->assertTrue(LibraryItem::query()->where('user_id', $this->owner->id)->where('media_id', $mine->id)->exists());
        $this->assertSame(Audience::SpecificPeople, $mine->fresh()->audience);
        $this->assertNotNull($mine->fresh()->submitted_at);
        $this->assertDatabaseHas('privacy_audit_logs', ['privacyable_id' => $mine->id, 'user_id' => $this->owner->id, 'action' => PrivacyAuditLog::ACTION_SUBMITTED]);

        $other = $this->draft();
        $toLibrary([$other], ['kind' => 'collection', 'ulid' => $collection->ulid])
            ->assertUnprocessable()->assertJsonValidationErrors('destination.confirm_shared');
        $toLibrary([$other], ['kind' => 'collection', 'ulid' => $collection->ulid, 'confirm_shared' => true])->assertOk();
        $this->assertTrue($collection->items()->where('media_id', $other->id)->exists());

        $persona = Character::factory()->for($this->owner)->create(['is_linked' => false]);
        $separate = Media::factory()->for($this->owner)->approved()->create(['character_id' => $persona->id]);
        $toLibrary([$separate], ['kind' => 'collection'])->assertUnprocessable()->assertJsonValidationErrors('media_ulids.0');
        $this->submit([$this->draft()], ['destination' => ['kind' => 'collection']])->assertUnprocessable()->assertJsonValidationErrors(['audience', 'discoverable']);
    }

    public function test_media_already_on_the_profile_changes_only_when_the_owner_opts_in(): void
    {
        $committed = Media::factory()->for($this->owner)->approved()->create(['audience' => Audience::Everyone, 'discoverable' => true]);
        $shown = ['audience' => 'everyone', 'discoverable' => true, 'member_ids' => []];
        $draft = $this->draft();

        $this->submit([$draft, $committed])->assertOk()->assertJsonPath('data.results.1.status', 'unchanged');
        $this->assertSame(Audience::Everyone, $committed->fresh()->audience);

        $this->submit([$committed], ['privacy_edits' => [['ulid' => $committed->ulid, 'expected' => ['audience' => 'mutuals', 'discoverable' => false, 'member_ids' => []]]]])
            ->assertStatus(409)->assertJsonPath('conflicts', [$committed->ulid]);
        $this->submit([$committed], ['privacy_edits' => [['ulid' => $committed->ulid, 'expected' => $shown]]])
            ->assertOk()->assertJsonPath('data.results.0.status', 'updated');
        $this->assertSame(Audience::Followers, $committed->fresh()->audience);
        $this->assertTrue(PrivacyAuditLog::query()->where('privacyable_id', $committed->id)->where('new_audience', 'followers')->exists());
        // An opted-in privacy edit is never a new feed update.
        $this->assertSame(1, Post::query()->count());

        $persona = Character::factory()->for($this->owner)->create(['is_linked' => true]);
        $asPersona = Media::factory()->for($this->owner)->approved()->create(['character_id' => $persona->id]);
        $this->submit([$asPersona])->assertUnprocessable()->assertJsonValidationErrors('media_ulids.0');
        $this->submit([$this->draft()], ['privacy_edits' => [['ulid' => (string) Str::ulid(), 'expected' => $shown]]])
            ->assertUnprocessable()->assertJsonValidationErrors('privacy_edits.0.ulid');
    }

    public function test_the_batch_records_where_it_was_submitted(): void
    {
        $event = $this->event();
        $this->actingAs($this->owner)->postJson('/api/uploads', [
            'type' => 'photo', 'filename' => 'photo.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'upload_batch' => $this->batch, 'destination' => ['kind' => 'event', 'ulid' => $event->ulid],
        ])->assertCreated();

        $this->submit([$this->draft()])->assertOk();

        $this->assertDatabaseHas('upload_batches', ['user_id' => $this->owner->id, 'batch' => $this->batch, 'destination_kind' => 'profile', 'event_id' => null]);
    }

    public function test_large_submit_batches_duplicate_and_privacy_queries_for_each_destination(): void
    {
        $collection = $this->owner->libraryCollections()->create(['name' => 'Trip']);
        $event = $this->event();
        foreach ([
            ['kind' => 'profile'],
            ['kind' => 'event', 'ulid' => $event->ulid],
            ['kind' => 'collection', 'ulid' => $collection->ulid],
        ] as $destination) {
            $items = collect(range(1, 40))->map(fn (int $minute) => $this->draft(['reported_captured_at' => sprintf('2025-08-01T12:%02d:00', $minute)]));
            $profile = $destination['kind'] === 'profile';
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $this->actingAs($this->owner)->postJson('/api/uploads/commit', [
                    'request_id' => (string) Str::uuid(),
                    'upload_batch' => $this->batch,
                    'destination' => $destination,
                    'media_ulids' => $items->pluck('ulid')->all(),
                    ...($profile ? ['audience' => 'everyone', 'discoverable' => true, 'announce' => true] : []),
                ])->assertOk()->assertJsonCount(40, 'data.results');
                $queries = DB::getQueryLog();
            } finally {
                DB::disableQueryLog();
            }
            // The limit includes HTTP middleware and the idempotency receipt.
            $this->assertLessThan(50, count($queries), $destination['kind']);
            if ($destination['kind'] === 'event') {
                $this->assertSame(40, Media::where('event_id', $event->id)->distinct()->count('captured_at'));
                $this->assertFalse(Media::where('event_id', $event->id)->whereColumn('captured_at', '!=', 'gallery_sort_at')->exists());
            }
            $this->assertSame(40, PrivacyAuditLog::query()->where('action', PrivacyAuditLog::ACTION_SUBMITTED)
                ->whereIn('privacyable_id', $items->pluck('id'))->count());
        }
        $this->assertSame(40, $collection->items()->count());
    }
}
