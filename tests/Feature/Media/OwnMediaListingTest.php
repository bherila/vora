<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Models\Character;
use App\Models\Media;
use App\Models\MediaShareLink;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * GET /api/media is the owner's own profile media, as the Library's "Profile
 * media" view lists it: filtered by who can see it, posting identity, review
 * state and title, sorted, with per-audience counts.
 */
class OwnMediaListingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private Character $persona;

    /** @var array<string, Media> */
    private array $media = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://r2.example/view');
        });

        $this->owner = User::factory()->approved()->create();
        $friend = User::factory()->approved()->create();
        $this->persona = Character::factory()->for($this->owner)->audience(Audience::Followers)->create();

        $this->media['private'] = Media::factory()->for($this->owner)->audience(Audience::SpecificPeople)->create(['title' => 'Beach draft', 'created_at' => now()->subDays(4)]);
        $this->media['chosen'] = Media::factory()->for($this->owner)->audience(Audience::SpecificPeople)->approved()->create(['title' => 'Birthday clip', 'created_at' => now()->subDays(3)]);
        $this->media['chosen']->audienceMembers()->create(['user_id' => $friend->id]);
        $this->media['public'] = Media::factory()->for($this->owner)->audience(Audience::Everyone)->approved()->create(['title' => 'Alps', 'created_at' => now()->subDays(2)]);
        $this->media['persona'] = Media::factory()->for($this->owner)->audience(Audience::Followers)->create(['title' => 'Cosplay', 'character_id' => $this->persona->id, 'created_at' => now()->subDay()]);

        // Neither someone else's media nor a profile picture is listed or counted.
        Media::factory()->audience(Audience::Everyone)->create(['title' => 'Not mine']);
        Media::factory()->for($this->owner)->profilePicture()->create();
    }

    /**
     * @param  array<string, string>  $query
     * @return list<string>
     */
    private function titles(array $query = []): array
    {
        $response = $this->actingAs($this->owner)->getJson('/api/media?'.http_build_query($query))->assertOk();

        return array_column($response->json('data'), 'title');
    }

    public function test_lists_own_profile_media_newest_first_with_audience_counts(): void
    {
        $response = $this->actingAs($this->owner)->getJson('/api/media')->assertOk();

        $this->assertSame(['Cosplay', 'Alps', 'Birthday clip', 'Beach draft'], array_column($response->json('data'), 'title'));
        $this->assertSame(['only_me' => 1, 'specific' => 1, 'mutuals' => 0, 'followers' => 1, 'everyone' => 1], $response->json('meta.audience_counts'));
        $this->assertSame([0, 1], [$response->json('data.3.audience_member_count'), $response->json('data.2.audience_member_count')]);
    }

    public function test_filters_by_who_can_see_it_splitting_only_me_from_chosen_people(): void
    {
        $this->assertSame(['Beach draft'], $this->titles(['audience' => 'only_me']));
        $this->assertSame(['Birthday clip'], $this->titles(['audience' => 'specific']));
        $this->assertSame(['Alps'], $this->titles(['audience' => 'everyone']));
        $this->assertSame([], $this->titles(['audience' => 'mutuals']));
    }

    public function test_filters_by_posting_identity_review_state_and_title(): void
    {
        $this->assertSame(['Cosplay'], $this->titles(['posted_as' => (string) $this->persona->id]));
        $this->assertSame(['Alps', 'Birthday clip', 'Beach draft'], $this->titles(['posted_as' => 'account']));
        $this->assertSame(['Cosplay', 'Beach draft'], $this->titles(['review' => 'in_review']));
        $this->assertSame(['Alps', 'Birthday clip'], $this->titles(['review' => 'live']));
        $this->assertSame(['Birthday clip', 'Beach draft'], $this->titles(['q' => 'B']));
    }

    public function test_audience_counts_follow_the_other_filters(): void
    {
        $response = $this->actingAs($this->owner)->getJson('/api/media?posted_as=account&audience=everyone')->assertOk();

        $this->assertSame(['only_me' => 1, 'specific' => 1, 'mutuals' => 0, 'followers' => 0, 'everyone' => 1], $response->json('meta.audience_counts'));
    }

    public function test_sorts_oldest_first_and_by_title(): void
    {
        $this->assertSame(['Beach draft', 'Birthday clip', 'Alps', 'Cosplay'], $this->titles(['sort' => 'oldest']));
        $this->assertSame(['Alps', 'Beach draft', 'Birthday clip', 'Cosplay'], $this->titles(['sort' => 'title']));
    }

    public function test_rejects_someone_elses_persona_and_unknown_values(): void
    {
        $stranger = Character::factory()->create();

        $this->actingAs($this->owner)
            ->getJson('/api/media?'.http_build_query(['posted_as' => (string) $stranger->id, 'audience' => 'friends', 'sort' => 'size', 'review' => 'rejected', 'q' => str_repeat('x', 101)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['posted_as', 'audience', 'sort', 'review', 'q']);
    }

    public function test_library_page_offers_the_owners_personas(): void
    {
        $response = $this->actingAs($this->owner)->get('/library')->assertOk();
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches);
        $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([$this->persona->id], array_column($data['library']['characters'], 'id'));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function link(Media $media, array $attributes = []): void
    {
        $link = new MediaShareLink;
        $link->forceFill($attributes + [
            'ulid' => (string) Str::ulid(),
            'media_id' => $media->id,
            'created_by_user_id' => $this->owner->id,
            'token_hash' => hash('sha256', (string) Str::uuid()),
            'token' => 'token',
            'expires_at' => now()->addDay(),
        ])->save();
    }

    public function test_privacy_check_splits_everyone_by_explore_and_finds_live_public_links(): void
    {
        $unlisted = Media::factory()->for($this->owner)->audience(Audience::Everyone)->unlisted()->approved()->create(['title' => 'Garden', 'created_at' => now()->subDays(5)]);
        $this->link($this->media['chosen']);
        $this->link($this->media['public'], ['revoked_at' => now()]);
        $this->link($unlisted, ['expires_at' => now()->subMinute()]);

        $response = $this->actingAs($this->owner)->getJson('/api/media?sharing_counts=1')->assertOk();

        $this->assertSame(['explore' => 1, 'unlisted' => 1, 'public_link' => 1, 'in_review' => 2, 'not_submitted' => 0], $response->json('meta.sharing_counts'));
        $counts = array_column($response->json('data'), 'active_share_link_count', 'title');
        $this->assertSame(['Cosplay' => 0, 'Alps' => 0, 'Birthday clip' => 1, 'Beach draft' => 0, 'Garden' => 0], $counts);

        $this->assertSame(['Alps'], $this->titles(['audience' => 'explore']));
        $this->assertSame(['Garden'], $this->titles(['audience' => 'unlisted']));
        // A revoked or expired link no longer counts; a live one does, whatever the audience.
        $this->assertSame(['Birthday clip'], $this->titles(['audience' => 'public_link']));
    }

    public function test_sharing_counts_are_only_sent_when_asked_and_follow_the_other_filters(): void
    {
        $this->link($this->media['public']);

        $this->assertNull($this->actingAs($this->owner)->getJson('/api/media')->assertOk()->json('meta.sharing_counts'));
        $this->assertSame(
            ['explore' => 0, 'unlisted' => 0, 'public_link' => 0, 'in_review' => 1, 'not_submitted' => 0],
            $this->actingAs($this->owner)->getJson('/api/media?'.http_build_query(['sharing_counts' => 1, 'posted_as' => (string) $this->persona->id]))->json('meta.sharing_counts'),
        );
    }

    public function test_privacy_check_page_offers_the_owners_personas(): void
    {
        $response = $this->actingAs($this->owner)->get('/me/privacy')->assertOk()->assertSee('id="privacy-check"', false);
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches);
        $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([$this->persona->id], array_column($data['privacyCheck']['characters'], 'id'));
    }

    public function test_privacy_check_page_requires_sign_in(): void
    {
        $this->get('/me/privacy')->assertRedirect();
    }

    public function test_your_media_page_is_in_the_account_menu_and_offers_the_owners_personas(): void
    {
        $response = $this->actingAs($this->owner)->get('/me/media')->assertOk()->assertSee('id="your-media"', false);
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches);
        $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame([$this->persona->id], array_column($data['yourMedia']['characters'], 'id'));
        $this->assertContains(
            ['type' => 'link', 'label' => 'Your media', 'href' => '/me/media', 'icon' => 'images'],
            $data['navbar']['accountMenu']['items'],
        );
    }

    public function test_your_media_lists_and_discards_unsubmitted_uploads_with_profiles_off(): void
    {
        config(['instance.profile' => 'event', 'instance.modules.galleries' => false, 'instance.modules.following' => false, 'instance.modules.feed' => false, 'instance.modules.explore' => false]);
        $draft = Media::factory()->for($this->owner)->create(['audience' => Audience::SpecificPeople, 'submitted_at' => null]);

        $this->actingAs($this->owner)->get('/me/media')->assertOk()->assertSee('id="your-media"', false);
        $this->getJson('/api/media?submitted=not_submitted&sharing_counts=1')
            ->assertOk()
            ->assertJsonPath('data.0.ulid', $draft->ulid)
            ->assertJsonPath('data.0.submitted', false)
            ->assertJsonPath('meta.sharing_counts.not_submitted', 1);
        $this->deleteJson('/api/uploads/unsubmitted')->assertOk()->assertJsonPath('deleted_count', 1);
        $this->assertSoftDeleted($draft);
    }

    public function test_your_media_page_requires_sign_in(): void
    {
        $this->get('/me/media')->assertRedirect();
    }
}
