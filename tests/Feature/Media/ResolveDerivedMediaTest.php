<?php

namespace Tests\Feature\Media;

use App\Console\Commands\ResolveDerivedMedia;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\HlsService;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * media:resolve-derived reads back worker output (PDQ hashes, HLS content ids
 * and perceptual matches) for finished uploads nobody has opened, so their
 * near-duplicate flags are raised without an admin or viewer visiting them.
 */
class ResolveDerivedMediaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('hls');
        config(['filesystems.disks.hls.bucket' => 'hls-test']);
    }

    public function test_it_resolves_pending_photos_and_videos_and_raises_their_flags(): void
    {
        $owner = User::factory()->approved()->create();
        $photoOriginal = Media::factory()->for($owner)->approved()->create(['pdq_hash' => str_repeat('0', 64)]);
        $photo = Media::factory()->for($owner)->approved()->create();
        $videoOriginal = Media::factory()->for($owner)->video()->approved()->create(['hls_content_id' => 'sha256:aaa']);
        $video = Media::factory()->for($owner)->video()->approved()->create();
        $pending = Media::factory()->for($owner)->create(['upload_status' => 'pending']);

        Storage::disk('hls')->put('image-mappings/'.$photo->playbackObjectKey().'.json', json_encode(['pdqHash' => str_repeat('0', 63).'1']));
        Storage::disk('hls')->put('mappings/'.$video->playbackObjectKey().'.json', json_encode(['contentId' => 'sha256:bbb']));
        Storage::disk('hls')->put('by-id/sha256:bbb/metadata.json', json_encode(['perceptualMatches' => [['contentId' => 'sha256:aaa', 'similarity' => 0.9]]]));

        $this->artisan('media:resolve-derived')
            ->expectsOutputToContain('photos: 1 hashed of 1 checked; videos: 1 resolved of 1 checked')
            ->assertSuccessful();

        $this->assertSame($photoOriginal->id, $photo->fresh()->duplicate_of_media_id);
        $this->assertSame('sha256:bbb', $video->fresh()->hls_content_id);
        $this->assertSame($videoOriginal->id, $video->fresh()->duplicate_of_media_id);
        $this->assertNull($pending->fresh()->pdq_checked_at);
    }

    public function test_it_backfills_perceptual_matches_for_videos_ready_before_they_were_recorded(): void
    {
        $owner = User::factory()->approved()->create();
        $original = Media::factory()->for($owner)->video()->approved()->create([
            'hls_content_id' => 'sha256:aaa', 'hls_similarity_checked_at' => now(),
        ]);
        // Already playable, but its matches were never read.
        $copy = Media::factory()->for($owner)->video()->approved()->create(['hls_content_id' => 'sha256:bbb']);
        Storage::disk('hls')->put('by-id/sha256:bbb/metadata.json', json_encode(['perceptualMatches' => [['contentId' => 'sha256:aaa', 'similarity' => 0.97]]]));

        $this->artisan('media:resolve-derived')
            ->expectsOutputToContain('similar-video matches: 1 read of 1 checked')
            ->assertSuccessful();

        $copy->refresh();
        $this->assertSame(['sha256:aaa'], $copy->hls_similar_content_ids);
        $this->assertNotNull($copy->hls_similarity_checked_at);
        $this->assertSame($original->id, $copy->duplicate_of_media_id);

        // Read once: a later run finds nothing left to backfill.
        $this->artisan('media:resolve-derived')
            ->expectsOutputToContain('similar-video matches: 0 read of 0 checked')
            ->assertSuccessful();
    }

    public function test_a_missing_similarity_record_is_read_again_a_day_later(): void
    {
        $owner = User::factory()->approved()->create();
        $original = Media::factory()->for($owner)->video()->approved()->create([
            'hls_content_id' => 'sha256:aaa', 'hls_similarity_checked_at' => now(), 'hls_similar_content_ids' => [],
        ]);
        $copy = Media::factory()->for($owner)->video()->approved()->create(['hls_content_id' => 'sha256:bbb']);

        // No metadata yet: read, and recorded as unknown, not "no matches".
        $this->artisan('media:resolve-derived')->expectsOutputToContain('similar-video matches: 1 read of 1 checked')->assertSuccessful();
        $this->assertNull($copy->fresh()->hls_similar_content_ids);
        $this->assertNotNull($copy->fresh()->hls_similarity_checked_at);

        // Not re-read within the day, however often the schedule runs.
        Storage::disk('hls')->put('by-id/sha256:bbb/metadata.json', json_encode(['perceptualMatches' => [['contentId' => 'sha256:aaa', 'similarity' => 0.95]]]));
        $this->artisan('media:resolve-derived')->expectsOutputToContain('similar-video matches: 0 read of 0 checked')->assertSuccessful();

        $this->travel(25)->hours();
        $this->artisan('media:resolve-derived')->expectsOutputToContain('similar-video matches: 1 read of 1 checked')->assertSuccessful();
        $this->assertSame(['sha256:aaa'], $copy->fresh()->hls_similar_content_ids);
        $this->assertSame($original->id, $copy->fresh()->duplicate_of_media_id);

        // A known result (even an empty one) is not read again.
        $this->travel(25)->hours();
        $this->artisan('media:resolve-derived')->expectsOutputToContain('similar-video matches: 0 read of 0 checked')->assertSuccessful();
    }

    public function test_a_rejected_video_is_never_resolved_back(): void
    {
        $owner = User::factory()->approved()->create();
        // Rejection cleared its content id; the transcoder's mapping for the
        // original is still in the bucket.
        $rejected = Media::factory()->for($owner)->video()->create([
            'upload_status' => 'ready', 'moderation_status' => 'rejected',
        ]);
        Storage::disk('hls')->put('mappings/'.$rejected->playbackObjectKey().'.json', json_encode(['contentId' => 'sha256:rej']));

        $this->artisan('media:resolve-derived')
            ->expectsOutputToContain('videos: 0 resolved of 0 checked')
            ->assertSuccessful();

        $this->assertNull($rejected->fresh()->hls_content_id);
        $this->assertNull($rejected->fresh()->hls_checked_at);
    }

    public function test_it_checks_a_bounded_batch_least_recently_checked_first(): void
    {
        $owner = User::factory()->approved()->create();
        $recent = Media::factory()->for($owner)->approved()->create(['pdq_checked_at' => now()->subMinutes(10)]);
        $older = Media::factory()->for($owner)->approved()->create(['pdq_checked_at' => now()->subHour()]);
        $never = Media::factory()->for($owner)->approved()->create();

        $this->artisan('media:resolve-derived', ['--limit' => 2])
            ->expectsOutputToContain('photos: 0 hashed of 2 checked')
            ->assertSuccessful();

        $this->assertNotNull($never->fresh()->pdq_checked_at);
        $this->assertTrue($older->fresh()->pdq_checked_at->gt(now()->subMinute()));
        $this->assertTrue($recent->fresh()->pdq_checked_at->lt(now()->subMinutes(5)));
    }

    public function test_rows_whose_lookups_keep_failing_rotate_out_of_the_next_batch(): void
    {
        $owner = User::factory()->approved()->create();
        $first = Media::factory()->for($owner)->video()->approved()->create(['hls_content_id' => 'sha256:first']);
        $second = Media::factory()->for($owner)->video()->approved()->create(['hls_content_id' => 'sha256:second']);
        // Every read fails without advancing the row's own checked timestamp.
        $attempted = [];
        $this->partialMock(HlsService::class, function ($mock) use (&$attempted): void {
            $mock->shouldReceive('backfillPerceptualMatches')->andReturnUsing(function (Media $video) use (&$attempted): bool {
                $attempted[] = $video->id;

                return false;
            });
        });

        foreach (range(1, 3) as $run) {
            $this->artisan('media:resolve-derived', ['--limit' => 1])->assertSuccessful();
            $this->travel(1)->minutes();
        }

        $this->assertSame([$first->id, $second->id, $first->id], $attempted);
        $this->assertNull($first->fresh()->hls_similarity_checked_at);
    }

    public function test_a_row_that_never_resolves_is_raised_once_and_a_resolved_step_resets_it(): void
    {
        Exceptions::fake();
        $owner = User::factory()->approved()->create();
        $video = Media::factory()->for($owner)->video()->approved()->create(['created_at' => now()->subDays(2)]);
        $fresh = Media::factory()->for($owner)->video()->approved()->create();

        // No mapping is ever written: the transcoder never produced output.
        foreach (range(1, ResolveDerivedMedia::STUCK_AFTER_ATTEMPTS - 1) as $run) {
            $this->artisan('media:resolve-derived')->assertSuccessful();
            $this->travel(3)->minutes();
        }
        Exceptions::assertNothingReported();

        $this->artisan('media:resolve-derived')->expectsOutputToContain('still unresolved')->assertSuccessful();
        $this->travel(3)->minutes();
        $this->artisan('media:resolve-derived')->assertSuccessful();

        // Once, and only for the row uploaded long enough ago.
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $e): bool => str_ends_with($e->getMessage(), ": video content id {$video->id}."));
        $this->assertNotNull($video->fresh()->derived_lookup_alerted_at);
        $this->assertNull($fresh->fresh()->derived_lookup_alerted_at);

        // The output appears: the step resolves and the count starts over.
        $this->travel(3)->minutes();
        Storage::disk('hls')->put('mappings/'.$video->playbackObjectKey().'.json', json_encode(['contentId' => 'sha256:late']));
        $this->artisan('media:resolve-derived')->assertSuccessful();
        $this->assertSame(0, $video->fresh()->derived_lookup_attempts);
        $this->assertNull($video->fresh()->derived_lookup_alerted_at);
    }

    public function test_a_video_awaiting_review_without_a_copy_the_transcoder_reads_is_not_stuck(): void
    {
        Exceptions::fake();
        // The transcoder reads only review copies, and none was made yet: its
        // output cannot appear before the copy exists.
        config(['media.reviewed_key_prefix' => 'videos']);
        $owner = User::factory()->approved()->create();
        $awaiting = Media::factory()->for($owner)->video()->create(['created_at' => now()->subDays(2)]);
        $prepared = Media::factory()->for($owner)->video()->create([
            'created_at' => now()->subDays(2), 'reviewed_object_key' => 'videos/prepared.mp4',
        ]);

        foreach (range(1, ResolveDerivedMedia::STUCK_AFTER_ATTEMPTS) as $run) {
            $this->artisan('media:resolve-derived')->assertSuccessful();
            $this->travel(3)->minutes();
        }

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (\RuntimeException $e): bool => str_ends_with($e->getMessage(), ": video content id {$prepared->id}."));
        $this->assertSame(0, $awaiting->fresh()->derived_lookup_attempts);
        $this->assertNull($awaiting->fresh()->derived_lookup_alerted_at);
        $this->assertNotNull($awaiting->fresh()->derived_lookup_attempted_at);
    }

    public function test_photos_are_skipped_without_a_pdq_bucket(): void
    {
        config(['media.pdq_disk' => 'pdq-unset', 'filesystems.disks.pdq-unset' => ['driver' => 'local', 'root' => sys_get_temp_dir()]]);
        Media::factory()->approved()->create();

        $this->artisan('media:resolve-derived')
            ->expectsOutputToContain('photos: 0 hashed of 0 checked')
            ->assertSuccessful();
    }

    public function test_videos_are_skipped_without_an_hls_bucket(): void
    {
        config(['filesystems.disks.hls.bucket' => null]);
        Media::factory()->video()->approved()->create();

        $this->artisan('media:resolve-derived')
            ->expectsOutputToContain('videos: 0 resolved of 0 checked')
            ->assertSuccessful();
    }

    public function test_it_is_scheduled(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($event): bool => str_contains((string) $event->command, 'media:resolve-derived'));

        $this->assertCount(1, $events);
        $this->assertSame('*/5 * * * *', $events->first()->expression);
    }
}
