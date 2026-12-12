<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Models\Character;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * /upload is the full-page profile uploader. It hydrates the same upload
 * context /me gives the dialog: the owner's personas with the privacy each
 * passes on, and the interests from the last upload.
 */
class MediaUploadPageTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, mixed>
     */
    private function initialData(TestResponse $response): array
    {
        $this->assertSame(1, preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $response->getContent(), $matches));

        /** @var array<string, mixed> $data */
        $data = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }

    public function test_upload_page_hydrates_the_owner_upload_context(): void
    {
        $owner = User::factory()->approved()->create(['last_media_interest_ids' => [4, 2]]);
        $granted = User::factory()->approved()->create();
        $private = Character::factory()->for($owner)->audience(Audience::SpecificPeople)->create(['display_name' => 'Kira']);
        $private->audienceMembers()->create(['user_id' => $granted->id]);
        Character::factory()->for($owner)->audience(Audience::Followers)->create(['display_name' => 'Ash']);
        Character::factory()->create(['display_name' => 'Someone else']);

        $response = $this->actingAs($owner)->get('/upload')->assertOk();
        $response->assertSee('id="media-upload"', false);

        $context = $this->initialData($response)['mediaUpload'];

        $this->assertSame([4, 2], $context['last_interest_ids']);
        $this->assertSame(['Ash', 'Kira'], array_column($context['characters'], 'display_name'));
        $this->assertSame('followers', $context['characters'][0]['audience']);
        $this->assertSame([], $context['characters'][0]['audience_user_ids']);
        $this->assertSame([$granted->id], $context['characters'][1]['audience_user_ids']);
    }

    public function test_profile_hydrates_the_same_context_for_the_dialog(): void
    {
        $owner = User::factory()->approved()->create(['last_media_interest_ids' => [7]]);
        Character::factory()->for($owner)->create(['display_name' => 'Kira']);

        $me = $this->initialData($this->actingAs($owner)->get('/me')->assertOk())['profileMedia'];
        $page = $this->initialData($this->actingAs($owner)->get('/upload')->assertOk())['mediaUpload'];

        $this->assertSame($page, $me);
    }

    public function test_upload_page_requires_the_profiles_module(): void
    {
        config(['instance.modules.profiles' => false]);
        $this->actingAs(User::factory()->approved()->create())->get('/upload')->assertNotFound();
    }

    public function test_signed_out_visitors_cannot_open_the_upload_page(): void
    {
        $this->get('/upload')->assertRedirect();
    }
}
