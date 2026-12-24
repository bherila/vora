<?php

namespace Tests\Feature\Admin;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\MediaAccessLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Who viewed and downloaded what, and bandwidth by Event: admins only. */
class AdminMediaStatsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true]);
        // Created first, so no other account is the site's first (and so its admin).
        $this->admin = User::factory()->admin()->create();
    }

    public function test_only_admins_reach_the_page_and_its_data(): void
    {
        [$owner, $guest] = $this->accounts(2);
        $photo = $this->photo($owner, $this->event('Shower'));
        foreach ([$owner, $guest] as $user) {
            $this->actingAs($user)->get('/admin/media-stats')->assertForbidden();
            $this->getJson('/api/admin/media-stats/events')->assertForbidden();
            $this->getJson('/api/admin/media-stats/events/none/items')->assertForbidden();
            // Not even the uploader learns who viewed their photo.
            $this->getJson("/api/admin/media/{$photo->ulid}/access")->assertForbidden();
        }
        $this->actingAs($this->admin())->get('/admin/media-stats')->assertOk()->assertSee('admin-media-stats', false);
    }

    public function test_totals_by_event_and_top_items_for_the_range(): void
    {
        [$owner, $sam, $alex] = $this->accounts(3);
        $shower = $this->event('Shower');
        $party = $this->event('Party');
        $cake = $this->photo($owner, $shower, 'Cake');
        $dance = $this->photo($owner, $shower, 'Dance');
        $toast = $this->photo($owner, $party, 'Toast');
        $log = app(MediaAccessLog::class);
        $log->viewed($sam, $cake);
        $log->viewed($alex, $cake);
        $log->viewed($sam, $dance);
        ($log->downloadStarted($sam, $dance))(1000, true);
        $log->viewed($alex, $toast);
        $this->travel(40)->days();
        // Outside the default 30-day range.
        $log->viewed($sam, $toast);
        $this->travelBack();

        $response = $this->actingAs($this->admin())->getJson('/api/admin/media-stats/events')->assertOk();
        $response->assertJsonPath('totals', ['views' => 4, 'plays' => 0, 'downloads' => 1, 'bytes_sent' => 1000, 'items' => 3]);
        $response->assertJsonPath('data.0.event.name', 'Shower')
            ->assertJsonPath('data.0.views', 3)
            ->assertJsonPath('data.0.downloads', 1)
            ->assertJsonPath('data.0.bytes_sent', 1000)
            ->assertJsonPath('data.0.items', 2)
            ->assertJsonPath('data.1.event.name', 'Party')
            ->assertJsonPath('data.1.views', 1);

        $this->getJson("/api/admin/media-stats/events/{$shower->ulid}/items?sort=bytes")->assertOk()
            ->assertJsonPath('event.name', 'Shower')
            ->assertJsonPath('data.0.title', 'Dance')
            ->assertJsonPath('data.0.bytes_sent', 1000)
            ->assertJsonPath('data.0.uploader.name', $owner->display_name ?: $owner->name)
            ->assertJsonPath('data.1.title', 'Cake')
            ->assertJsonPath('data.1.views', 2);

        $later = now()->addDays(40)->toDateString();
        $this->getJson("/api/admin/media-stats/events?from={$later}&to={$later}")->assertUnprocessable();
        $this->getJson('/api/admin/media-stats/events?from='.now()->subDays(1)->toDateString().'&to='.now()->toDateString().'&sort=size')->assertUnprocessable();
    }

    public function test_a_range_over_a_year_is_cut_to_the_latest_year(): void
    {
        $response = $this->actingAs($this->admin())->getJson('/api/admin/media-stats/events?from=2020-01-01&to='.now()->toDateString())->assertOk();
        $this->assertSame(now()->subDays(365)->toDateString(), $response->json('range.from'));
    }

    public function test_who_viewed_played_and_downloaded_one_item(): void
    {
        [$owner, $sam, $alex] = $this->accounts(3);
        $photo = $this->photo($owner, $this->event('Shower'));
        $log = app(MediaAccessLog::class);
        $log->viewed($sam, $photo);
        $this->travel(1)->minutes();
        ($log->downloadStarted($alex, $photo))(400, false);
        $this->travel(1)->minutes();
        $log->played($sam, $photo);

        $response = $this->actingAs($this->admin())->getJson("/api/admin/media/{$photo->ulid}/access")->assertOk();
        $response->assertJsonPath('totals', ['views' => 1, 'plays' => 1, 'downloads' => 1, 'bytes_sent' => 400])
            ->assertJsonPath('retention_days', 90)
            ->assertJsonPath('data.0.kind', 'play')
            ->assertJsonPath('data.0.user.id', $sam->id)
            ->assertJsonPath('data.1.kind', 'download')
            ->assertJsonPath('data.1.user.id', $alex->id)
            ->assertJsonPath('data.1.bytes_sent', 400)
            ->assertJsonPath('data.1.completed', false)
            ->assertJsonPath('data.2.kind', 'view');

        $this->getJson("/api/admin/media/{$photo->ulid}/access?kind=download")->assertOk()->assertJsonCount(1, 'data');
        $this->getJson("/api/admin/media/{$photo->ulid}/access?kind=share")->assertUnprocessable();
    }

    public function test_activity_excludes_expired_names_before_pruning_and_keeps_totals(): void
    {
        config(['media.access_log.retention_days' => 7]);
        [$owner, $earlier, $current] = $this->accounts(3);
        $photo = $this->photo($owner, $this->event('Shower'));
        $log = app(MediaAccessLog::class);
        $log->viewed($earlier, $photo);
        $this->travel(8)->days();
        $log->viewed($current, $photo);

        $this->actingAs($this->admin())->getJson("/api/admin/media/{$photo->ulid}/access?kind=view")
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('retention_days', 7)
            ->assertJsonPath('totals.views', 2)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user.id', $current->id)
            ->assertJsonPath('meta.total', 1);
    }

    private function admin(): User
    {
        return $this->admin;
    }

    /** @return list<User> */
    private function accounts(int $count): array
    {
        return User::factory()->approved()->count($count)->create()->all();
    }

    private function event(string $name): Event
    {
        return Event::create(['name' => $name, 'visibility' => 'everyone', 'timezone' => 'UTC']);
    }

    private function photo(User $owner, Event $event, string $title = 'Photo'): Media
    {
        return Media::factory()->for($owner)->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'audience' => Audience::Everyone, 'discoverable' => false, 'title' => $title,
        ]);
    }

    public function test_totals_and_items_can_be_narrowed_to_one_accounts_uploads(): void
    {
        [$owner, $other, $guest] = $this->accounts(3);
        $shower = $this->event('Shower');
        $cake = $this->photo($owner, $shower, 'Cake');
        $dance = $this->photo($other, $shower, 'Dance');
        $log = app(MediaAccessLog::class);
        $log->viewed($guest, $cake);
        $log->viewed($guest, $dance);

        $this->actingAs($this->admin())->getJson("/api/admin/media-stats/events?user_id={$owner->id}")->assertOk()
            ->assertJsonPath('filtered_user', ['id' => $owner->id, 'name' => $owner->display_name ?: $owner->name])
            ->assertJsonPath('totals.views', 1)
            ->assertJsonPath('data.0.items', 1);
        $this->getJson("/api/admin/media-stats/events/{$shower->ulid}/items?user_id={$owner->id}")->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.title', 'Cake');
        $this->getJson('/api/admin/media-stats/events?user_id=nobody')->assertUnprocessable();
    }

    public function test_only_admins_see_what_one_person_viewed_and_downloaded_within_the_retention(): void
    {
        config(['media.access_log.retention_days' => 7]);
        [$owner, $sam, $alex] = $this->accounts(3);
        $shower = $this->event('Shower');
        $old = $this->photo($owner, $shower, 'Old');
        $cake = $this->photo($owner, $shower, 'Cake');
        $gone = $this->photo($owner, $shower, 'Gone');
        $log = app(MediaAccessLog::class);
        $log->viewed($sam, $old);
        $this->travel(8)->days();
        $log->viewed($sam, $cake);
        $log->viewed($alex, $cake);
        $this->travel(1)->minutes();
        ($log->downloadStarted($sam, $gone))(400, true);
        $gone->delete();
        $url = "/api/admin/media-stats/users/{$sam->id}/access";

        // Not the uploader, and not the person themselves.
        foreach ([$owner, $sam] as $user) {
            $this->actingAs($user)->getJson($url)->assertForbidden();
        }
        $this->actingAs($this->admin())->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('user.id', $sam->id)
            ->assertJsonPath('retention_days', 7)
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('data.0.kind', 'download')
            ->assertJsonPath('data.0.bytes_sent', 400)
            ->assertJsonPath('data.0.media', ['ulid' => $gone->ulid, 'title' => 'Gone', 'event_ulid' => $shower->ulid, 'deleted' => true])
            ->assertJsonPath('data.1.media', ['ulid' => $cake->ulid, 'title' => 'Cake', 'event_ulid' => $shower->ulid, 'deleted' => false]);
        $this->getJson($url.'?kind=view')->assertOk()->assertJsonCount(1, 'data');
        $sam->delete();
        $this->getJson($url)->assertOk()->assertJsonPath('meta.total', 2);
    }
}
