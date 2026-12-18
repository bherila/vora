<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Models\Character;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Support\InstanceFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The Edit media page (/m/{ulid}/edit) replaced the dialog on the view page.
 * It is authorized as the PATCH /api/media/{id} endpoint it saves through.
 */
class MediaEditPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://r2.example/view');
        });
    }

    /** @return array<string, mixed> */
    private function initialData(TestResponse $response): array
    {
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches);
        $this->assertArrayHasKey(1, $matches, 'initial-data script not found');

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_the_owner_gets_the_edit_page_with_the_editable_payload(): void
    {
        $owner = User::factory()->approved()->create();
        $mutual = User::factory()->approved()->create();
        $character = Character::factory()->for($owner)->create(['display_name' => 'Kira']);
        $media = Media::factory()->for($owner)->approved()->audience(Audience::SpecificPeople)->create(['title' => 'Lakeside']);
        $media->syncAudienceMembers([$mutual->id]);

        $response = $this->actingAs($owner)->get("/m/{$media->ulid}/edit")
            ->assertOk()
            ->assertSee('id="media-edit"', false);
        $data = $this->initialData($response)['mediaEdit'];

        $this->assertSame($media->id, $data['id']);
        $this->assertSame($media->ulid, $data['ulid']);
        $this->assertSame('Lakeside', $data['editable']['title']);
        $this->assertNull($data['editable']['character_id']);
        $this->assertSame('specific', $data['editable']['audience']);
        $this->assertSame([$mutual->id], $data['editable']['audience_user_ids']);
        $this->assertTrue($data['editable']['discoverable']);
        $this->assertSame([['id' => $character->id, 'display_name' => 'Kira']], $data['editable']['characters']);
        $this->assertSame("/m/{$media->ulid}/edit", route('media.edit', ['ulid' => $media->ulid], false));
    }

    public function test_someone_who_can_view_but_not_edit_gets_the_api_not_found(): void
    {
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create(['title' => 'Public lake']);

        // They can see the item, and the update API refuses them with a 404...
        $this->actingAs($viewer)->get("/m/{$media->ulid}")->assertOk();
        $this->patchJson("/api/media/{$media->id}", ['title' => 'Hijacked'])->assertNotFound();
        // ...so the edit page does too, without revealing anything.
        $this->get("/m/{$media->ulid}/edit")->assertNotFound()->assertDontSee('Public lake');
    }

    public function test_a_private_item_of_someone_else_is_not_found(): void
    {
        $owner = User::factory()->approved()->create();
        $stranger = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->audience(Audience::SpecificPeople)->create(['title' => 'Secret']);

        $this->actingAs($stranger)->get("/m/{$media->ulid}/edit")->assertNotFound()->assertDontSee('Secret');
    }

    public function test_an_admin_may_open_the_editor_as_the_update_policy_allows(): void
    {
        $owner = User::factory()->approved()->create();
        $admin = User::factory()->admin()->create();
        $media = Media::factory()->for($owner)->approved()->create();

        $this->actingAs($admin)->get("/m/{$media->ulid}/edit")->assertOk();
    }

    public function test_signed_out_visitors_are_sent_to_sign_in(): void
    {
        $media = Media::factory()->approved()->create();

        $this->get("/m/{$media->ulid}/edit")->assertRedirect();
    }

    public function test_missing_deleted_and_non_gallery_items_are_not_found(): void
    {
        $owner = User::factory()->approved()->create();
        $trashed = Media::factory()->for($owner)->approved()->create();
        $trashed->delete();
        $picture = Media::factory()->for($owner)->profilePicture()->approved()->create();

        $this->actingAs($owner)->get("/m/{$trashed->ulid}/edit")->assertNotFound();
        $this->get("/m/{$picture->ulid}/edit")->assertNotFound();
        $this->get('/m/01ARZ3NDEKTSV4RRFFQ69G5FAV/edit')->assertNotFound();
        // Anything not ULID-shaped matches no route.
        $this->assertSame('[0-9A-HJKMNP-TV-Z]{26}', Route::getRoutes()->getByName('media.edit')?->wheres['ulid']);
    }

    public function test_the_page_is_gated_by_the_profiles_module_like_the_update_api(): void
    {
        $this->assertSame(['galleries'], InstanceFeatures::routeModules('m/{ulid}/edit'));

        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();
        config(['instance.modules.galleries' => false, 'instance.modules.following' => false]);

        $this->actingAs($owner)->get("/m/{$media->ulid}/edit")->assertNotFound();
        $this->patchJson("/api/media/{$media->id}", ['title' => 'Renamed'])->assertNotFound();
    }
}
