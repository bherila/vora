<?php

namespace Tests\Feature\Account;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * New accounts browse without setting up a profile. /upload asks before an
 * upload, and pages ask before a post, comment or follow request, until the
 * account saves the step; saving is recorded so it is not asked again.
 */
class ProfileSetupTest extends TestCase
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

    public function test_upload_page_asks_a_new_account_to_set_up_its_profile(): void
    {
        $user = User::factory()->approved()->create(['display_name' => 'Ada Guest']);

        $setup = $this->initialData($this->actingAs($user)->get('/upload')->assertOk())['profileSetup'];

        $this->assertSame([
            'display_name' => 'Ada Guest',
            'avatar_url' => null,
            'avatar_crop' => null,
            'profile_audience' => 'everyone',
            'audience_user_ids' => [],
        ], $setup);
    }

    public function test_saving_the_step_stops_the_upload_page_asking(): void
    {
        $user = User::factory()->approved()->create();

        $this->actingAs($user)->postJson('/api/account/profile-setup')->assertOk()->assertJson(['success' => true]);

        $this->assertNotNull($user->fresh()->profile_setup_at);
        $this->assertNull($this->initialData($this->get('/upload')->assertOk())['profileSetup']);
    }

    public function test_recording_the_step_again_keeps_the_first_time(): void
    {
        $first = Carbon::parse('2026-11-01 10:00:00');
        $user = User::factory()->approved()->create();
        $user->forceFill(['profile_setup_at' => $first])->save();

        $this->actingAs($user)->postJson('/api/account/profile-setup')->assertOk();

        $this->assertTrue($user->fresh()->profile_setup_at->equalTo($first));
    }

    public function test_a_guest_cannot_record_the_step(): void
    {
        $this->postJson('/api/account/profile-setup')->assertUnauthorized();
    }

    public function test_pages_tell_the_browser_whether_the_step_is_still_needed(): void
    {
        $user = User::factory()->approved()->create();

        $this->assertTrue($this->initialData($this->actingAs($user)->get('/explore')->assertOk())['profileSetupNeeded']);

        $this->postJson('/api/account/profile-setup')->assertOk();

        $this->assertFalse($this->initialData($this->get('/explore')->assertOk())['profileSetupNeeded']);
    }

    public function test_the_dialog_loads_the_step_until_it_is_saved(): void
    {
        $user = User::factory()->approved()->create(['display_name' => 'Ada Guest', 'profile_audience' => 'followers']);

        $this->actingAs($user)->getJson('/api/account/profile-setup')
            ->assertOk()
            ->assertExactJson(['data' => [
                'display_name' => 'Ada Guest',
                'avatar_url' => null,
                'avatar_crop' => null,
                'profile_audience' => 'followers',
                'audience_user_ids' => [],
            ]]);

        $this->postJson('/api/account/profile-setup')->assertOk();

        $this->getJson('/api/account/profile-setup')->assertOk()->assertExactJson(['data' => null]);
    }

    public function test_a_guest_cannot_load_the_step(): void
    {
        $this->getJson('/api/account/profile-setup')->assertUnauthorized();
    }
}
