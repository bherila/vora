<?php

namespace Tests\Feature\Profile;

use App\Models\Character;
use App\Models\Favorite;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The profile-as-container surfaces: /me renders the owner's own profile in
 * editable mode, and a visitor's profile payload carries the character strip
 * plus the viewer's own favorited state.
 */
class SelfProfileTest extends TestCase
{
    use RefreshDatabase;

    private function fakeStorage(): void
    {
        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://r2.example/view');
        });
    }

    public function test_me_hydrates_the_owner_profile_and_links_to_the_edit_page(): void
    {
        $user = User::factory()->approved()->create(['bio' => 'Owner biography.']);

        $response = $this->actingAs($user)->get('/me')->assertOk();
        $data = $this->initialData($response->getContent());

        $this->assertTrue($data['followProfile']['is_self']);
        // The editable block moved to /me/edit; /me no longer carries it.
        $this->assertArrayNotHasKey('profileEditable', $data);
    }

    public function test_edit_page_hydrates_the_owner_editable_profile(): void
    {
        $user = User::factory()->approved()->create([
            'bio' => 'Owner biography.',
            'pronouns' => 'she/her',
        ]);

        $response = $this->actingAs($user)->get('/me/edit')->assertOk();
        $response->assertSee('id="profile-edit"', false);
        $data = $this->initialData($response->getContent());

        $this->assertSame('Owner biography.', $data['profileEditable']['bio']);
        $this->assertSame('she/her', $data['profileEditable']['pronouns']);
        $this->assertArrayHasKey('location', $data['profileEditable']);
    }

    public function test_edit_page_requires_sign_in(): void
    {
        $this->get('/me/edit')->assertRedirect();
    }

    /**
     * Personas are opt-in: a user who has never created one must see no persona
     * affordances hydrated into /me — no identity counts, no character records —
     * and /me no longer carries the feed onboarding checklist (it lives on /feed).
     */
    public function test_me_hydrates_no_persona_affordances_for_a_persona_free_user(): void
    {
        $user = User::factory()->approved()->create();

        $data = $this->initialData($this->actingAs($user)->get('/me')->assertOk()->getContent());

        $this->assertSame([], $data['followProfile']['characters']);
        $this->assertSame([], $data['profileCharacters']);
        $this->assertNull($data['profileIdentityCounts']);
        $this->assertArrayNotHasKey('feedOnboarding', $data);
    }

    public function test_me_hydrates_per_identity_content_totals_once_a_persona_exists(): void
    {
        $this->fakeStorage();
        $user = User::factory()->approved()->create();
        $character = Character::factory()->for($user)->create();

        Media::factory()->for($user)->approved()->create();
        Media::factory()->for($user)->approved()->create(['character_id' => $character->id]);
        Post::factory()->for($user)->approved()->create();

        $data = $this->initialData($this->actingAs($user)->get('/me')->assertOk()->getContent());

        $this->assertSame(2, $data['profileIdentityCounts']['self']); // media + post
        $this->assertSame(1, $data['profileIdentityCounts']['characters'][(string) $character->id]);
    }

    /**
     * Decode the hydrated initial-data JSON out of a rendered page.
     *
     * @return array<string, mixed>
     */
    private function initialData(string $html): array
    {
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);
        $this->assertArrayHasKey(1, $matches, 'initial-data script not found');

        /** @var array<string, mixed> */
        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_profile_payload_exposes_the_character_strip_and_viewer_favorite_state(): void
    {
        $this->fakeStorage();
        User::factory()->create(); // spacer so nobody under test is the admin (id 1)
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        Character::factory()->for($owner)->create(['display_name' => 'Aria']);

        $this->actingAs($viewer)->getJson("/api/users/{$owner->id}")
            ->assertOk()
            ->assertJsonPath('data.is_self', false)
            ->assertJsonPath('data.characters.0.display_name', 'Aria')
            ->assertJsonPath('data.viewer_favorited', false);

        Favorite::query()->create([
            'user_id' => $viewer->id,
            'favoritable_type' => $owner->getMorphClass(),
            'favoritable_id' => $owner->id,
        ]);

        $this->actingAs($viewer)->getJson("/api/users/{$owner->id}")
            ->assertOk()
            ->assertJsonPath('data.viewer_favorited', true);
    }

    public function test_owner_profile_character_strip_does_not_enumerate_separate_personas_to_other_users(): void
    {
        $this->fakeStorage();
        User::factory()->create(); // spacer so nobody under test is the admin (id 1)
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        Character::factory()->for($owner)->create([
            'display_name' => 'Linked Persona',
            'is_linked' => true,
        ]);
        Character::factory()->for($owner)->create([
            'display_name' => 'Separate Persona',
            'is_linked' => false,
        ]);

        $this->actingAs($viewer)
            ->getJson("/api/users/{$owner->id}")
            ->assertOk()
            ->assertJsonCount(1, 'data.characters')
            ->assertJsonPath('data.characters.0.display_name', 'Linked Persona')
            ->assertJsonMissing(['display_name' => 'Separate Persona']);

        $pageData = $this->initialData(
            $this->actingAs($viewer)->get("/users/{$owner->id}")->assertOk()->getContent(),
        );
        $this->assertSame(['Linked Persona'], array_column($pageData['followProfile']['characters'], 'display_name'));
    }

    public function test_owner_and_admin_retain_separate_personas_in_owner_profile_payloads(): void
    {
        $this->fakeStorage();
        $admin = User::factory()->admin()->approved()->create();
        $owner = User::factory()->approved()->create();
        Character::factory()->for($owner)->create([
            'display_name' => 'Separate Persona',
            'is_linked' => false,
        ]);

        $ownerData = $this->initialData(
            $this->actingAs($owner)->get('/me')->assertOk()->getContent(),
        );
        $this->assertSame('Separate Persona', $ownerData['followProfile']['characters'][0]['display_name']);

        $this->actingAs($admin)
            ->getJson("/api/users/{$owner->id}")
            ->assertOk()
            ->assertJsonPath('data.characters.0.display_name', 'Separate Persona');
    }
}
