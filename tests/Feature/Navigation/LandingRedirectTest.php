<?php

namespace Tests\Feature\Navigation;

use App\Models\FollowRequest;
use App\Models\Post;
use App\Models\StaticPage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The marketing home remains public while signed-in entry points land on the
 * feed, or in Explore while the account's feed would be empty. The legacy /characters route still forwards to the profile.
 */
class LandingRedirectTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_sees_the_marketing_home(): void
    {
        StaticPage::query()->create([
            'slug' => 'home',
            'title' => 'Public welcome',
            'body_markdown' => 'Guest-only marketing copy.',
            'is_published' => true,
        ]);

        $this->get('/')
            ->assertOk()
            ->assertSee('Public welcome')
            ->assertSee('Guest-only marketing copy.');
    }

    public function test_an_account_with_an_empty_feed_starts_in_explore(): void
    {
        $user = User::factory()->approved()->create();

        $this->actingAs($user)->get('/')->assertRedirect('/explore');
    }

    public function test_an_account_that_follows_someone_starts_on_its_feed(): void
    {
        $user = User::factory()->approved()->create();
        FollowRequest::query()->create([
            'requester_id' => $user->id,
            'recipient_id' => User::factory()->approved()->create()->id,
            'status' => FollowRequest::STATUS_ACCEPTED,
        ]);

        $this->actingAs($user)->get('/')->assertRedirect(route('feed'));
    }

    public function test_a_pending_follow_request_does_not_fill_the_feed(): void
    {
        $user = User::factory()->approved()->create();
        FollowRequest::query()->create([
            'requester_id' => $user->id,
            'recipient_id' => User::factory()->approved()->create()->id,
            'status' => FollowRequest::STATUS_PENDING,
        ]);

        $this->actingAs($user)->get('/')->assertRedirect('/explore');
    }

    public function test_an_account_that_has_posted_starts_on_its_feed(): void
    {
        $user = User::factory()->approved()->create();
        Post::factory()->for($user)->create();

        $this->actingAs($user)->get('/')->assertRedirect(route('feed'));
    }

    public function test_dashboard_forwards_to_feed(): void
    {
        $user = User::factory()->approved()->create();

        $this->actingAs($user)->get('/dashboard')->assertRedirect(route('feed'));
    }

    public function test_feed_renders_for_an_approved_user(): void
    {
        $user = User::factory()->approved()->create();

        $this->actingAs($user)
            ->get('/feed')
            ->assertOk()
            ->assertSee('id="feed"', false);
    }

    public function test_characters_still_forwards_to_profile(): void
    {
        $user = User::factory()->approved()->create();

        $this->actingAs($user)->get('/characters')->assertRedirect(route('me'));
    }
}
