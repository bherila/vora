<?php

namespace Tests\Feature;

use App\Enums\SiteFeature;
use App\Exceptions\SiteFeaturesConflict;
use App\Jobs\NotifyFollowersOfPost;
use App\Models\FollowRequest;
use App\Models\Post;
use App\Models\Setting;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\InstanceFeatures;
use App\Support\SiteFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

class SiteFeaturesTest extends TestCase
{
    use RefreshDatabase;

    public function test_unsaved_features_follow_the_deployment_configuration(): void
    {
        $features = app(SiteFeatures::class);
        $this->assertFalse($features->isSaved());
        $this->assertSame(0, $features->revision());
        $this->assertSame(config('instance.modules'), $features->all());
        $this->assertSame(array_map(fn (SiteFeature $feature): string => $feature->value, SiteFeature::cases()), array_keys($features->all()));
        config(['instance.modules.chat' => false]);
        $this->assertFalse($features->enabled('chat'));
        $this->assertSame(['guest_home' => 'home_page', 'signed_in_home' => 'feed', 'library_access' => 'per_account', 'library_name' => 'library', 'gallery_sort' => 'taken'], $features->preferences());
    }

    public function test_repeat_initialization_is_a_no_op_and_never_overwrites_a_saved_choice(): void
    {
        $features = app(SiteFeatures::class);
        $this->assertTrue($features->initialize());
        $stored = Setting::query()->where('key', SiteFeatures::SETTING_KEY)->value('value');
        $this->assertFalse($features->initialize());
        $this->assertSame($stored, Setting::query()->where('key', SiteFeatures::SETTING_KEY)->value('value'));

        $features->save(['chat' => false], ['library_access' => 'everyone'], 1);
        config(['instance.modules.chat' => true, 'instance.preferences.library_access' => 'per_account']);
        $this->artisan('ops:site-features', ['--initialize' => true])->assertSuccessful()
            ->expectsOutput('Features were already saved; nothing changed.');
        $this->assertFalse($features->enabled('chat'));
        $this->assertTrue($features->libraryForEveryone());
        $this->assertSame(2, $features->revision());
        $this->getJson('/api/chat/conversations')->assertUnauthorized();
        $this->actingAs(User::factory()->approved()->create())->getJson('/api/chat/conversations')->assertNotFound();
    }

    public function test_a_first_save_pins_every_current_value_and_validates_the_whole_configuration(): void
    {
        config(['instance.modules.events' => true, 'instance.modules.chat' => false]);
        $features = app(SiteFeatures::class);
        $features->save(['interests' => false], [], 0);
        config(['instance.modules' => array_fill_keys(array_keys(config('instance.modules')), true), 'instance.preferences.guest_home' => 'event_welcome']);
        $this->assertFalse($features->enabled('chat'));
        $this->assertFalse($features->enabled(SiteFeature::Interests));
        $this->assertTrue($features->enabled('events'));
        $this->assertSame('events', $features->preferences()['signed_in_home']);
        $this->assertSame('home_page', $features->preferences()['guest_home']);

        foreach ([[['nope' => true], []], [['chat' => 'yes'], []], [[], ['guest_home' => 'feed']], [[], ['theme' => 'dark']]] as [$switches, $preferences]) {
            try {
                $features->save($switches, $preferences, 1);
                $this->fail('An invalid configuration was saved.');
            } catch (InvalidArgumentException) {
            }
        }
        $this->assertSame(1, $features->revision());
        $this->expectException(InvalidArgumentException::class);
        $features->enabled('unknown');
    }

    public function test_a_stale_revision_is_refused_without_writing(): void
    {
        $features = app(SiteFeatures::class);
        $features->save(['chat' => false], [], 0);
        $stored = Setting::query()->where('key', SiteFeatures::SETTING_KEY)->value('value');
        foreach ([0, 2] as $stale) {
            try {
                $features->save(['chat' => true], [], $stale);
                $this->fail('A stale edit was saved.');
            } catch (SiteFeaturesConflict) {
            }
        }
        $this->assertSame($stored, Setting::query()->where('key', SiteFeatures::SETTING_KEY)->value('value'));
        $this->assertFalse($features->enabled('chat'));
    }

