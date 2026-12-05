<?php

namespace Tests\Feature\Media;

use App\Console\Commands\ExcludeRejectedVideos;
use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaModerationService;
use App\Services\Media\MediaService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A rejected video loses its preview and its processing eligibility: it is
 * never resolved back, its original is marked for the transcoder to skip (and
 * its cleanup to reclaim), the original itself is kept, and a later approval
 * still publishes a processable copy.
 */
class RejectedVideoLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Event $event;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'instance.modules.events' => true,
            'media.reviewed_key_prefix' => 'videos',
            'media.transcode_exclude_prefix' => 'transcode-exclusions',
            'filesystems.disks.hls.bucket' => 'hls-test',
        ]);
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

    private function pendingVideo(User $owner): Media
    {
        $video = Media::factory()->for($owner)->video()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $this->event->id, 'discoverable' => false,
        ]);
        Storage::disk($video->disk)->put($video->object_key, 'original bytes');
        // Made moments after an upload completes; the video is reviewed and
        // transcoded from it.
        $this->assertTrue(app(MediaModerationService::class)->prepareForReview($video));

        return $video->refresh();
    }

    private function marker(Media $media): string
    {
        return 'transcode-exclusions/'.$media->object_key.'.json';
    }

    private function reject(Media $video): void
    {
        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'reject'])->assertOk();
    }

    public function test_a_pending_original_preview_is_private_and_rejection_revokes_it(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);
        // The transcoder processed the review copy: the pending video has a stream.
        Storage::disk('hls')->put('mappings/'.$video->reviewed_object_key.'.json', json_encode(['contentId' => 'sha256:pending']));
        Storage::disk('hls')->put('by-id/sha256:pending/master.m3u8', "#EXTM3U\n720p/index.m3u8\n");
        Storage::disk('hls')->put('by-id/sha256:pending/720p/seg_00000.m4s', 'segment');
        $this->artisan('media:resolve-derived')->assertSuccessful();

        $outsider = User::factory()->approved()->create();
        $this->actingAs($this->admin)->get("/api/media/{$video->id}/hls/master.m3u8")->assertOk();
        $this->actingAs($owner)->get("/api/media/{$video->id}/hls/master.m3u8")->assertOk();
        $this->actingAs($outsider)->get("/api/media/{$video->id}/hls/master.m3u8")->assertNotFound();
        $this->actingAs($outsider)->get("/api/media/{$video->id}/hls/720p/seg_00000.m4s")->assertNotFound();

        $this->reject($video);

        // Nothing resolves it back: not the queue, its refresh, nor the schedule.
        $this->actingAs($this->admin)->getJson('/api/admin/media?status=rejected')->assertOk()
            ->assertJsonPath('data.0.video.status', 'processing')
            ->assertJsonPath('refreshing', []);
        $this->artisan('media:resolve-derived')->assertSuccessful();
        $this->travel(10)->minutes();
        $this->artisan('media:resolve-derived')->assertSuccessful();
        $this->assertNull($video->fresh()->hls_content_id);
        foreach ([$this->admin, $owner, $outsider] as $viewer) {
            $this->actingAs($viewer)->get("/api/media/{$video->id}/hls/master.m3u8")->assertNotFound();
            $this->actingAs($viewer)->get("/api/media/{$video->id}/hls/720p/seg_00000.m4s")->assertNotFound();
        }
        // The original is kept; only its eligibility goes.
        $this->assertTrue(Storage::disk('s3')->exists($video->object_key));
    }

    public function test_rejected_originals_are_marked_once_and_only_rejected_videos(): void
    {
        $owner = User::factory()->approved()->create();
        $rejected = $this->pendingVideo($owner);
        $pending = $this->pendingVideo($owner);
        $approved = $this->pendingVideo($owner);
        $this->actingAs($this->admin)->postJson("/api/admin/media/{$approved->id}/moderate", ['action' => 'approve'])->assertOk();
        // Rejected before marking existed: picked up like any other.
        $legacy = $this->pendingVideo($owner);
        $legacy->forceFill(['moderation_status' => 'rejected'])->save();
        $this->reject($rejected);

        $this->artisan('media:exclude-rejected', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run: 2 rejected video(s) would be marked')
            ->assertSuccessful();
        $this->assertFalse(Storage::disk('s3')->exists($this->marker($rejected)));

        $this->artisan('media:exclude-rejected')
            ->expectsOutputToContain('Marked 2 rejected video(s)')
            ->assertSuccessful();

        $this->assertTrue(Storage::disk('s3')->exists($this->marker($rejected)));
        $this->assertTrue(Storage::disk('s3')->exists($this->marker($legacy)));
        $this->assertFalse(Storage::disk('s3')->exists($this->marker($pending)));
        $this->assertFalse(Storage::disk('s3')->exists($this->marker($approved)));
        $this->assertNotNull($rejected->fresh()->processing_excluded_at);
        $this->assertSame('rejected', json_decode((string) Storage::disk('s3')->get($this->marker($rejected)), true)['reason']);

        // Idempotent: nothing left to mark.
        $this->artisan('media:exclude-rejected')->expectsOutputToContain('Marked 0 rejected video(s)')->assertSuccessful();
    }

    public function test_a_failed_marker_write_is_retried_next_run(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);
        $this->reject($video);

        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('putString')->once()->andReturn(false);
        });
        $this->artisan('media:exclude-rejected')->expectsOutputToContain('1 failed')->assertFailed();
        $this->assertNull($video->fresh()->processing_excluded_at);

        $this->app->forgetInstance(FileStorageService::class);
        $this->artisan('media:exclude-rejected')->expectsOutputToContain('Marked 1 rejected video(s)')->assertSuccessful();
        $this->assertNotNull($video->fresh()->processing_excluded_at);
    }

    public function test_failing_marker_writes_rotate_behind_the_rest_of_the_backlog(): void
    {
        $owner = User::factory()->approved()->create();
        $failing = $this->pendingVideo($owner);
        $healthy = $this->pendingVideo($owner);
        $this->reject($failing);
        $this->reject($healthy);
        $this->partialMock(FileStorageService::class, function ($mock) use ($failing): void {
            $mock->shouldReceive('putString')->andReturnUsing(
                fn (string $disk, string $key): bool => ! str_contains($key, $failing->object_key) && Storage::disk($disk)->put($key, '{}'),
            );
        });

        $this->artisan('media:exclude-rejected', ['--limit' => 1])->expectsOutputToContain('1 failed')->assertFailed();
        $this->travel(1)->minutes();
        // The failed row moved behind the backlog: the next run reaches the healthy one.
        $this->artisan('media:exclude-rejected', ['--limit' => 1])->expectsOutputToContain('Marked 1 rejected video(s)')->assertSuccessful();

        $this->assertNotNull($healthy->fresh()->processing_excluded_at);
        $this->assertNull($failing->fresh()->processing_excluded_at);
        $this->assertNotNull($failing->fresh()->processing_exclusion_attempted_at);
    }

    public function test_a_video_whose_marker_keeps_failing_is_raised_once(): void
    {
        Exceptions::fake();
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);
        $this->reject($video);
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('putString')->andReturn(false);
        });

        foreach (range(1, ExcludeRejectedVideos::ALERT_AFTER_FAILURES - 1) as $run) {
            $this->artisan('media:exclude-rejected')->assertFailed();
        }
        Exceptions::assertNothingReported();

        $this->artisan('media:exclude-rejected')->expectsOutputToContain('could not be marked')->assertFailed();
        $this->artisan('media:exclude-rejected')->assertFailed();

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $e): bool => str_contains($e->getMessage(), (string) $video->id));
        $this->assertSame(ExcludeRejectedVideos::ALERT_AFTER_FAILURES + 1, $video->fresh()->processing_exclusion_failures);
    }

    public function test_marking_is_off_without_a_prefix(): void
    {
        config(['media.transcode_exclude_prefix' => '']);
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);
        $this->reject($video);

        $this->artisan('media:exclude-rejected')->expectsOutputToContain('is off')->assertSuccessful();
        $this->assertSame([], Storage::disk('s3')->allFiles('transcode-exclusions'));
        $this->assertNull($video->fresh()->processing_excluded_at);
    }

    public function test_a_later_approval_publishes_a_processable_copy(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);
        $this->reject($video);
        $this->artisan('media:exclude-rejected')->assertSuccessful();

        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'approve'])->assertOk();
        $video->refresh();

        // The review copy is not marked (only the original is), so it is
        // transcoded and resolves normally.
        $this->assertNotNull($video->reviewed_object_key);
        $this->assertFalse(Storage::disk('s3')->exists('transcode-exclusions/'.$video->reviewed_object_key.'.json'));
        Storage::disk('hls')->put('mappings/'.$video->reviewed_object_key.'.json', json_encode(['contentId' => 'sha256:approved']));
        // (The approval's own background refresh looked before the stream existed.)
        $this->travel(5)->minutes();
        $this->artisan('media:resolve-derived')->assertSuccessful();
        $this->assertSame('sha256:approved', $video->fresh()->hls_content_id);
    }

    public function test_purging_a_rejected_video_removes_its_marker(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);
        $this->reject($video);
        $this->artisan('media:exclude-rejected')->assertSuccessful();
        $this->assertTrue(Storage::disk('s3')->exists($this->marker($video)));

        app(MediaService::class)->delete($video->fresh());

        $this->assertFalse(Storage::disk('s3')->exists($video->object_key));
        $this->assertFalse(Storage::disk('s3')->exists($this->marker($video)));
    }

    public function test_marking_is_scheduled(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => str_contains((string) $event->command, 'media:exclude-rejected'));

        $this->assertNotNull($event);
        $this->assertSame('*/5 * * * *', $event->expression);
        $this->assertTrue($event->withoutOverlapping);
    }
}
