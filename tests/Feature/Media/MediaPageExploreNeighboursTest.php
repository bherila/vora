<?php

namespace Tests\Feature\Media;

use App\Models\Interest;
use App\Models\InterestRating;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Opened from Explore (`/m/{ulid}?from=/explore?...`), Previous/Next on the
 * single media page step through the Explore view the grid was showing, in its
 * order and with its filters, as the Event lightbox steps through its grid.
 */
class MediaPageExploreNeighboursTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example/signed');
        });
        User::factory()->create(); // nobody under test is the id-1 admin
        $this->viewer = User::factory()->approved()->create();
    }

    /** @param array<string, mixed> $attributes */
    private function media(User $owner, int $minutesAgo, array $attributes = []): Media
    {
        $media = Media::factory()->for($owner)->approved()->create($attributes);
        $media->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

        return $media;
    }

    /** @return array<string, mixed> */
    private function page(Media $media, string $from): array
    {
        $response = $this->actingAs($this->viewer)->get("/m/{$media->ulid}?from=".rawurlencode($from))->assertOk();

        return $this->initial($response);
    }

    /** @return array<string, mixed> */
    private function initial(TestResponse $response): array
    {
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches, 'initial-data script not found');

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['mediaView'];
    }

    private function href(Media $media, string $from): string
    {
        return "/m/{$media->ulid}?from=".rawurlencode($from);
    }

    public function test_neighbours_step_across_uploaders_in_explore_order(): void
    {
        $alice = User::factory()->approved()->create();
        $bob = User::factory()->approved()->create();
        $newest = $this->media($alice, 1);
        $middle = $this->media($bob, 2);
        $oldest = $this->media($alice, 3);
        // The same Explore order the grid shows.
        $this->actingAs($this->viewer)->getJson('/api/explore?interest_ids=')->assertOk()
            ->assertJsonPath('data.0.ulid', $newest->ulid)->assertJsonPath('data.1.ulid', $middle->ulid)->assertJsonPath('data.2.ulid', $oldest->ulid);

        $data = $this->page($middle, '/explore');

        $this->assertSame($this->href($newest, '/explore'), $data['neighbours']['previous']['href']);
        $this->assertSame($this->href($oldest, '/explore'), $data['neighbours']['next']['href']);
        $this->assertSame('/explore', $data['back_href']);
        // Without `from`, the same page keeps to the owner's gallery.
        $gallery = $this->initial($this->actingAs($this->viewer)->get("/m/{$middle->ulid}")->assertOk());
        $this->assertNull($gallery['neighbours']['previous']);
        $this->assertNull($gallery['back_href']);
    }

    public function test_the_type_and_interest_filters_are_kept(): void
    {
        $owner = User::factory()->approved()->create();
        $travel = Interest::query()->create(['name' => 'Travel']);
        $food = Interest::query()->create(['name' => 'Food']);
        $first = $this->media($owner, 1);
        $skippedVideo = Media::factory()->for($owner)->approved()->video()->create();
        $skippedVideo->forceFill(['created_at' => now()->subMinutes(2)])->save();
        $skippedTopic = $this->media($owner, 3);
        $last = $this->media($owner, 4);
        $first->interests()->sync([$travel->id]);
        $skippedVideo->interests()->sync([$travel->id]);
        $skippedTopic->interests()->sync([$food->id]);
        $last->interests()->sync([$travel->id]);
        $from = "/explore?type=photo&interests={$travel->id}";

        $data = $this->page($first, $from);

        $this->assertNull($data['neighbours']['previous']);
        $this->assertSame($this->href($last, $from), $data['neighbours']['next']['href']);
        $this->assertSame($from, $data['back_href']);
    }

    public function test_no_interests_means_the_viewers_own_and_an_empty_list_means_everything(): void
    {
        $owner = User::factory()->approved()->create();
        $travel = Interest::query()->create(['name' => 'Travel']);
        InterestRating::query()->create(['user_id' => $this->viewer->id, 'character_id' => null, 'interest_id' => $travel->id, 'level' => 3]);
        $onTopic = $this->media($owner, 1);
        $offTopic = $this->media($owner, 2);
        $alsoOnTopic = $this->media($owner, 3);
        $onTopic->interests()->sync([$travel->id]);
        $alsoOnTopic->interests()->sync([$travel->id]);

        $this->assertSame($alsoOnTopic->ulid, $this->page($onTopic, '/explore')['neighbours']['next']['ulid']);
        $this->assertSame($offTopic->ulid, $this->page($onTopic, '/explore?interests=')['neighbours']['next']['ulid']);
    }

    public function test_items_explore_does_not_list_are_skipped(): void
    {
        $owner = User::factory()->approved()->create();
        $first = $this->media($owner, 1);
        Media::factory()->for($owner)->create()->forceFill(['created_at' => now()->subMinutes(2)])->save(); // pending review
        $this->media($owner, 3, ['discoverable' => false]); // link-only
        $last = $this->media($owner, 4);

        $this->assertSame($last->ulid, $this->page($first, '/explore')['neighbours']['next']['ulid']);
    }

    public function test_an_item_explore_does_not_list_has_no_neighbours(): void
    {
        $owner = User::factory()->approved()->create();
        $this->media($owner, 1);
        $linkOnly = $this->media($owner, 2, ['discoverable' => false]);
        $this->media($owner, 3);

        $data = $this->page($linkOnly, '/explore');

        $this->assertNull($data['neighbours']);
    }

    public function test_from_naming_anything_but_explore_media_falls_back_to_the_gallery(): void
    {
        $owner = User::factory()->approved()->create();
        $newer = $this->media($owner, 1);
        $item = $this->media($owner, 2);

        foreach (['https://evil.example/explore', '//evil.example/explore', '/explore?tab=stories', '/library', '/explore/../admin'] as $from) {
            $data = $this->page($item, $from);
            $this->assertNull($data['back_href'], $from);
            $this->assertSame("/m/{$newer->ulid}", $data['neighbours']['previous']['href'], $from);
        }
    }

    public function test_the_return_path_is_rebuilt_not_echoed(): void
    {
        $owner = User::factory()->approved()->create();
        $travel = Interest::query()->create(['name' => 'Travel']);
        $item = $this->media($owner, 1);
        $item->interests()->sync([$travel->id]);

        $data = $this->page($item, "/explore?type=bogus&interests={$travel->id},999999,x&utm=<script>#frag");

        $this->assertSame("/explore?interests={$travel->id}", $data['back_href']);
    }
}