    public function test_a_write_reaches_another_worker_on_its_next_job_and_a_racing_stale_cache_expires(): void
    {
        $workerA = new SiteFeatures(app(SettingsService::class));
        $workerB = new SiteFeatures(app(SettingsService::class));
        $workerA->initialize();
        $this->assertTrue($workerB->enabled('chat'));

        $workerA->save(['chat' => false], [], 1);
        // Within one job a worker keeps the state it started with...
        $this->assertTrue($workerB->enabled('chat'));
        // ...and its next job reads the invalidated row.
        $workerB->forgetMemo();
        $this->assertFalse($workerB->enabled('chat'));

        // A slow reader that cached the old row after the invalidation leaves
        // a stale copy only until the short cache lifetime ends.
        $current = Setting::query()->where('key', SiteFeatures::SETTING_KEY)->value('value');
        DB::table('settings')->where('key', SiteFeatures::SETTING_KEY)->update(['value' => str_replace('"chat":false', '"chat":true', $current)]);
        $workerB->forgetMemo();
        $this->assertFalse($workerB->enabled('chat'));
        $this->travel(SiteFeatures::CACHE_SECONDS + 1)->seconds();
        $workerB->forgetMemo();
        $this->assertTrue($workerB->enabled('chat'));
    }

    public function test_a_queued_job_reads_the_saved_state_after_the_worker_resets_between_jobs(): void
    {
        User::factory()->create();
        $author = User::factory()->approved()->create();
        $follower = User::factory()->approved()->create();
        FollowRequest::query()->create(['requester_id' => $follower->id, 'recipient_id' => $author->id, 'status' => FollowRequest::STATUS_ACCEPTED, 'responded_at' => now()]);

        $this->assertTrue(InstanceFeatures::enabled('community'));
        (new SiteFeatures(app(SettingsService::class)))->save(['community' => false], [], 0);
        // What the queue worker does before each job.
        app()->forgetScopedInstances();
        (new NotifyFollowersOfPost(Post::factory()->for($author)->approved()->create()))->handle();
        $this->assertSame(0, $follower->notifications()->count());

        app(SiteFeatures::class)->save(['community' => true], [], 1);
        app()->forgetScopedInstances();
        (new NotifyFollowersOfPost(Post::factory()->for($author)->approved()->create()))->handle();
        $this->assertSame(1, $follower->notifications()->count());
    }

    public function test_a_request_reads_the_saved_state_once(): void
    {
        app(SiteFeatures::class)->initialize();
        app()->forgetScopedInstances();
        Cache::flush();
        DB::enableQueryLog();
        $features = app(SiteFeatures::class);
        foreach (range(1, 50) as $ignored) {
            $features->all();
            InstanceFeatures::enabled('events');
        }
        $reads = array_filter(DB::getQueryLog(), fn (array $query): bool => str_contains($query['query'], 'settings'));
        $this->assertCount(1, $reads);
    }

    public function test_the_browser_bootstrap_matches_the_server_state(): void
    {
        $user = User::factory()->approved()->create(['library_enabled' => false]);
        app(SiteFeatures::class)->save(['events' => true, 'community' => false], ['library_access' => 'everyone', 'library_name' => 'my_collection'], 0);
        $html = (string) $this->actingAs($user)->get('/user/settings')->assertOk()->getContent();
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);
        $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(app(SiteFeatures::class)->bootstrap(), $payload['instance']);
        $this->assertSame(['modules', 'preferences', 'home_path'], array_keys($payload['instance']));
        $this->assertTrue($payload['instance']['modules']['events']);
        $this->assertSame('/events', $payload['instance']['home_path']);
        $this->assertSame('everyone', $payload['instance']['preferences']['library_access']);
        $this->assertTrue($user->canUseLibrary());
        $this->assertContains('Events', array_column($payload['navbar']['navItems'], 'label'));
        $this->assertNotContains('Feed', array_column($payload['navbar']['navItems'], 'label'));
    }

    public function test_a_chosen_home_whose_feature_is_off_falls_back(): void
    {
        $features = app(SiteFeatures::class);
        $features->save(['community' => false], ['signed_in_home' => 'feed'], 0);
        $this->assertSame('/user/settings', $features->homePath());
        $features->save(['events' => true], [], 1);
        $this->assertSame('/events', $features->homePath());
    }

    public function test_the_operator_command_reports_and_changes_features(): void
    {
        $this->artisan('ops:site-features')->assertSuccessful()->expectsOutputToContain('"source":"deployment defaults"');
        $this->artisan('ops:site-features', ['--set' => ['chat=off', 'library_name=my_collection']])->assertSuccessful()
            ->expectsOutputToContain('"source":"saved","revision":1');
        $this->assertFalse(InstanceFeatures::enabled('chat'));
        $this->assertSame('my_collection', app(SiteFeatures::class)->preferences()['library_name']);
        $this->artisan('ops:site-features', ['--set' => ['chat=maybe']])->assertFailed();
        $this->artisan('ops:site-features', ['--set' => ['unknown=on']])->assertFailed();
        $this->assertSame(1, app(SiteFeatures::class)->revision());
    }
}
