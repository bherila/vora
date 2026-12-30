<?php

namespace Tests\Feature\Events;

use App\Http\Middleware\RequireProviderAccount;
use App\Models\Block;
use App\Models\Event;
use App\Models\EventGuestJoin;
use App\Models\EventGuestLink;
use App\Models\User;
use App\Services\Admin\AdminActivityLog;
use App\Services\Events\GuestLinks;
use App\Services\SettingsService;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\Testing\FakeApplicationInviteCodes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** One link that signs guests up and adds them to an Event (docs/event-instances.md, "Guest links"). */
class EventGuestLinkTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER_URL = 'https://id.example.test';

    private FakeApplicationInviteCodes $provider;

    private User $admin;

    private Event $event;

    /** @var list<array<string, mixed>> what the provider says about who used which code */
    private array $uses = [];

    private int $usesStatus = 200;

    /** @var array<string, mixed> */
    private array $identity = ['email_verified' => true, 'sub' => '42', 'name' => 'Maya Example', 'email' => 'maya@example.test', 'credential_version' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'instance.modules.events' => true,
            'bherila-auth.oauth_client.provider' => 'example',
            'bherila-auth.oauth_client.base_url' => self::PROVIDER_URL,
            'bherila-auth.oauth_client.client_id' => 'client-1',
            'bherila-auth.oauth_client.client_secret' => 'secret-1',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);
        Notification::fake();
        $this->travelTo('2027-06-01 12:00:00');
        $this->provider = FakeApplicationInviteCodes::swap();
        Http::fake([
            self::PROVIDER_URL.'/oauth/token' => fn () => Http::response(['access_token' => 'access-1', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            self::PROVIDER_URL.'/api/oauth/user' => fn () => Http::response($this->identity),
            self::PROVIDER_URL.'/api/reconciliation/code-redemptions*' => function ($request) {
                parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
                $uses = array_values(array_filter($this->uses, fn (array $use): bool => $use['id'] > (int) $query['after']
                    && (! isset($query['subject']) || $use['subject'] === $query['subject'])));

                return Http::response(['contract_version' => 1, 'application' => 'vora', 'redemptions' => $uses, 'next_after' => null], $this->usesStatus);
            },
        ]);
        $this->admin = $this->person('7', admin: true);
        $this->event = Event::create(['name' => 'Ana & Luis', 'description' => 'At the old mill', 'visibility' => 'specific', 'timezone' => 'America/New_York',
            'starts_at' => '2027-06-12 20:00:00', 'ends_at' => '2027-06-13 03:00:00']);
    }

    /** @param array<string, mixed> $attributes */
    private function person(string $subject, bool $admin = false, array $attributes = []): User
    {
        $factory = User::factory()->approved();

        return ($admin ? $factory->admin() : $factory)->create([...$attributes, 'oauth_provider' => 'example', 'oauth_subject' => $subject]);
    }

    private function signedIn(User $user): static
    {
        return $this->actingAs($user)->withSession([RequireProviderAccount::SESSION_KEY => [$user->oauth_provider, $user->oauth_subject]]);
    }

    private function visitor(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushSession();
    }

    private function api(): string
    {
        return '/api/events/'.$this->event->ulid.'/guest-link';
    }

    private function make(int $guests = 150, string $lastDay = '2027-06-20'): EventGuestLink
    {
        $this->signedIn($this->admin)->postJson($this->api(), ['max_uses' => $guests, 'last_day' => $lastDay,
            'replaces' => app(GuestLinks::class)->current($this->event)?->id])->assertCreated();

        return EventGuestLink::query()->latest('id')->firstOrFail();
    }

    /** The provider admits someone with the link, as its own pages do. */
    private function usedAtProvider(EventGuestLink $link, string $subject): void
    {
        $this->provider->redeem($subject, (string) $link->code);
        $this->uses[] = ['id' => count($this->uses) + 1, 'subject' => $subject, 'code_id' => $link->provider_code_id,
            'redeemed_at' => now()->toIso8601String(), 'payload' => ['event' => $this->event->ulid]];
    }

    /** Runs the provider round trip and returns the callback response. */
    private function signIn(): TestResponse
    {
        parse_str((string) parse_url((string) $this->get('/login')->assertRedirect()->headers->get('Location'), PHP_URL_QUERY), $query);

        return $this->get('/oauth/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]));
    }

    private function isGuest(User $user): bool
    {
        return $this->event->members()->whereKey($user->id)->exists();
    }

    public function test_an_organizer_makes_a_link_with_a_limit_and_a_last_day(): void
    {
        $this->signedIn($this->admin)->get('/events/'.$this->event->ulid.'/guest-link')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->getJson($this->api())->assertOk()->assertJsonPath('data.link', null)
            ->assertJsonPath('data.defaults', ['max_uses' => 150, 'last_day' => '2027-07-01']);

        $made = $this->postJson($this->api(), ['max_uses' => 80, 'last_day' => '2027-06-20'])->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            // The end of that day where the Event is.
            ->assertJsonPath('data.link.expires_at', '2027-06-21T03:59:59+00:00')
            ->assertJsonPath('data.link.max_uses', 80)->assertJsonPath('data.link.uses', 0);
        $link = EventGuestLink::query()->sole();
        $this->assertSame(route('events.guest-link.open', ['code' => $link->code]), $made->json('data.link.url'));
        $this->assertStringNotContainsString((string) $link->code, json_encode((array) DB::table('event_guest_links')->sole(), JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('code', $link->toArray());
        $this->assertSame(['event' => $this->event->ulid], $this->provider->codes('7')[0]->payload);

        $this->get('/events/'.$this->event->ulid.'/guest-link/card')->assertOk()->assertSee('Ana & Luis')->assertSee((string) $link->code);
        $log = DB::table('auth_audit_log')->where('event', AdminActivityLog::GUEST_LINK_MADE)->sole();
        $this->assertStringNotContainsString((string) $link->code, (string) $log->metadata);
    }

    public function test_only_an_organizer_sees_or_changes_a_guest_link(): void
    {
        $link = $this->make();
        $guest = $this->person('8');
        $this->event->members()->attach($guest);

        $this->signedIn($guest)->get('/events/'.$this->event->ulid.'/guest-link')->assertForbidden();
        $this->get('/events/'.$this->event->ulid.'/guest-link/card')->assertForbidden();
        $this->getJson($this->api())->assertForbidden();
        $this->postJson($this->api(), ['max_uses' => 5, 'last_day' => '2027-06-20'])->assertForbidden();
        $this->deleteJson($this->api())->assertForbidden();
        $this->signedIn($this->person('9'))->getJson($this->api())->assertNotFound();
        $this->assertTrue($link->fresh()->active);
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalidLinks')]
    public function test_a_link_needs_a_sensible_limit_and_last_day(array $input, string $field): void
    {
        $this->signedIn($this->admin)->postJson($this->api(), $input)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertDatabaseCount('event_guest_links', 0);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function invalidLinks(): array
    {
        return [
            'no guests' => [['max_uses' => 0, 'last_day' => '2027-06-20'], 'max_uses'],
            'too many guests' => [['max_uses' => 501, 'last_day' => '2027-06-20'], 'max_uses'],
            'yesterday' => [['max_uses' => 5, 'last_day' => '2027-05-31'], 'last_day'],
            'far away' => [['max_uses' => 5, 'last_day' => '2030-06-02'], 'last_day'],
            'not a day' => [['max_uses' => 5, 'last_day' => 'next week'], 'last_day'],
        ];
    }

    public function test_opening_the_link_names_the_event_and_joins_nobody(): void
    {
        $link = $this->make();

        $this->visitor()->get('/join/event/'.Str::lower((string) $link->code))->assertOk()
            ->assertSee('Ana & Luis')->assertSee('June 12, 2027')->assertDontSee('At the old mill')
            ->assertSee(self::PROVIDER_URL.'/codes?code='.$link->code)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
            ->assertHeader('Cache-Control', 'no-store, private');

        $guest = $this->person('8');
        $this->signedIn($guest)->get('/join/event/'.$link->code)->assertOk()->assertSee('Join this event')->assertDontSee(self::PROVIDER_URL.'/codes');
        $this->assertFalse($this->isGuest($guest));
        $this->assertSame([], $this->provider->calls('redeem'));
    }

    public function test_someone_with_an_account_joins_with_one_press_and_opens_the_event(): void
    {
        $link = $this->make();
        $guest = $this->person('8');

        $this->signedIn($guest)->post('/join/event/'.$link->code)->assertRedirect(route('events.join.continue'));
        $this->get('/events/continue')->assertRedirect(route('events.index', ['event_ulid' => $this->event->ulid]));
        $this->assertTrue($this->isGuest($guest));

        // Scanning the code again just opens the Event, also after the link is turned off.
        $this->signedIn($this->admin)->deleteJson($this->api(), ['link' => $link->id])->assertOk();
        $this->signedIn($guest)->get('/join/event/'.$link->code)->assertRedirect(route('events.index', ['event_ulid' => $this->event->ulid]));
        $this->assertCount(1, $this->provider->calls('redeem'));
    }

    public function test_someone_who_logs_in_from_the_link_comes_back_to_it(): void
    {
        $link = $this->make();
        $this->person('42', attributes: ['email' => 'maya@example.test']);

        $this->visitor()->get('/join/event/'.$link->code)->assertOk();
        $this->signIn()->assertRedirect(route('events.guest-link.open', ['code' => $link->code], false));
    }

    public function test_someone_who_signs_up_with_the_link_is_on_the_guest_list_and_opens_the_event(): void
    {
        app(SettingsService::class)->set('minimum_age', '');
        $link = $this->make();
        $this->usedAtProvider($link, '42');

        // Another browser than the one that opened the link: only the provider knows.
        $this->visitor()->signIn()->assertRedirect(route('events.join', ['ulid' => $this->event->ulid], false));
        $guest = User::query()->where('oauth_subject', '42')->sole();
        $this->assertTrue($this->isGuest($guest));
        $this->get('/events/continue')->assertRedirect(route('events.index', ['event_ulid' => $this->event->ulid]));

        $this->visitor()->signedIn($this->admin)->getJson($this->api())->assertJsonPath('data.link.uses', 1)->assertJsonPath('data.total', 1)
            ->assertJsonPath('data.guests.0.display_name', $guest->display_name)->assertJsonPath('data.guests.0.state', 'joined')
            ->assertJsonMissing(['email' => 'maya@example.test']);
    }

    public function test_a_new_guest_who_must_give_a_birth_date_first_joins_after_that(): void
    {
        app(SettingsService::class)->set('minimum_age', 18);
        $link = $this->make();
        $this->usedAtProvider($link, '42');

        $this->visitor()->signIn()->assertRedirect(route('age.eligibility', [], false));
        $guest = User::query()->where('oauth_subject', '42')->sole();
        $this->assertFalse($this->isGuest($guest));
        $this->assertSame('needs_birth_date', app(GuestLinks::class)->guests($this->admin, $this->event)['guests'][0]['state']);

        $this->post(route('age.birth-date'), ['birth_date' => '1990-01-01'])->assertRedirect(route('age.eligibility'));
        $this->get(route('age.eligibility'))->assertRedirect(route('events.join', ['ulid' => $this->event->ulid], false));
        $this->get('/events/continue')->assertRedirect(route('events.index', ['event_ulid' => $this->event->ulid]));
        $this->assertTrue($this->isGuest($guest));
    }

    public function test_someone_who_used_the_link_is_still_added_after_it_is_turned_off_and_the_event_restricted(): void
    {
        app(SettingsService::class)->set('minimum_age', 18);
        $this->event->update(['visibility' => 'everyone']);
        $link = $this->make();
        $this->usedAtProvider($link, '42');
        $this->visitor()->signIn()->assertRedirect(route('age.eligibility', [], false));
        $guest = User::query()->where('oauth_subject', '42')->sole();

        $this->visitor()->signedIn($this->admin)->deleteJson($this->api(), ['link' => $link->id])->assertOk();
        $this->patchJson('/api/admin/events/'.$this->event->ulid, ['visibility' => 'specific', 'member_ids' => [], 'known_member_ids' => []])->assertOk();
        $this->getJson($this->api())->assertJsonPath('data.link', null)->assertJsonPath('data.guests.0.state', 'needs_birth_date');

        $guest->forceFill(['birth_date' => '1990-01-01'])->save();
        app(GuestLinks::class)->settle($guest->fresh());
        $this->assertTrue($this->isGuest($guest));
    }

    public function test_a_guest_the_sign_in_could_not_read_is_added_by_the_scheduled_read(): void
    {
        app(SettingsService::class)->set('minimum_age', '');
        $link = $this->make();
        $this->usedAtProvider($link, '42');
        $this->usesStatus = 503;
        $this->visitor()->signIn()->assertRedirect();
        $guest = User::query()->where('oauth_subject', '42')->sole();
        $this->assertFalse($this->isGuest($guest));
        $this->artisan('events:sync-guest-links')->assertFailed();

        $this->usesStatus = 200;
        $this->artisan('events:sync-guest-links')->assertSuccessful();
        $this->assertTrue($this->isGuest($guest));
        $this->assertSame(1, Cache::get(GuestLinks::CURSOR_KEY));
        $this->artisan('events:sync-guest-links')->assertSuccessful();
        $this->assertDatabaseCount('event_guest_joins', 1);
    }

    public function test_someone_removed_from_the_guest_list_cannot_come_back_with_a_link(): void
    {
        $link = $this->make();
        $joined = $this->person('8');
        $this->signedIn($joined)->post('/join/event/'.$link->code);
        $byHand = $this->person('9');
        $this->event->members()->attach($byHand);

        $this->signedIn($this->admin)->putJson("/api/admin/events/attendees/{$joined->id}/access", ['event_ulids' => []])->assertOk();
        $this->patchJson('/api/admin/events/'.$this->event->ulid, ['member_ids' => []])->assertOk();

        // A new link, too: the organizer may have replaced it for that reason.
        $again = $this->make();
        foreach ([$joined, $byHand] as $removed) {
            $this->signedIn($removed)->get('/join/event/'.$again->code)->assertNotFound()->assertSee('Event unavailable')->assertDontSee('Ana & Luis');
            $this->post('/join/event/'.$again->code)->assertNotFound();
            $this->assertFalse($this->isGuest($removed));
        }
        $this->signedIn($this->admin)->getJson($this->api())->assertJsonPath('data.guests.0.state', 'removed')->assertJsonPath('data.total', 1);

        // The organizer can still add them back.
        $this->patchJson('/api/admin/events/'.$this->event->ulid, ['member_ids' => [$joined->id]])->assertOk();
        $this->signedIn($joined)->get('/join/event/'.$again->code)->assertRedirect(route('events.index', ['event_ulid' => $this->event->ulid]));
    }

    public function test_saving_an_event_form_opened_earlier_keeps_guests_who_joined_meanwhile(): void
    {
        $before = $this->person('8');
        $this->event->members()->attach($before);
        $link = $this->make();
        $meanwhile = $this->person('9');
        $this->signedIn($meanwhile)->post('/join/event/'.$link->code);

        $this->signedIn($this->admin)->patchJson('/api/admin/events/'.$this->event->ulid, ['member_ids' => [], 'known_member_ids' => [$before->id]])->assertOk()
            ->assertJsonPath('data.member_ids', [$meanwhile->id]);
    }

    public function test_making_an_open_event_private_does_not_let_in_someone_who_joined_unseen(): void
    {
        $this->event->update(['visibility' => 'everyone']);
        $unseen = $this->person('8');
        $this->event->members()->attach($unseen);
        $form = ['visibility' => 'specific', 'member_ids' => [$this->admin->id], 'known_member_ids' => []];
        $this->signedIn($this->admin)->patchJson('/api/admin/events/'.$this->event->ulid, $form)->assertStatus(409);
        $this->assertSame('everyone', $this->event->fresh()->visibility->value);

        $this->patchJson('/api/admin/events/'.$this->event->ulid, ['known_member_ids' => [$unseen->id]] + $form)->assertOk();
        $this->assertFalse($this->isGuest($unseen));
    }

    public function test_a_list_longer_than_the_form_accepts_can_still_be_shortened(): void
    {
        $this->signedIn($this->admin)->patchJson('/api/admin/events/'.$this->event->ulid, ['member_ids' => [], 'known_member_ids' => range(1, 1001)])->assertOk();
    }

    public function test_a_guest_removed_while_being_added_stays_off_the_list(): void
    {
        $guest = $this->person('8');
        EventGuestJoin::query()->insert(['event_id' => $this->event->id, 'user_id' => $guest->id, 'joined_at' => now()]);
        // The removal lands after this person was found waiting, and before they are added.
        $removed = false;
        Event::retrieved(function (Event $event) use ($guest, &$removed): void {
            if (! $removed) {
                $removed = true;
                app(GuestLinks::class)->keepOut($event, [$guest->id]);
            }
        });
        app(GuestLinks::class)->settle($guest);
        $this->assertTrue($removed);
        $this->assertFalse($this->isGuest($guest));
    }

    public function test_an_organizer_never_ends_a_link_they_did_not_see(): void
    {
        $seen = $this->make();
        $current = $this->make();
        $this->deleteJson($this->api(), ['link' => $seen->id])->assertStatus(409);
        $this->deleteJson($this->api())->assertStatus(409);
        foreach ([$seen->id, null] as $stale) {
            $this->postJson($this->api(), ['max_uses' => 5, 'last_day' => '2027-06-20', 'replaces' => $stale])->assertStatus(409);
        }
        $this->assertTrue($current->fresh()->works());
        $this->assertCount(2, $this->provider->codes('7'));
    }

    public function test_someone_the_scheduled_read_added_first_still_opens_the_event(): void
    {
        app(SettingsService::class)->set('minimum_age', '');
        $guest = $this->person('42');
        $this->usedAtProvider($this->make(), '42');
        $this->artisan('events:sync-guest-links')->assertSuccessful();
        $this->assertTrue($this->isGuest($guest));

        // Not a page they were sent to log in from earlier.
        $this->visitor()->withSession(['url.intended' => url('/library')])->signIn()
            ->assertRedirect(route('events.join', ['ulid' => $this->event->ulid], false));
        // An ordinary login later goes where it always does.
        $this->travel(11)->minutes();
        $this->assertStringNotContainsString('/events/join/', (string) $this->visitor()->signIn()->headers->get('Location'));
    }

    public function test_the_schedule_keeps_reading_until_every_use_is_read(): void
    {
        app(SettingsService::class)->set('minimum_age', '');
        $links = app(GuestLinks::class);
        $this->assertFalse($links->hasWork());
        $link = $this->make();
        $this->usedAtProvider($link, '42');
        // Read before the person has an account here, and then their first sign-in cannot read it.
        $this->artisan('events:sync-guest-links')->assertSuccessful();
        $this->usesStatus = 503;
        $this->visitor()->signIn();
        $guest = User::query()->where('oauth_subject', '42')->sole();

        // The link is over before the provider answers again.
        $this->travelTo('2027-06-21 04:00:00');
        $this->artisan('events:sync-guest-links')->assertFailed();
        $this->assertFalse($link->fresh()->active);
        $this->assertTrue($links->hasWork());

        $this->usesStatus = 200;
        $this->artisan('events:sync-guest-links')->assertSuccessful();
        $this->assertTrue($this->isGuest($guest));
        $this->assertFalse($links->hasWork());

        // Nothing to do for someone whose account is deleted.
        EventGuestJoin::query()->update(['settled_at' => null]);
        $guest->delete();
        $this->assertFalse($links->hasWork());
    }

    public function test_replacing_or_turning_off_a_link_ends_it_at_the_provider(): void
    {
        $first = $this->make();
        $firstCode = (string) $first->code;
        $second = $this->make(200);
        $this->assertSame(['active', 'revoked'], array_column($this->provider->codes('7'), 'status'));
        $this->assertNull($first->fresh()->code);
        $this->visitor()->get('/join/event/'.$firstCode)->assertNotFound()->assertSee('This guest link is over')->assertDontSee('Ana & Luis');

        $this->signedIn($this->admin)->deleteJson($this->api(), ['link' => $second->id])->assertOk()->assertJsonPath('data.link', null);
        $this->assertSame(['revoked', 'revoked'], array_column($this->provider->codes('7'), 'status'));
        $this->visitor()->get('/join/event/'.$second->code)->assertNotFound();
        $this->get('/join/event/NOSUCH-LINK')->assertNotFound()->assertSee('This guest link is over');
    }

    public function test_a_link_ends_on_its_last_day_and_when_every_place_is_taken(): void
    {
        $link = $this->make(1);
        $this->signedIn($this->person('8'))->post('/join/event/'.$link->code)->assertRedirect(route('events.join.continue'));
        $late = $this->person('9');
        $this->signedIn($late)->post('/join/event/'.$link->code)->assertNotFound()->assertSee('This guest link is over');
        $this->assertFalse($this->isGuest($late));

        $link = $this->make(5);
        $code = (string) $link->code;
        $this->travelTo('2027-06-21 04:00:00');
        $this->visitor()->get('/join/event/'.$code)->assertNotFound()->assertDontSee('Ana & Luis');
        $this->artisan('events:sync-guest-links')->assertSuccessful();
        $this->assertNull($link->fresh()->code);
    }

    public function test_a_provider_that_refuses_changes_nothing_here(): void
    {
        $link = $this->make();
        $this->provider->refuseNext(ApplicationInvitationError::Unavailable);
        $this->signedIn($this->admin)->deleteJson($this->api(), ['link' => $link->id])->assertStatus(503);
        $this->assertTrue($link->fresh()->works());

        $guest = $this->person('8');
        $this->provider->refuseNext(ApplicationInvitationError::RateLimited);
        $this->signedIn($guest)->post('/join/event/'.$link->code)->assertStatus(503)->assertSee('Joining didn’t work just now');
        $this->assertSame(0, EventGuestJoin::query()->count());

        $this->signedIn($this->admin)->deleteJson($this->api(), ['link' => $link->id])->assertOk();
        $this->provider->refuseNext(ApplicationInvitationError::AdministrationNotEnabled);
        $this->postJson($this->api(), ['max_uses' => 5, 'last_day' => '2027-06-20'])->assertStatus(503)->assertJsonPath('success', false);
        $this->assertNull(app(GuestLinks::class)->current($this->event));
    }

    public function test_guest_links_are_gone_when_events_are_off(): void
    {
        $link = $this->make();
        config(['instance.modules.events' => false]);

        $this->visitor()->get('/join/event/'.$link->code)->assertNotFound()->assertDontSee('Ana & Luis');
        $this->signedIn($this->admin)->getJson($this->api())->assertNotFound();
    }

    public function test_a_host_manages_the_link_of_their_own_event_only(): void
    {
        $host = $this->person('8');
        $guest = $this->person('9');
        $this->event->members()->attach([$host->id => ['is_host' => true], $guest->id => ['is_host' => false]]);
        $this->signedIn($host)->get('/events/'.$this->event->ulid.'/guest-link')->assertOk();
        $this->postJson($this->api(), ['max_uses' => 500, 'last_day' => '2027-06-20'])->assertCreated();
        $this->getJson($this->api())->assertOk()->assertJsonPath('data.link.max_uses', 500);
        $this->get('/events/'.$this->event->ulid.'/guest-link/card')->assertOk();
        $other = Event::create(['name' => 'Other', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $this->getJson('/api/events/'.$other->ulid.'/guest-link')->assertForbidden();
        $this->postJson('/api/events/'.$other->ulid.'/guest-link', ['max_uses' => 5, 'last_day' => '2027-06-20'])->assertForbidden();
        $this->visitor()->signedIn($guest)->getJson($this->api())->assertForbidden();
        $this->visitor()->signedIn($host)->deleteJson($this->api(), ['link' => EventGuestLink::query()->sole()->id])->assertOk();
    }

    public function test_someone_new_signs_up_with_a_hosts_link_and_is_approved(): void
    {
        app(SettingsService::class)->set('minimum_age', '');
        $host = $this->person('8');
        $this->event->members()->attach([$host->id => ['is_host' => true]]);
        $this->signedIn($host)->postJson($this->api(), ['max_uses' => 5, 'last_day' => '2027-06-20'])->assertCreated();
        $link = EventGuestLink::query()->sole();
        $this->visitor();
        $this->usedAtProvider($link, '42');
        $this->signIn();
        $maya = User::query()->where('email', 'maya@example.test')->sole();
        $this->assertTrue($maya->isApproved());
        $this->assertTrue($this->isGuest($maya));
    }

    public function test_a_guest_a_host_removes_cannot_come_back_with_the_link(): void
    {
        $host = $this->person('8');
        $guest = $this->person('9');
        $this->event->members()->attach([$host->id => ['is_host' => true], $guest->id => ['is_host' => false]]);
        $link = $this->make();
        $this->visitor()->signedIn($host)->deleteJson('/api/events/'.$this->event->ulid.'/guests/'.$guest->id)->assertSuccessful();
        $this->visitor()->signedIn($guest)->post('/join/event/'.$link->code);
        $this->assertFalse($this->isGuest($guest));
    }

    public function test_the_event_form_keeps_late_guests_hosts_and_removals_together(): void
    {
        [$host, $late, $gone] = [$this->person('8'), $this->person('9'), $this->person('10')];
        $this->event->members()->attach([$host->id => ['is_host' => true], $gone->id => ['is_host' => false]]);
        $link = $this->make();
        $this->visitor()->signedIn($late)->post('/join/event/'.$link->code);
        $this->assertTrue($this->isGuest($late));
        $this->visitor()->signedIn($this->admin)->patchJson('/api/admin/events/'.$this->event->ulid, ['member_ids' => [], 'host_ids' => [$host->id],
            'known_member_ids' => [$host->id, $gone->id]])->assertOk();
        $this->assertEqualsCanonicalizing([$host->id, $late->id], $this->event->members()->pluck('users.id')->all());
        $this->assertSame([$host->id], $this->event->hosts()->pluck('users.id')->all());
        $this->visitor()->signedIn($gone)->post('/join/event/'.$link->code);
        $this->assertFalse($this->isGuest($gone));
        $this->visitor()->signedIn($host)->post('/join/event/'.$link->code);
        $this->assertSame([$host->id], $this->event->hosts()->pluck('users.id')->all());
    }

    public function test_a_host_does_not_see_who_blocked_them_among_those_who_joined(): void
    {
        [$host, $blocking, $other] = [$this->person('8'), $this->person('9'), $this->person('10')];
        $this->event->members()->attach([$host->id => ['is_host' => true]]);
        $link = $this->make();
        foreach ([$blocking, $other] as $guest) {
            $this->visitor()->signedIn($guest)->post('/join/event/'.$link->code);
        }
        Block::create(['blocker_id' => $blocking->id, 'blocked_user_id' => $host->id]);

        $this->visitor()->signedIn($host)->getJson($this->api())->assertOk()
            ->assertJsonPath('data.total', 1)->assertJsonPath('data.guests.*.id', [$other->id]);
        $this->visitor()->signedIn($this->admin)->getJson($this->api())->assertOk()->assertJsonPath('data.total', 2);
    }
}
