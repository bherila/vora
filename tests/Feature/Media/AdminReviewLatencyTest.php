<?php

namespace Tests\Feature\Media;

use App\Jobs\RefreshMediaProcessingResults;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\HlsService;
use App\Services\Media\MediaProcessingRefresh;
use App\Support\RateLimits;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The review queue and moderation actions answer from cached state and never
 * wait on the results bucket; worker results are read by a bounded,
 * coalesced background refresh. A video is listed (and its stream looked up)
 * once its review copy exists.
 */
class AdminReviewLatencyTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['media.reviewed_key_prefix' => 'videos', 'filesystems.disks.hls.bucket' => 'hls-test']);
        $this->admin = User::factory()->admin()->create(['id' => 1]);
        Storage::fake('s3');
        Storage::fake('photos');
        Storage::fake('hls');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
            $mock->shouldReceive('getSignedDownloadUrl')->andReturn('https://storage.example.test/download');
        });
    }

    /** A video awaiting review; its review copy exists unless $reviewedKey is false. */
    private function pendingVideo(User $owner, string|false|null $reviewedKey = null): Media
    {
        $reviewedKey = $reviewedKey === false ? null : ($reviewedKey ?? 'videos/'.$owner->id.'/'.Str::ulid().'.mp4');
        $video = Media::factory()->for($owner)->video()->create([
            'upload_status' => 'ready',
            'reviewed_object_key' => $reviewedKey,
        ]);
        Storage::disk('s3')->put($video->object_key, 'original bytes');
        if ($reviewedKey !== null) {
            Storage::disk('s3')->put($reviewedKey, 'original bytes');
        }

        return $video;
    }

    private function mapped(Media $video, string $contentId): void
    {
        Storage::disk('hls')->put('mappings/'.$video->playbackObjectKey().'.json', json_encode(['contentId' => $contentId]));
    }

    /** @return list<int> */
    private function processingState(Media ...$videos): array
    {
        $query = implode('&', array_map(fn (Media $v): string => 'ids[]='.$v->id, $videos));

        return $this->actingAs($this->admin)->getJson('/api/admin/media/processing-state?'.$query)
            ->assertOk()->json('data');
    }

    public function test_a_cold_page_reads_no_mapping_and_queues_one_bounded_refresh(): void
    {
        Bus::fake();
        $owner = User::factory()->approved()->create();
        $videos = collect(range(1, 24))->map(fn (): Media => $this->pendingVideo($owner));

        $response = $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk();

        $response->assertJsonCount(24, 'data');
        $this->assertSame(['processing'], collect($response->json('data'))->pluck('video.status')->unique()->values()->all());
        // Nothing was looked up while the page was built.
        foreach ($videos as $video) {
            $this->assertNull($video->fresh()->hls_checked_at);
        }
        $this->assertEqualsCanonicalizing($videos->pluck('id')->all(), $response->json('refreshing'));
        Bus::assertDispatchedTimes(RefreshMediaProcessingResults::class, 1);

        // Reloading the page (or another administrator opening it) while that
        // refresh is recent dispatches nothing more, but still tells the page
        // which rows to poll for the running refresh's results.
        $reloaded = $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk();
        $this->assertEqualsCanonicalizing($videos->pluck('id')->all(), $reloaded->json('refreshing'));
        Bus::assertDispatchedTimes(RefreshMediaProcessingResults::class, 1);
    }

    public function test_a_refresh_is_capped(): void
    {
        Bus::fake();
        $owner = User::factory()->approved()->create();
        $videos = collect(range(1, MediaProcessingRefresh::MAX_PER_REFRESH + 5))->map(fn (): Media => $this->pendingVideo($owner));

        $queued = app(MediaProcessingRefresh::class)->queue($videos);

        $this->assertCount(MediaProcessingRefresh::MAX_PER_REFRESH, $queued);
    }

    public function test_refresh_jobs_are_capped_across_pages_and_administrators(): void
    {
        Bus::fake();
        $owner = User::factory()->approved()->create();
        $refresh = app(MediaProcessingRefresh::class);
        foreach (range(1, MediaProcessingRefresh::MAX_JOBS_PER_MINUTE) as $page) {
            $this->assertCount(1, $refresh->queue([$this->pendingVideo($owner)]));
        }

        // Over the budget: nothing is dispatched and the row is not held back
        // from a later page.
        $late = $this->pendingVideo($owner);
        $this->assertSame([], $refresh->queue([$late]));
        Bus::assertDispatchedTimes(RefreshMediaProcessingResults::class, MediaProcessingRefresh::MAX_JOBS_PER_MINUTE);

        $this->travel(61)->seconds();
        $this->assertSame([$late->id], $refresh->queue([$late]));
    }

    public function test_reaching_the_refresh_job_budget_is_logged_once_a_minute(): void
    {
        Bus::fake();
        $logged = 0;
        Log::listen(function (MessageLogged $entry) use (&$logged): void {
            $logged += $entry->message === 'Media processing refresh job budget reached' ? 1 : 0;
        });
        $owner = User::factory()->approved()->create();
        $refresh = app(MediaProcessingRefresh::class);
        foreach (range(1, MediaProcessingRefresh::MAX_JOBS_PER_MINUTE + 3) as $page) {
            $refresh->queue([$this->pendingVideo($owner)]);
        }

        $this->assertSame(1, $logged);
    }

    public function test_the_review_queue_is_throttled_per_administrator(): void
    {
        Bus::fake();
        foreach (range(1, RateLimits::ADMIN_MEDIA_REVIEW_PER_MINUTE) as $request) {
            $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk();
        }
        $logged = [];
        Log::listen(function (MessageLogged $entry) use (&$logged): void {
            if ($entry->message === 'Admin media review rate limit reached') {
                $logged[] = $entry->context;
            }
        });
        $this->actingAs($this->admin)->getJson('/api/admin/media/processing-state?ids[]=1')->assertTooManyRequests()->assertHeader('Retry-After');
        $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertTooManyRequests();

        // Logged once a minute per administrator, however often they are refused.
        $this->assertCount(1, $logged);
        $this->assertSame($this->admin->id, $logged[0]['user_id']);
    }

    public function test_a_video_awaiting_its_review_copy_is_neither_listed_nor_looked_up(): void
    {
        // The transcoder reads only review copies: an output mapped for the
        // original (older installations) is never used for a pending video.
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner, reviewedKey: false);
        $this->mapped($video, 'sha256:original');

        $response = $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk()
            ->assertJsonPath('preparing_videos', 1)
            ->assertJsonPath('refreshing', []);
        $this->assertSame([], $response->json('data'));

        $this->assertFalse(app(HlsService::class)->ensureResolved($video->fresh()));
        $this->assertNull($video->fresh()->hls_checked_at);
        $this->assertSame('processing', $this->processingState($video)[0]['video']['status']);
    }

    public function test_a_prepared_copy_is_discovered(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner, reviewedKey: 'videos/prepared.mp4');
        $this->mapped($video, 'sha256:prepared');

        $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk();

        $this->assertSame('ready', $this->processingState($video)[0]['video']['status']);
    }

    public function test_missing_output_stays_processing_and_is_retried_later(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);

        $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk();
        $this->assertSame('processing', $this->processingState($video)[0]['video']['status']);
        $this->assertTrue($this->processingState($video)[0]['pending']);
        $this->assertNotNull($video->fresh()->hls_checked_at);

        // Unknown is not "never": once the output lands, a later page finds it.
        $this->mapped($video, 'sha256:late');
        $this->travel(5)->minutes();
        $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk()
            ->assertJsonPath('refreshing', [$video->id]);
        $this->assertSame('ready', $this->processingState($video)[0]['video']['status']);
        $this->assertFalse($this->processingState($video)[0]['pending']);
    }

    public function test_an_unhashed_photo_stays_pending_in_its_processing_state(): void
    {
        $owner = User::factory()->approved()->create();
        $photo = Media::factory()->for($owner)->create(['upload_status' => 'ready']);

        $state = $this->actingAs($this->admin)->getJson('/api/admin/media/processing-state?ids[]='.$photo->id)->assertOk()->json('data.0');
        $this->assertTrue($state['pending']);
        $this->assertNull($state['video']);

        $photo->forceFill(['pdq_hash' => str_repeat('0', 64)])->save();
        $this->assertFalse($this->actingAs($this->admin)->getJson('/api/admin/media/processing-state?ids[]='.$photo->id)->json('data.0.pending'));
    }

    public function test_cached_ready_videos_are_not_refreshed(): void
    {
        Bus::fake();
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);
        $video->forceFill(['hls_content_id' => 'sha256:ready'])->save();

        $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk()
            ->assertJsonPath('data.0.video.status', 'ready')
            ->assertJsonPath('refreshing', []);
        Bus::assertNothingDispatched();
    }

    public function test_moderation_answers_without_reading_the_new_stream(): void
    {
        Bus::fake();
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);
        // The published copy's output already exists; the response must not wait to find it.
        Storage::disk('hls')->put('mappings/videos/'.$owner->id.'/'.$video->ulid.'.mp4.json', json_encode(['contentId' => 'sha256:x']));

        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'approve', 'review_version' => $video->reviewVersion()])
            ->assertOk()
            ->assertJsonPath('data.moderation_status', 'approved')
            ->assertJsonPath('data.video.status', 'processing')
            ->assertJsonPath('data.refreshing', true);

        $this->assertNull($video->fresh()->hls_checked_at);
        Bus::assertDispatched(RefreshMediaProcessingResults::class, fn ($job): bool => $job->mediaIds === [$video->id]);
    }

    public function test_a_lookup_that_finishes_after_rejection_is_discarded(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);
        $this->mapped($video, 'sha256:late');

        // The row is rejected while the lookup is in flight (the instance the
        // refresh holds was loaded before).
        $stale = Media::query()->findOrFail($video->id);
        $this->actingAs($this->admin)->postJson("/api/admin/media/{$video->id}/moderate", ['action' => 'reject'])->assertOk();

        $this->assertFalse(app(HlsService::class)->ensureResolved($stale));
        $this->assertNull($video->fresh()->hls_content_id);
        $this->assertNull($stale->hls_content_id);
    }

    public function test_a_lookup_for_a_replaced_review_copy_is_discarded(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner, reviewedKey: 'videos/old.mp4');
        $this->mapped($video, 'sha256:old');
        $stale = Media::query()->findOrFail($video->id);
        $video->forceFill(['reviewed_object_key' => 'videos/new.mp4'])->save();

        $this->assertFalse(app(HlsService::class)->ensureResolved($stale));
        $this->assertNull($video->fresh()->hls_content_id);
    }

    public function test_processing_state_is_admin_only_and_bounded(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->pendingVideo($owner);

        $this->actingAs($owner)->getJson('/api/admin/media/processing-state?ids[]='.$video->id)->assertForbidden();
        $tooMany = implode('&', array_map(fn (int $i): string => 'ids[]='.$i, range(1, MediaProcessingRefresh::MAX_PER_REFRESH + 1)));
        $this->actingAs($this->admin)->getJson('/api/admin/media/processing-state?'.$tooMany)->assertUnprocessable();
    }

    public function test_load_more_by_offset_does_not_skip_rows_after_in_place_moderation(): void
    {
        Bus::fake();
        config(['media.page_size' => 2]);
        $owner = User::factory()->approved()->create();
        $videos = collect(range(1, 4))->map(fn (): Media => $this->pendingVideo($owner));

        $first = $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->json('data');
        $this->assertCount(2, $first);
        // One shown row is rejected in place; the client holds one row now.
        $this->actingAs($this->admin)->postJson('/api/admin/media/'.$first[0]['id'].'/moderate', ['action' => 'reject'])->assertOk();

        $more = $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending&offset=1')
            ->assertOk()->assertJsonPath('meta.has_more', false)->json('data');

        $seen = array_merge([$first[1]['id']], array_column($more, 'id'));
        $this->assertEqualsCanonicalizing($videos->pluck('id')->reject(fn (int $id): bool => $id === $first[0]['id'])->values()->all(), $seen);
    }
}
