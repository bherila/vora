<?php

namespace Tests\Feature\Admin;

use App\Enums\MediaPurpose;
use App\Enums\ReportStatus;
use App\Models\Event;
use App\Models\InterestRequest;
use App\Models\Media;
use App\Models\Post;
use App\Models\Report;
use App\Models\Story;
use App\Models\User;
use App\Services\Admin\AdminWorkQueue;
use App\Services\FileStorageService;
use Dom\HTMLDocument;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

class AdminWorkQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_active_approved_administrators_reach_the_landing_page(): void
    {
        $this->get('/admin')->assertRedirect('/login');
        $this->get('/admin/work-queue')->assertRedirect('/login');
        $admin = User::factory()->admin()->create(['id' => 1]);
        foreach ([
            User::factory()->approved()->create(),
            User::factory()->admin()->disabled()->create(),
            User::factory()->admin()->create(['approved_at' => null]),
        ] as $user) {
            $this->actingAs($user)->getJson('/admin')->assertForbidden();
            $this->actingAs($user)->getJson('/admin/work-queue')->assertForbidden();
        }

        $this->actingAs($admin)->get('/admin')->assertOk();
        $this->get('/admin/work-queue')->assertRedirect('/admin');
    }

    public function test_every_admin_page_has_the_sidebar_and_marks_itself(): void
    {
        config(['instance.modules.events' => true, 'instance.modules.stories' => false]);
        $this->actingAs(User::factory()->admin()->create());
        $links = $this->sidebar($this->get('/admin')->assertOk());

        $this->assertSame('/admin', $links['Work queue']['href']);
        $this->assertSame('/events/organizer', $links['Manage attendees']['href']);
        $this->assertSame('/events/new', $links['Create event']['href']);
        $this->assertSame('/events?review=1', $links['Event upload review']['href']);
        $this->assertArrayNotHasKey('Story review', $links);
        foreach ($links as $label => ['href' => $href]) {
            $page = $this->get($href)->assertOk();
            if ($label === 'Event upload review') {
                // The Events gallery itself, which members open too.
                $page->assertDontSee('ui-sidebar', false);

                continue;
            }
            $shown = $this->sidebar($page);
            $this->assertSame(array_keys($links), array_keys($shown), $label);
            $this->assertSame([$label], array_keys(array_filter(array_column($shown, 'current', 'label'))), $label);
        }
    }

    public function test_the_landing_page_lists_the_other_pages_for_small_screens(): void
    {
        $page = $this->actingAs(User::factory()->admin()->create())->get('/admin')->assertOk();
        $links = array_column($this->sidebar($page), 'href');

        $this->assertSame(array_slice($links, 1), array_column($this->links($page, 'Admin pages'), 'href'));
    }

    public function test_the_sidebar_shows_what_waits_beside_its_page(): void
    {
        $admin = User::factory()->admin()->create();
        User::factory()->count(2)->create(['approved_at' => null]);
        Media::factory()->for($admin)->create();
        Media::factory()->for($admin)->create(['moderation_status' => 'requested']);

        $links = $this->sidebar($this->actingAs($admin)->get('/admin/features')->assertOk());

        $this->assertSame(['Work queue' => '4', 'Users' => '2', 'Media review' => '2'], array_filter(array_column($links, 'count', 'label')));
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
        foreach (['pending', 'pending', 'approved', 'rejected'] as $index => $status) {
            InterestRequest::create(['user_id' => $admin->id, 'name' => "Interest {$index}", 'status' => $status]);
        }

        $page = $this->actingAs($admin)->get('/admin')->assertOk();
        $counts = ['reports' => 1, 'users' => 1, 'appeals' => 0, 'media' => 2, 'media_requested' => 3, 'stories' => 1, 'posts' => 2, 'interests' => 2];
        $page->assertViewHas('queueCounts', $counts)->assertSee('Review requests for hidden media');
        $links = [
            'reports' => '/admin/reports?status=open',
            'users' => '/admin/users?status=pending',
            'media' => '/admin/media?status=pending',
            'media_requested' => '/admin/media?status=requested',
            'stories' => '/admin/stories?status=pending',
            'posts' => '/admin/posts?status=pending',
        ];
        foreach (array_intersect_key($counts, $links) as $key => $count) {
            // Each row links to the list its count is taken from, and that list
            // holds exactly as many rows.
            $page->assertSee('href="'.$links[$key].'"', false);
            $this->getJson('/api'.$links[$key])->assertOk()->assertJsonPath('meta.total', $count);
        }
        // The interests page opens with the pending requests, on one page.
        $page->assertSee('Requests for new interests')->assertSee('href="/admin/interests"', false);
        $this->getJson('/api/admin/interest-requests')->assertOk()->assertJsonCount($counts['interests'], 'data');
        $this->assertSame(array_sum($counts), $this->navbar($page)['adminMenu']['badge']);
    }

    public function test_event_uploads_are_counted_once_and_each_list_matches_its_row(): void
    {
        config(['instance.modules.events' => true]);
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $event = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $attributes = ['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'discoverable' => false];
        $this->partialMock(FileStorageService::class)->shouldReceive('getSignedViewUrl', 'getSignedDownloadUrl')->andReturn('https://storage.example.test/review');
        $eventPhoto = Media::factory()->for($owner)->create($attributes);
        Media::factory()->for($owner)->video()->create($attributes);
        Media::factory()->for($owner)->pendingUpload()->create($attributes);
        Media::factory()->for($owner)->approved()->create($attributes);
        // Not submitted, so the Event queue omits it: it stays under Media.
        $unsubmitted = Media::factory()->for($owner)->create(['submitted_at' => null] + $attributes);
        Media::factory()->for($owner)->create(['moderation_status' => 'requested'] + $attributes);
        $galleryPhoto = Media::factory()->for($owner)->create();
        Media::factory()->for($owner)->video()->create();

        $page = $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertViewHas('queueCounts', fn ($counts) => $counts['events'] === 2 && $counts['media'] === 2 && $counts['media_requested'] === 1)
            ->assertSee('href="/events?review=1"', false)->assertSee('href="/admin/media?status=pending&amp;events=hide"', false)
            ->assertDontSee('Hidden because the feature is off');
        $this->assertSame(5, $this->navbar($page)['adminMenu']['badge']);
        $this->getJson('/api/events/media?review=1')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/events/settings')->assertOk()->assertJsonPath('data.pending_review_count', 2);
        $listed = $this->getJson('/api/admin/media?status=pending&events=hide')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('preparing_videos', 1);
        $this->assertEqualsCanonicalizing([$galleryPhoto->id, $unsubmitted->id], array_column($listed->json('data'), 'id'));
        // The media page itself still lists every upload unless asked not to.
        $all = $this->getJson('/api/admin/media?status=pending')->assertOk()->assertJsonPath('preparing_videos', 2);
        $this->assertEqualsCanonicalizing([$galleryPhoto->id, $unsubmitted->id, $eventPhoto->id], array_column($all->json('data'), 'id'));
    }

    public function test_event_uploads_stay_under_media_while_events_is_off(): void
    {
        config(['instance.modules.events' => false]);
        $admin = User::factory()->admin()->create();
        $event = Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $this->partialMock(FileStorageService::class)->shouldReceive('getSignedViewUrl', 'getSignedDownloadUrl')->andReturn('https://storage.example.test/review');
        Media::factory()->for($admin)->create(['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'discoverable' => false]);

        $page = $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertViewHas('queueCounts', fn ($counts) => $counts['media'] === 1 && ! isset($counts['events']))
            ->assertSee('href="/admin/media?status=pending"', false);
        $this->assertSame(1, $this->navbar($page)['adminMenu']['badge']);
        // A link saved while Events was on hides nothing now.
        $this->getJson('/api/admin/media?status=pending&events=hide')->assertOk()->assertJsonPath('meta.total', 1);
    }

    public function test_clear_queues_and_disabled_features(): void
    {
        config(['instance.modules.feed' => false, 'instance.modules.stories' => false, 'instance.modules.interests' => false]);
        $admin = User::factory()->admin()->create();
        Post::factory()->for($admin)->create();
        Story::factory()->for($admin)->create();
        InterestRequest::create(['user_id' => $admin->id, 'name' => 'Kayaking']);
        $page = $this->actingAs($admin)->get('/admin')->assertOk()
            ->assertViewHas('queueCounts', ['reports' => 0, 'users' => 0, 'appeals' => 0, 'media' => 0, 'media_requested' => 0])
            ->assertDontSee('Accounts awaiting approval')->assertDontSee('Review requests for hidden media')->assertDontSee('/events?review=1')
            ->assertSee('Hidden because the feature is off: Event uploads, Stories, Feed posts, Interest requests.')->assertDontSee('Requests for new interests')
            ->assertSee('Nothing is waiting for review')->assertDontSee('Stories awaiting review')->assertDontSee('Posts awaiting review');
        $this->assertSame(0, $this->navbar($page)['adminMenu']['badge']);
    }

    public function test_failure_offers_retry_and_still_lists_the_admin_pages(): void
    {
        $this->partialMock(AdminWorkQueue::class)->shouldReceive('counts')->once()->andThrow(new RuntimeException('Queue unavailable'));
        $page = $this->actingAs(User::factory()->admin()->create())->get('/admin')
            ->assertStatus(503)->assertSee('Try again')->assertSee('href="/admin/users"', false)->assertDontSee('Nothing is waiting for review');
        $this->assertNull($this->navbar($page)['adminMenu']['badge']);
    }

    public function test_other_pages_open_without_the_total_when_counting_fails(): void
    {
        $this->partialMock(AdminWorkQueue::class)->shouldReceive('counts')->once()->andThrow(new RuntimeException('Queue unavailable'));
        $page = $this->actingAs(User::factory()->admin()->create())->get('/admin/users')->assertOk();

        $this->assertNull($this->navbar($page)['adminMenu']['badge']);
        $this->assertSame('/admin/reports', $this->sidebar($page)['Abuse reports']['href']);
    }

    public function test_each_page_counts_once_and_only_for_admins(): void
    {
        $admin = User::factory()->admin()->create();
        $member = User::factory()->approved()->create();
        $reportCounts = 0;
        DB::listen(function (QueryExecuted $query) use (&$reportCounts): void {
            // SQLite quotes names with ", MariaDB with `.
            if (preg_match('/from ["`]reports["`]/', $query->sql) === 1) {
                $reportCounts++;
            }
        });

        foreach (['/admin', '/admin/users'] as $path) {
            $reportCounts = 0;
            $this->actingAs($admin)->get($path)->assertOk();
            $this->assertSame(1, $reportCounts, $path);
        }

        $reportCounts = 0;
        $this->assertNull($this->navbar($this->actingAs($member)->get('/user/settings')->assertOk())['adminMenu']);
        $this->assertSame(0, $reportCounts);
    }

    /** @return array<string, array{label: string, href: string, current: bool, count: string}> */
    private function sidebar(TestResponse $page): array
    {
        $html = (string) $page->getContent();
        $start = strpos($html, '<aside class="ui-sidebar">');
        $this->assertNotFalse($start, 'The page has no sidebar.');

        return $this->links($page, 'Admin', $start);
    }

    /** @return array<string, array{label: string, href: string, current: bool, count: string}> */
    private function links(TestResponse $page, string $nav, int $from = 0): array
    {
        $document = HTMLDocument::createFromString('<!DOCTYPE html>'.substr((string) $page->getContent(), $from), LIBXML_NOERROR);
        $links = [];
        foreach ($document->querySelectorAll('nav[aria-label="'.$nav.'"] a') as $link) {
            $label = trim((string) $link->querySelector('.ui-nav-label')?->textContent);
            $links[$label] = [
                'label' => $label,
                'href' => (string) $link->getAttribute('href'),
                'current' => $link->getAttribute('aria-current') === 'page',
                'count' => preg_replace('/\D/', '', (string) $link->querySelector('.ui-count')?->textContent) ?? '',
            ];
        }

        return $links;
    }

    /** @return array<string, mixed> */
    private function navbar(TestResponse $page): array
    {
        preg_match('/<script id="initial-data"[^>]*>(.*?)<\/script>/s', (string) $page->getContent(), $matches);

        return json_decode($matches[1] ?? '', true, 512, JSON_THROW_ON_ERROR)['navbar'];
    }
}
