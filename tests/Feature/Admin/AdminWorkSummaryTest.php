<?php

namespace Tests\Feature\Admin;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Enums\ReportStatus;
use App\Models\Event;
use App\Models\Media;
use App\Models\Post;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AdminWorkSummaryTest extends TestCase
{
    use RefreshDatabase;

    private const ALL_ON = ['instance.modules.events' => true, 'instance.modules.stories' => true, 'instance.modules.feed' => true];

    private User $admin;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
            $mock->shouldReceive('getSignedDownloadUrl')->andReturn('https://storage.example.test/original');
        });
        $this->admin = User::factory()->admin()->create();
        // Every row below belongs to an approved account, so only the accounts
        // made pending on purpose wait for approval.
        $this->owner = User::factory()->approved()->create();
    }

    /** @return array<string, array<string, mixed>> */
    private function summary(): array
    {
        $response = $this->actingAs($this->admin)->getJson('/api/admin/work-summary')->assertOk()->assertJsonPath('success', true);

        return collect($response->json('data.queues'))->keyBy('key')->all();
    }

    private function total(TestResponse $queue): int
    {
        return (int) $queue->assertOk()->json('meta.total');
    }

    private function seedWork(): void
    {
        // Accounts: two wait (a disabled one still waits); a deleted one does not.
        User::factory()->pendingApproval()->create();
        User::factory()->pendingApproval()->disabled()->create();
        User::factory()->pendingApproval()->create()->delete();

        // Uploads: two finished photos wait; an unfinished upload, a video
        // without its review copy, and reviewed media do not.
        Media::factory()->for($this->owner)->count(2)->create();
        Media::factory()->for($this->owner)->pendingUpload()->create();
        Media::factory()->for($this->owner)->video()->create();
        Media::factory()->for($this->owner)->approved()->create();
        Media::factory()->for($this->owner)->rejected()->create();

        // One finished Event upload waits in both queues; an unfinished one in neither.
        $event = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $eventMedia = ['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'discoverable' => false, 'size_bytes' => 8];
        Media::factory()->for($this->owner)->create($eventMedia);
        Media::factory()->for($this->owner)->pendingUpload()->create($eventMedia);
        Media::factory()->for($this->owner)->approved()->create($eventMedia);

        foreach ([ReportStatus::Open, ReportStatus::Open, ReportStatus::Resolved] as $status) {
            $reporter = User::factory()->approved()->create();
            Report::factory()->targeting($this->owner)->create(['reporter_user_id' => $reporter->id, 'status' => $status]);
        }

        Story::factory()->for($this->owner)->create();
        Story::factory()->for($this->owner)->approved()->create();

        Post::factory()->for($this->owner)->count(3)->create();
        Post::factory()->for($this->owner)->approved()->create();
    }

    public function test_each_count_matches_its_queue_and_unfinished_uploads_are_excluded(): void
    {
        config(self::ALL_ON);
        $this->seedWork();

        $queues = $this->summary();
        $this->assertSame(['accounts', 'media', 'event_media', 'reports', 'stories', 'posts'], array_keys($queues));
        $this->assertSame(
            ['accounts' => 2, 'media' => 3, 'event_media' => 1, 'reports' => 2, 'stories' => 1, 'posts' => 3],
            array_map(fn (array $queue): int => $queue['count'], $queues),
        );

        // Each count is what its queue lists, opened with the summary's filters.
        $this->assertSame($queues['accounts']['count'], $this->total($this->getJson('/api/admin/users?status=pending')));
        $this->getJson('/api/admin/users')->assertJsonPath('counts.pending', $queues['accounts']['count']);
        $this->assertSame($queues['media']['count'], $this->total($this->getJson('/api/admin/media?status=pending')));
        $this->assertSame($queues['event_media']['count'], $this->total($this->getJson('/api/events/media?review=1')));
        $this->getJson('/api/events/settings')->assertOk()->assertJsonPath('data.pending_review_count', $queues['event_media']['count']);
        $this->assertSame($queues['reports']['count'], $this->total($this->getJson('/api/admin/reports')));
        $this->assertSame($queues['stories']['count'], $this->total($this->getJson('/api/admin/stories?status=pending')));
        $this->assertSame($queues['posts']['count'], $this->total($this->getJson('/api/admin/posts?status=pending')));

        // The links open those same filters.
        $this->assertSame('/admin/users?status=pending', $queues['accounts']['url']);
        $this->assertSame('/admin/media', $queues['media']['url']);
        $this->assertSame('/events?review=1', $queues['event_media']['url']);
        $this->assertSame('/admin/reports', $queues['reports']['url']);
        $this->assertSame('/admin/stories', $queues['stories']['url']);
        $this->assertSame('/admin/posts', $queues['posts']['url']);
        foreach ($queues as $queue) {
            $this->get($queue['url'])->assertOk();
        }

        $this->assertSame('media', $queues['event_media']['part_of']);
        $this->assertNull($queues['media']['part_of']);
        $this->assertSame('Accounts waiting for approval', $queues['accounts']['label']);
        $this->assertSame('2 accounts waiting for approval', $queues['accounts']['sentence']);
        $this->assertSame('1 story waiting for review', $queues['stories']['sentence']);
        $this->assertSame('1 Event upload waiting for review', $queues['event_media']['sentence']);
        $this->assertStringContainsString('Event uploads included', $queues['media']['detail']);

        $this->getJson('/api/admin/work-summary')->assertJsonPath('data.hidden', []);
    }

    public function test_a_video_counts_once_its_review_copy_exists(): void
    {
        $video = Media::factory()->for($this->owner)->video()->create();
        $this->assertSame(0, $this->summary()['media']['count']);

        $video->forceFill(['reviewed_object_key' => 'videos/0/copy.mp4'])->save();
        $this->assertSame(1, $this->summary()['media']['count']);
        $this->assertSame(1, $this->total($this->getJson('/api/admin/media?status=pending')));
    }

    public function test_queues_whose_feature_is_off_are_named_instead_of_counted(): void
    {
        config(['instance.modules.events' => false, 'instance.modules.stories' => false, 'instance.modules.feed' => false]);
        $this->seedWork();

        $response = $this->actingAs($this->admin)->getJson('/api/admin/work-summary')->assertOk();
        $this->assertSame(['accounts', 'media', 'reports'], array_column($response->json('data.queues'), 'key'));
        $this->assertSame('Profile and gallery uploads. Unfinished uploads aren’t counted.', $response->json('data.queues.1.detail'));
        $response->assertJsonPath('data.hidden', [
            ['key' => 'event_media', 'name' => 'Event upload review', 'feature' => 'events', 'feature_label' => 'Events',
                'message' => 'Event upload review isn’t shown because Events is off.'],
            ['key' => 'stories', 'name' => 'Story review', 'feature' => 'stories', 'feature_label' => 'Stories',
                'message' => 'Story review isn’t shown because Stories is off.'],
            ['key' => 'posts', 'name' => 'Posts review', 'feature' => 'feed', 'feature_label' => 'Activity feed',
                'message' => 'Posts review isn’t shown because Activity feed is off.'],
        ]);
    }

    public function test_each_feature_hides_only_its_own_queue(): void
    {
        foreach (['events' => 'event_media', 'stories' => 'stories', 'feed' => 'posts'] as $feature => $key) {
            config([...self::ALL_ON, "instance.modules.{$feature}" => false]);
            $this->app->forgetScopedInstances();

            $response = $this->actingAs($this->admin)->getJson('/api/admin/work-summary')->assertOk();
            $this->assertNotContains($key, array_column($response->json('data.queues'), 'key'));
            $this->assertCount(5, $response->json('data.queues'));
            $this->assertSame([$key], array_column($response->json('data.hidden'), 'key'));
        }
    }

    public function test_every_queue_is_empty_when_nothing_waits(): void
    {
        config(self::ALL_ON);
        Media::factory()->for($this->owner)->approved()->create();
        Media::factory()->for($this->owner)->pendingUpload()->create();

        $queues = $this->summary();
        $this->assertCount(6, $queues);
        foreach ($queues as $queue) {
            $this->assertSame(0, $queue['count']);
        }
        $this->assertSame('0 open reports', $queues['reports']['sentence']);
    }

    public function test_only_approved_active_admins_can_read_it(): void
    {
        $this->getJson('/api/admin/work-summary')->assertUnauthorized();

        $this->actingAs($this->owner)->getJson('/api/admin/work-summary')->assertForbidden();
        $this->actingAs(User::factory()->admin()->pendingApproval()->create())->getJson('/api/admin/work-summary')->assertForbidden();
        $this->actingAs(User::factory()->admin()->disabled()->create())->getJson('/api/admin/work-summary')->assertForbidden();
    }

    public function test_it_is_read_only(): void
    {
        $this->actingAs($this->admin)->postJson('/api/admin/work-summary')->assertMethodNotAllowed();
        $pending = Media::factory()->for($this->owner)->create();

        $this->getJson('/api/admin/work-summary')->assertOk();
        $this->assertSame(ModerationStatus::Pending, $pending->fresh()->moderation_status);
    }
}
