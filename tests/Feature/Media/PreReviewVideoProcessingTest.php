<?php

namespace Tests\Feature\Media;

use App\Enums\MediaPurpose;
use App\Jobs\PrepareVideoForReview;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaModerationService;
use App\Services\Media\VideoWorkerWaker;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\WithConsoleEvents;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class PreReviewVideoProcessingTest extends TestCase
{
    use RefreshDatabase, WithConsoleEvents;

    private User $admin;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'media.reviewed_key_prefix' => 'videos']);
        $this->admin = User::factory()->admin()->create(['id' => 1]);
        $this->event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        Storage::fake('s3');
        Storage::fake('photos');
        Storage::fake('hls');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
            $mock->shouldReceive('getSignedDownloadUrl')->andReturn('https://storage.example.test/download');
        });
    }

    private function upload(User $owner, bool $video = true, string $state = 'ready'): Media
    {
        $factory = Media::factory()->for($owner);
        $factory = $video ? $factory->video() : $factory;
        $factory = match ($state) {
            'uploading' => $factory->pendingUpload(),
            'approved' => $factory->approved(),
            default => $factory,
        };
        $media = $factory->create(['purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false]);
        Storage::disk($media->disk)->put($media->object_key, 'original bytes');

        return $media;
    }

    private function prepare(): void
    {
        $this->artisan('media:prepare-videos-for-review')->assertSuccessful();
    }

    public function test_videos_awaiting_review_are_transcoded_from_the_copy_approval_publishes(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->upload($owner);
        $photo = $this->upload($owner, video: false);
        $uploading = $this->upload($owner, state: 'uploading');
        $approved = $this->upload($owner, state: 'approved');

        // Until its review copy exists the video is not listed (only counted),
        // the event viewer shows it as being prepared, and it cannot be
        // approved: nothing the reviewer could not have seen is published.
        $listed = $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')
            ->assertOk()->assertJsonPath('preparing_videos', 1);
        $this->assertNotContains($video->id, collect($listed->json('data'))->pluck('id')->all());
        $this->assertContains($photo->id, collect($listed->json('data'))->pluck('id')->all());
        $this->actingAs($this->admin)->getJson('/api/admin/media?status=approved')->assertJsonPath('preparing_videos', 0);
        $this->actingAs($this->admin)->getJson("/api/events/media/{$video->ulid}")->assertJsonPath('data.review.preparing', true);
        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'approve'])
            ->assertStatus(409)->assertJsonPath('code', 'review_copy_pending');
        $this->assertTrue($video->fresh()->isPendingReview());

        $this->prepare();
        $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertJsonPath('preparing_videos', 0);
        $this->actingAs($this->admin)->getJson("/api/events/media/{$video->ulid}")->assertJsonPath('data.review.preparing', false);

        $video->refresh();
        $reviewed = 'videos/'.$owner->id.'/'.$video->ulid.'.mp4';
        $this->assertTrue($video->isPendingReview());
        $this->assertSame($reviewed, $video->reviewed_object_key);
        $this->assertSame($reviewed, $video->playbackObjectKey());
        $this->assertSame('original bytes', Storage::disk('s3')->get($reviewed));
        foreach ([$photo, $uploading, $approved] as $untouched) {
            $this->assertNull($untouched->fresh()->reviewed_object_key);
        }

        // The transcoder finished: the uploader and administrators can play the
        // pending video; other attendees still cannot see it.
        Storage::disk('hls')->put('mappings/'.$reviewed.'.json', json_encode(['contentId' => 'sha256:abc']));
        Storage::disk('hls')->put('by-id/sha256:abc/master.m3u8', "#EXTM3U\n720p/index.m3u8\n");
        // The review queue answers from cached state and reads the finished
        // stream in the background; its processing state then shows it ready.
        $this->travel(5)->minutes();
        $response = $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending');
        $this->assertSame('processing', collect($response->json('data'))->firstWhere('id', $video->id)['video']['status']);
        $this->assertContains($video->id, $response->json('refreshing'));
        $this->actingAs($this->admin)->getJson('/api/admin/media/processing-state?ids[]='.$video->id)
            ->assertOk()->assertJsonPath('data.0.video.status', 'ready');
        $this->actingAs($this->admin)->get("/api/media/{$video->id}/hls/master.m3u8")->assertOk();
        $this->actingAs($owner)->get("/api/media/{$video->id}/hls/master.m3u8")->assertOk();
        $attendee = User::factory()->approved()->create();
        $this->actingAs($attendee)->get("/api/media/{$video->id}/hls/master.m3u8")->assertNotFound();

        // The upload URL could still replace the original after preparation;
        // approval publishes the prepared bytes and keeps the finished stream.
        Storage::disk('s3')->put($video->object_key, 'replaced after preparation');
        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'approve'])->assertOk();
        $video->refresh();
        $this->assertTrue($video->isApprovedContent());
        $this->assertSame($reviewed, $video->playbackObjectKey());
        $this->assertSame('original bytes', Storage::disk('s3')->get($reviewed));
        $this->assertSame('sha256:abc', $video->hls_content_id);
        $this->actingAs($attendee)->get("/api/media/{$video->id}/hls/master.m3u8")->assertOk();
    }

    public function test_rejecting_a_prepared_video_deletes_the_copy(): void
    {
        $video = $this->upload(User::factory()->approved()->create());
        $this->prepare();
        $reviewed = $video->fresh()->reviewed_object_key;
        $this->assertNotNull($reviewed);

        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'reject'])->assertOk();

        Storage::disk('s3')->assertMissing($reviewed);
        $this->assertSame($video->object_key, $video->fresh()->playbackObjectKey());
        // A rejected video is not prepared again.
        $this->prepare();
        $this->assertNull($video->fresh()->reviewed_object_key);
    }

    public function test_rejection_deletes_a_copy_prepared_while_the_request_was_loading(): void
    {
        $video = $this->upload(User::factory()->approved()->create());
        // Preparation finishes just after the request bound its model.
        $prepared = false;
        Media::retrieved(function (Media $media) use (&$prepared, $video): void {
            if ($prepared || $media->id !== $video->id) {
                return;
            }
            $prepared = true;
            $this->assertTrue(app(MediaModerationService::class)->prepareForReview(Media::query()->findOrFail($media->id)));
        });

        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'reject'])->assertOk();

        $this->assertTrue($prepared);
        $this->assertNull($video->fresh()->reviewed_object_key);
        $this->assertSame([], array_values(array_filter(Storage::disk('s3')->allFiles(), fn (string $key): bool => str_starts_with($key, 'videos/'))));
    }

    public function test_approval_from_a_review_page_loaded_before_preparation_is_refused(): void
    {
        $video = $this->upload(User::factory()->approved()->create());
        // The event viewer shows a video awaiting its copy (with Approve off).
        $stale = $this->actingAs($this->admin)->getJson("/api/events/media/{$video->ulid}")->json('data.review.review_version');

        // That page links the original. The copy is made afterwards, and the
        // upload URL can then replace the original the reviewer was shown.
        $this->prepare();
        Storage::disk('s3')->put($video->object_key, 'replaced after preparation');

        // The refusal carries the row as it is now, so the page can show the
        // new copy (and drop a stream that belonged to the original).
        $refused = $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'approve', 'review_version' => $stale])
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('code', 'review_version_changed')
            ->assertJsonPath('data.id', $video->id)
            ->assertJsonPath('data.moderation_status', 'pending')
            ->assertJsonPath('data.video.master_url', null);
        $this->assertTrue($video->fresh()->isPendingReview());

        $current = $this->actingAs($this->admin)->getJson("/api/events/media/{$video->ulid}")->json('data.review.review_version');
        $this->assertNotSame($stale, $current);
        $this->assertSame($current, $refused->json('data.review_version'));
        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'approve', 'review_version' => $current])
            ->assertOk()->assertJsonPath('data.review_version', $current);
        $this->assertTrue($video->fresh()->isApprovedContent());
    }

    public function test_videos_that_keep_failing_do_not_block_newer_ones(): void
    {
        $owner = User::factory()->approved()->create();
        $missing = $this->upload($owner);
        Storage::disk('s3')->delete($missing->object_key);
        $this->travel(1)->minutes();
        $newer = $this->upload($owner);
        $this->travel(1)->minutes();

        $this->artisan('media:prepare-videos-for-review', ['--limit' => 1])->assertSuccessful();
        $this->assertNull($newer->fresh()->reviewed_object_key);
        $this->artisan('media:prepare-videos-for-review', ['--limit' => 1])->assertSuccessful();

        $this->assertNotNull($newer->fresh()->reviewed_object_key);
        $this->assertNull($missing->fresh()->reviewed_object_key);
    }

    public function test_completing_a_video_upload_queues_its_review_copy_and_the_schedule_is_the_fallback(): void
    {
        Queue::fake();
        $owner = User::factory()->approved()->create();
        $video = Media::factory()->for($owner)->video()->pendingUpload()
            ->create(['purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false]);
        Storage::disk($video->disk)->put($video->object_key, str_repeat('v', (int) $video->size_bytes));
        $photo = Media::factory()->for($owner)->pendingUpload()
            ->create(['purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false]);
        Storage::disk($photo->disk)->put($photo->object_key, str_repeat('p', (int) $photo->size_bytes));

        $this->actingAs($owner)->postJson("/api/media/{$video->id}/complete")->assertOk();
        $this->actingAs($owner)->postJson("/api/media/{$photo->id}/complete")->assertOk();

        Queue::assertPushed(PrepareVideoForReview::class, fn (PrepareVideoForReview $job): bool => $job->mediaId === $video->id);
        Queue::assertNotPushed(PrepareVideoForReview::class, fn (PrepareVideoForReview $job): bool => $job->mediaId === $photo->id);

        // The job makes the copy; a run of it for a video already approved,
        // rejected or prepared changes nothing.
        (new PrepareVideoForReview($video->id))->handle(app(MediaModerationService::class));
        $reviewed = $video->fresh()->reviewed_object_key;
        $this->assertNotNull($reviewed);
        (new PrepareVideoForReview($video->id))->handle(app(MediaModerationService::class));
        $this->assertSame($reviewed, $video->fresh()->reviewed_object_key);

        $event = collect(app(Schedule::class)->events())
            ->sole(fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'media:prepare-videos-for-review'));
        $this->assertSame('* * * * *', $event->expression);
        $this->assertTrue($event->filtersPass($this->app));
    }

    private function configureTranscoderWake(int $status = 202): void
    {
        config(['media.transcoder_wake_url' => 'https://transcoder.example.test/wake', 'media.transcoder_wake_token' => 'wake-token']);
        Http::fake(['transcoder.example.test/*' => Http::response(status: $status)]);
    }

    public function test_new_review_copies_wake_the_transcoder_once_per_run(): void
    {
        $this->configureTranscoderWake();
        $owner = User::factory()->approved()->create();
        $first = $this->upload($owner);
        $second = $this->upload($owner);

        $this->prepare();

        $this->assertNotNull($first->fresh()->reviewed_object_key);
        $this->assertNotNull($second->fresh()->reviewed_object_key);
        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
            && $request->url() === 'https://transcoder.example.test/wake'
            && $request->hasHeader('Authorization', 'Bearer wake-token'));

        // Nothing new to encode: no wake.
        $this->prepare();
        Http::assertSentCount(1);
    }

    public function test_a_copy_made_after_the_response_wakes_the_transcoder(): void
    {
        config(['queue.default' => 'sync']);
        $this->configureTranscoderWake();
        $owner = User::factory()->approved()->create();
        $video = $this->upload($owner, state: 'uploading');

        $this->actingAs($owner)->postJson("/api/media/{$video->id}/complete")->assertOk();

        $this->assertNotNull($video->fresh()->reviewed_object_key);
        Http::assertSentCount(1);
    }

    public function test_only_copies_the_transcoder_encodes_wake_it(): void
    {
        $this->configureTranscoderWake();
        $owner = User::factory()->approved()->create();
        $photo = $this->upload($owner, video: false);

        $this->actingAs($this->admin)->postJson("/api/admin/media/{$photo->id}/moderate", ['action' => 'approve'])->assertOk();

        $this->assertNotNull($photo->fresh()->reviewed_object_key);
        Http::assertNothingSent();

        $live = $this->upload($owner, video: false);
        $live->forceFill(['live_disk' => 's3', 'live_object_key' => 'uploads/live.mov', 'live_mime_type' => 'video/quicktime'])->save();
        Storage::disk('s3')->put('uploads/live.mov', 'clip');
        $this->assertTrue($live->fresh()->hasLiveClip());
        $this->prepare();

        $this->assertNotNull($live->fresh()->live_reviewed_object_key);
        Http::assertSentCount(1);
    }

    #[TestWith(['https://worker.example.test/wake', true])]
    #[TestWith(['http://127.0.0.1:8787/wake', true])]
    #[TestWith(['http://localhost:8787/wake', true])]
    #[TestWith(['http://[::1]:8787/wake', true])]
    #[TestWith(['http://worker.example.test/wake', false])]
    #[TestWith(['http://127.0.0.1.example.test/wake', false])]
    #[TestWith(['http://10.0.0.5:8787/wake', false])]
    public function test_the_wake_token_is_never_sent_unencrypted_to_another_machine(string $url, bool $sent): void
    {
        Http::fake();
        config(['media.moments.framegrabber_wake_url' => $url, 'media.moments.framegrabber_wake_token' => 'wake-token']);

        app(VideoWorkerWaker::class)->frameWorker();
        Http::assertSentCount($sent ? 1 : 0);

        // Without a token there is nothing to protect.
        config(['media.moments.framegrabber_wake_token' => null]);
        app(VideoWorkerWaker::class)->frameWorker();
        Http::assertSentCount($sent ? 2 : 1);
    }

    public function test_a_failed_or_unset_wake_does_not_affect_the_copy(): void
    {
        $owner = User::factory()->approved()->create();
        $unset = $this->upload($owner);
        Http::fake();
        $this->prepare();
        $this->assertNotNull($unset->fresh()->reviewed_object_key);
        Http::assertNothingSent();

        $this->configureTranscoderWake(status: 500);
        $refused = $this->upload($owner);
        $this->prepare();
        $this->assertNotNull($refused->fresh()->reviewed_object_key);
        Http::assertSentCount(1);
    }
}
