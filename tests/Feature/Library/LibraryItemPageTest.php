<?php

namespace Tests\Feature\Library;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LibraryItemPageTest extends TestCase
{
    use RefreshDatabase;

    private function account(): User
    {
        return User::factory()->approved()->create(['library_enabled' => true]);
    }

    private function note(User $owner, string $title = 'A private note'): string
    {
        return $this->actingAs($owner)->postJson('/api/library/notes', ['title' => $title, 'body' => 'Kept privately.'])
            ->assertCreated()->json('data.ulid');
    }

    /** @return array<string, mixed> */
    private function initialData(TestResponse $response): array
    {
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches, 'initial-data script not found');

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_the_owner_gets_the_item_page_with_its_bootstrap_data(): void
    {
        $owner = $this->account();
        $ulid = $this->note($owner);

        $response = $this->actingAs($owner)->get("/library/items/{$ulid}")->assertOk()->assertSee('id="library-item"', false);
        $data = $this->initialData($response)['libraryItem'];

        $this->assertTrue($data['enabled']);
        $this->assertSame($ulid, $data['item']['ulid']);
        $this->assertSame('A private note', $data['item']['title']);
        $this->assertSame('Kept privately.', $data['item']['body']);
        $this->assertTrue($data['item']['owned']);
        $this->assertSame("/library/items/{$ulid}", route('library.items.show', ['ulid' => $ulid], false));
    }

    public function test_a_direct_recipient_sees_the_item_and_loses_it_when_sharing_stops(): void
    {
        $owner = $this->account();
        $recipient = $this->account();
        $ulid = $this->note($owner);
        $this->putJson("/api/library/items/{$ulid}/sharing", ['user_ids' => [$recipient->id]])->assertOk();

        $data = $this->initialData($this->actingAs($recipient)->get("/library/items/{$ulid}")->assertOk())['libraryItem'];
        $this->assertFalse($data['item']['owned']);

        $this->actingAs($owner)->putJson("/api/library/items/{$ulid}/sharing", ['user_ids' => []])->assertOk();
        $this->actingAs($recipient)->get("/library/items/{$ulid}")->assertNotFound();
    }

    public function test_someone_elses_private_item_and_unknown_items_are_not_found(): void
    {
        $owner = $this->account();
        $outsider = $this->account();
        $ulid = $this->note($owner);

        $this->actingAs($outsider)->get("/library/items/{$ulid}")->assertNotFound()->assertDontSee('A private note');
        $this->get('/library/items/01ARZ3NDEKTSV4RRFFQ69G5FAV')->assertNotFound();
        // The route accepts only a ULID, so other paths never reach the controller.
        $this->getJson('/library/items/not-a-ulid')->assertNotFound();
    }

    public function test_signed_out_visitors_are_sent_to_sign_in(): void
    {
        $ulid = $this->note($this->account());
        auth()->logout();

        $this->get("/library/items/{$ulid}")->assertRedirect(route('login'));
    }

    public function test_the_page_is_not_found_when_the_library_module_is_disabled(): void
    {
        $owner = $this->account();
        $ulid = $this->note($owner);
        config(['instance.modules.library' => false]);

        $this->actingAs($owner)->get("/library/items/{$ulid}")->assertNotFound();
        $this->get('/library')->assertNotFound();
    }

    public function test_legacy_item_links_redirect_to_the_item_page(): void
    {
        $owner = $this->account();
        $ulid = $this->note($owner);

        $this->actingAs($owner)->get("/library?item={$ulid}")->assertRedirect("/library/items/{$ulid}");
        $this->get('/library?item=../../feed')->assertOk();
        $this->get('/library?item[]=x')->assertOk();
    }
}
