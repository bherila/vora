<?php

namespace Tests\Feature;

use App\Enums\MediaPurpose;
use App\Models\Character;
use App\Models\Event;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\User;
use App\Notifications\ContentFavorited;
use App\Notifications\FollowedUserPosted;
use App\Notifications\FollowRequestReceived;
use App\Notifications\PostCommentedOn;
use App\Services\FileStorageService;
use App\Support\ActiveIdentity;
use App\Support\InstanceFeatures;
use App\Support\SiteFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Each feature split from the old `community` and `profiles` switches, off
 * and on: its pages, APIs, writes, navigation and notifications, and what
 * stays available without it.
 */
class SiteFeatureEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        // The first account is the administrator; keep it out of the way.
        User::factory()->admin()->approved()->create();
        $this->viewer = User::factory()->approved()->create(['library_enabled' => true]);
        $this->other = User::factory()->approved()->create();
        Notification::fake();
        Queue::fake();
        Storage::fake('photos');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/upload', 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
    }

    /** @param  array<string, bool>  $modules */
    private function modules(array $modules): void
    {
        foreach ($modules as $module => $enabled) {
            config(['instance.modules.'.$module => $enabled]);
        }
        app()->forgetScopedInstances();
    }

    /** @return array{nav: list<string>, account: list<string>, profile: string} */
    private function navigation(): array
    {
        $html = (string) $this->actingAs($this->viewer)->get('/user/settings')->assertOk()->getContent();
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);
        $navbar = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['navbar'];

        return [
            'nav' => array_column($navbar['navItems'], 'label'),
            'account' => array_column($navbar['accountMenu']['items'], 'label'),
            'profile' => $navbar['accountMenu']['profileHref'],
        ];
    }

    private function storedNotification(User $user, string $type): void
    {
        $user->notifications()->create(['id' => (string) Str::uuid(), 'type' => $type, 'data' => ['actor_id' => $this->other->id, 'url' => '/'], 'read_at' => null]);
    }

    /** @return list<string> */
    private function listedNotificationTypes(): array
    {
        return array_map(fn (array $row): string => (string) ($row['type'] ?? ''), $this->actingAs($this->viewer)->getJson('/api/notifications')->assertOk()->json('data'));
    }

    private function unreadCount(): int
    {
        return (int) $this->actingAs($this->viewer)->getJson('/api/notifications/unread-count')->assertOk()->json('data.count');
    }

    public function test_personal_galleries_off_hides_profiles_and_the_directory_but_keeps_account_tools(): void
    {
        $this->modules(['galleries' => false, 'following' => false, 'chat' => false, 'interests' => false, 'personas' => true]);
        Character::factory()->for($this->viewer)->create();
        $this->actingAs($this->viewer);
        foreach (['/me', '/me/edit', '/users', '/users/'.$this->other->id] as $page) {
            $this->get($page)->assertNotFound();
        }
        foreach (['/api/users', '/api/users/'.$this->other->id, '/api/users/'.$this->other->id.'/media', '/api/users/'.$this->other->id.'/content-counts'] as $api) {
            $this->getJson($api)->assertNotFound();
        }
        $this->patchJson('/api/media/bulk', ['media_ids' => [1], 'audience' => 'only_me'])->assertNotFound();
        $this->postJson('/api/uploads', ['type' => 'photo', 'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'upload_batch' => (string) Str::uuid(), 'destination' => ['kind' => 'profile']])
            ->assertForbidden()->assertJsonPath('code', 'destination_unavailable')->assertJsonPath('feature', 'galleries');

        // Account tools, Your media and blocking stay.
        $this->get('/me/media')->assertOk();
        $this->postJson('/api/users/'.$this->other->id.'/block')->assertSuccessful();
        $this->deleteJson('/api/users/'.$this->other->id.'/block')->assertSuccessful();
        $navigation = $this->navigation();
        $this->assertNotContains('Profile', $navigation['nav']);
        $this->assertNotContains('People', $navigation['nav']);
        $this->assertNotContains('Profile', $navigation['account']);
        $this->assertContains('Your media', $navigation['account']);
        $this->assertSame('/user/settings', $navigation['profile']);

        $this->modules(['galleries' => true]);
        $this->actingAs($this->viewer)->get('/me')->assertOk();
        $this->get('/users')->assertOk();
        $this->getJson('/api/users/'.$this->other->id)->assertOk();
        $navigation = $this->navigation();
        $this->assertContains('Profile', $navigation['nav']);
        $this->assertContains('People', $navigation['nav']);
        $this->assertSame('/me', $navigation['profile']);
    }

    public function test_following_off_closes_requests_and_their_notifications_until_it_returns(): void
    {
        $request = FollowRequest::query()->create(['requester_id' => $this->other->id, 'recipient_id' => $this->viewer->id, 'status' => FollowRequest::STATUS_PENDING]);
        $this->storedNotification($this->viewer, FollowRequestReceived::class);
        $this->modules(['following' => false, 'chat' => false]);

        $this->actingAs($this->viewer)->get('/users/follow-requests')->assertNotFound();
        $this->getJson('/api/users/follow-requests')->assertNotFound();
        $this->postJson('/api/users/follow-requests/'.$request->id.'/accept')->assertNotFound();
        $this->postJson('/api/users/'.$this->other->id.'/follow-requests')->assertNotFound();
        $this->assertNotContains('Requests', $this->navigation()['nav']);
        $notification = new FollowRequestReceived($request);
        $this->assertSame([], $notification->via($this->viewer));
        // A notification queued before the switch is not delivered.
        $this->assertFalse($notification->shouldSend($this->viewer, 'database'));
        $this->assertNotContains(FollowRequestReceived::class, $this->listedNotificationTypes());
        $this->assertSame(0, $this->unreadCount());
        $this->assertSame(1, $this->viewer->notifications()->count());

        $this->modules(['following' => true]);
        $this->actingAs($this->viewer)->getJson('/api/users/follow-requests')->assertOk();
        $this->assertContains('Requests', $this->navigation()['nav']);
        $this->assertTrue($notification->shouldSend($this->viewer, 'database'));
        $this->assertNotSame([], $notification->via($this->viewer));
        $this->assertSame(1, $this->unreadCount());
    }

    public function test_the_activity_feed_and_explore_turn_off_separately(): void
    {
        $this->storedNotification($this->viewer, FollowedUserPosted::class);
        $this->modules(['feed' => false, 'explore' => true, 'events' => false]);
        $this->actingAs($this->viewer);
        foreach (['/feed', '/me/activity'] as $page) {
            $this->get($page)->assertNotFound();
        }
        foreach (['/api/feed', '/api/side-rail', '/api/me/activity'] as $api) {
            $this->getJson($api)->assertNotFound();
        }
        $this->postJson('/api/posts', ['body' => 'Hello'])->assertNotFound();
        $this->get('/explore')->assertOk();
        $this->getJson('/api/explore')->assertOk();
        $this->assertSame('/user/settings', InstanceFeatures::homePath());
        $navigation = $this->navigation();
        $this->assertNotContains('Feed', $navigation['nav']);
        $this->assertNotContains('Your activity', $navigation['account']);
        $this->assertContains('Explore', $navigation['nav']);
        $this->assertNotContains(FollowedUserPosted::class, $this->listedNotificationTypes());
        $this->assertSame(0, $this->unreadCount());

        $this->modules(['feed' => true, 'explore' => false]);
        $this->actingAs($this->viewer)->get('/explore')->assertNotFound();
        $this->getJson('/api/explore')->assertNotFound();
        $this->get('/')->assertRedirect('/feed');
        $this->get('/feed')->assertOk();
        $this->getJson('/api/feed')->assertOk();
        $navigation = $this->navigation();
        $this->assertContains('Feed', $navigation['nav']);
        $this->assertNotContains('Explore', $navigation['nav']);
        $this->assertSame(1, $this->unreadCount());
    }

    public function test_notifications_follow_their_target_even_when_favorites_and_comments_stay_enabled(): void
    {
        $this->actingAs($this->viewer);
        $save = new ContentFavorited($this->other, 'story', 'A story', '/s/story');
        foreach ([
            [PostCommentedOn::class, '/events?item=photo'],
            [PostCommentedOn::class, '/p/post'],
            [ContentFavorited::class, '/s/story'],
        ] as [$type, $url]) {
            $this->viewer->notifications()->create([
                'id' => (string) Str::uuid(), 'type' => $type,
                'data' => ['type' => $url, 'url' => $url], 'read_at' => null,
            ]);
        }

        $this->modules(['events' => true, 'feed' => false, 'stories' => false]);
        $this->assertSame(['/events?item=photo'], $this->listedNotificationTypes());
        $this->assertSame(1, $this->unreadCount());
        $this->assertFalse($save->shouldSend($this->viewer, 'database'));

        $this->modules(['events' => false, 'feed' => true, 'stories' => true]);
        $this->assertEqualsCanonicalizing(['/p/post', '/s/story'], $this->listedNotificationTypes());
        $this->assertSame(2, $this->unreadCount());
        $this->assertTrue($save->shouldSend($this->viewer, 'database'));
        $this->assertSame(3, $this->viewer->notifications()->count());
    }

    public function test_an_event_site_runs_with_attendee_profiles_and_without_the_feed_personas_explore_or_stories(): void
    {
        app(SiteFeatures::class)->save([
            'events' => true, 'galleries' => true, 'following' => true,
            'feed' => false, 'personas' => false, 'explore' => false, 'stories' => false, 'chat' => false,
        ], [], 0);
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'America/Los_Angeles']);
        $event->members()->attach([$this->viewer->id, $this->other->id]);

        $this->actingAs($this->viewer);
        foreach (['/events', '/attendees', '/me', '/users/'.$this->other->id] as $page) {
            $this->get($page)->assertOk();
        }
        $this->getJson('/api/events')->assertOk();
        foreach (['/feed', '/explore', '/stories', '/c/'.Str::ulid(), '/messages'] as $page) {
            $this->get($page)->assertNotFound();
        }
        foreach (['/api/feed', '/api/explore', '/api/characters', '/api/stories', '/api/side-rail'] as $api) {
            $this->getJson($api)->assertNotFound();
        }
        $this->assertSame('/events', InstanceFeatures::homePath());
        $navigation = $this->navigation();
        $this->assertSame(['Events', 'Attendees', 'Profile', 'People'], array_values(array_intersect($navigation['nav'], ['Events', 'Attendees', 'Feed', 'Messages', 'Profile', 'Explore', 'People'])));
        $this->assertSame([], app(SiteFeatures::class)->unmetRequirements());
    }

    public function test_with_personas_off_everyone_writes_as_their_account(): void
    {
        $persona = Character::factory()->for($this->viewer)->create(['is_linked' => false]);
        $draft = Media::factory()->for($this->viewer)->approved()->unsubmitted()->create(['upload_batch' => $batch = (string) Str::uuid(), 'file_hash' => str_repeat('b', 64)]);
        $this->modules(['personas' => false]);

        $request = Request::create('/');
        $request->setLaravelSession($session = app('session.store'));
        $session->put(ActiveIdentity::SESSION_KEY, $persona->id);
        $this->assertNull(app(ActiveIdentity::class)->id($request, $this->viewer));
        $this->actingAs($this->viewer)->getJson('/api/characters')->assertNotFound();
        $this->get('/c/'.$persona->ulid)->assertNotFound();
        $this->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $batch, 'destination' => ['kind' => 'profile'],
            'audience' => 'followers', 'media_ulids' => [$draft->ulid], 'character_id' => $persona->id,
        ])->assertUnprocessable()->assertJsonValidationErrors(['character_id' => 'Personas are turned off on this site.']);
        $this->assertNull($draft->refresh()->submitted_at);
        $this->assertNull($draft->character_id);

        $this->modules(['personas' => true]);
        $this->assertSame($persona->id, app(ActiveIdentity::class)->id($request, $this->viewer));
    }

    public function test_a_destination_turned_off_during_a_transfer_refuses_the_rest_and_keeps_the_uploads_private(): void
    {
        $this->modules(['events' => true, 'library' => true]);
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'America/Los_Angeles']);
        $event->members()->attach($this->viewer->id);
        $batch = (string) Str::uuid();
        $destination = ['kind' => 'event', 'ulid' => $event->ulid];
        $reserve = fn (): TestResponse => $this->actingAs($this->viewer)->postJson('/api/uploads', [
            'type' => 'photo', 'filename' => 'photo.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'upload_batch' => $batch, 'destination' => $destination, 'file_hash' => str_repeat('c', 64),
        ]);
        $ulid = $reserve()->assertCreated()->json('data.ulid');
        $draft = Media::query()->where('ulid', $ulid)->sole();
        $draft->forceFill(['upload_status' => 'ready'])->save();

        $this->modules(['events' => false]);
        $refused = fn (TestResponse $response): TestResponse => $response->assertForbidden()
            ->assertJsonPath('code', 'destination_unavailable')->assertJsonPath('feature', 'events')
            ->assertJsonPath('message', fn (string $message): bool => str_contains($message, 'Files already uploaded stay private in Your media'));
        $refused($reserve());
        $refused($this->postJson('/api/uploads/duplicates', ['hashes' => [str_repeat('d', 64)], 'destination' => $destination]));
        $refused($this->patchJson("/api/uploads/batches/$batch/destination", ['destination' => $destination]));
        $refused($this->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $batch, 'destination' => $destination,
            'media_ulids' => [$ulid],
        ]));
        $this->assertNull($draft->refresh()->submitted_at);
        $this->assertSame(MediaPurpose::Gallery, $draft->purpose);
        $this->assertNull($draft->event_id);
        // Nothing moves elsewhere by itself; the owner still finds the upload.
        $this->getJson('/api/uploads/batches')->assertOk();
        $this->get('/me/media')->assertOk();

        // An older direct upload was shared when it was created; it cannot
        // finish into a disabled destination. A private draft still can.
        $legacy = Media::factory()->for($this->viewer)->create(['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'submitted_at' => now(), 'upload_status' => 'pending']);
        $refused($this->postJson('/api/media/'.$legacy->id.'/complete'));
        $pendingDraft = Media::factory()->for($this->viewer)->unsubmitted()->create(['upload_status' => 'pending']);
        $this->assertNotSame('destination_unavailable', $this->postJson('/api/media/'.$pendingDraft->id.'/complete')->json('code'));

        $this->modules(['library' => false]);
        $this->postJson('/api/uploads', ['type' => 'photo', 'filename' => 'b.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'upload_batch' => (string) Str::uuid(), 'destination' => ['kind' => 'collection']])
            ->assertForbidden()->assertJsonPath('feature', 'library');

        $this->modules(['events' => true]);
        $this->actingAs($this->viewer)->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $batch, 'destination' => $destination,
            'media_ulids' => [$ulid],
        ])->assertOk();
        $this->assertNotNull($draft->refresh()->submitted_at);
    }
}
