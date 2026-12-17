<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Models\Block;
use App\Models\Character;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Previous/Next on the single media page (/m/{ulid}) follow the owning
 * identity's gallery as the viewer's own profile tab lists it, newest first.
 */
class MediaPageNeighboursTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Owner and admin pages sign storage URLs; nothing here reads them.
        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example/signed');
        });
    }

    private function owner(): User
    {
        User::factory()->create(); // nobody under test is the id-1 admin

        return User::factory()->approved()->create(['display_name' => 'Gallery Owner Sentinel']);
    }

    /** @param array<string, mixed> $attributes */
    private function media(User $owner, int $minutesAgo, array $attributes = []): Media
    {
        $media = Media::factory()->for($owner)->approved()->create($attributes);
        $media->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

        return $media;
    }

    /** @return array<string, mixed>|null */
    private function neighbours(TestResponse $response): ?array
    {
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches, 'initial-data script not found');
        $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['mediaView'];
        $this->assertArrayHasKey('neighbours', $data);

        return $data['neighbours'];
    }

    private function follow(User $requester, User $recipient): void
    {
        FollowRequest::query()->create([
            'requester_id' => $requester->id,
            'recipient_id' => $recipient->id,
            'status' => FollowRequest::STATUS_ACCEPTED,
            'responded_at' => now(),
        ]);
    }

    public function test_only_the_owner_can_filter_the_gallery_and_its_neighbours_by_submission(): void
    {
        $owner = $this->owner();
        $draft = ['submitted_at' => null, 'audience' => Audience::SpecificPeople, 'announce_on_approval' => false];
        $first = $this->media($owner, 1, $draft);
        $middle = $this->media($owner, 2);
        $last = $this->media($owner, 3, $draft);
        $filter = '?submitted=not_submitted';
        $this->actingAs($owner)->getJson("/api/users/{$owner->id}/media".$filter)
            ->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.audience_member_count', 0);
        $around = $this->neighbours($this->get("/m/{$first->ulid}".$filter)->assertOk());
        $this->assertFalse($around['next']['submitted']);
        $this->assertSame("/m/{$last->ulid}".$filter, $around['next']['href']);

        $this->actingAs(User::factory()->approved()->create())->getJson("/api/users/{$owner->id}/media".$filter)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.ulid', $middle->ulid)->assertJsonMissingPath('data.0.submitted');
    }

    public function test_neighbours_follow_the_gallery_newest_first_and_end_with_null(): void
    {
        $owner = $this->owner();
        $viewer = User::factory()->approved()->create();
        $newest = $this->media($owner, 1);
        $middle = $this->media($owner, 2);
        $oldest = $this->media($owner, 3);

        $this->actingAs($viewer);
        $around = $this->neighbours($this->get("/m/{$middle->ulid}")->assertOk());
        $this->assertSame([
            'previous' => [
                'ulid' => $newest->ulid,
                'href' => "/m/{$newest->ulid}",
                'type' => 'photo',
                'image_url' => "/api/media/by-ulid/{$newest->ulid}/asset/original",
            ],
            'next' => [
                'ulid' => $oldest->ulid,
                'href' => "/m/{$oldest->ulid}",
                'type' => 'photo',
                'image_url' => "/api/media/by-ulid/{$oldest->ulid}/asset/original",
            ],
        ], $around);

        $this->assertNull($this->neighbours($this->get("/m/{$newest->ulid}"))['previous']);
        $this->assertSame($middle->ulid, $this->neighbours($this->get("/m/{$newest->ulid}"))['next']['ulid']);
        $this->assertNull($this->neighbours($this->get("/m/{$oldest->ulid}"))['next']);
        $this->assertSame($middle->ulid, $this->neighbours($this->get("/m/{$oldest->ulid}"))['previous']['ulid']);
    }

    public function test_items_sharing_a_timestamp_are_ordered_by_id_as_the_gallery_lists_them(): void
    {
        $owner = $this->owner();
        $first = $this->media($owner, 5);
        $second = $this->media($owner, 5);
        $third = $this->media($owner, 5);

        $listed = $this->actingAs(User::factory()->approved()->create())
            ->getJson("/api/users/{$owner->id}/media")->assertOk()->json('data.*.ulid');
        $this->assertSame([$third->ulid, $second->ulid, $first->ulid], $listed);

        $around = $this->neighbours($this->get("/m/{$second->ulid}"));
        $this->assertSame($third->ulid, $around['previous']['ulid']);
        $this->assertSame($first->ulid, $around['next']['ulid']);
    }

    public function test_items_the_viewer_cannot_list_are_skipped_without_a_trace(): void
    {
        $owner = $this->owner();
        $viewer = User::factory()->approved()->create();
        $visibleNewer = $this->media($owner, 1);
        $hidden = [
            $this->media($owner, 2, ['moderation_status' => 'pending']),
            $this->media($owner, 3, ['moderation_status' => 'rejected']),
            $this->media($owner, 4, ['upload_status' => 'pending']),
            $this->media($owner, 5, ['audience' => Audience::Followers]),
            $this->media($owner, 6, ['audience' => Audience::Mutuals]),
            $this->media($owner, 7, ['audience' => Audience::SpecificPeople]),
            $this->media($owner, 8, ['purpose' => 'library']),
        ];
        $current = $this->media($owner, 9);
        $hidden[] = $this->media($owner, 10, ['moderation_status' => 'pending']);
        $hidden[] = $this->media($owner, 11, ['audience' => Audience::SpecificPeople]);
        $visibleOlder = $this->media($owner, 12);
        // A specific-people grant to someone else does not admit this viewer.
        $hidden[5]->audienceMembers()->create(['user_id' => User::factory()->approved()->create()->id]);

        $response = $this->actingAs($viewer)->get("/m/{$current->ulid}")->assertOk();
        $around = $this->neighbours($response);
        $this->assertSame($visibleNewer->ulid, $around['previous']['ulid']);
        $this->assertSame($visibleOlder->ulid, $around['next']['ulid']);
        foreach ($hidden as $item) {
            $response->assertDontSee($item->ulid, false);
        }
        $this->assertSame(['ulid', 'href', 'type', 'image_url'], array_keys($around['previous']));

        // The owner's own gallery includes what awaits review.
        $owners = $this->neighbours($this->actingAs($owner)->get("/m/{$current->ulid}"));
        $this->assertSame($hidden[5]->ulid, $owners['previous']['ulid']);
        $this->assertSame($hidden[7]->ulid, $owners['next']['ulid']);
        // Owner pages show freshly signed URLs, so there is nothing to warm.
        $this->assertNull($owners['next']['image_url']);
    }

    public function test_follower_only_items_appear_once_the_viewer_follows(): void
    {
        $owner = $this->owner();
        $viewer = User::factory()->approved()->create();
        $followersOnly = $this->media($owner, 1, ['audience' => Audience::Followers]);
        $current = $this->media($owner, 2);

        $this->actingAs($viewer);
        $this->assertNull($this->neighbours($this->get("/m/{$current->ulid}"))['previous']);
        $this->follow($viewer, $owner);
        $this->assertSame($followersOnly->ulid, $this->neighbours($this->get("/m/{$current->ulid}"))['previous']['ulid']);
    }

    public function test_a_public_item_on_a_profile_the_viewer_cannot_list_has_no_neighbours(): void
    {
        $owner = $this->owner();
        $owner->forceFill(['profile_audience' => Audience::Followers])->save();
        $viewer = User::factory()->approved()->create();
        $other = $this->media($owner, 1);
        $current = $this->media($owner, 2);
        $this->media($owner, 3);

        $response = $this->actingAs($viewer)->get("/m/{$current->ulid}")->assertOk();
        $this->assertNull($this->neighbours($response));
        $response->assertDontSee($other->ulid, false);
        // The gallery tab itself is closed to this viewer.
        $this->getJson("/api/users/{$owner->id}/media")->assertForbidden();

        $this->follow($viewer, $owner);
        $this->assertSame($other->ulid, $this->neighbours($this->get("/m/{$current->ulid}"))['previous']['ulid']);
    }

    public function test_blocking_keeps_the_page_and_its_gallery_not_found(): void
    {
        $owner = $this->owner();
        $viewer = User::factory()->approved()->create();
        $this->media($owner, 1);
        $current = $this->media($owner, 2);
        Block::query()->create(['blocker_id' => $owner->id, 'blocked_user_id' => $viewer->id]);

        $this->actingAs($viewer)->get("/m/{$current->ulid}")->assertNotFound();
        $this->getJson("/api/users/{$owner->id}/media")->assertNotFound();
    }

    public function test_missing_and_hidden_items_stay_indistinguishable(): void
    {
        $owner = $this->owner();
        $hidden = $this->media($owner, 1, ['audience' => Audience::SpecificPeople]);
        $this->actingAs(User::factory()->approved()->create());

        $missing = $this->get('/m/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
        $denied = $this->get("/m/{$hidden->ulid}")->assertNotFound();
        $this->assertSame($missing->getContent(), str_replace($hidden->ulid, '01ARZ3NDEKTSV4RRFFQ69G5FAV', (string) $denied->getContent()));
    }

    public function test_a_persona_item_moves_only_through_that_personas_gallery(): void
    {
        $owner = $this->owner();
        $viewer = User::factory()->approved()->create();
        $persona = Character::factory()->for($owner)->create(['display_name' => 'Separate Persona', 'is_linked' => false]);
        $personaNewer = $this->media($owner, 1, ['character_id' => $persona->id]);
        $accountItem = $this->media($owner, 2, ['title' => 'Account Item Sentinel']);
        $current = $this->media($owner, 3, ['character_id' => $persona->id]);
        $accountOlder = $this->media($owner, 4);

        $response = $this->actingAs($viewer)->get("/m/{$current->ulid}")->assertOk();
        $around = $this->neighbours($response);
        $this->assertSame($personaNewer->ulid, $around['previous']['ulid']);
        $this->assertNull($around['next']);
        foreach ([$accountItem->ulid, $accountOlder->ulid, 'Gallery Owner Sentinel', "/users/{$owner->id}", 'Account Item Sentinel'] as $sentinel) {
            $response->assertDontSee($sentinel, false);
        }

        // The account's own gallery never steps into the persona's.
        $accountAround = $this->neighbours($this->get("/m/{$accountItem->ulid}"));
        $this->assertNull($accountAround['previous']);
        $this->assertSame($accountOlder->ulid, $accountAround['next']['ulid']);
    }

    public function test_a_persona_hidden_by_its_audience_gives_no_neighbours_for_a_public_item(): void
    {
        $owner = $this->owner();
        $viewer = User::factory()->approved()->create();
        $persona = Character::factory()->for($owner)->create(['is_linked' => false, 'audience' => Audience::Followers]);
        $current = $this->media($owner, 1, ['character_id' => $persona->id]);
        $this->media($owner, 2, ['character_id' => $persona->id]);

        // The item's own audience admits the viewer; the persona's does not.
        $this->assertNull($this->neighbours($this->actingAs($viewer)->get("/m/{$current->ulid}")->assertOk()));
        $this->getJson("/api/c/{$persona->ulid}/media")->assertNotFound();
    }

    public function test_the_media_api_is_unchanged(): void
    {
        $owner = $this->owner();
        $this->media($owner, 1);
        $current = $this->media($owner, 2);

        $this->actingAs(User::factory()->approved()->create())
            ->getJson("/api/media/by-ulid/{$current->ulid}")
            ->assertOk()
            ->assertJsonMissingPath('data.neighbours');
    }
}
