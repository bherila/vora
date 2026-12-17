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

    public function test_only_admins_get_the_queue_and_it_stays_out_of_the_ordinary_gallery(): void
    {
        $pending = $this->media(['title' => 'Pending toast']);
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
        $heic = $this->media(['mime_type' => 'image/heic', 'original_filename' => 'IMG_0001.HEIC']);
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
    }
}
