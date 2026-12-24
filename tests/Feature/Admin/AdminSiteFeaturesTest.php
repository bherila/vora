<?php

namespace Tests\Feature\Admin;

use App\Enums\SiteFeature;
use App\Enums\SitePreference;
use App\Models\SiteFeatureChange;
use App\Models\User;
use App\Support\InstanceFeatures;
use App\Support\RateLimits;
use App\Support\SiteFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AdminSiteFeaturesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('admin-site-features');
    }

    /**
     * @param  array<string, bool>  $features
     * @param  array<string, string>  $preferences
     */
    private function saveAs(User $admin, array $features, array $preferences = [], ?int $revision = null): TestResponse
    {
        return $this->actingAs($admin)->putJson('/api/admin/features', [
            'revision' => $revision ?? app(SiteFeatures::class)->revision(),
            'features' => $features,
            'preferences' => $preferences,
        ]);
    }

    /** @return array<string, mixed> */
    private function navbar(User $user): array
    {
        app()->forgetScopedInstances();
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $this->actingAs($user)->get('/user/settings')->assertOk()->getContent(), $matches);

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['navbar'];
    }

    public function test_an_admin_sets_the_site_color_for_everyone(): void
    {
        $this->actingAs(User::factory()->admin()->create());
        $this->get('/admin/app-icon')->assertOk()->assertSee('data-accent="ocean"', false);

        $save = fn (string $accent) => $this->putJson('/api/admin/features', ['revision' => 0, 'features' => [], 'preferences' => ['accent' => $accent]]);
        $save('crimson')->assertUnprocessable();
        $save('forest')->assertOk();

        $this->get('/admin')->assertOk()->assertSee('data-accent="forest"', false);
        $this->actingAs(User::factory()->approved()->create())->get('/user/settings')->assertOk()->assertSee('data-accent="forest"', false);
    }

    public function test_only_admins_can_open_or_change_site_features(): void
    {
        $this->get('/admin/features')->assertRedirect(route('login'));
        $this->getJson('/api/admin/features')->assertUnauthorized();
        $this->putJson('/api/admin/features', ['revision' => 0, 'features' => ['chat' => false], 'preferences' => []])->assertUnauthorized();

        // Account 1 is always an administrator.
        $admin = User::factory()->admin()->create();
        $member = User::factory()->approved()->create();
        $this->actingAs($member)->get('/admin/features')->assertForbidden();
        $this->getJson('/api/admin/features')->assertForbidden();
        $this->saveAs($member, ['chat' => false])->assertForbidden();
        $this->assertFalse(app(SiteFeatures::class)->isSaved());

        $this->actingAs($admin)->get('/admin/features')->assertOk()->assertSee('id="admin-features"', false)
            ->assertSee('<a href="/admin/features" data-nav="admin.features" aria-current="page"', false);
    }

    public function test_the_page_lists_every_feature_and_preference_from_the_enums(): void
    {
        $admin = User::factory()->admin()->create();
        $data = $this->actingAs($admin)->getJson('/api/admin/features')->assertOk()->json('data');

        $this->assertSame(0, $data['revision']);
        $this->assertFalse($data['saved']);
        $this->assertSame(array_map(fn (SiteFeature $feature): string => $feature->value, SiteFeature::cases()), array_column($data['features'], 'key'));
        foreach ($data['features'] as $row) {
            $feature = SiteFeature::from($row['key']);
            $this->assertSame($feature->label(), $row['label']);
            $this->assertSame($feature->description(), $row['description']);
            $this->assertNotSame('', $row['description']);
            $this->assertSame(app(SiteFeatures::class)->enabled($feature), $row['enabled']);
            $this->assertSame(array_map(fn (SiteFeature $required): string => $required->value, $feature->requires()), $row['requires']);
        }
        $this->assertSame(array_map(fn (SitePreference $preference): string => $preference->value, SitePreference::cases()), array_column($data['preferences'], 'key'));
        $home = collect($data['preferences'])->firstWhere('key', 'signed_in_home');
        $this->assertSame([
            ['value' => 'events', 'label' => 'Events', 'requires' => 'events', 'notice' => null],
            ['value' => 'feed', 'label' => 'Feed', 'requires' => 'feed', 'notice' => null],
            ['value' => 'settings', 'label' => 'Settings', 'requires' => null, 'notice' => null],
        ], $home['options']);
        $this->assertSame(['taken', 'recent'], array_column(collect($data['preferences'])->firstWhere('key', 'gallery_sort')['options'], 'value'));
        $this->assertSame([], $data['changes']);
    }

    public function test_a_save_applies_every_change_together_on_the_next_request_and_is_audited(): void
    {
        config(['instance.modules.chat' => true, 'instance.modules.events' => false]);
        $admin = User::factory()->admin()->create(['display_name' => 'Ada Admin']);
        $member = User::factory()->approved()->create();

        $this->saveAs($admin, ['chat' => false, 'events' => true], ['library_name' => 'my_collection', 'gallery_sort' => 'recent'])
            ->assertOk()
            ->assertJsonPath('message', 'Saved. Changes apply on everyone’s next page load.')
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('data.saved', true);

        app()->forgetScopedInstances();
        $this->assertFalse(InstanceFeatures::enabled('chat'));
        $this->assertTrue(InstanceFeatures::enabled('events'));
        $this->assertSame('my_collection', app(SiteFeatures::class)->preference(SitePreference::LibraryName));
        $this->actingAs($member)->getJson('/api/chat/conversations')->assertNotFound();
        $this->getJson('/api/events')->assertOk();

        $change = SiteFeatureChange::query()->sole();
        $this->assertSame($admin->id, $change->user_id);
        $this->assertSame(1, $change->revision);
        $this->assertSame(SiteFeatureChange::SOURCE_ADMIN, $change->source);
        $this->assertSame([
            ['kind' => 'feature', 'key' => 'chat', 'from' => true, 'to' => false],
            ['kind' => 'feature', 'key' => 'events', 'from' => false, 'to' => true],
            ['kind' => 'preference', 'key' => 'library_name', 'from' => 'library', 'to' => 'my_collection'],
            ['kind' => 'preference', 'key' => 'gallery_sort', 'from' => 'taken', 'to' => 'recent'],
        ], $change->changes);

        $recent = $this->actingAs($admin)->getJson('/api/admin/features')->assertOk()->json('data.changes');
        $this->assertCount(1, $recent);
        $this->assertSame(['id' => $admin->id, 'name' => 'Ada Admin'], $recent[0]['actor']);
        $this->assertSame([
            ['kind' => 'feature', 'key' => 'chat', 'label' => 'Messaging', 'from' => 'On', 'to' => 'Off'],
            ['kind' => 'feature', 'key' => 'events', 'label' => 'Events', 'from' => 'Off', 'to' => 'On'],
            ['kind' => 'preference', 'key' => 'library_name', 'label' => 'What the Library is called', 'from' => 'Library', 'to' => 'My collection'],
            ['kind' => 'preference', 'key' => 'gallery_sort', 'label' => 'Default order of Event galleries', 'from' => 'Time taken', 'to' => 'Recently uploaded'],
        ], $recent[0]['changes']);
    }

    public function test_saving_the_current_values_writes_nothing(): void
    {
        $admin = User::factory()->admin()->create();
        $current = app(SiteFeatures::class);

        $this->saveAs($admin, $current->all(), $current->preferences())->assertOk()
            ->assertJsonPath('message', 'Nothing changed.')
            ->assertJsonPath('data.revision', 0);
        $this->assertFalse(app(SiteFeatures::class)->isSaved());
        $this->assertSame(0, SiteFeatureChange::query()->count());
    }

    public function test_a_stale_revision_is_refused_and_the_newer_change_is_kept(): void
    {
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $this->saveAs($other, ['chat' => false])->assertOk();

        $this->saveAs($admin, ['chat' => true, 'stories' => false], [], 0)
            ->assertStatus(409)
            ->assertJsonPath('success', false)
            ->assertJsonPath('data.revision', 1)
            ->assertJsonPath('message', 'Someone else changed these settings after you opened this page. Reload to see their changes, then make yours again.');

        app()->forgetScopedInstances();
        $this->assertFalse(InstanceFeatures::enabled('chat'));
        $this->assertTrue(InstanceFeatures::enabled('stories'));
        $this->assertSame([$other->id], SiteFeatureChange::query()->pluck('user_id')->all());
    }

    public function test_a_reload_after_a_refused_save_shows_the_newer_settings_in_a_long_lived_process(): void
    {
        // Each request below starts as a fresh one would in a long-lived
        // worker: scoped services are rebuilt, but the router keeps the
        // controller it built for the first request.
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        $this->actingAs($admin)->getJson('/api/admin/features')->assertOk()->assertJsonPath('data.revision', 0);

        app()->forgetScopedInstances();
        $this->saveAs($other, ['chat' => false], [], 0)->assertOk()->assertJsonPath('data.revision', 1);

        app()->forgetScopedInstances();
        $this->saveAs($admin, ['stories' => false], [], 0)->assertStatus(409)->assertJsonPath('data.revision', 1);

        app()->forgetScopedInstances();
        $reloaded = $this->actingAs($admin)->getJson('/api/admin/features')->assertOk()->assertJsonPath('data.revision', 1);
        $features = collect($reloaded->json('data.features'))->keyBy('key');
        $this->assertFalse($features['chat']['enabled']);
        $this->assertTrue($features['stories']['enabled']);
    }

    public function test_input_is_allowlisted_and_bounded(): void
    {
        $admin = User::factory()->admin()->create();
        $bad = [
            'unknown feature' => [['revision' => 0, 'features' => ['billing' => true], 'preferences' => []], 'features'],
            'non-boolean feature' => [['revision' => 0, 'features' => ['chat' => 'maybe'], 'preferences' => []], 'features.chat'],
            'unknown preference' => [['revision' => 0, 'features' => [], 'preferences' => ['theme' => 'dark']], 'preferences'],
            'unsupported preference value' => [['revision' => 0, 'features' => [], 'preferences' => ['gallery_sort' => 'random']], 'preferences.gallery_sort'],
            'preference value of the wrong type' => [['revision' => 0, 'features' => [], 'preferences' => ['gallery_sort' => ['recent']]], 'preferences.gallery_sort'],
            'features not a list of switches' => [['revision' => 0, 'features' => 'chat', 'preferences' => []], 'features'],
            'missing revision' => [['features' => ['chat' => false], 'preferences' => []], 'revision'],
            'negative revision' => [['revision' => -1, 'features' => ['chat' => false], 'preferences' => []], 'revision'],
            'oversized revision' => [['revision' => 2_147_483_648, 'features' => ['chat' => false], 'preferences' => []], 'revision'],
            'missing features' => [['revision' => 0, 'preferences' => []], 'features'],
        ];
        foreach ($bad as $case => [$payload, $field]) {
            $this->actingAs($admin)->putJson('/api/admin/features', $payload)->assertUnprocessable()->assertJsonValidationErrorFor($field);
            $this->assertFalse(app(SiteFeatures::class)->isSaved(), $case);
        }
        $this->assertSame(0, SiteFeatureChange::query()->count());
    }

    public function test_a_missing_dependency_is_explained_and_nothing_is_switched_on_to_satisfy_it(): void
    {
        config(['instance.modules.events' => false, 'instance.modules.following' => false, 'instance.modules.chat' => false]);
        $admin = User::factory()->admin()->create();

        $features = collect($this->actingAs($admin)->getJson('/api/admin/features')->assertOk()->json('data.features'))->keyBy('key');
        $this->assertSame(['following'], $features['chat']['requires']);

        $this->saveAs($admin, ['chat' => true])->assertUnprocessable()->assertJsonValidationErrors([
            'features.chat' => 'Messaging needs Following. Without Events, only mutual followers can message each other. Turn on Following as well, or leave Messaging off.',
        ]);
        app()->forgetScopedInstances();
        $this->assertFalse(InstanceFeatures::enabled('following'));
        $this->assertFalse(InstanceFeatures::enabled('chat'));
        $this->assertFalse(app(SiteFeatures::class)->isSaved());

        // Turning off what another feature needs is refused the same way.
        config(['instance.modules.following' => true, 'instance.modules.chat' => true]);
        $this->saveAs($admin, ['following' => false])->assertUnprocessable()->assertJsonValidationErrorFor('features.chat');

        $this->saveAs($admin, ['chat' => false, 'following' => false])->assertOk();
    }

    public function test_a_newly_chosen_home_must_be_available_but_a_kept_one_falls_back(): void
    {
        config(['instance.modules.events' => false, 'instance.modules.feed' => true]);
        $admin = User::factory()->admin()->create();

        $this->saveAs($admin, [], ['signed_in_home' => 'events'])->assertUnprocessable()
            ->assertJsonValidationErrors(['preferences.signed_in_home' => 'Events needs Events. Turn on Events or choose another option.']);
        $this->saveAs($admin, [], ['guest_home' => 'event_welcome'])->assertUnprocessable()->assertJsonValidationErrorFor('preferences.guest_home');
        $this->saveAs($admin, ['events' => true], ['signed_in_home' => 'events', 'guest_home' => 'event_welcome'])->assertOk();

        // Turning Events off keeps both choices for when it returns; meanwhile
        // members start at the feed and guests get the Home page.
        $this->saveAs($admin, ['events' => false], ['signed_in_home' => 'events', 'guest_home' => 'event_welcome'])->assertOk();
        app()->forgetScopedInstances();
        $this->assertSame('events', app(SiteFeatures::class)->preference(SitePreference::SignedInHome));
        $this->assertSame('/feed', InstanceFeatures::homePath());
        $this->assertFalse(app(SiteFeatures::class)->showsEventWelcome());
        $this->app['auth']->forgetGuards();
        $this->get('/')->assertOk()->assertDontSee('Share photos and videos from your events');
    }

    public function test_command_line_changes_are_audited_without_an_account(): void
    {
        $this->artisan('ops:site-features', ['--set' => ['chat=off']])->assertSuccessful()->expectsOutput('Saved.');
        $this->artisan('ops:site-features', ['--set' => ['chat=off']])->assertSuccessful()->expectsOutput('Nothing changed.');

        $change = SiteFeatureChange::query()->sole();
        $this->assertNull($change->user_id);
        $this->assertSame(SiteFeatureChange::SOURCE_CONSOLE, $change->source);
        $this->assertSame([['kind' => 'feature', 'key' => 'chat', 'from' => true, 'to' => false]], $change->changes);

        $admin = User::factory()->admin()->create();
        $entry = $this->actingAs($admin)->getJson('/api/admin/features')->assertOk()->json('data.changes.0');
        $this->assertNull($entry['actor']);
        $this->assertSame('console', $entry['source']);
    }

    public function test_saves_have_their_own_limit_per_admin(): void
    {
        $admin = User::factory()->admin()->create();
        $other = User::factory()->admin()->create();
        for ($i = 0; $i < RateLimits::ADMIN_SITE_FEATURES_PER_MINUTE; $i++) {
            $this->saveAs($admin, ['chat' => $i % 2 === 0])->assertOk();
        }
        $this->saveAs($admin, ['chat' => true])->assertTooManyRequests();
        $this->saveAs($other, ['chat' => true])->assertOk();
        // Reading the page is not limited by saves.
        $this->actingAs($admin)->getJson('/api/admin/features')->assertOk();
    }

    public function test_the_account_menu_names_the_library_by_the_site_preference(): void
    {
        config(['instance.modules.library' => true, 'instance.modules.events' => true, 'instance.preferences.library_name' => 'library']);
        User::factory()->admin()->create();
        $member = User::factory()->approved()->create();
        $labels = fn (): array => array_column($this->navbar($member)['accountMenu']['items'], 'label');

        // Events on no longer renames it: the preference does.
        $this->assertContains('Library', $labels());
        $this->assertNotContains('My collection', $labels());

        // Nor does Events off keep the old "Library" label against the preference.
        app(SiteFeatures::class)->save(['events' => false], ['library_name' => 'my_collection'], 0);
        $this->assertContains('My collection', $labels());
        $this->assertNotContains('Library', $labels());
    }
}
