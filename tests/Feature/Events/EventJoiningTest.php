<?php

namespace Tests\Feature\Events;

use App\Models\Event;
use App\Models\User;
use App\Services\Auth\VoraAuthUserPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class EventJoiningTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER_URL = 'https://id.example.test';

    /** @var array<string, mixed> */
    private array $identity = ['email_verified' => true, 'sub' => '42', 'name' => 'Attendee Example', 'email' => 'attendee@example.test', 'credential_version' => 1];

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true]);
        Notification::fake();
        User::factory()->admin()->create(['id' => 100]);
        config([
            'bherila-auth.oauth_client.provider' => 'example',
            'bherila-auth.oauth_client.base_url' => self::PROVIDER_URL,
            'bherila-auth.oauth_client.client_id' => 'client-1',
            'bherila-auth.oauth_client.client_secret' => 'secret-1',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);
        Http::fake([
            self::PROVIDER_URL.'/oauth/token' => fn () => Http::response(['access_token' => 'access-1', 'token_type' => 'Bearer', 'expires_in' => 3600]),
            self::PROVIDER_URL.'/api/oauth/user' => fn () => Http::response($this->identity),
        ]);
    }

    /** Runs the provider round trip and returns the callback response. */
    private function signIn(): TestResponse
    {
        $location = (string) $this->get('/login')->assertRedirect()->headers->get('Location');
        $this->assertStringStartsWith(self::PROVIDER_URL.'/oauth/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $this->get('/oauth/callback?'.http_build_query(['code' => 'code-1', 'state' => $query['state']]));
    }

    private function event(string $visibility = 'everyone'): Event
    {
        return Event::create(['name' => 'Hidden gathering name', 'description' => 'Private location', 'visibility' => $visibility, 'timezone' => 'UTC']);
    }

    private function joinUrl(Event $event): string
    {
        return '/events/join/'.$event->ulid;
    }

    public function test_guest_joining_link_keeps_its_destination_through_the_provider_round_trip_until_event_authorization(): void
    {
        $event = $this->event('specific');
        $user = User::factory()->approved()->create(['email' => 'attendee@example.test', 'oauth_provider' => 'example', 'oauth_subject' => '42', 'birth_date' => '1990-01-01']);
        $event->members()->attach($user);
        $join = $this->joinUrl($event);
        $this->get($join.'?next=https://evil.example')->assertRedirect(route('login'))
            ->assertSessionHas('events.join_ulid', $event->ulid);
        $this->assertGuest();

        $this->signIn()->assertRedirect($join);
        $this->assertAuthenticatedAs($user);
        $this->get($join)->assertRedirect(route('events.join.continue'));
        $this->get('/events/continue')->assertRedirect(route('events.index', ['event_ulid' => $event->ulid]))
            ->assertSessionMissing('events.join_ulid')->assertSessionMissing('url.intended');
        $this->assertDatabaseCount('event_user', 1);
    }

    public function test_a_first_provider_sign_in_from_an_event_link_grants_no_restricted_membership(): void
    {
        $event = $this->event('specific');
        $join = $this->joinUrl($event);
        $this->get($join)->assertRedirect(route('login'));

        $this->signIn()->assertRedirect();
        $user = User::where('email', 'attendee@example.test')->firstOrFail();
        $this->assertFalse($user->isAdmin());
        $this->assertAuthenticatedAs($user);
        $user->forceFill(['birth_date' => '1990-01-01', 'id_verified_at' => now()])->save();

        $this->actingAs($user->fresh())->get($join)->assertRedirect(route('events.join.continue'));
        $this->get('/events/continue')->assertNotFound()->assertViewIs('events.unavailable')
            ->assertDontSee($event->name)->assertDontSee($event->description);
        $this->assertDatabaseCount('event_user', 0);
    }

    public function test_joining_never_grants_restricted_membership_and_hidden_or_missing_links_are_indistinguishable(): void
    {
        $event = $this->event('specific');
        $missing = '/events/join/'.Str::ulid();
        foreach ([$this->joinUrl($event), $missing] as $join) {
            $this->get($join)->assertRedirect(route('login'));
        }
        $user = User::factory()->approved()->create();
        $bodies = [];
        foreach ([$this->joinUrl($event), $missing] as $join) {
            $this->actingAs($user)->get($join)->assertRedirect(route('events.join.continue'));
            $response = $this->get('/events/continue')->assertNotFound()->assertViewIs('events.unavailable')
                ->assertSee('This event isn’t available to your account. Check the link or ask the organizer for access.')
                ->assertSee('href="/events"', false)->assertDontSee($event->name)->assertDontSee($event->description)
                ->assertDontSee($event->ulid)->assertDontSee(basename($missing));
            $bodies[] = $response->getContent();
        }
        $this->assertSame($bodies[0], $bodies[1]);
        $this->assertDatabaseCount('event_user', 0);
    }

    public function test_module_disable_and_invalid_joining_identifiers_fail_closed(): void
    {
        foreach (['https%3A%2F%2Fevil.example', '%2F%2Fevil.example', 'not-an-event'] as $ulid) {
            $this->get('/events/join/'.$ulid)->assertNotFound();
        }
        $event = $this->event();
        config(['instance.modules.events' => false]);
        $this->get($this->joinUrl($event))->assertNotFound()->assertSessionMissing('events.join_ulid');
        User::factory()->approved()->create(['email' => 'attendee@example.test', 'oauth_provider' => 'example', 'oauth_subject' => '42', 'birth_date' => '1990-01-01']);
        $this->withSession(['events.join_ulid' => 'https://evil.example']);
        $this->signIn()->assertRedirect('/')->assertSessionMissing('events.join_ulid');
    }

    public function test_joining_preserves_the_disabled_account_gate(): void
    {
        $event = $this->event();
        $user = User::factory()->approved()->create(['force_change_pw' => true]);
        // The provider owns passwords, so a leftover forced-change flag no
        // longer detours the return to the event.
        $this->actingAs($user)->get($this->joinUrl($event))->assertRedirect(route('events.join.continue'));
        $this->get('/events/continue')->assertRedirect(route('events.index', ['event_ulid' => $event->ulid]));
        $this->actingAs($user)->get($this->joinUrl($event))->assertRedirect(route('events.join.continue'));
        $user->forceFill(['is_disabled' => true])->save();
        $this->actingAs($user->fresh())->get('/events/continue')->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_email_verification_returns_to_the_event_link(): void
    {
        $event = $this->event();
        $user = User::factory()->approved()->unverified()->create();
        $this->actingAs($user)->get($this->joinUrl($event));
        $verification = URL::temporarySignedRoute('verification.verify', now()->addMinutes(60), ['id' => $user->id, 'hash' => sha1($user->email)]);
        $this->get($verification)->assertRedirect($this->joinUrl($event))->assertSessionHas('events.join_ulid', $event->ulid);
    }

    public function test_auth_redirects_reject_external_and_encoded_redirects_but_preserve_safe_local_destinations(): void
    {
        $user = User::factory()->approved()->create();
        $request = Request::create('http://localhost/oauth/callback');
        $request->setLaravelSession(app('session')->driver());
        $policy = app(VoraAuthUserPolicy::class);
        foreach (['https://evil.example', '//evil.example', '///evil.example', '/\\evil.example', '/%5cevil.example', '/%2f%2fevil.example',
            'javascript:alert(1)', 'http://localhost@evil.example', 'http://localhost:8000/events', 'https://localhost/events', 'events', ['invalid']] as $bad) {
            $request->session()->put('url.intended', $bad);
            $this->assertSame('/', $policy->redirectAfterLogin($user, $request));
            $this->assertFalse($request->session()->has('url.intended'));
        }
        foreach (['/events?featured=1', 'http://localhost/events?featured=1'] as $safe) {
            $request->session()->put('url.intended', $safe);
            $this->assertSame('/events?featured=1', $policy->redirectAfterLogin($user, $request));
        }
    }
}
