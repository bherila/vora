<?php

namespace Tests\Feature\Media;

use App\Enums\RestrictionCapability;
use App\Models\Character;
use App\Models\Media;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\FileStorageService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Explore's optional uploader byline (an instance setting) and the viewer's
 * own "Show my media" preference.
 */
class ExploreBylineTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // User id 1 is always an admin; create it first so other accounts are not.
        $this->admin = User::factory()->approved()->create();
        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://r2.example/view');
        });
    }

    private function showUploaders(): void
    {
        app(SettingsService::class)->setExploreShowsUploader(true);
    }

    public function test_bylines_are_off_by_default(): void
    {
        $owner = User::factory()->approved()->create(['display_name' => 'Ada']);
        $viewer = User::factory()->approved()->create();
        Media::factory()->for($owner)->approved()->create();

        $item = $this->actingAs($viewer)->getJson('/api/explore')->assertOk()->json('data.0');

        $this->assertArrayNotHasKey('byline', $item);
    }

    public function test_account_media_names_the_account_when_bylines_are_on(): void
    {
        $this->showUploaders();
        $owner = User::factory()->approved()->create(['display_name' => 'Ada']);
        $viewer = User::factory()->approved()->create();
        Media::factory()->for($owner)->approved()->create();

        $this->actingAs($viewer)->getJson('/api/explore')
            ->assertOk()
            ->assertJsonPath('data.0.byline.display_name', 'Ada')
            ->assertJsonPath('data.0.byline.href', "/users/{$owner->id}")
            ->assertJsonPath('data.0.byline.is_self', false);
    }

    public function test_separate_persona_media_names_only_the_persona(): void
    {
        $this->showUploaders();
        $owner = User::factory()->approved()->create(['display_name' => 'Ada Private', 'name' => 'Ada Real Name']);
        $viewer = User::factory()->approved()->create();
        $persona = Character::factory()->for($owner)->create(['display_name' => 'Moth', 'is_linked' => false]);
        Media::factory()->for($owner)->approved()->create(['character_id' => $persona->id]);

        $response = $this->actingAs($viewer)->getJson('/api/explore')
            ->assertOk()
            ->assertJsonPath('data.0.byline.display_name', 'Moth')
            ->assertJsonPath('data.0.byline.href', "/c/{$persona->ulid}");

        $body = (string) $response->getContent();
        $this->assertStringNotContainsString('Ada Private', $body);
        $this->assertStringNotContainsString('Ada Real Name', $body);
        $this->assertStringNotContainsString("/users/{$owner->id}", $body);
    }

    public function test_linked_persona_media_names_the_persona_it_was_shared_as(): void
    {
        $this->showUploaders();
        $owner = User::factory()->approved()->create(['display_name' => 'Ada']);
        $viewer = User::factory()->approved()->create();
        $persona = Character::factory()->for($owner)->create(['display_name' => 'Moth', 'is_linked' => true]);
        Media::factory()->for($owner)->approved()->create(['character_id' => $persona->id]);

        $this->actingAs($viewer)->getJson('/api/explore')
            ->assertOk()
            ->assertJsonPath('data.0.byline.display_name', 'Moth')
            ->assertJsonPath('data.0.byline.href', "/c/{$persona->ulid}");
    }

    public function test_media_of_a_deleted_persona_never_falls_back_to_the_account(): void
    {
        $this->showUploaders();
        $owner = User::factory()->approved()->create(['display_name' => 'Ada Private']);
        $viewer = User::factory()->approved()->create();
        $persona = Character::factory()->for($owner)->create(['is_linked' => false]);
        Media::factory()->for($owner)->approved()->create(['character_id' => $persona->id]);
        $persona->delete();

        $response = $this->actingAs($viewer)->getJson('/api/explore')->assertOk();

        foreach ($response->json('data') as $item) {
            $this->assertNull($item['byline']);
        }
        $this->assertStringNotContainsString('Ada Private', (string) $response->getContent());
    }

    public function test_the_viewers_own_media_is_marked_and_links_to_their_page(): void
    {
        $this->showUploaders();
        $viewer = User::factory()->approved()->create(['display_name' => 'Me']);
        Media::factory()->for($viewer)->approved()->create();

        $this->actingAs($viewer)->getJson('/api/explore')
            ->assertOk()
            ->assertJsonPath('data.0.byline.is_self', true)
            ->assertJsonPath('data.0.byline.href', '/me');
    }

    public function test_hiding_own_media_drops_the_viewers_account_and_persona_media(): void
    {
        $other = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $persona = Character::factory()->for($viewer)->create(['is_linked' => false]);
        $theirs = Media::factory()->for($other)->approved()->create();
        $mine = Media::factory()->for($viewer)->approved()->create();
        $minePersona = Media::factory()->for($viewer)->approved()->create(['character_id' => $persona->id]);

        $ids = collect($this->actingAs($viewer)->getJson('/api/explore')->assertOk()->json('data'))->pluck('id');
        $this->assertEqualsCanonicalizing([$theirs->id, $mine->id, $minePersona->id], $ids->all());

        $this->actingAs($viewer)->patchJson('/api/account', ['explore_include_own' => false])
            ->assertOk()
            ->assertJsonPath('data.explore_include_own', false);

        $ids = collect($this->actingAs($viewer->fresh())->getJson('/api/explore')->assertOk()->json('data'))->pluck('id');
        $this->assertSame([$theirs->id], $ids->all());
    }

    public function test_a_viewer_restricted_from_others_media_still_sees_their_own(): void
    {
        $other = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create(['explore_include_own' => false]);
        Media::factory()->for($other)->approved()->create();
        $mine = Media::factory()->for($viewer)->approved()->create();
        UserRestriction::factory()->for($viewer)->capability(RestrictionCapability::MediaView)->create([
            'reason' => 'Capability restricted for testing.',
        ]);

        $ids = collect($this->actingAs($viewer)->getJson('/api/explore')->assertOk()->json('data'))->pluck('id');

        $this->assertSame([$mine->id], $ids->all());
    }

    public function test_the_explore_page_sends_the_saved_preference(): void
    {
        $viewer = User::factory()->approved()->create(['explore_include_own' => false]);

        $html = (string) $this->actingAs($viewer)->get('/explore')->assertOk()->getContent();
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);
        $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        $explore = $payload['initialData']['explore'] ?? $payload['explore'];

        $this->assertFalse($explore['include_own']);
    }

    public function test_new_accounts_include_their_own_media(): void
    {
        $viewer = User::factory()->approved()->create();

        $this->assertTrue($viewer->explore_include_own);
        $this->assertTrue($viewer->fresh()->explore_include_own);
    }

    public function test_only_admins_change_the_byline_setting(): void
    {
        $member = User::factory()->approved()->create();

        $this->actingAs($member)->putJson('/api/admin/media/settings', ['explore_show_uploader' => true])->assertForbidden();
        $this->assertFalse(app(SettingsService::class)->exploreShowsUploader());

        $this->actingAs($this->admin)->putJson('/api/admin/media/settings', ['explore_show_uploader' => true])
            ->assertOk()
            ->assertJsonPath('data.explore_show_uploader', true);
        $this->assertTrue(app(SettingsService::class)->exploreShowsUploader());

        $this->actingAs($this->admin)->putJson('/api/admin/media/settings', [])->assertUnprocessable();
    }

    public function test_the_admin_media_page_sends_the_current_setting(): void
    {
        $this->showUploaders();

        $html = (string) $this->actingAs($this->admin)->get('/admin/media')->assertOk()->getContent();
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);
        $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        $settings = $payload['initialData']['media_settings'] ?? $payload['media_settings'];

        $this->assertTrue($settings['explore_show_uploader']);
    }
}
