<?php

namespace Tests\Feature\Library;

use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Previous/Next on a Library item page (/library/items/{ulid}) follow the
 * Library view named by `?from=`, as the viewer's own listing orders it.
 */
class LibraryItemNeighboursTest extends TestCase
{
    use RefreshDatabase;

    private function account(): User
    {
        return User::factory()->approved()->create(['library_enabled' => true]);
    }

    /** @param array<string, mixed> $attributes */
    private function item(User $owner, int $minutesAgo, array $attributes = ['source' => 'note', 'body' => 'Note']): LibraryItem
    {
        $item = $owner->libraryItems()->create($attributes);
        $item->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

        return $item;
    }

    /** @return array<string, mixed>|null */
    private function neighbours(TestResponse $response): ?array
    {
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches, 'initial-data script not found');
        $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['libraryItem'];
        $this->assertArrayHasKey('neighbours', $data);

        return $data['neighbours'];
    }

    private function page(LibraryItem $item, ?string $from = null): TestResponse
    {
        $query = $from === null ? '' : '?from='.rawurlencode($from);

        return $this->get("/library/items/{$item->ulid}{$query}")->assertOk();
    }

    public function test_neighbours_follow_the_default_view_newest_first(): void
    {
        $owner = $this->account();
        $newest = $this->item($owner, 1);
        $middle = $this->item($owner, 2);
        $oldest = $this->item($owner, 3);
        // Someone else's private items never appear.
        $this->item($this->account(), 2);

        $this->actingAs($owner);
        $this->assertSame([
            'previous' => ['ulid' => $newest->ulid, 'href' => "/library/items/{$newest->ulid}", 'type' => 'note', 'image_url' => null],
            'next' => ['ulid' => $oldest->ulid, 'href' => "/library/items/{$oldest->ulid}", 'type' => 'note', 'image_url' => null],
        ], $this->neighbours($this->page($middle)));
        $this->assertNull($this->neighbours($this->page($newest))['previous']);
        $this->assertNull($this->neighbours($this->page($oldest))['next']);

        $listed = $this->getJson('/api/library/items')->assertOk()->json('data.*.ulid');
        $this->assertSame([$newest->ulid, $middle->ulid, $oldest->ulid], $listed);
    }

    public function test_a_section_keeps_its_items_and_carries_its_return_path(): void
    {
        $owner = $this->account();
        $photo = Media::factory()->for($owner)->approved()->create();
        $upload = $this->item($owner, 1, ['source' => 'upload', 'media_id' => $photo->id]);
        $note = $this->item($owner, 2);
        $current = $this->item($owner, 3);

        $around = $this->neighbours($this->actingAs($owner)->page($current, '/library?section=notes'));
        $this->assertSame($note->ulid, $around['previous']['ulid']);
        $this->assertSame("/library/items/{$note->ulid}?from=".rawurlencode('/library?section=notes'), $around['previous']['href']);
        $this->assertNull($around['next']);

        $all = $this->neighbours($this->page($note));
        $this->assertSame([
            'ulid' => $upload->ulid,
            'href' => "/library/items/{$upload->ulid}",
            'type' => 'photo',
            'image_url' => "/api/library/items/{$upload->ulid}/assets/original",
        ], $all['previous']);
        // The item is not in that view, so there is nothing to step through.
        $this->assertNull($this->neighbours($this->page($note, '/library?section=uploaded')));
    }

    public function test_a_collection_context_needs_a_collection_the_viewer_can_see(): void
    {
        $owner = $this->account();
        $outsider = $this->account();
        $collection = $owner->libraryCollections()->create(['name' => 'Trip']);
        $inside = $this->item($owner, 1);
        $this->item($owner, 2); // not in the collection
        $current = $this->item($owner, 3);
        $collection->items()->attach([$inside->id, $current->id]);
        $foreign = $outsider->libraryCollections()->create(['name' => 'Foreign']);

        $this->actingAs($owner);
        $around = $this->neighbours($this->page($current, "/library?collection={$collection->ulid}"));
        $this->assertSame($inside->ulid, $around['previous']['ulid']);
        $this->assertSame("/library/items/{$inside->ulid}?from=".rawurlencode("/library?collection={$collection->ulid}"), $around['previous']['href']);
        $this->assertNull($around['next']);

        $this->assertNull($this->neighbours($this->page($current, "/library?collection={$foreign->ulid}")));
        $this->assertNull($this->neighbours($this->page($current, '/library?collection=01ARZ3NDEKTSV4RRFFQ69G5FAV')));
    }

    public function test_unreadable_contexts_give_no_neighbours_and_never_echo_input(): void
    {
        $owner = $this->account();
        $this->item($owner, 1);
        $current = $this->item($owner, 2);
        $this->actingAs($owner);

        foreach ([
            'https://evil.example/library?section=all',
            '//evil.example/library',
            '/feed?section=all',
            '/library?section=media',
            '/library?section=bogus',
            '/library?collection=../../x',
            '/library?collection[]=x',
            '/library?section[]=all',
            '/library?section=all&'.str_repeat('x', 300),
        ] as $from) {
            $response = $this->page($current, $from);
            $this->assertNull($this->neighbours($response), $from);
            $response->assertDontSee('evil.example', false);
        }
        $this->get("/library/items/{$current->ulid}?from[]=x")->assertOk();
    }

    public function test_shared_items_step_through_shared_with_me_only(): void
    {
        $owner = $this->account();
        $recipient = $this->account();
        $sharedNewer = $this->item($owner, 1);
        $private = $this->item($owner, 2, ['source' => 'note', 'body' => 'Private body sentinel']);
        $current = $this->item($owner, 3);
        $sharedNewer->members()->attach($recipient);
        $current->members()->attach($recipient);

        $response = $this->actingAs($recipient)->page($current);
        $around = $this->neighbours($response);
        $this->assertSame($sharedNewer->ulid, $around['previous']['ulid']);
        $this->assertSame("/library/items/{$sharedNewer->ulid}?from=".rawurlencode('/library?section=shared'), $around['previous']['href']);
        $this->assertNull($around['next']);
        $response->assertDontSee($private->ulid, false);
    }

    public function test_a_private_collection_holding_a_shared_item_is_not_a_context_for_its_recipient(): void
    {
        $owner = $this->account();
        $recipient = $this->account();
        $private = $owner->libraryCollections()->create(['name' => 'Private collection']);
        $privateItem = $this->item($owner, 1, ['source' => 'note', 'body' => 'Private body sentinel']);
        $current = $this->item($owner, 2);
        $private->items()->attach([$privateItem->id, $current->id]);
        $current->members()->attach($recipient);

        $response = $this->actingAs($recipient)->page($current, "/library?collection={$private->ulid}");
        $this->assertNull($this->neighbours($response));
        $response->assertDontSee($privateItem->ulid, false);
        // The owner steps through it.
        $this->assertSame($privateItem->ulid, $this->neighbours($this->actingAs($owner)->page($current, "/library?collection={$private->ulid}"))['previous']['ulid']);
    }

    public function test_unapproved_shared_media_is_skipped(): void
    {
        $owner = $this->account();
        $recipient = $this->account();
        $pending = Media::factory()->for($owner)->create(['moderation_status' => 'pending']);
        $hidden = $this->item($owner, 1, ['source' => 'upload', 'media_id' => $pending->id]);
        $current = $this->item($owner, 2);
        $hidden->members()->attach($recipient);
        $current->members()->attach($recipient);

        $response = $this->actingAs($recipient)->page($current);
        $this->assertNull($this->neighbours($response)['previous']);
        $response->assertDontSee($hidden->ulid, false);
    }

    public function test_the_page_still_404s_for_hidden_and_missing_items(): void
    {
        $owner = $this->account();
        $current = $this->item($owner, 1);

        $this->actingAs($this->account())->get("/library/items/{$current->ulid}?from=%2Flibrary")->assertNotFound();
        $this->get('/library/items/01ARZ3NDEKTSV4RRFFQ69G5FAV?from=%2Flibrary')->assertNotFound();
    }
}
