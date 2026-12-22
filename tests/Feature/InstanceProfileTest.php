<?php

namespace Tests\Feature;

use App\Enums\MediaPurpose;
use App\Enums\SiteFeature;
use App\Exceptions\SiteFeatureRequirementsUnmet;
use App\Models\Event;
use App\Models\InviteGrant;
use App\Models\Media;
use App\Models\SiteFeatureChange;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\SiteFeatureChanges;
use App\Support\InstanceFeatures;
use App\Support\SiteFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InstanceProfileTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_defaults_and_module_overrides_are_resolved_from_deployment_configuration(): void
    {
        $keys = ['APP_PROFILE', 'MODULE_EVENTS_ENABLED', 'MODULE_CHAT_ENABLED'];
        $previous = [];
        foreach ($keys as $key) {
            $previous[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
        }
        $setEnvironment = static function (string $key, ?string $value): void {
            if ($value === null) {
                unset($_ENV[$key], $_SERVER[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $_SERVER[$key] = $value;
                putenv($key.'='.$value);
            }
        };

        try {
            $setEnvironment('MODULE_EVENTS_ENABLED', null);
            $setEnvironment('MODULE_CHAT_ENABLED', null);
            $setEnvironment('APP_PROFILE', 'event');
            $event = require config_path('instance.php');
            $this->assertSame('event', $event['profile']);
            $this->assertTrue($event['modules']['events']);
            $this->assertTrue($event['modules']['library']);
            $this->assertTrue($event['modules']['favorites']);
            foreach (['chat', 'feed', 'explore', 'personas', 'stories', 'galleries', 'following', 'interests'] as $module) {
                $this->assertFalse($event['modules'][$module]);
            }

            $setEnvironment('MODULE_CHAT_ENABLED', 'true');
            $override = require config_path('instance.php');
            $this->assertTrue($override['modules']['chat']);
            $setEnvironment('APP_PROFILE', 'vora');
            $setEnvironment('MODULE_CHAT_ENABLED', null);
            $vora = require config_path('instance.php');
            $this->assertFalse($vora['modules']['events']);
            $this->assertTrue($vora['modules']['chat']);
        } finally {
            foreach ($previous as $key => [$environment, $server, $process]) {
                unset($_ENV[$key], $_SERVER[$key]);
                if ($environment !== null) {
                    $_ENV[$key] = $environment;
                }
                if ($server !== null) {
                    $_SERVER[$key] = $server;
                }
                putenv($process === false ? $key : $key.'='.$process);
            }
        }
    }

    public function test_disabled_modules_deny_pages_and_direct_apis_even_for_admins(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        foreach (array_column(SiteFeature::cases(), 'value') as $module) {
            config(['instance.modules.'.$module => false]);
        }

        foreach (['/feed', '/api/feed', '/messages', '/api/chat/conversations', '/personas/new', '/c/missing/followers', '/api/characters', '/api/c/missing/counts', '/stories', '/api/stories', '/me', '/me/edit', '/me/privacy', '/api/users', '/interests/1', '/api/interests', '/api/favorites', '/api/library/items', '/events', '/events/new', '/api/events', '/api/admin/events'] as $path) {
            $method = in_array($path, ['/api/favorites', '/api/admin/events'], true) ? 'postJson' : 'getJson';
            $this->$method($path)->assertNotFound();
        }

        $this->postJson('/api/media', [])->assertNotFound();
        // The caller's own media list ("Your media") is on every instance
        // that can upload; publishing to a profile is not.
        $this->getJson('/api/media')->assertOk();
        // An admin may edit any media, so only the module gate refuses this.
        $this->get('/m/'.Media::factory()->approved()->create()->ulid.'/edit')->assertNotFound();
        $this->get('/user/settings')->assertOk();
    }

    public function test_event_navigation_home_and_account_destinations_do_not_link_disabled_modules(): void
    {
        config(['instance.profile' => 'event', 'instance.preferences.library_name' => 'my_collection', 'instance.modules' => array_fill_keys(['events', 'library', 'favorites'], true) + array_fill_keys(['feed', 'explore', 'chat', 'personas', 'stories', 'galleries', 'following', 'interests'], false)]);
        $user = User::factory()->approved()->create();
        InviteGrant::factory()->create(['user_id' => $user->id, 'quantity' => 2, 'remaining' => 2]);
        $this->actingAs($user)->get('/')->assertRedirect('/events');
        $this->assertSame('/events', InstanceFeatures::homePath());
        $response = $this->get('/user/settings')->assertOk();
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', $response->getContent(), $matches);
        $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        // The browser gets resolved features and preferences, never the deployment label.
        $this->assertArrayNotHasKey('profile', $payload['instance']);
        $this->assertSame(app(SiteFeatures::class)->bootstrap(), $payload['instance']);
        $this->assertSame(['Events', 'Attendees'], array_column($payload['navbar']['navItems'], 'label'));
        $this->assertSame('/attendees/'.$user->id, $payload['navbar']['accountMenu']['profileHref']);
        $this->assertSame(['Your media', 'My collection', 'Hidden items', 'Settings', 'Invites', 'Log out'], array_column($payload['navbar']['accountMenu']['items'], 'label'));
        $this->assertSame([], $payload['navbar']['identities']);
    }

    public function test_event_guest_home_is_branded_for_event_media(): void
    {
        config(['instance.modules.events' => true, 'instance.preferences.guest_home' => 'event_welcome']);
        $this->get('/')->assertOk()->assertSee('Share photos and videos from your events')->assertDontSee('creating, organizing, and sharing media, characters');
    }

    public function test_the_event_welcome_falls_back_to_the_home_page_while_events_are_off(): void
    {
        config(['instance.modules.events' => false, 'instance.preferences.guest_home' => 'event_welcome']);
        $this->assertFalse(app(SiteFeatures::class)->showsEventWelcome());
        $this->get('/')->assertOk()->assertDontSee('Share photos and videos from your events');

        config(['instance.modules.events' => true]);
        $this->get('/')->assertOk()->assertSee('Share photos and videos from your events');
    }

    public function test_the_guest_home_follows_the_saved_preference_not_the_deployment_profile(): void
    {
        $this->deploy(['APP_PROFILE' => 'event']);
        app(SiteFeatures::class)->save([], ['guest_home' => 'home_page'], 0);
        $this->get('/')->assertOk()->assertDontSee('Share photos and videos from your events');
    }

    public function test_release_profile_check_fails_for_a_mismatched_server_configuration(): void
    {
        config(['instance.profile' => 'vora']);
        $this->artisan('ops:instance-profile', ['--expect' => 'event'])->assertFailed();
        $this->artisan('ops:instance-profile', ['--expect' => 'vora'])->assertSuccessful()->expectsOutput('{"profile":"vora"}');
    }

    public function test_the_release_profile_check_is_deployment_identity_and_ignores_saved_features(): void
    {
        $this->deploy(['APP_PROFILE' => 'event']);
        User::factory()->create();
        $this->runPreservationMigration();
        $this->deploy(['APP_PROFILE' => 'vora']);
        // Saved features keep the Event site's experience, but the release
        // check still reports what this server is configured to be.
        $this->assertTrue(InstanceFeatures::enabled('events'));
        $this->artisan('ops:instance-profile', ['--expect' => 'event'])->assertFailed();
        $this->artisan('ops:instance-profile', ['--expect' => 'vora'])->assertSuccessful();
    }

    /** @return array<string, array{array<string, string>}> */
    public static function upgradedInstallations(): array
    {
        return [
            'vora defaults' => [['APP_PROFILE' => 'vora']],
            'event defaults' => [['APP_PROFILE' => 'event']],
            'vora with module overrides' => [['APP_PROFILE' => 'vora', 'MODULE_EVENTS_ENABLED' => 'true', 'MODULE_CHAT_ENABLED' => 'false', 'MODULE_LIBRARY_ENABLED' => 'false']],
            'event with module overrides' => [['APP_PROFILE' => 'event', 'MODULE_EVENTS_ENABLED' => 'false', 'MODULE_COMMUNITY_ENABLED' => 'true', 'MODULE_PROFILES_ENABLED' => 'true']],
        ];
    }

    /**
     * @param  array<string, string>  $environment
     */
    #[DataProvider('upgradedInstallations')]
    public function test_an_upgrade_preserves_features_homes_navigation_and_library_access_through_later_deployments(array $environment): void
    {
        $this->deploy($environment);
        User::factory()->approved()->admin()->create();
        $member = User::factory()->approved()->create(['library_enabled' => false]);
        $before = $this->experience($member);
        $this->assertFalse(app(SiteFeatures::class)->isSaved());

        $this->runPreservationMigration();
        $this->assertSame($before, $this->experience($member));
        $this->assertSame(1, app(SiteFeatures::class)->revision());

        // A later deployment with a different profile and no overrides changes
        // nothing: the saved state wins over every deployment default.
        $this->deploy(['APP_PROFILE' => $environment['APP_PROFILE'] === 'event' ? 'vora' : 'event', 'MODULE_CHAT_ENABLED' => 'true']);
        $this->runPreservationMigration();
        $this->artisan('ops:site-features', ['--initialize' => true])->assertSuccessful();
        $this->assertSame($before, $this->experience($member));
        $this->assertSame(1, app(SiteFeatures::class)->revision());
    }

    /** @return array<string, array{array<string, string>, bool}> */
    public static function schemaOneInstallations(): array
    {
        return [
            'vora defaults' => [['APP_PROFILE' => 'vora'], true],
            'event defaults' => [['APP_PROFILE' => 'event'], true],
            'community without profiles' => [['APP_PROFILE' => 'vora', 'MODULE_PROFILES_ENABLED' => 'false', 'MODULE_INTERESTS_ENABLED' => 'false', 'MODULE_CHAT_ENABLED' => 'false'], true],
            'event with community and profiles' => [['APP_PROFILE' => 'event', 'MODULE_COMMUNITY_ENABLED' => 'true', 'MODULE_PROFILES_ENABLED' => 'true', 'MODULE_CHAT_ENABLED' => 'false'], true],
            // Interests now need personal galleries and messaging needs
            // following; the saved state keeps working until an admin next saves.
            'interests and chat without profiles' => [['APP_PROFILE' => 'vora', 'MODULE_PROFILES_ENABLED' => 'false'], false],
        ];
    }

    /**
     * A state saved by the release before `community` and `profiles` were
     * split keeps the same experience, whatever the deployment defaults
     * become, and the next save writes the current schema with the old keys
     * beside it for a rollback.
     *
     * @param  array<string, string>  $environment
     */
    #[DataProvider('schemaOneInstallations')]
    public function test_a_state_saved_before_the_feature_split_keeps_its_experience(array $environment, bool $meetsRequirements): void
    {
        $this->deploy($environment);
        User::factory()->approved()->admin()->create();
        $member = User::factory()->approved()->create(['library_enabled' => false]);
        $before = $this->experience($member);

        $features = [];
        foreach (['events', 'personas', 'stories', 'chat', 'discussions', 'interests', 'library', 'favorites'] as $key) {
            $features[$key] = config('instance.modules.'.$key);
        }
        $features['community'] = config('instance.modules.feed');
        $features['profiles'] = config('instance.modules.galleries');
        $preferences = app(SiteFeatures::class)->preferences();
        DB::table('settings')->insert(['key' => SiteFeatures::SETTING_KEY, 'value' => json_encode(['schema' => 1, 'revision' => 4, 'features' => $features, 'preferences' => $preferences], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();

        $this->deploy(['APP_PROFILE' => $environment['APP_PROFILE'] === 'event' ? 'vora' : 'event', 'MODULE_COMMUNITY_ENABLED' => $features['community'] ? 'false' : 'true', 'MODULE_PROFILES_ENABLED' => $features['profiles'] ? 'false' : 'true']);
        $this->assertSame($before, $this->experience($member));
        $this->assertSame(4, app(SiteFeatures::class)->revision());
        $this->assertSame($meetsRequirements, app(SiteFeatures::class)->unmetRequirements() === []);

        if (! $meetsRequirements) {
            $this->expectException(SiteFeatureRequirementsUnmet::class);
        }
        app(SiteFeatures::class)->save([], [], 4);
        $stored = json_decode((string) DB::table('settings')->where('key', SiteFeatures::SETTING_KEY)->value('value'), true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(SiteFeatures::SCHEMA, $stored['schema']);
        $this->assertSame($features['community'], $stored['features']['community']);
        $this->assertSame($features['profiles'], $stored['features']['profiles']);
        $this->assertSame($before, $this->experience($member));
    }

    public function test_a_fresh_installation_follows_its_deployment_defaults_until_a_choice_is_saved(): void
    {
        $this->deploy(['APP_PROFILE' => 'event']);
        $this->runPreservationMigration();
        $this->assertFalse(app(SiteFeatures::class)->isSaved());
        $this->deploy(['APP_PROFILE' => 'vora']);
        $this->assertFalse(InstanceFeatures::enabled('events'));
        $this->assertSame('/feed', InstanceFeatures::homePath());
    }

    /** @return array<string, array{array<string, string>}> */
    public static function deploymentConfigurations(): array
    {
        return [
            'vora' => [['APP_PROFILE' => 'vora']],
            'event' => [['APP_PROFILE' => 'event']],
        ];
    }

    /**
     * An installation whose admin has since changed its features keeps those
     * choices through later deployments with other defaults, the migration
     * running again or being rolled back, and `--initialize` on every deploy.
     *
     * @param  array<string, string>  $environment
     */
    #[DataProvider('deploymentConfigurations')]
    public function test_a_site_that_saved_its_own_choices_keeps_them_through_redeployments_and_migration_reruns(array $environment): void
    {
        $this->deploy($environment);
        $admin = User::factory()->approved()->admin()->create();
        $member = User::factory()->approved()->create(['library_enabled' => false]);
        $this->runPreservationMigration();
        $event = $environment['APP_PROFILE'] === 'event';
        app(SiteFeatureChanges::class)->apply(
            ['events' => ! $event, 'feed' => $event, 'explore' => false, 'galleries' => true, 'following' => true, 'chat' => false, 'library' => true],
            ['library_access' => 'everyone', 'gallery_sort' => 'recent', 'guest_home' => 'home_page'],
            1, $admin, SiteFeatureChange::SOURCE_ADMIN,
        );
        app()->forgetScopedInstances();
        $before = $this->experience($member);
        $stored = DB::table('settings')->where('key', SiteFeatures::SETTING_KEY)->value('value');
        $this->assertSame(2, app(SiteFeatures::class)->revision());

        foreach ([
            ['APP_PROFILE' => $event ? 'vora' : 'event'],
            [...$environment, 'MODULE_EVENTS_ENABLED' => $event ? 'true' : 'false', 'MODULE_EXPLORE_ENABLED' => 'true', 'MODULE_CHAT_ENABLED' => 'true', 'MODULE_LIBRARY_ENABLED' => 'false'],
        ] as $redeployment) {
            $this->deploy($redeployment);
            $this->runPreservationMigration();
            (require database_path('migrations/2026_12_18_000000_preserve_site_features.php'))->down();
            $this->runPreservationMigration();
            $this->artisan('ops:site-features', ['--initialize' => true])->assertSuccessful()
                ->expectsOutput('Features were already saved; nothing changed.');
            $this->assertSame($stored, DB::table('settings')->where('key', SiteFeatures::SETTING_KEY)->value('value'));
            $this->assertSame($before, $this->experience($member));
        }
        $this->assertSame(1, SiteFeatureChange::query()->count());
    }

    /** @return array<string, array{array<string, bool>}> */
    public static function splitCombinations(): array
    {
        return [
            'feed without Explore' => [['feed' => true, 'explore' => false]],
            'Explore without the feed' => [['feed' => false, 'explore' => true]],
            'galleries without following' => [['galleries' => true, 'following' => false, 'chat' => false]],
            'following without galleries' => [['galleries' => false, 'following' => true, 'interests' => false]],
            'everything split on' => [['feed' => true, 'explore' => true, 'galleries' => true, 'following' => true]],
            'everything split off' => [['feed' => false, 'explore' => false, 'galleries' => false, 'following' => false, 'chat' => false, 'interests' => false]],
        ];
    }

    /**
     * Rolling back to the release before the split (schema 1) reads only the
     * keys it knows. Whatever an admin turned off must stay off there too, and
     * nothing turned off on one side of a split may come back on.
     *
     * @param  array<string, bool>  $changes
     */
    #[DataProvider('splitCombinations')]
    public function test_a_rollback_to_the_release_before_the_split_keeps_every_switched_off_surface_off(array $changes): void
    {
        $features = app(SiteFeatures::class);
        $features->save($changes, [], 0);
        $current = $features->all();
        $stored = json_decode((string) DB::table('settings')->where('key', SiteFeatures::SETTING_KEY)->value('value'), true, 8, JSON_THROW_ON_ERROR);

        // What the schema 1 release resolves from the same row: its own keys,
        // with `community` and `profiles` each driving both halves of the split.
        $legacy = ['feed' => 'community', 'explore' => 'community', 'galleries' => 'profiles', 'following' => 'profiles'];
        foreach ($current as $key => $on) {
            $legacyValue = $stored['features'][$legacy[$key] ?? $key];
            $this->assertIsBool($legacyValue, $key);
            if (! $on) {
                $this->assertFalse($legacyValue, $key.' is off here and must stay off after a rollback.');
            }
            if (! isset($legacy[$key])) {
                $this->assertSame($on, $legacyValue, $key);
            }
        }
        $this->assertSame($current['feed'] && $current['explore'], $stored['features']['community']);
        $this->assertSame($current['galleries'] && $current['following'], $stored['features']['profiles']);

        // Returning to this release reads the row exactly as it was saved.
        Cache::flush();
        app()->forgetScopedInstances();
        $this->assertSame($current, app(SiteFeatures::class)->all());
    }

    public function test_a_row_written_by_a_newer_release_is_read_key_by_key(): void
    {
        config(['instance.modules.stories' => true]);
        $features = array_fill_keys(array_column(SiteFeature::cases(), 'value'), true);
        unset($features['stories']);
        $features['chat'] = 'sometimes';
        DB::table('settings')->insert(['key' => SiteFeatures::SETTING_KEY, 'value' => json_encode([
            'schema' => SiteFeatures::SCHEMA + 1, 'revision' => 7,
            'features' => ['events' => false, 'billing' => true] + $features,
            'preferences' => ['gallery_sort' => 'recent', 'theme' => 'dark', 'library_name' => 'shelf'],
        ], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        Cache::flush();

        $site = app(SiteFeatures::class);
        $this->assertSame(7, $site->revision());
        $this->assertFalse($site->enabled('events'));
        // A missing key, or one this release cannot read, follows the deployment.
        $this->assertTrue($site->enabled('stories'));
        $this->assertSame(config('instance.modules.chat'), $site->enabled('chat'));
        $this->assertArrayNotHasKey('billing', $site->all());
        $this->assertSame('recent', $site->preferences()['gallery_sort']);
        $this->assertSame(config('instance.preferences.library_name'), $site->preferences()['library_name']);
        $this->assertArrayNotHasKey('theme', $site->preferences());
    }

    /**
     * A reader that cached the old row while an admin's save was still being
     * committed must not keep it for the cache lifetime: the cache is cleared
     * again once the save commits, so the next request sees the change.
     */
    public function test_a_save_is_visible_on_the_next_request_even_if_the_old_row_was_cached_during_the_commit(): void
    {
        config(['instance.modules.chat' => true, 'instance.modules.following' => true]);
        $admin = User::factory()->approved()->admin()->create();
        $member = User::factory()->approved()->create();
        app(SiteFeatures::class)->initialize();
        $old = DB::table('settings')->where('key', SiteFeatures::SETTING_KEY)->value('value');
        $this->actingAs($member)->getJson('/api/chat/conversations')->assertOk();

        // Another request reads the committed (old) row while the save's
        // transaction is open, after save() has already cleared the cache.
        SiteFeatureChange::created(fn () => Cache::put('setting:'.SiteFeatures::SETTING_KEY, $old, SiteFeatures::CACHE_SECONDS));
        $this->actingAs($admin)->putJson('/api/admin/features', ['revision' => 1, 'features' => ['chat' => false], 'preferences' => []])->assertOk();

        app()->forgetScopedInstances();
        $this->actingAs($member)->getJson('/api/chat/conversations')->assertNotFound();
        $this->assertNotSame($old, Cache::get('setting:'.SiteFeatures::SETTING_KEY));
        $this->assertFalse(app(SiteFeatures::class)->bootstrap()['modules']['chat']);
    }

    /**
     * What an account and a guest experience: features, preferences, homes,
     * navigation, Library access and a few gated routes.
     *
     * @return array<string, mixed>
     */
    private function experience(User $member): array
    {
        app()->forgetScopedInstances();
        $this->app['auth']->forgetGuards();
        $guest = $this->get('/');
        $experience = [
            'bootstrap' => app(SiteFeatures::class)->bootstrap(),
            'guest_home' => $guest->status().':'.(str_contains((string) $guest->getContent(), 'Share photos and videos from your events') ? 'event welcome' : 'home page'),
            'signed_in_home' => $this->actingAs($member)->get('/')->headers->get('Location'),
            'library' => $member->fresh()?->canUseLibrary(),
        ];
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $this->get('/user/settings')->assertOk()->getContent(), $matches);
        $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($experience['bootstrap'], $payload['instance']);
        $experience['nav'] = $payload['navbar']['navItems'];
        $experience['account_menu'] = $payload['navbar']['accountMenu']['items'];
        $experience['profile_href'] = $payload['navbar']['accountMenu']['profileHref'];
        foreach (['/api/feed', '/api/events', '/api/chat/conversations', '/api/library/items', '/api/characters', '/api/stories', '/api/explore', '/api/users', '/api/users/follow-requests', '/api/side-rail', '/users', '/me'] as $path) {
            $experience['routes'][$path] = $this->getJson($path)->status();
        }
        $this->app['auth']->forgetGuards();

        return $experience;
    }

    private function runPreservationMigration(): void
    {
        (require database_path('migrations/2026_12_18_000000_preserve_site_features.php'))->up();
        app()->forgetScopedInstances();
    }

    /**
     * Load config/instance.php as a deployment with exactly these variables would.
     *
     * @param  array<string, string>  $environment
     */
    private function deploy(array $environment): void
    {
        // COMMUNITY and PROFILES still seed the keys split from them.
        $keys = ['APP_PROFILE', 'MODULE_COMMUNITY_ENABLED', 'MODULE_PROFILES_ENABLED', ...array_map(fn (string $module): string => 'MODULE_'.strtoupper($module).'_ENABLED', array_keys(config('instance.modules')))];
        $previous = [];
        foreach ($keys as $key) {
            $previous[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null, getenv($key)];
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
            if (isset($environment[$key])) {
                $_ENV[$key] = $_SERVER[$key] = $environment[$key];
                putenv($key.'='.$environment[$key]);
            }
        }
        try {
            config(['instance' => require config_path('instance.php')]);
        } finally {
            foreach ($previous as $key => [$env, $server, $process]) {
                unset($_ENV[$key], $_SERVER[$key]);
                if ($env !== null) {
                    $_ENV[$key] = $env;
                }
                if ($server !== null) {
                    $_SERVER[$key] = $server;
                }
                putenv($process === false ? $key : $key.'='.$process);
            }
        }
        app()->forgetScopedInstances();
    }

    public function test_disabled_profiles_hide_gallery_from_others_but_keep_it_for_its_owner_private_saves_and_admin_review(): void
    {
        config(['instance.modules.galleries' => true, 'instance.modules.following' => true]);
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        $this->partialMock(FileStorageService::class, fn ($mock) => $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view'));
        $admin = User::factory()->approved()->admin()->create();
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create(['library_enabled' => true]);
        $photo = Media::factory()->for($owner)->approved()->create(['disk' => 'photos', 'reviewed_object_key' => 'reviewed/legacy.jpg']);
        $video = Media::factory()->for($owner)->video()->approved()->create(['disk' => 's3', 'hls_content_id' => 'legacy-gallery']);
        Storage::disk('photos')->put($photo->reviewed_object_key, 'retained-photo');
        Storage::disk('hls')->put('by-id/legacy-gallery/master.m3u8', "#EXTM3U\nstream/index.m3u8");
        $saved = $this->actingAs($viewer)->postJson('/api/library/save', ['media_ulid' => $photo->ulid])->assertCreated()->json('data.ulid');
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false]);

        $this->actingAs($viewer)->get('/m/'.$photo->ulid)->assertNotFound();
        $this->getJson('/api/media/by-ulid/'.$photo->ulid)->assertNotFound();
        $this->getJson('/api/media/'.$photo->id)->assertNotFound();
        $this->get('/api/media/by-ulid/'.$photo->ulid.'/asset/original')->assertNotFound();
        $this->get('/api/media/'.$video->id.'/hls/master.m3u8')->assertNotFound();
        $this->assertFalse($photo->audienceAllows($viewer));
        $this->assertFalse($photo->isViewableBy($viewer));
        $this->assertFalse(Media::query()->viewableBy($viewer)->whereKey($photo->id)->exists());
        // Its owner still sees their own uploads ("Your media").
        $this->actingAs($owner)->getJson('/api/media/by-ulid/'.$photo->ulid)->assertOk();
        $this->getJson('/api/media/'.$photo->id)->assertOk();
        $this->get('/api/media/by-ulid/'.$photo->ulid.'/asset/original')->assertOk();
        $this->assertSame([$video->id, $photo->id], array_column($this->getJson('/api/media')->assertOk()->json('data'), 'id'));
        $this->assertTrue($photo->isViewableBy($owner));
        $this->assertTrue(Media::query()->viewableBy($owner)->whereKey($photo->id)->exists());
        $this->actingAs($owner)->patchJson('/api/media/'.$photo->id, ['title' => 'Hidden gallery edit'])->assertNotFound();
        $this->patchJson('/api/media/bulk', ['media_ids' => [$photo->id], 'title' => 'Hidden bulk edit'])->assertNotFound();
        $this->deleteJson('/api/media/bulk', ['media_ids' => [$photo->id]])->assertNotFound();
        $this->assertSame($photo->title, $photo->fresh()->title);
        $this->assertFalse(Media::query()->viewableBy(null)->whereKey($photo->id)->exists());
        $this->actingAs($viewer)->postJson('/api/favorites', ['type' => 'media', 'id' => $photo->id])->assertForbidden();
        $this->postJson('/api/library/save', ['media_ulid' => $video->ulid])->assertNotFound();
        $this->getJson('/api/library/items/'.$saved)->assertOk()->assertJsonPath('data.available', true);
        $this->get('/api/library/items/'.$saved.'/assets/original')->assertOk()->assertStreamedContent('retained-photo');
        $this->actingAs($admin)->get('/api/media/by-ulid/'.$photo->ulid.'/asset/original')->assertOk()->assertStreamedContent('retained-photo');
        $this->patchJson('/api/media/'.$photo->id, ['title' => str_repeat('x', 256)])->assertNotFound();
        $this->assertTrue(Gate::forUser($admin)->allows('view', $photo));
        $this->assertTrue(Media::query()->viewableBy($admin)->whereKey($photo->id)->exists());
    }

    public function test_disabled_profiles_preserve_event_media_and_core_profile_pictures(): void
    {
        Storage::fake('photos');
        User::factory()->approved()->admin()->create();
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $event = Event::create(['name' => 'Welcome', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $media = Media::factory()->for($owner)->approved()->create(['purpose' => MediaPurpose::Event, 'event_id' => $event->id]);
        $avatar = Media::factory()->for($owner)->profilePicture()->approved()->create();
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false, 'instance.modules.events' => true]);
        $this->actingAs($viewer)->getJson('/api/events/media/'.$media->ulid)->assertOk();
        foreach ([$media, $avatar] as $item) {
            $this->assertTrue(Gate::forUser($owner)->allows('view', $item));
            $this->assertTrue($item->isViewableBy($owner));
            $this->assertTrue(Media::query()->viewableBy($owner)->whereKey($item->id)->exists());
        }
    }
}
