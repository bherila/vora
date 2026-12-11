<?php

namespace Tests\Feature\Characters;

use App\Enums\Audience;
use App\Models\Character;
use App\Models\FollowRequest;
use App\Models\User;
use App\Services\Profile\PersonaFollowerList;
use App\Support\ActiveIdentity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The persona followers page (/c/{ulid}/followers). It shares
 * PersonaFollowerList with GET /api/characters/{character}/followers, so the
 * property under test throughout is parity: whoever the API refuses gets the
 * same refusal from the page, and the page hydrates exactly the API's rows.
 */
class PersonaFollowersPageTest extends TestCase
{
    use RefreshDatabase;

    private function follow(User $requester, User $recipient, ?Character $persona = null, ?string $at = null): void
    {
        FollowRequest::query()->create([
            'requester_id' => $requester->id,
            'recipient_id' => $recipient->id,
            'recipient_character_id' => $persona?->id,
            'status' => FollowRequest::STATUS_ACCEPTED,
            'responded_at' => $at ?? now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function initialData(string $html): array
    {
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);
        $this->assertArrayHasKey(1, $matches, 'initial-data script not found');

        /** @var array<string, mixed> */
        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{0: TestResponse, 1: TestResponse}
     */
    private function pageAndApi(Character $persona, string $query = ''): array
    {
        return [
            $this->get("/c/{$persona->ulid}/followers{$query}"),
            $this->getJson("/api/characters/{$persona->id}/followers{$query}"),
        ];
    }

    /**
     * The owner's own navbar names their personas, so only a non-owner's
     * refusal page is checked for the persona's name.
     */
    private function assertSameRefusal(Character $persona, string $query = '', bool $viewerIsOwner = false): void
    {
        [$page, $api] = $this->pageAndApi($persona, $query);
        $page->assertNotFound();
        $api->assertNotFound();
        $this->assertSame('Not found.', $page->exception?->getMessage());
        $this->assertSame('Not found.', $api->json('message'));
        if (! $viewerIsOwner) {
            $this->assertStringNotContainsString($persona->display_name, $page->getContent());
        }
    }

    public function test_page_hydrates_exactly_the_api_payload_and_an_owner_free_persona_card(): void
    {
        User::factory()->create(); // spacer so nobody under test is the admin (id 1)
        $owner = User::factory()->approved()->create(['name' => 'Owner Sentinel', 'display_name' => 'Owner Sentinel']);
        $viewer = User::factory()->approved()->create();
        $alice = User::factory()->approved()->create(['display_name' => 'Alice']);
        $persona = Character::factory()->for($owner)->create(['display_name' => 'Kira', 'is_linked' => true]);
        $this->follow($alice, $owner, $persona);

        [$page, $api] = $this->actingAs($viewer)->pageAndApi($persona);
        $data = $this->initialData($page->assertOk()->assertViewIs('user.persona-followers')->getContent());

        $this->assertSame($api->assertOk()->json('data'), $data['personaFollowers']['followers']);
        $this->assertSame(1, $data['personaFollowers']['followers']['count']);
        $this->assertSame($alice->id, $data['personaFollowers']['followers']['followers'][0]['follower']['id']);
        $this->assertSame(
            ['id', 'ulid', 'display_name', 'description', 'avatar_url', 'avatar_crop', 'user_type', 'gender', 'href'],
            array_keys($data['personaFollowers']['persona']),
        );
        $this->assertSame("/c/{$persona->ulid}", $data['personaFollowers']['persona']['href']);
        $this->assertNull($data['profileViewAs']);
        // Even a Linked persona's followers page carries no owner reference;
        // the owner meta belongs to the profile page alone.
        $this->assertStringNotContainsString('Owner Sentinel', $page->getContent());
        $this->assertStringNotContainsString("/users/{$owner->id}", $page->getContent());
    }

    public function test_separate_persona_page_lists_only_persona_followers_and_never_the_owner(): void
    {
        User::factory()->create();
        $owner = User::factory()->approved()->create([
            'name' => 'Owner Correlation Sentinel',
            'display_name' => 'Owner Correlation Sentinel',
            'email' => 'owner-correlation-sentinel@example.test',
        ]);
        $accountFollower = User::factory()->approved()->create(['display_name' => 'Account Follower']);
        $personaFollower = User::factory()->approved()->create(['display_name' => 'Persona Follower']);
        $persona = Character::factory()->for($owner)->create(['display_name' => 'Vex', 'is_linked' => false]);
        $this->follow($accountFollower, $owner);
        $this->follow($personaFollower, $owner, $persona);
        // A legacy self-follow must not put the owner in the list.
        $this->follow($owner, $owner, $persona);

        [$page, $api] = $this->actingAs($personaFollower)->pageAndApi($persona);
        $html = $page->assertOk()->getContent();
        $followers = $this->initialData($html)['personaFollowers']['followers'];

        $this->assertSame($api->assertOk()->json('data'), $followers);
        $this->assertSame(1, $followers['count']);
        $this->assertTrue($followers['viewer_is_following']);
        $this->assertSame([$personaFollower->id], array_column(array_column($followers['followers'], 'follower'), 'id'));
        $this->assertArrayNotHasKey('target', $followers['followers'][0]);
        foreach (['Owner Correlation Sentinel', 'owner-correlation-sentinel@example.test', "/users/{$owner->id}", 'Account Follower'] as $leak) {
            $this->assertStringNotContainsString($leak, $html);
        }
    }

    public function test_hidden_missing_and_deleted_personas_share_the_apis_generic_404(): void
    {
        User::factory()->create();
        $owner = User::factory()->approved()->create();
        $stranger = User::factory()->approved()->create();
        $follower = User::factory()->approved()->create();
        $this->follow($follower, $owner);
        $hidden = Character::factory()->for($owner)->audience(Audience::Followers)->create(['display_name' => 'Hidden Persona']);
        $deleted = Character::factory()->for($owner)->create(['display_name' => 'Deleted Persona']);
        $deleted->delete();

        $this->actingAs($stranger);
        $this->assertSameRefusal($hidden);
        $missing = $this->get('/c/'.((string) Str::ulid()).'/followers')->assertNotFound();
        $this->assertSame('Not found.', $missing->exception?->getMessage());

        // The audience admits the owner's follower and the owner, on both routes.
        foreach ([$follower, $owner] as $admitted) {
            [$page, $api] = $this->actingAs($admitted)->pageAndApi($hidden);
            $page->assertOk();
            $api->assertOk();
        }

        // Soft-deleted: 404 even for the owner, as on the API.
        $this->actingAs($owner);
        $this->get("/c/{$deleted->ulid}/followers")->assertNotFound();
        $this->getJson("/api/characters/{$deleted->id}/followers")->assertNotFound();
    }

    public function test_inactive_or_unapproved_owner_404s_on_both_routes(): void
    {
        User::factory()->create();
        $viewer = User::factory()->approved()->create();
        $deactivated = Character::factory()
            ->for(User::factory()->approved()->create(['deactivated_at' => now()]))
            ->create();
        $unapproved = Character::factory()->for(User::factory()->create(['approved_at' => null]))->create();

        $this->actingAs($viewer);
        $this->assertSameRefusal($deactivated);
        $this->assertSameRefusal($unapproved);
    }

    public function test_blocked_viewers_get_the_same_404_from_page_and_api(): void
    {
        User::factory()->create();
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $persona = Character::factory()->for($owner)->create(['display_name' => 'Kira', 'is_linked' => false]);
        $this->follow($viewer, $owner, $persona);

        $this->actingAs($viewer)->get("/c/{$persona->ulid}/followers")->assertOk();

        $this->actingAs($owner)->postJson("/api/users/{$viewer->id}/block")->assertCreated();

        $this->actingAs($viewer);
        $this->assertSameRefusal($persona);
        // Switching the viewer's authoring identity does not reopen it.
        $viewerPersona = Character::factory()->for($viewer)->create();
        $this->withSession([ActiveIdentity::SESSION_KEY => $viewerPersona->id]);
        $this->assertSameRefusal($persona);
    }

    public function test_viewer_block_of_a_listed_follower_removes_them_from_page_and_api_alike(): void
    {
        User::factory()->create();
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $blocked = User::factory()->approved()->create(['display_name' => 'Blocked Follower']);
        $kept = User::factory()->approved()->create(['display_name' => 'Kept Follower']);
        $persona = Character::factory()->for($owner)->create();
        $this->follow($blocked, $owner, $persona);
        $this->follow($kept, $owner, $persona);

        $this->actingAs($viewer)->postJson("/api/users/{$blocked->id}/block")->assertCreated();

        [$page, $api] = $this->pageAndApi($persona);
        $html = $page->assertOk()->getContent();
        $followers = $this->initialData($html)['personaFollowers']['followers'];
        $this->assertSame($api->assertOk()->json('data'), $followers);
        $this->assertSame([$kept->id], array_column(array_column($followers['followers'], 'follower'), 'id'));
        $this->assertStringNotContainsString('Blocked Follower', $html);
    }

    public function test_personas_module_off_404s_the_page_like_the_api(): void
    {
        User::factory()->create();
        $owner = User::factory()->approved()->create();
        $persona = Character::factory()->for($owner)->create();
        config(['instance.modules.personas' => false]);

        $this->actingAs($owner);
        $this->get("/c/{$persona->ulid}/followers")->assertNotFound();
        $this->getJson("/api/characters/{$persona->id}/followers")->assertNotFound();
    }

    public function test_signed_out_visitors_are_sent_to_sign_in(): void
    {
        User::factory()->create();
        $persona = Character::factory()->for(User::factory()->approved()->create())->create(['display_name' => 'Kira']);

        $response = $this->get("/c/{$persona->ulid}/followers")->assertRedirect(route('login'));
        $this->assertStringNotContainsString('Kira', $response->getContent());
        $this->getJson("/api/characters/{$persona->id}/followers")->assertUnauthorized();
    }

    public function test_owner_preview_uses_the_simulated_viewer_and_refuses_anyone_else(): void
    {
        User::factory()->create();
        $owner = User::factory()->approved()->create();
        $stranger = User::factory()->approved()->create();
        $alice = User::factory()->approved()->create();
        $persona = Character::factory()->for($owner)->audience(Audience::Followers)->create(['is_linked' => false]);
        $this->follow($alice, $owner, $persona);

        // Public cannot see a Followers persona: 404 on both routes.
        $this->actingAs($owner)->withSession([ActiveIdentity::SESSION_KEY => $persona->id]);
        $this->assertSameRefusal($persona, '?view_as=public', viewerIsOwner: true);

        [$page, $api] = $this->pageAndApi($persona, '?view_as=follower');
        $data = $this->initialData($page->assertOk()->getContent());
        $this->assertSame($api->assertOk()->json('data'), $data['personaFollowers']['followers']);
        $this->assertSame('follower', $data['profileViewAs']['mode']);
        $this->assertTrue($data['personaFollowers']['followers']['viewer_is_following']);

        // view_as belongs to the owner, previewing their active identity only.
        $this->actingAs($owner)->withSession([ActiveIdentity::SESSION_KEY => null]);
        $this->assertSameRefusal($persona, '?view_as=follower', viewerIsOwner: true);
        $this->actingAs($stranger)->withSession([]);
        $this->assertSameRefusal($persona, '?view_as=follower');
    }

    public function test_pages_follow_the_api_and_count_a_linked_double_follower_once(): void
    {
        $this->travelTo(now()->startOfSecond());
        User::factory()->create();
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $persona = Character::factory()->for($owner)->create(['is_linked' => true]);
        $perPage = PersonaFollowerList::PER_PAGE;

        $followers = User::factory()->approved()->count($perPage + 1)->create();
        foreach ($followers as $index => $follower) {
            $this->follow($follower, $owner, $persona, now()->subMinutes(500 - $index)->toDateTimeString());
        }
        // The first follower also follows the owner's account, earlier: one row,
        // dated by that oldest edge.
        $double = $followers->first();
        $this->follow($double, $owner, null, now()->subDays(2)->toDateTimeString());

        $this->actingAs($viewer);
        [$page, $api] = $this->pageAndApi($persona);
        $first = $this->initialData($page->assertOk()->getContent())['personaFollowers']['followers'];
        $this->assertSame($api->assertOk()->json('data'), $first);
        $this->assertSame($perPage + 1, $first['count']);
        $this->assertCount($perPage, $first['followers']);
        $this->assertTrue($first['meta']['has_more']);
        $this->assertSame($double->id, $first['followers'][0]['follower']['id']);
        $this->assertSame(now()->subDays(2)->toIso8601String(), $first['followers'][0]['followed_at']);

        $second = $this->getJson("/api/characters/{$persona->id}/followers?page=2")->assertOk()->json('data');
        $this->assertSame($perPage + 1, $second['count']);
        $this->assertFalse($second['meta']['has_more']);
        $ids = [
            ...array_column(array_column($first['followers'], 'follower'), 'id'),
            ...array_column(array_column($second['followers'], 'follower'), 'id'),
        ];
        $this->assertSame($followers->pluck('id')->all(), $ids);
    }
}
