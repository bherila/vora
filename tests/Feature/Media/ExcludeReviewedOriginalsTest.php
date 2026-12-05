<?php

namespace Tests\Feature\Media;

use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaModerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Before the transcoder is narrowed to review copies, the originals of videos
 * reviewed from a copy are marked once, so its cleanup removes the mappings it
 * made from them while it still scans the whole bucket. Playback never reads
 * those mappings, so marking changes nothing a viewer sees.
 */
class ExcludeReviewedOriginalsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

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
        $this->owner = User::factory()->approved()->create();
        Storage::fake('s3');
        Storage::fake('photos');
        Storage::fake('hls');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
            $mock->shouldReceive('getSignedDownloadUrl')->andReturn('https://storage.example.test/download');
        });
    }

    private function video(bool $prepared = true): Media
    {
        $event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $video = Media::factory()->for($this->owner)->video()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'discoverable' => false,
        ]);
        Storage::disk($video->disk)->put($video->object_key, 'original bytes');
        if ($prepared) {
            $this->assertTrue(app(MediaModerationService::class)->prepareForReview($video));
        }

        return $video->refresh();
    }

    private function marker(Media $media): string
    {
        return 'transcode-exclusions/'.$media->object_key.'.json';
    }

    public function test_marks_only_originals_of_videos_reviewed_from_a_copy(): void
    {
        $pending = $this->video();
        $approved = $this->video();
        $this->actingAs($this->admin)->postJson("/api/admin/media/{$approved->id}/moderate", ['action' => 'approve'])->assertOk();
        $rejected = $this->video();
        $this->actingAs($this->admin)->postJson("/api/admin/media/{$rejected->id}/moderate", ['action' => 'reject'])->assertOk();
        $unprepared = $this->video(prepared: false);
        // Approved before review copies existed: still streamed from its original.
        $legacy = Media::factory()->for($this->owner)->video()->approved()->create(['reviewed_object_key' => null]);
        $deleted = $this->video();
        $deleted->delete();

        $this->artisan('media:exclude-reviewed-originals', ['--dry-run' => true])
            ->expectsOutputToContain('Dry run: 3 original(s)')
            ->assertSuccessful();
        $this->assertSame([], Storage::disk('s3')->allFiles('transcode-exclusions'));

        $this->artisan('media:exclude-reviewed-originals')
            ->expectsOutputToContain('Marked 3 original(s)')
            ->assertSuccessful();

        foreach ([$pending, $approved->fresh(), $deleted] as $video) {
            $this->assertTrue(Storage::disk('s3')->exists($this->marker($video)), "video {$video->id}");
            $this->assertNotNull(Media::withTrashed()->find($video->id)->processing_excluded_at);
            // Never the copy, which the transcoder must keep processing.
            $this->assertFalse(Storage::disk('s3')->exists('transcode-exclusions/'.Media::withTrashed()->find($video->id)->reviewed_object_key.'.json'));
        }
        $this->assertSame('reviewed-from-copy', json_decode((string) Storage::disk('s3')->get($this->marker($pending)), true)['reason']);
        foreach ([$rejected, $unprepared, $legacy] as $video) {
            $this->assertFalse(Storage::disk('s3')->exists($this->marker($video)), "video {$video->id}");
        }

        // Idempotent.
        $this->artisan('media:exclude-reviewed-originals')->expectsOutputToContain('Marked 0 original(s)')->assertSuccessful();
    }

    public function test_an_original_already_transcoded_waits_until_its_copy_streams(): void
    {
        $video = $this->video();
        // The transcoder reached the original first; the copy (same bytes)
        // will reuse that output, so marking now would let cleanup delete it.
        Storage::disk('hls')->put('mappings/'.$video->object_key.'.json', json_encode(['contentId' => 'sha256:same']));

        $this->artisan('media:exclude-reviewed-originals', ['--dry-run' => true])
            ->expectsOutputToContain('0 original(s) of videos reviewed from a copy would be marked; 1 held back')
            ->assertSuccessful();
        $this->artisan('media:exclude-reviewed-originals')
            ->expectsOutputToContain('Marked 0 original(s) for the transcoder to skip; 1 held back')
            ->assertSuccessful();
        $this->assertFalse(Storage::disk('s3')->exists($this->marker($video)));
        $this->assertNull($video->fresh()->processing_excluded_at);

        Storage::disk('hls')->put('mappings/'.$video->reviewed_object_key.'.json', json_encode(['contentId' => 'sha256:same']));
        $this->artisan('media:exclude-reviewed-originals')
            ->expectsOutputToContain('Marked 1 original(s) for the transcoder to skip; 0 held back')
            ->assertSuccessful();
        $this->assertTrue(Storage::disk('s3')->exists($this->marker($video)));
    }

    public function test_a_marked_video_still_streams_from_its_copy_and_a_later_rejection_keeps_the_marker(): void
    {
        $video = $this->video();
        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'approve'])->assertOk();
        $video->refresh();
        $this->artisan('media:exclude-reviewed-originals')->assertSuccessful();

        Storage::disk('hls')->put('mappings/'.$video->reviewed_object_key.'.json', json_encode(['contentId' => 'sha256:copy']));
        $this->travel(5)->minutes();
        $this->artisan('media:resolve-derived')->assertSuccessful();
        $this->assertSame('sha256:copy', $video->fresh()->hls_content_id);

        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'reject'])->assertOk();
        $this->artisan('media:exclude-rejected')->expectsOutputToContain('Marked 0 rejected video(s)')->assertSuccessful();
        $this->assertTrue(Storage::disk('s3')->exists($this->marker($video)));
    }

    public function test_a_failed_write_is_reported_and_retried_by_running_again(): void
    {
        $video = $this->video();
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('putString')->once()->andReturn(false);
        });
        $this->artisan('media:exclude-reviewed-originals')->expectsOutputToContain('1 failed')->assertFailed();
        $this->assertNull($video->fresh()->processing_excluded_at);

        $this->app->forgetInstance(FileStorageService::class);
        $this->artisan('media:exclude-reviewed-originals')->expectsOutputToContain('Marked 1 original(s)')->assertSuccessful();
        $this->assertTrue(Storage::disk('s3')->exists($this->marker($video)));
    }

    public function test_refuses_without_an_exclude_prefix(): void
    {
        config(['media.transcode_exclude_prefix' => '']);
        $this->video();

        $this->artisan('media:exclude-reviewed-originals')->expectsOutputToContain('is off')->assertFailed();
    }
}
