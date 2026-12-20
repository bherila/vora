<?php

namespace Tests\Feature\Admin;

use App\Enums\MediaPurpose;
use App\Enums\ReportStatus;
use App\Http\Controllers\Admin\AdminWorkQueueController;
use App\Models\Event;
use App\Models\Media;
use App\Models\Post;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\TestCase;

class AdminWorkQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_active_approved_administrators_reach_the_summary(): void
    {
        User::factory()->admin()->create(['id' => 1]);
        foreach ([
            User::factory()->approved()->create(),
            User::factory()->admin()->disabled()->create(),
            User::factory()->admin()->create(['approved_at' => null]),
        ] as $user) {
            $this->actingAs($user)->getJson('/admin/work-queue')->assertForbidden();
        }
    }

    public function test_counts_match_the_filtered_lists_and_omit_unfinished_copies(): void
    {
        $admin = User::factory()->admin()->create(['id' => 1]);
        User::factory()->create(['approved_at' => null]);
        User::factory()->create(['approved_at' => null])->delete();
        User::factory()->disabled()->create(['approved_at' => null]);
        User::factory()->banned()->create(['approved_at' => null]);
        User::factory()->create(['approved_at' => null, 'deactivated_at' => now()]);
        $this->partialMock(FileStorageService::class)->shouldReceive('getSignedViewUrl', 'getSignedDownloadUrl')->andReturn('https://storage.example.test/review');
        $photo = Media::factory()->for($admin)->create();
        Media::factory()->for($admin)->approved()->create();
        Media::factory()->for($admin)->pendingUpload()->create();
        Media::factory()->for($admin)->video()->create();
        Media::factory()->for($admin)->video()->preparedForReview()->create();
        Media::factory()->for($admin)->create(['live_object_key' => 'video.mov', 'live_disk' => 's3', 'live_size_bytes' => 1024, 'live_mime_type' => 'video/quicktime']);
        // An owner asked for review of media an admin hid: its own row, not the pending one.
        Media::factory()->for($admin)->count(3)->create(['moderation_status' => 'requested']);
        Media::factory()->for($admin)->create(['moderation_status' => 'hidden']);
        Media::factory()->for($admin)->pendingUpload()->create(['moderation_status' => 'requested']);
        Report::factory()->targeting($photo)->create(['reporter_user_id' => $admin->id]);
        Report::factory()->targeting($photo)->create(['reporter_user_id' => $admin->id, 'status' => ReportStatus::Dismissed]);
        Story::factory()->for($admin)->create();
        Post::factory()->for($admin)->count(2)->create();
        Post::factory()->for($admin)->approved()->create();

        $page = $this->actingAs($admin)->get('/admin/work-queue')->assertOk();
        $counts = ['reports' => 1, 'users' => 1, 'media' => 2, 'media_requested' => 3, 'stories' => 1, 'posts' => 2];
        $page->assertViewHas('queueCounts', $counts)->assertSee('Review requests for hidden media');
        $links = [
            'reports' => '/admin/reports?status=open',
            'users' => '/admin/users?status=pending',
            'media' => '/admin/media?status=pending',
            'media_requested' => '/admin/media?status=requested',
            'stories' => '/admin/stories?status=pending',
            'posts' => '/admin/posts?status=pending',
        ];
        foreach ($counts as $key => $count) {
            // Each row links to the list its count is taken from, and that list
            // holds exactly as many rows.
            $page->assertSee('href="'.$links[$key].'"', false);
            $this->getJson('/api'.$links[$key])->assertOk()->assertJsonPath('meta.total', $count);
        }
    }

    public function test_event_review_matches_the_gallery_including_videos_still_preparing(): void
    {
        config(['instance.modules.events' => true]);
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $event = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $attributes = ['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'discoverable' => false];
        $this->partialMock(FileStorageService::class)->shouldReceive('getSignedViewUrl', 'getSignedDownloadUrl')->andReturn('https://storage.example.test/review');
        Media::factory()->for($owner)->create($attributes);
        Media::factory()->for($owner)->video()->create($attributes);
        Media::factory()->for($owner)->pendingUpload()->create($attributes);
        Media::factory()->for($owner)->approved()->create($attributes);

        $this->actingAs($admin)->get('/admin/work-queue')->assertOk()
            ->assertViewHas('queueCounts', fn ($counts) => $counts['events'] === 2 && $counts['media'] === 1)
            ->assertSee('href="/events?review=1"', false)->assertDontSee('Queues hidden by feature settings');
        $this->getJson('/api/events/media?review=1')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/events/settings')->assertOk()->assertJsonPath('data.pending_review_count', 2);
        $this->getJson('/api/admin/media?status=pending')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_clear_queues_and_disabled_features(): void
    {
        config(['instance.modules.feed' => false, 'instance.modules.stories' => false]);
        $admin = User::factory()->admin()->create();
        Post::factory()->for($admin)->create();
        Story::factory()->for($admin)->create();
        $this->actingAs($admin)->get('/admin/work-queue')->assertOk()
            ->assertViewHas('queueCounts', ['reports' => 0, 'users' => 0, 'media' => 0, 'media_requested' => 0])
            ->assertDontSee('Accounts awaiting approval')->assertDontSee('Review requests for hidden media')->assertDontSee('/events?review=1')
            ->assertSee('Queues hidden by feature settings — Event uploads, Stories, Feed posts')
            ->assertSee('Nothing is waiting for review')->assertDontSee('Stories awaiting review')->assertDontSee('Posts awaiting review');
    }

    public function test_failure_offers_retry_instead_of_showing_empty_queues(): void
    {
        $this->partialMock(AdminWorkQueueController::class)->shouldReceive('counts')->once()->andThrow(new RuntimeException('Queue unavailable'));
        $this->actingAs(User::factory()->admin()->create())->get('/admin/work-queue')
            ->assertStatus(503)->assertSee('Try again')->assertDontSee('Nothing is waiting for review');
    }
}
