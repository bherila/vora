<?php

namespace Tests\Feature\Posts;

use App\Enums\Audience;
use App\Models\Character;
use App\Models\FollowRequest;
use App\Models\Interest;
use App\Models\Post;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PostFeedTest extends TestCase
{
    use RefreshDatabase;

    private function follow(User $follower, User $followee, ?Character $character = null): void
    {
        FollowRequest::query()->create([
            'requester_id' => $follower->id,
            'recipient_id' => $followee->id,
            'recipient_character_id' => $character?->id,
            'status' => FollowRequest::STATUS_ACCEPTED,
            'responded_at' => now(),
        ]);
    }

    /**
     * @return list<string> the ulids in the viewer's feed
     */
    private function feedUlids(User $viewer, ?string $scope = null): array
    {
        $url = '/api/feed'.($scope === null ? '' : '?scope='.$scope);

        return collect($this->actingAs($viewer)->getJson($url)->assertOk()->json('data'))
            ->pluck('ulid')->all();
    }

    public function test_feed_contains_own_and_followed_posts_only(): void
    {
        // Create the unfollowed author first so the viewer is never user id 1
        // (which is always treated as an admin and would bypass the audience gate).
        $unfollowed = User::factory()->approved()->create();
        $followed = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $this->follow($viewer, $followed);

        $own = Post::factory()->for($viewer)->approved()->create();
        $followedPost = Post::factory()->for($followed)->approved()->create();
        $unfollowedPost = Post::factory()->for($unfollowed)->approved()->create();

        $ulids = $this->feedUlids($viewer);

        $this->assertEqualsCanonicalizing([$own->ulid, $followedPost->ulid], $ulids);
        $this->assertNotContains($unfollowedPost->ulid, $ulids);
    }

    public function test_mixed_scope_adds_only_reviewed_discoverable_everyone_posts_from_active_accounts(): void
    {
        $viewer = User::factory()->approved()->create();
        $stranger = User::factory()->approved()->create();
        $inactive = User::factory()->approved()->create();
        $inactive->forceFill(['deactivated_at' => now()])->save();

        $public = Post::factory()->for($stranger)->approved()->create();
        $unlisted = Post::factory()->for($stranger)->approved()->unlisted()->create();
        $restricted = Post::factory()->for($stranger)->approved()->audience(Audience::Followers)->create();
        $pending = Post::factory()->for($stranger)->create();
        $inactivePost = Post::factory()->for($inactive)->approved()->create();

        $this->assertNotContains($public->ulid, $this->feedUlids($viewer), 'following remains the safe default');

        $ulids = $this->feedUlids($viewer, 'mixed');

        $this->assertContains($public->ulid, $ulids);
        $this->assertNotContains($unlisted->ulid, $ulids);
        $this->assertNotContains($restricted->ulid, $ulids);
        $this->assertNotContains($pending->ulid, $ulids);
        $this->assertNotContains($inactivePost->ulid, $ulids);
    }

    public function test_missing_and_invalid_scope_values_use_the_following_feed(): void
    {
        $followed = User::factory()->approved()->create();
        $stranger = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $this->follow($viewer, $followed);

        $followedPost = Post::factory()->for($followed)->approved()->create();
        $publicPost = Post::factory()->for($stranger)->approved()->create();

        $this->assertSame(
            $this->feedUlids($viewer),
            $this->feedUlids($viewer, 'not-a-scope'),
        );
        $this->assertContains($followedPost->ulid, $this->feedUlids($viewer, 'not-a-scope'));
        $this->assertNotContains($publicPost->ulid, $this->feedUlids($viewer, 'not-a-scope'));
    }

    public function test_mixed_scope_keeps_followed_membership_but_still_applies_viewable_by(): void
    {
        $followed = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $this->follow($viewer, $followed);

        $followersPost = Post::factory()->for($followed)->approved()
            ->audience(Audience::Followers)->unlisted()->create();
        $mutualsPost = Post::factory()->for($followed)->approved()
            ->audience(Audience::Mutuals)->create();

        $ulids = $this->feedUlids($viewer, 'mixed');

        $this->assertContains(
            $followersPost->ulid,
            $ulids,
            'mixed adds discovery to the existing following membership instead of replacing it',
        );
        $this->assertNotContains(
            $mutualsPost->ulid,
            $ulids,
            'mixed membership must not bypass the existing audience gate',
        );
    }

    public function test_feed_applies_the_audience_tier_of_followed_posts(): void
    {
        $followed = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $this->follow($viewer, $followed); // one-way: viewer follows, not mutual

        $followersPost = Post::factory()->for($followed)->approved()->audience(Audience::Followers)->create();
        $mutualsPost = Post::factory()->for($followed)->approved()->audience(Audience::Mutuals)->create();

        $ulids = $this->feedUlids($viewer);

        $this->assertContains($followersPost->ulid, $ulids, 'a follower sees a followers-only post');
        $this->assertNotContains($mutualsPost->ulid, $ulids, 'a one-way follow is not a mutual');
    }

    public function test_persona_only_follow_includes_only_that_personas_posts(): void
    {
        User::factory()->create();
        $author = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $followedPersona = Character::factory()->for($author)->create(['is_linked' => false]);
        $otherPersona = Character::factory()->for($author)->create(['is_linked' => false]);
        $this->follow($viewer, $author, $followedPersona);

        $ownerPost = Post::factory()->for($author)->approved()->audience(Audience::Followers)->create();
        $followedPersonaPost = Post::factory()->for($author)->approved()->audience(Audience::Followers)->create([
            'character_id' => $followedPersona->id,
        ]);
        $otherPersonaPost = Post::factory()->for($author)->approved()->audience(Audience::Followers)->create([
            'character_id' => $otherPersona->id,
        ]);

        $ulids = $this->feedUlids($viewer);

        $this->assertSame([$followedPersonaPost->ulid], $ulids);
        $this->assertNotContains($ownerPost->ulid, $ulids);
        $this->assertNotContains($otherPersonaPost->ulid, $ulids);
    }

    public function test_feed_hides_unapproved_posts_from_others_but_not_your_own(): void
    {
        $followed = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $this->follow($viewer, $followed);

        $othersRejected = Post::factory()->for($followed)->rejected()->create();
        $ownRejected = Post::factory()->for($viewer)->rejected()->create();

        $ulids = $this->feedUlids($viewer);

        $this->assertNotContains($othersRejected->ulid, $ulids, "another user's unreviewed post is hidden");
        $this->assertContains($ownRejected->ulid, $ulids, 'the author always sees their own post');
    }

    public function test_feed_excludes_posts_from_an_inactive_followed_author(): void
    {
        $followed = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $this->follow($viewer, $followed);
        $post = Post::factory()->for($followed)->approved()->create();

        $this->assertContains($post->ulid, $this->feedUlids($viewer));

        // The author deactivates after the viewer followed them (deactivated_at
        // is not mass-assignable, so set it directly).
        $followed->forceFill(['deactivated_at' => now()])->save();

        $this->assertNotContains($post->ulid, $this->feedUlids($viewer), 'an inactive author drops out of the feed');
    }

    public function test_feed_is_newest_first(): void
    {
        $spacer = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();

        $first = Post::factory()->for($viewer)->approved()->create();
        $second = Post::factory()->for($viewer)->approved()->create();
        $third = Post::factory()->for($viewer)->approved()->create();

        // Same created_at in tests; the id desc tiebreaker keeps it deterministic.
        $this->assertSame([$third->ulid, $second->ulid, $first->ulid], $this->feedUlids($viewer));
    }

    public function test_feed_paginates_with_a_cursor(): void
    {
        $spacer = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $pageSize = (int) config('media.page_size', 24);
        Post::factory()->for($viewer)->approved()->count($pageSize + 3)->create();

        $first = $this->actingAs($viewer)->getJson('/api/feed')->assertOk();
        $this->assertCount($pageSize, $first->json('data'));
        $cursor = $first->json('next_cursor');
        $this->assertNotNull($cursor);

        $second = $this->actingAs($viewer)->getJson('/api/feed?cursor='.$cursor)->assertOk();
        $this->assertCount(3, $second->json('data'));
        $this->assertNull($second->json('next_cursor'));
    }

    public function test_mixed_feed_paginates_with_a_cursor_without_losing_its_scope(): void
    {
        $viewer = User::factory()->approved()->create();
        $stranger = User::factory()->approved()->create();
        $pageSize = (int) config('media.page_size', 24);
        Post::factory()->for($stranger)->approved()->count($pageSize + 3)->create();

        $first = $this->actingAs($viewer)->getJson('/api/feed?scope=mixed')->assertOk();
        $this->assertCount($pageSize, $first->json('data'));
        $cursor = $first->json('next_cursor');
        $this->assertNotNull($cursor);

        $second = $this->actingAs($viewer)->getJson('/api/feed?scope=mixed&cursor='.$cursor)->assertOk();
        $this->assertCount(3, $second->json('data'));
        $this->assertNull($second->json('next_cursor'));
    }

    public function test_interest_filter_is_exact_private_and_cursor_paginated(): void
    {
        $viewer = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $parent = Interest::query()->create(['name' => 'Outdoors']);
        $child = Interest::query()->create(['name' => 'Hiking', 'parent_interest_id' => $parent->id]);
        $pageSize = (int) config('media.page_size', 24);

        Post::factory()->for($author)->approved()->count($pageSize + 2)->create([
            'context_interest_id' => $parent->id,
        ]);
        $childPost = Post::factory()->for($author)->approved()->create(['context_interest_id' => $child->id]);
        $privatePost = Post::factory()->for($author)->approved()->audience(Audience::Followers)->create([
            'context_interest_id' => $parent->id,
        ]);

        $first = $this->actingAs($viewer)->getJson('/api/feed?scope=mixed&interest='.$parent->slug)->assertOk();
        $this->assertCount($pageSize, $first->json('data'));
        $this->assertNotContains($childPost->ulid, collect($first->json('data'))->pluck('ulid'));
        $this->assertNotContains($privatePost->ulid, collect($first->json('data'))->pluck('ulid'));

        $second = $this->actingAs($viewer)->getJson('/api/feed?scope=mixed&interest='.$parent->slug.'&cursor='.$first->json('next_cursor'));
        $second->assertOk();
        $this->assertCount(2, $second->json('data'));
    }

    public function test_feed_page_hydrates_and_validates_the_interest_filter_by_opaque_slug(): void
    {
        $viewer = User::factory()->approved()->create();
        $interest = Interest::query()->create(['name' => 'Hiking']);

        $this->actingAs($viewer)
            ->get('/feed?interest='.$interest->slug)
            ->assertOk()
            ->assertViewHas('initialData', function (array $data): bool {
                $item = collect($data['feedInterests'])->firstWhere('slug', 'hiking');

                return $item === ['name' => 'Hiking', 'slug' => 'hiking'];
            });

        $this->actingAs($viewer)->get('/feed?interest=missing')->assertNotFound();
        $this->actingAs($viewer)->get('/feed?interest[]=hiking')->assertNotFound();
    }

    public function test_feed_hidden_posts_never_appear(): void
    {
        $viewer = User::factory()->approved()->create();
        $hidden = Post::factory()->for($viewer)->approved()->create(['is_feed_hidden' => true]);

        $this->assertNotContains($hidden->ulid, $this->feedUlids($viewer));
    }

    public function test_feed_and_single_post_report_saved_state_only_when_favorites_are_on(): void
    {
        User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $this->follow($viewer, $author);
        $saved = Post::factory()->for($author)->approved()->create();
        $other = Post::factory()->for($author)->approved()->create();

        $this->actingAs($viewer)->postJson('/api/favorites', ['type' => 'post', 'id' => $saved->id])->assertSuccessful();

        $feed = collect($this->actingAs($viewer)->getJson('/api/feed')->assertOk()->json('data'))->keyBy('ulid');
        $this->assertTrue($feed[$saved->ulid]['favorited']);
        $this->assertFalse($feed[$other->ulid]['favorited']);
        $this->actingAs($viewer)->getJson("/api/posts/by-ulid/{$saved->ulid}")->assertOk()->assertJsonPath('data.favorited', true);

        // Without the module the key is absent, so clients offer no Save control.
        config(['instance.modules.favorites' => false]);
        $feed = $this->actingAs($viewer)->getJson('/api/feed')->assertOk()->json('data');
        $this->assertArrayNotHasKey('favorited', $feed[0]);
        $this->assertArrayNotHasKey('favorited', $this->actingAs($viewer)->getJson("/api/posts/by-ulid/{$saved->ulid}")->json('data'));
    }

    public function test_own_posts_listing_reports_saved_state_with_one_favorites_query(): void
    {
        User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $posts = Post::factory()->count(5)->for($viewer)->approved()->create();
        $this->actingAs($viewer)->postJson('/api/favorites', ['type' => 'post', 'id' => $posts[2]->id])->assertSuccessful();

        DB::enableQueryLog();
        $data = collect($this->actingAs($viewer)->getJson('/api/posts')->assertOk()->json('data'))->keyBy('id');
        // Identifier quoting differs by driver (SQLite "x", MariaDB `x`).
        $favoriteQueries = collect(DB::getQueryLog())->filter(fn (array $query): bool => preg_match('/\bfrom\s+["`]?favorites["`]?(\s|$)/i', $query['query']) === 1);
        DB::disableQueryLog();

        $this->assertCount(1, $favoriteQueries);
        $this->assertTrue($data[$posts[2]->id]['favorited']);
        $this->assertFalse($data[$posts[0]->id]['favorited']);
    }

    public function test_only_the_author_is_told_who_can_see_their_post(): void
    {
        $friend = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $this->follow($friend, $author);
        $this->follow($author, $friend);
        $persona = Character::factory()->for($author)->create();

        $followers = Post::factory()->for($author)->approved()->audience(Audience::Followers)->create();
        $chosen = Post::factory()->for($author)->approved()->audience(Audience::SpecificPeople)->create();
        $chosen->audienceMembers()->create(['user_id' => $friend->id]);
        $onlyMe = Post::factory()->for($author)->approved()->audience(Audience::SpecificPeople)->create();
        $asPersona = Post::factory()->for($author)->approved()->audience(Audience::Everyone)->create(['character_id' => $persona->id, 'discoverable' => false]);

        $mine = collect($this->actingAs($author)->getJson('/api/feed')->assertOk()->json('data'))->keyBy('ulid');
        $this->assertSame(['audience' => 'followers', 'discoverable' => true, 'only_me' => false], $mine[$followers->ulid]['owner_privacy']);
        $this->assertSame(['audience' => 'specific', 'discoverable' => true, 'only_me' => false], $mine[$chosen->ulid]['owner_privacy']);
        $this->assertTrue($mine[$onlyMe->ulid]['owner_privacy']['only_me']);
        $this->assertSame(['audience' => 'everyone', 'discoverable' => false, 'only_me' => false], $mine[$asPersona->ulid]['owner_privacy']);

        $theirs = collect($this->actingAs($friend)->getJson('/api/feed')->assertOk()->json('data'))->keyBy('ulid');
        $this->assertTrue($theirs->has($followers->ulid) && $theirs->has($asPersona->ulid));
        $this->assertFalse($theirs->contains(fn (array $post): bool => array_key_exists('owner_privacy', $post)));
    }
}

