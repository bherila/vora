<?php

namespace Tests\Feature\Admin;

use App\Enums\MediaPurpose;
use App\Jobs\PrepareVideoForReview;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\VideoQueue;
use App\Services\Media\VideoWorkerRecords;
use BWH\Auth\Models\AuthAuditLog;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminMediaProcessingTest extends TestCase
{
    use RefreshDatabase;

    private const JOB = '0123456789abcdef0123456789abcdef';

    private Filesystem $hls;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-28 12:00:00');
        $this->hls = Storage::fake('hls');
        Storage::fake('photos');
        config(['filesystems.disks.hls.bucket' => 'hls-test', 'media.thumbnail_disk' => 'photos', 'media.pdq_disk' => 'hls']);
        $this->partialMock(FileStorageService::class)->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/thumbnail');
        $this->admin = User::factory()->admin()->create();
    }

    /** @param array<string, mixed> $attributes */
    private function video(array $attributes = []): Media
    {
        return Media::factory()->for($this->admin)->video()->preparedForReview()->create($attributes + ['title' => null, 'created_at' => now()->subMinutes(10)]);
    }

    /** @param array<string, mixed> $body */
    private function record(string $key, array $body): void
    {
        $this->hls->put($key, json_encode($body));
    }

    /** @param array<string, mixed> $body */
    private function transcoder(array $body = []): void
    {
        $this->record('status/transcoder.json', $body + [
            'version' => 1, 'state' => 'idle', 'encoderVersion' => '0.3.0', 'updatedAt' => now()->subSeconds(40)->toIso8601String(),
            'passStartedAt' => now()->subMinute()->toIso8601String(), 'sweepSeconds' => 900, 'maxAttempts' => 3,
        ]);
    }

    /** @param array<string, mixed> $body */
    private function failure(Media $media, array $body = []): void
    {
        $key = app(VideoQueue::class)->sourceKey($media);
        $this->record("errors/{$key}.json", $body + [
            'sourceKey' => $key, 'error' => 'ffprobe failed: moov atom not found', 'attempts' => 3,
            'failedAt' => now()->subMinutes(5)->toIso8601String(), 'encoderVersion' => '0.3.0',
        ]);
    }

    /** @return array<string, mixed> */
    private function processing(): array
    {
        $this->artisan('media:read-video-worker-records')->assertSuccessful();

        return $this->actingAs($this->admin)->getJson('/api/admin/media/processing')->assertOk()->json('data');
    }

    /**
     * @param  array<string, mixed>  $status
     * @return array<int, string> id => state
     */
    private function states(array $status, string $section): array
    {
        return array_column($status['videos'][$section]['items'], 'state', 'id');
    }

    public function test_only_administrators_reach_it_and_the_old_page_leads_to_the_photos_tab(): void
    {
        $video = $this->video();
        $this->actingAs(User::factory()->approved()->create());
        $this->get('/admin/media/processing')->assertForbidden();
        $this->getJson('/api/admin/media/processing')->assertForbidden();
        $this->getJson('/api/admin/media/processing/photos')->assertForbidden();
        $this->postJson("/api/admin/media/{$video->id}/transcode-retry")->assertForbidden();

        $this->actingAs($this->admin)->get('/admin/media/processing')->assertOk()->assertSee('admin-media-processing', false);
        $this->get('/admin/media/thumbnails')->assertRedirect('/admin/media/processing?tab=photos');
    }

    public function test_every_video_is_listed_once_where_it_is(): void
    {
        $encoding = $this->video();
        $failed = $this->video();
        $retrying = $this->video();
        $waiting = $this->video();
        $copying = Media::factory()->for($this->admin)->video()->create();
        $stuck = $this->video(['created_at' => now()->subHours(26), 'derived_lookup_attempts' => 12]);
        $slow = $this->video(['created_at' => now()->subHours(26), 'derived_lookup_attempts' => 3]);
        $clip = Media::factory()->for($this->admin)->create(['live_disk' => 's3', 'live_object_key' => 'live/a.mov', 'live_reviewed_object_key' => 'videos/live-a.mov', 'live_size_bytes' => 2048]);
        $ready = $this->video(['hls_content_id' => 'sha256:'.str_repeat('a', 64), 'hls_checked_at' => now()->subMinutes(4)]);
        $this->video(['hls_content_id' => 'sha256:'.str_repeat('b', 64), 'hls_checked_at' => now()->subDays(2)]);
        Media::factory()->for($this->admin)->video()->rejected()->create();
        Media::factory()->for($this->admin)->video()->pendingUpload()->create();
        $this->transcoder(['state' => 'running', 'current' => ['sourceKey' => $encoding->reviewed_object_key, 'startedAt' => now()->subMinutes(3)->toIso8601String()]]);
        $this->failure($failed);
        $this->failure($retrying, ['attempts' => 1]);

        $status = $this->processing();
        $videos = $status['videos'];
        $this->assertSame('working', $videos['worker']['state']);
        $this->assertSame([$encoding->id => 'encoding'], $this->states($status, 'encoding'));
        $this->assertSame(now()->subMinutes(3)->toIso8601String(), $videos['encoding']['items'][0]['since']);
        $this->assertSame([$stuck->id => 'stuck', $failed->id => 'failed'], $this->states($status, 'attention'));
        $this->assertSame(['incomplete', 3], [$videos['attention']['items'][1]['failure']['reason'], $videos['attention']['items'][1]['failure']['attempts']]);
        // The longest wait first.
        $this->assertSame([$slow->id => 'waiting', $retrying->id => 'retrying', $waiting->id => 'waiting', $copying->id => 'copying', $clip->id => 'waiting'], $this->states($status, 'waiting'));
        $this->assertTrue($videos['waiting']['items'][4]['clip']);
        $this->assertSame(2048, $videos['waiting']['items'][4]['size_bytes']);
        $this->assertSame([$ready->id], array_column($videos['ready']['items'], 'id'));
        $this->assertSame([1, 360, 2], [$videos['ready']['total'], $videos['usual_wait_seconds'], $videos['needs_you']]);
        // The sidebar and the work queue show the same number.
        $this->actingAs($this->admin)->get('/admin')->assertOk()->assertViewHas('queueCounts', fn (array $counts): bool => $counts['processing'] === 2)
            ->assertSee('Uploads that are stuck')->assertSee('href="/admin/media/processing"', false);
    }

    public function test_a_failure_from_an_older_transcoder_is_tried_again_so_it_is_not_final(): void
    {
        $video = $this->video();
        $this->failure($video, ['encoderVersion' => '0.2.0']);
        $this->transcoder();
        $this->assertSame([$video->id => 'retrying'], $this->states($this->processing(), 'waiting'));

        // Without a status file the page takes the record at its word.
        $this->hls->delete('status/transcoder.json');
        $status = $this->processing();
        $this->assertSame([$video->id => 'failed'], $this->states($status, 'attention'));
        $this->assertSame(['state' => 'unknown', 'seen_at' => null], $status['videos']['worker']);
    }

    public function test_cloud_jobs_show_where_they_are(): void
    {
        $video = $this->video();
        $folder = 'cloud-jobs/'.self::JOB;
        $dispatched = now()->subMinutes(6)->toIso8601String();
        $this->record("{$folder}/job.json", ['id' => self::JOB, 'sourceKey' => $video->reviewed_object_key, 'dispatchedAt' => $dispatched]);
        $this->assertSame([$video->id => 'cloud_waiting'], $this->states($this->processing(), 'waiting'));

        $this->record("{$folder}/claim.json", ['startedAt' => now()->subMinutes(4)->toIso8601String(), 'lockTtlSeconds' => 600]);
        $status = $this->processing();
        $this->assertSame([$video->id => 'cloud'], $this->states($status, 'encoding'));
        $this->assertSame(now()->subMinutes(4)->toIso8601String(), $status['videos']['encoding']['items'][0]['since']);

        $this->record("{$folder}/claim.json", ['startedAt' => now()->subMinutes(20)->toIso8601String(), 'lockTtlSeconds' => 600]);
        $this->assertSame([$video->id => 'cloud_interrupted'], $this->states($this->processing(), 'waiting'));

        $this->record("{$folder}/result.json", ['status' => 'encoded']);
        $this->assertSame([$video->id => 'cloud_finishing'], $this->states($this->processing(), 'waiting'));

        // The cloud gave this one up: it waits for the server like any other.
        $this->record("{$folder}/job.json", ['id' => self::JOB, 'sourceKey' => $video->reviewed_object_key, 'hostOnly' => 'timed out', 'dispatchedAt' => $dispatched]);
        $this->assertSame([$video->id => 'waiting'], $this->states($this->processing(), 'waiting'));
    }

    public function test_silence_means_stopped_only_after_the_wait_the_transcoder_announced(): void
    {
        config(['media.transcoder_silent_after_minutes' => 60]);
        $state = function (array $body): string {
            $this->transcoder($body);

            return $this->processing()['videos']['worker']['state'];
        };
        $ago = fn (int $minutes): string => now()->subMinutes($minutes)->toIso8601String();

        $this->assertSame('working', $state(['updatedAt' => $ago(18)]));
        $this->assertSame('stopped', $state(['updatedAt' => $ago(21)]));
        $this->assertSame('working', $state(['updatedAt' => $ago(59), 'sweepSeconds' => null]));
        $this->assertSame('stopped', $state(['updatedAt' => $ago(61), 'sweepSeconds' => null]));
        $this->assertSame('stopped', $state(['updatedAt' => $ago(6), 'state' => 'running']));
        $this->assertSame(1, $this->processing()['videos']['needs_you']);
    }

    public function test_a_private_chat_is_never_named(): void
    {
        $video = $this->video(['purpose' => MediaPurpose::Chat, 'title' => 'Secret', 'thumbnail_key' => 'thumbnails/a.jpg']);
        Media::factory()->for($this->admin)->create(['purpose' => MediaPurpose::Chat, 'title' => 'Secret', 'mime_type' => 'image/heic']);

        $status = $this->processing();
        $item = $status['videos']['waiting']['items'][0];
        $this->assertSame([$video->id, true, null, null, null], [$item['id'], $item['private'], $item['name'], $item['url'], $item['thumbnail_url']]);
        $this->assertStringNotContainsString('Secret', $this->getJson('/api/admin/media/processing/photos')->assertOk()->assertJsonCount(1, 'data')->content().json_encode($status));
    }

    public function test_a_poll_never_waits_for_storage_and_refreshes_after_the_response(): void
    {
        $finished = $this->video();
        $failed = $this->video();
        $this->record("mappings/{$finished->reviewed_object_key}.json", ['contentId' => 'sha256:'.str_repeat('c', 64)]);
        $this->failure($failed);
        $this->actingAs($this->admin);

        $this->getJson('/api/admin/media/processing')->assertOk()->assertJsonPath('data.videos.read_at', null)->assertJsonPath('data.videos.waiting.total', 2);
        $this->getJson('/api/admin/media/processing')->assertOk()->assertJsonPath('data.videos.waiting.total', 0)
            ->assertJsonPath('data.videos.ready.items.0.id', $finished->id)->assertJsonPath('data.videos.attention.items.0.id', $failed->id);

        // The next read is FRESH_SECONDS away, however often pages ask.
        $this->failure($failed, ['attempts' => 1, 'error' => 'other']);
        $this->getJson('/api/admin/media/processing')->assertOk();
        $this->getJson('/api/admin/media/processing')->assertOk()->assertJsonPath('data.videos.attention.total', 1);
        $this->travel(VideoWorkerRecords::FRESH_SECONDS + 1)->seconds();
        $this->getJson('/api/admin/media/processing')->assertOk();
        $this->getJson('/api/admin/media/processing')->assertOk()->assertJsonPath('data.videos.waiting.items.0.state', 'retrying');
    }

    public function test_a_failed_read_keeps_the_last_records_and_says_so(): void
    {
        $video = $this->video();
        $this->failure($video);
        $this->assertFalse($this->processing()['videos']['read_failed']);
        app(FileStorageService::class)->shouldReceive('listObjects')->andThrow(new \RuntimeException('Access denied'));

        $status = $this->processing();
        $this->assertTrue($status['videos']['read_failed']);
        $this->assertSame([$video->id => 'failed'], $this->states($status, 'attention'));
    }

    public function test_malformed_records_are_ignored(): void
    {
        $video = $this->video();
        $this->hls->put("errors/{$video->reviewed_object_key}.json", 'not json');
        $this->hls->put('status/transcoder.json', '{"updatedAt": 5, "current": "x"}');
        $this->hls->put('cloud-jobs/'.self::JOB.'/job.json', '[]');
        $this->hls->put('cloud-jobs/other/job.json', '{}');

        $status = $this->processing();
        $this->assertFalse($status['videos']['read_failed']);
        $this->assertSame([$video->id => 'waiting'], $this->states($status, 'waiting'));
    }

    public function test_try_again_forgets_the_failure_wakes_the_transcoder_and_is_logged(): void
    {
        config(['media.transcoder_wake_url' => 'http://127.0.0.1:8787/wake']);
        Http::fake();
        $video = $this->video(['derived_lookup_attempts' => 12, 'derived_lookup_alerted_at' => now(), 'hls_checked_at' => now()]);
        $this->failure($video);
        $this->assertSame([$video->id => 'failed'], $this->states($this->processing(), 'attention'));

        $this->postJson("/api/admin/media/{$video->id}/transcode-retry")->assertOk();

        $this->hls->assertMissing("errors/{$video->reviewed_object_key}.json");
        Http::assertSentCount(1);
        $this->assertSame([0, null, null], [$video->refresh()->derived_lookup_attempts, $video->derived_lookup_alerted_at, $video->hls_checked_at]);
        $this->getJson('/api/admin/media/processing')->assertOk()->assertJsonPath('data.videos.waiting.items.0.id', $video->id);
        $this->assertSame($video->id, AuthAuditLog::query()->where('event', 'media_transcode_retried')->firstOrFail()->metadata['media_id']);
    }

    public function test_try_again_makes_a_missing_review_copy_and_refuses_what_is_finished(): void
    {
        Queue::fake();
        config(['queue.default' => 'database']);
        $copying = Media::factory()->for($this->admin)->video()->create();
        $ready = $this->video(['hls_content_id' => 'sha256:'.str_repeat('a', 64)]);
        $this->actingAs($this->admin);

        $this->postJson("/api/admin/media/{$copying->id}/transcode-retry")->assertOk();
        Queue::assertPushed(PrepareVideoForReview::class, fn (PrepareVideoForReview $job): bool => $job->mediaId === $copying->id);
        $this->postJson("/api/admin/media/{$ready->id}/transcode-retry")->assertConflict();
        $this->postJson('/api/admin/media/'.Media::factory()->create()->id.'/transcode-retry')->assertConflict();
    }

    public function test_try_again_changes_nothing_when_storage_refuses(): void
    {
        $video = $this->video(['derived_lookup_attempts' => 12]);
        app(FileStorageService::class)->shouldReceive('deleteFile')->andReturn(false);

        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/transcode-retry")->assertServerError();
        $this->assertSame(12, $video->refresh()->derived_lookup_attempts);
    }

    public function test_photos_missing_a_copy_are_listed_in_pages_and_only_unviewable_ones_need_you(): void
    {
        $photo = fn (array $attributes): Media => Media::factory()->for($this->admin)->create($attributes + ['size_bytes' => 5000, 'thumbnail_key' => fake()->unique()->uuid().'.jpg', 'pdq_hash' => str_repeat('0', 64)]);
        $photo([]);
        $photo(['size_bytes' => 9_000_000, 'mime_type' => 'image/gif']);
        $photo(['size_bytes' => 9_000_000, 'reviewed_display_key' => 'b.jpg']);
        $photo(['mime_type' => 'image/heic', 'display_key' => 'c.jpg']);
        $photo(['thumbnail_key' => null, 'moderation_status' => 'rejected']);
        $heic = $photo(['mime_type' => 'image/HEIC', 'thumbnail_key' => null]);
        $large = $photo(['size_bytes' => 9_000_000]);
        $wide = $photo(['photo_width' => 4000]);
        $small = $photo(['thumbnail_key' => null, 'pdq_hash' => null, 'created_at' => now()->subMinutes(4)]);

        $data = $this->actingAs($this->admin)->getJson('/api/admin/media/processing/photos')->assertOk()->assertJsonPath('meta.next_cursor', null)->json('data');
        $this->assertSame([
            $heic->id => ['display', 'thumbnail'], $large->id => ['display'], $wide->id => ['display'], $small->id => ['thumbnail'],
        ], array_column($data, 'missing', 'id'));
        $this->getJson('/api/admin/media/processing/photos?cursor='.$large->id)->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/admin/media/processing/photos?cursor=-1')->assertUnprocessable();

        $photos = $this->processing()['photos'];
        $this->assertSame([1, 4, null], [$photos['needs_you'], $photos['missing'], $photos['checked_at']]);
        $this->assertSame([1, now()->subMinutes(4)->toIso8601String()], [$photos['duplicates']['waiting'], $photos['duplicates']['oldest_at']]);

        // The storage check ends with display copies.
        $this->getJson('/api/admin/media/thumbnails/scan?kind=thumbnail')->assertOk();
        $this->assertNull($this->processing()['photos']['checked_at']);
        $this->getJson('/api/admin/media/thumbnails/scan?kind=display')->assertOk();
        $this->assertSame(now()->toIso8601String(), $this->processing()['photos']['checked_at']);
    }

    public function test_a_site_without_a_transcoder_has_no_videos_that_need_you(): void
    {
        config(['filesystems.disks.hls.bucket' => null]);
        $this->video(['created_at' => now()->subDays(3), 'derived_lookup_attempts' => 20]);

        $this->assertSame(0, app(VideoQueue::class)->needsYou());
        $this->actingAs($this->admin)->getJson('/api/admin/media/processing')->assertOk()
            ->assertJsonPath('data.videos.configured', false)->assertJsonPath('data.photos.duplicates', null);
    }
}
