<?php

namespace Tests\Feature\Admin;

use App\Enums\ReportStatus;
use App\Http\Controllers\Admin\AdminWorkQueueController;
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
        $this->partialMock(FileStorageService::class)->shouldReceive('getSignedViewUrl', 'getSignedDownloadUrl')->andReturn('https://storage.example.test/review');
        $photo = Media::factory()->for($admin)->create();
        Media::factory()->for($admin)->approved()->create();
        Media::factory()->for($admin)->pendingUpload()->create();
        Media::factory()->for($admin)->video()->create();
        Media::factory()->for($admin)->video()->preparedForReview()->create();
        Media::factory()->for($admin)->create(['live_object_key' => 'video.mov', 'live_disk' => 's3', 'live_size_bytes' => 1024, 'live_mime_type' => 'video/quicktime']);
        Report::factory()->targeting($photo)->create(['reporter_user_id' => $admin->id]);
        Report::factory()->targeting($photo)->create(['reporter_user_id' => $admin->id, 'status' => ReportStatus::Dismissed]);
        Story::factory()->for($admin)->create();
        Post::factory()->for($admin)->count(2)->create();
        Post::factory()->for($admin)->approved()->create();

        $page = $this->actingAs($admin)->get('/admin/work-queue')->assertOk();
        $counts = ['reports' => 1, 'users' => 1, 'media' => 2, 'stories' => 1, 'posts' => 2];
        $page->assertViewHas('queueCounts', $counts);
        foreach ($counts as $key => $count) {
            $url = '/admin/'.$key.'?status='.($key === 'reports' ? 'open' : 'pending');
            $page->assertSee('href="'.$url.'"', false);
            $this->getJson('/api'.$url)->assertOk()->assertJsonPath('meta.total', $count);
        }
    }

    public function test_clear_queues_and_disabled_features(): void
    {
        config(['instance.modules.feed' => false, 'instance.modules.stories' => false]);
        $admin = User::factory()->admin()->create();
        Post::factory()->for($admin)->create();
        Story::factory()->for($admin)->create();
        $this->actingAs($admin)->get('/admin/work-queue')->assertOk()
            ->assertViewHas('queueCounts', ['reports' => 0, 'users' => 0, 'media' => 0])
            ->assertSee('Nothing is waiting for review')->assertDontSee('Stories awaiting review')->assertDontSee('Posts awaiting review');
    }

    public function test_failure_offers_retry_instead_of_showing_empty_queues(): void
    {
        $this->partialMock(AdminWorkQueueController::class)->shouldReceive('counts')->once()->andThrow(new RuntimeException('Queue unavailable'));
        $this->actingAs(User::factory()->admin()->create())->get('/admin/work-queue')
            ->assertStatus(503)->assertSee('Try again')->assertDontSee('Nothing is waiting for review');
    }
}
