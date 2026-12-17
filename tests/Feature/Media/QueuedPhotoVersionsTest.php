<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\ModerationStatus;
use App\Jobs\GroupReviewedPhotos;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaModerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class QueuedPhotoVersionsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        $this->admin = User::factory()->admin()->create(['id' => 100]);
        $this->owner = User::factory()->approved()->create();
        config(['queue.default' => 'database', 'instance.modules.events' => true]);
    }

    /** @return array<string, mixed> */
    private function reviewed(string $bytes = 'same'): array
    {
        $key = 'reviewed/'.Str::ulid().'.jpg';
        Storage::disk('photos')->put($key, $bytes);

        return ['reviewed_object_key' => $key, 'size_bytes' => strlen($bytes), 'announce_on_approval' => false];
    }

    /** Exercise Laravel's actual unique lock, middleware and continuation. */
    private function runPass(): void
    {
        $job = Queue::connection('database')->pop();
        $this->assertNotNull($job);
        $this->assertSame(GroupReviewedPhotos::class, $job->resolveName());
        $job->fire();
        $this->assertTrue($job->isDeleted());
    }

    public function test_review_commits_before_dispatch_and_two_uploaders_group_without_cron(): void
    {
        $first = Media::factory()->for($this->owner)->create($this->reviewed());
        $other = Media::factory()->for(User::factory()->approved())->create($this->reviewed());
        $review = app(MediaModerationService::class);

        DB::beginTransaction();
        $this->assertTrue($review->approve($first, $this->admin));
        $this->assertDatabaseCount('jobs', 0);
        DB::rollBack();
        $this->assertDatabaseCount('jobs', 0);

        DB::transaction(function () use ($first, $review, $other): void {
            $this->assertTrue($review->approve($first->refresh(), $this->admin));
            $this->assertTrue($review->approve($other, null));
            $this->assertDatabaseCount('jobs', 0);
        });
        $this->assertDatabaseCount('jobs', 2);
        $this->assertNull($first->refresh()->version_attempted_at);
        $this->runPass();
        $this->assertSame(hash('sha256', 'same'), $first->refresh()->version_sha256);
        $this->assertNull($other->refresh()->version_sha256);
        $this->runPass();
        $this->assertSame($first->ulid, $other->refresh()->version_group_ulid);
        $this->assertDatabaseCount('jobs', 0);
    }

    public static function destinations(): array
    {
        return [['profile'], ['event']];
    }

    #[DataProvider('destinations')]
    public function test_bulk_submit_coalesces_and_drains_in_bounded_passes(string $kind): void
    {
        $batch = (string) Str::uuid();
        $items = collect(range(1, GroupReviewedPhotos::LIMIT + 1))->map(fn () => Media::factory()
            ->for($this->owner)->approved()->unsubmitted()->create($this->reviewed() + [
                'upload_batch' => $batch, 'moderated_by_user_id' => $this->admin->id, 'file_hash' => bin2hex(random_bytes(32)),
            ]));
        $this->assertDatabaseCount('jobs', 0);
        $destination = ['kind' => $kind];
        $privacy = [];
        if ($kind === 'event') {
            $destination['ulid'] = Event::create(['name' => 'Wedding', 'timezone' => 'UTC', 'visibility' => 'everyone'])->ulid;
        } else {
            $privacy = ['audience' => 'everyone', 'discoverable' => true, 'announce' => false];
        }
        foreach ($items->chunk(10) as $chunk) {
            $this->actingAs($this->owner)->postJson('/api/uploads/commit', [
                'request_id' => (string) Str::uuid(), 'upload_batch' => $batch,
                'destination' => $destination, 'media_ulids' => $chunk->pluck('ulid')->all(), ...$privacy,
            ])->assertOk();
        }
        $this->assertDatabaseCount('jobs', 1);
        $this->assertSame(0, Media::whereNotNull('version_attempted_at')->count());
        $this->runPass();
        $this->assertSame(GroupReviewedPhotos::LIMIT, Media::whereNotNull('version_group_ulid')->count());
        $this->assertDatabaseCount('jobs', 1);
        $this->runPass();
        $this->assertSame($items->count(), Media::whereNotNull('version_group_ulid')->count());
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_worker_rechecks_visibility_and_verifies_only_the_current_reviewed_snapshot(): void
    {
        $photos = Media::factory()->for($this->owner)->approved();
        $hidden = $photos->unlisted()->create($this->reviewed());
        $private = $photos->audience(Audience::Followers)->create($this->reviewed());
        $photos->video()->create($this->reviewed());
        $this->assertDatabaseCount('jobs', 0);
        $hidden->update(['discoverable' => true]);
        $this->assertDatabaseCount('jobs', 1);
        $hidden->update(['discoverable' => false]);
        $pending = $photos->create($this->reviewed());
        $pending->forceFill(['moderation_status' => ModerationStatus::Pending])->save();
        $replaced = $photos->create($this->reviewed());
        $replaced->forceFill($this->reviewed('next'))->save();
        $this->assertDatabaseCount('jobs', 1);
        $this->runPass();
        $this->assertNull($hidden->refresh()->version_attempted_at);
        $this->assertNull($private->refresh()->version_attempted_at);
        $this->assertNull($pending->refresh()->version_attempted_at);
        $this->assertSame(hash('sha256', 'next'), $replaced->refresh()->version_sha256);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_concurrent_sweep_cannot_claim_the_same_read_and_a_privacy_change_prevents_grouping(): void
    {
        $media = Media::factory()->for($this->owner)->approved()->create($this->reviewed());
        $this->partialMock(FileStorageService::class)->shouldReceive('readStream')->once()->andReturnUsing(
            function (string $disk, string $key) use ($media) {
                $this->artisan('media:group-photo-versions')->expectsOutput('Grouped 0 photo(s).')->assertSuccessful();
                $media->update(['discoverable' => false]);

                return Storage::disk($disk)->readStream($key);
            }
        );
        $this->runPass();
        $this->assertSame(hash('sha256', 'same'), $media->refresh()->version_sha256);
        $this->assertNull($media->version_group_ulid);
        $media->update(['discoverable' => true]);
        $this->assertSame($media->ulid, $media->refresh()->version_group_ulid);
        $this->assertDatabaseCount('jobs', 0);
    }

    public function test_a_failed_read_is_left_for_the_scheduled_retry(): void
    {
        $media = Media::factory()->for($this->owner)->approved()->create([
            'reviewed_object_key' => 'reviewed/late.jpg', 'size_bytes' => 4, 'announce_on_approval' => false,
        ]);
        $this->runPass();
        $this->assertDatabaseCount('jobs', 0);
        $this->assertNotNull($media->refresh()->version_attempted_at);
        Storage::disk('photos')->put($media->reviewed_object_key, 'late');
        $this->artisan('media:group-photo-versions')->expectsOutput('Grouped 0 photo(s).')->assertSuccessful();
        $this->travel(61)->minutes();
        $this->artisan('media:group-photo-versions')->expectsOutput('Grouped 1 photo(s).')->assertSuccessful();
        $this->assertSame($media->ulid, $media->refresh()->version_group_ulid);
    }
}
