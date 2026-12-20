<?php

namespace Tests\Feature\Events;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EventReviewInPlaceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $guest;

    private User $uploader;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
            $mock->shouldReceive('getSignedDownloadUrl')->andReturn('https://storage.example.test/original');
        });
        $this->admin = User::factory()->admin()->approved()->create();
        $this->guest = User::factory()->approved()->create();
        $this->uploader = User::factory()->approved()->create();
        $this->event = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
    }

    private function media(array $attributes = []): Media
    {
        return Media::factory()->for($this->uploader)->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false,
            'upload_status' => 'ready', 'moderation_status' => ModerationStatus::Pending, 'size_bytes' => 8, ...$attributes,
        ]);
    }

    public function test_event_batch_requires_the_reviewed_version_and_never_reverses_another_decision(): void
    {
        $photo = $this->media();
        Storage::disk($photo->disk)->put($photo->object_key, 'photo bytes');
        $path = "/api/admin/media/{$photo->id}/moderate";
        $request = ['action' => 'approve', 'pending_event_photo' => true];
        $this->actingAs($this->uploader)->postJson($path, $request + ['review_version' => $photo->reviewVersion()])->assertForbidden();
        $this->actingAs($this->admin)->postJson($path, $request)->assertUnprocessable();
        $this->postJson($path, $request + ['review_version' => 'stale'])->assertConflict();
        $request['review_version'] = $photo->reviewVersion();
        $this->postJson($path, $request)->assertOk();
        $this->assertTrue($photo->refresh()->isApprovedContent());
        $this->assertSame($this->admin->id, $photo->moderated_by_user_id);
        $this->assertNotNull($photo->reviewed_object_key);
        $this->postJson($path, $request)->assertConflict();

        foreach ([
            ['moderation_status' => 'rejected'],
            ['purpose' => 'gallery'],
            ['submitted_at' => null],
            ['mime_type' => 'image/heic'],
            ['type' => 'video'],
            ['live_object_key' => 'motion.mov', 'live_disk' => 's3'],
            ['deleted_at' => now()],
        ] as $attributes) {
            $other = $this->media($attributes);
            $request['review_version'] = $other->reviewVersion();
            $this->postJson("/api/admin/media/{$other->id}/moderate", $request)->assertConflict();
            $this->assertFalse($other->refresh()->isApprovedContent());
        }
    }

    public function test_grid_decisions_require_the_selected_version_and_pending_event_state_even_for_rejection(): void
    {
        $photo = $this->media();
        $path = "/api/admin/media/{$photo->id}/moderate";
        $request = ['pending_event_review' => true, 'action' => 'reject', 'notes' => 'Wrong event'];
        $version = ['review_version' => $photo->reviewVersion()];
        $this->actingAs($this->uploader)->postJson($path, $request + $version)->assertForbidden();
        $this->actingAs($this->admin)->postJson($path, $request)->assertUnprocessable();
        $this->postJson($path, ['action' => 'hide'] + $request + $version)->assertUnprocessable();
        foreach (['approve', 'reject'] as $action) {
            $this->postJson($path, ['action' => $action, 'review_version' => 'stale'] + $request)
                ->assertConflict()->assertJsonPath('code', 'review_version_changed');
        }
        $this->assertTrue($photo->refresh()->isPendingReview());
        $this->postJson($path, $request + $version)->assertOk();
        $this->assertTrue($photo->refresh()->isRejected());
        $this->assertSame('Wrong event', $photo->moderation_notes);
        $this->postJson($path, ['action' => 'approve'] + $request + $version)->assertConflict();

        foreach ([['purpose' => 'gallery'], ['submitted_at' => null], ['deleted_at' => now()]] as $attributes) {
            $other = $this->media($attributes);
            $this->postJson("/api/admin/media/{$other->id}/moderate", $request + ['review_version' => $other->reviewVersion()])->assertConflict();
            $this->assertTrue($other->refresh()->isPendingReview());
        }
    }

    public function test_grid_can_review_heic_from_own_gallery_and_queue_and_keeps_the_reviewed_copies(): void
    {
        $heic = $this->media([
            'user_id' => $this->admin->id, 'mime_type' => 'image/heic', 'original_filename' => 'Toast.HEIC',
            'thumbnail_key' => 'thumb.jpg', 'display_key' => 'display.jpg',
        ]);
        Storage::disk($heic->disk)->put($heic->object_key, 'original');
        Storage::disk('photos')->put('thumb.jpg', 'thumb');
        Storage::disk('photos')->put('display.jpg', 'display');
        $this->actingAs($this->admin);
        foreach (['/api/events/media', '/api/events/media?review=1'] as $listing) {
            $this->getJson($listing)->assertOk()->assertJsonPath('data.0.review.requires_original_check', true)
                ->assertJsonPath('data.0.review.review_version', $heic->reviewVersion())
                ->assertJsonPath('data.0.review.original_url', 'https://storage.example.test/original')
                ->assertJsonPath('data.0.review.display_url', 'https://storage.example.test/view')
                ->assertJsonPath('data.0.thumbnail_url', 'https://storage.example.test/view');
        }

        $path = "/api/admin/media/{$heic->id}/moderate";
        $request = ['pending_event_review' => true, 'review_version' => $heic->reviewVersion()];
        $this->postJson($path, $request + ['action' => 'approve'])->assertOk();
        $this->assertTrue($heic->refresh()->isApprovedContent());
        $this->assertNotNull($heic->reviewed_object_key);
        $this->assertNotNull($heic->reviewed_thumbnail_key);
        $this->assertNotNull($heic->reviewed_display_key);
        $this->postJson($path, ['action' => 'reject', 'review_version' => $heic->reviewVersion()] + $request)->assertConflict();
    }

    public function test_grid_waits_for_motion_copies_before_approval(): void
    {
        foreach ([['type' => 'video'], ['live_object_key' => 'motion.mov', 'live_disk' => 's3']] as $attributes) {
            $media = $this->media($attributes);
            $this->actingAs($this->admin)->postJson("/api/admin/media/{$media->id}/moderate", [
                'action' => 'approve', 'pending_event_review' => true, 'review_version' => $media->reviewVersion(),
            ])->assertConflict()->assertJsonPath('code', 'review_copy_pending');
        }
    }

    public function test_only_admins_get_the_queue_and_it_stays_out_of_the_ordinary_gallery(): void
    {
        $pending = $this->media(['title' => 'Pending toast']);
        $this->media(['title' => 'Draft', 'submitted_at' => null]);
        $this->media(['title' => 'Still uploading', 'upload_status' => 'pending']);
        $this->media(['title' => 'Shared dance', 'moderation_status' => ModerationStatus::Approved]);

        $this->actingAs($this->guest)->getJson('/api/events/media?review=1')->assertForbidden();
        $this->getJson('/api/events/settings')->assertOk()->assertJsonPath('data.pending_review_count', null);
        $this->getJson('/api/events/media/'.$pending->ulid)->assertNotFound();

        $this->actingAs($this->admin)->getJson('/api/events/settings')->assertOk()->assertJsonPath('data.pending_review_count', 1);
        $queue = $this->getJson('/api/events/media?review=1')->assertOk()->assertJsonCount(1, 'data');
        $queue->assertJsonPath('data.0.title', 'Pending toast')->assertJsonPath('data.0.review.pending', true)->assertJsonPath('data.0.review.batch_original_url', 'https://storage.example.test/view')
            ->assertJsonPath('data.0.thumbnail_url', fn ($url) => $url === null || str_starts_with($url, 'https://storage.example.test/'));
        $gallery = array_column($this->getJson('/api/events/media')->assertOk()->json('data'), 'title');
        $this->assertSame(['Shared dance'], $gallery);
    }

    public function test_admin_detail_carries_review_data_and_heic_originals_need_a_check(): void
    {
        $jpeg = $this->media(['mime_type' => 'image/jpeg']);
        $heic = $this->media(['mime_type' => 'image/heic', 'original_filename' => 'IMG_0001.HEIC', 'thumbnail_key' => 'thumb.jpg', 'display_key' => 'display.jpg']);
        $shared = $this->media(['moderation_status' => ModerationStatus::Approved]);

        $this->actingAs($this->admin)->getJson('/api/events/media/'.$jpeg->ulid)->assertOk()
            ->assertJsonPath('data.review.pending', true)->assertJsonPath('data.review.requires_original_check', false)
            ->assertJsonPath('data.review.original_url', null)->assertJsonPath('data.url', 'https://storage.example.test/view')
            // Marked for refresh so the signed preview and original URLs are renewed.
            ->assertJsonPath('data.under_review', true);
        $this->getJson('/api/events/media/'.$heic->ulid)->assertOk()
            ->assertJsonPath('data.review.batch_original_url', null)->assertJsonPath('data.review.requires_original_check', true)->assertJsonPath('data.review.original_url', 'https://storage.example.test/original')
            ->assertJsonPath('data.review.original_size_bytes', 8)->assertJsonPath('data.review.original_filename', 'IMG_0001.HEIC');
        $this->getJson('/api/events/media/'.$shared->ulid)->assertOk()->assertJsonPath('data.review', null);

        // Approval goes through the existing admin moderation endpoint and leaves the queue.
        $this->postJson('/api/admin/media/'.$jpeg->id.'/moderate', ['action' => 'reject', 'notes' => 'Blurry'])->assertOk();
        $this->getJson('/api/events/settings')->assertJsonPath('data.pending_review_count', 1);
        $queue = $this->getJson('/api/events/media?review=1')->json('data');
        $this->assertSame([$heic->ulid], array_column($queue, 'ulid'));
        $this->assertTrue($queue[0]['under_review']);
        $this->assertSame('https://storage.example.test/original', $queue[0]['review']['original_url']);
        $this->assertSame('https://storage.example.test/view', $queue[0]['review']['display_url']);
        $this->assertSame('https://storage.example.test/view', $queue[0]['thumbnail_url']);
    }
}
