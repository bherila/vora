<?php

namespace Tests\Feature;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\Block;
use App\Models\Character;
use App\Models\ChatMessage;
use App\Models\Event;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\User;
use App\Notifications\ContentFavorited;
use App\Services\Chat\ChatService;
use App\Services\FileStorageService;
use App\Services\SettingsService;
use App\Support\SiteFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\Worker;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Turning features off and on while people are using the site: requests from
 * pages loaded before the change, jobs queued before it, workers that keep
 * running across it, and access when a feature returns.
 */
class SiteFeatureRuntimeTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('admin-site-features');
        $this->admin = User::factory()->admin()->create();
        Storage::fake('photos');
        $this->partialMock(FileStorageService::class, fn ($mock) => $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view'));
    }

    /**
     * Change features as an admin does, in Admin → Features.
     *
     * @param  array<string, bool>  $features
     * @param  array<string, string>  $preferences
     */
    private function adminSaves(array $features, array $preferences = []): void
    {
        $this->actingAs($this->admin)->putJson('/api/admin/features', [
            'revision' => app(SiteFeatures::class)->revision(), 'features' => $features, 'preferences' => $preferences,
        ])->assertOk();
        // The next request is a new one, as it is on a real server.
        app()->forgetScopedInstances();
    }

    /** What a queue worker does between two jobs. */
    private function workerStartsNextJob(): void
    {
        $worker = app('queue.worker');
        (fn () => ($this->resetScope)())->call($worker);
        $this->assertInstanceOf(Worker::class, $worker);
    }

    private function account(string $name, array $attributes = []): User
    {
        return User::factory()->approved()->create(['display_name' => $name, ...$attributes]);
    }

    private function eventPhoto(User $owner, Event $event, ModerationStatus $status = ModerationStatus::Approved): Media
    {
        return Media::factory()->for($owner)->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'moderation_status' => $status,
            'audience' => Audience::Everyone, 'discoverable' => false,
        ]);
    }

    /** @return list<string> */
    private function eventMediaFor(User $viewer): array
    {
        return array_column($this->actingAs($viewer)->getJson('/api/events/media')->assertOk()->json('data'), 'ulid');
    }

    /** @return list<string> */
    private function eventNamesFor(User $viewer): array
    {
        return array_column($this->actingAs($viewer)->getJson('/api/events')->assertOk()->json('data'), 'name');
    }

    private function follow(User $requester, User $recipient): void
    {
        FollowRequest::query()->create(['requester_id' => $requester->id, 'recipient_id' => $recipient->id, 'status' => FollowRequest::STATUS_ACCEPTED, 'responded_at' => now()]);
    }

    public function test_events_turned_back_on_apply_the_membership_blocks_and_moderation_in_effect_then(): void
    {
        $this->adminSaves(['events' => true]);
        $uploader = $this->account('Uploader');
        $kept = $this->account('Kept guest');
        $removed = $this->account('Removed guest');
        $added = $this->account('Added guest');
        $blocker = $this->account('Blocking guest');
        $outsider = $this->account('Outsider');
        $reception = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $reception->members()->attach([$uploader->id, $kept->id, $removed->id, $blocker->id]);
        $openHouse = Event::create(['name' => 'Open house', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $kept1 = $this->eventPhoto($uploader, $reception);
        $laterRejected = $this->eventPhoto($uploader, $reception);
        $pending = $this->eventPhoto($uploader, $reception, ModerationStatus::Pending);

        $this->assertEqualsCanonicalizing([$kept1->ulid, $laterRejected->ulid], $this->eventMediaFor($removed));
        $this->assertEqualsCanonicalizing([$kept1->ulid, $laterRejected->ulid], $this->eventMediaFor($blocker));
        $this->assertSame(['Open house'], $this->eventNamesFor($outsider));

        $this->adminSaves(['events' => false]);
        $this->actingAs($kept)->getJson('/api/events')->assertNotFound();
        // Meanwhile organizers change who is invited, a guest blocks the
        // uploader, a moderator rejects an upload and the open house closes.
        $reception->members()->detach($removed->id);
        $reception->members()->attach($added->id);
        Block::create(['blocker_id' => $blocker->id, 'blocked_user_id' => $uploader->id]);
        $laterRejected->forceFill(['moderation_status' => ModerationStatus::Rejected])->save();
        $openHouse->forceFill(['visibility' => 'specific'])->save();
        $openHouse->members()->attach($kept->id);

        $this->adminSaves(['events' => true]);
        $this->assertSame([$kept1->ulid], $this->eventMediaFor($kept));
        $this->assertSame([$kept1->ulid], $this->eventMediaFor($added));
        $this->assertSame([], $this->eventMediaFor($removed));
        $this->assertSame([], $this->eventNamesFor($removed));
        $this->assertSame([], $this->eventMediaFor($blocker));
        $this->assertSame([], $this->eventNamesFor($outsider));
        $this->assertEqualsCanonicalizing(['Reception', 'Open house'], $this->eventNamesFor($kept));
        foreach ([[$removed, $kept1], [$blocker, $kept1], [$kept, $laterRejected], [$kept, $pending]] as [$viewer, $media]) {
            $this->actingAs($viewer)->getJson('/api/events/media/'.$media->ulid)->assertNotFound();
        }
        // The uploader still manages everything they uploaded.
        $this->assertEqualsCanonicalizing([$kept1->ulid, $laterRejected->ulid, $pending->ulid], $this->eventMediaFor($uploader));
    }

    public function test_a_page_loaded_before_messaging_was_turned_off_gets_not_found_from_its_apis_and_history_returns_intact(): void
    {
        $this->adminSaves(['chat' => true, 'following' => true]);
        $alice = $this->account('Alice');
        $ben = $this->account('Ben');
        $this->follow($alice, $ben);
        $this->follow($ben, $alice);
        $conversation = app(ChatService::class)->conversationBetween($alice, $ben);
        $send = fn (string $body): TestResponse => $this->actingAs($alice)->postJson("/api/chat/conversations/{$conversation->ulid}/messages", ['client_message_id' => (string) Str::ulid(), 'body' => $body]);
        $send('Before')->assertCreated();
        $this->actingAs($alice)->get('/messages/'.$conversation->ulid)->assertOk();

        // The admin turns messaging off while Alice's page is still open.
        $this->adminSaves(['chat' => false]);
        $send('After')->assertNotFound();
        foreach (['/api/chat/sync', '/api/chat/unread-count', '/api/chat/conversations', "/api/chat/conversations/{$conversation->ulid}/messages"] as $api) {
            $this->actingAs($alice)->getJson($api)->assertNotFound();
        }
        $this->postJson("/api/chat/conversations/{$conversation->ulid}/read")->assertNotFound();
        $this->postJson('/api/chat/conversations', ['recipient_id' => $ben->public_ulid])->assertNotFound();
        $this->assertSame(['Before'], ChatMessage::query()->pluck('body')->all());
        // Her next page load no longer offers it.
        $html = (string) $this->actingAs($alice)->get('/user/settings')->assertOk()->getContent();
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);
        $payload = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
        $this->assertFalse($payload['instance']['modules']['chat']);
        $this->assertNotContains('Messages', array_column($payload['navbar']['navItems'], 'label'));
        $this->get('/messages/'.$conversation->ulid)->assertNotFound();

        $this->adminSaves(['chat' => true]);
        $message = $this->actingAs($ben)->getJson("/api/chat/conversations/{$conversation->ulid}/messages")->assertOk()->assertJsonPath('data.0.needs_view', true)->json('data.0.id');
        $this->postJson("/api/chat/conversations/{$conversation->ulid}/read", ['message_id' => $message])->assertOk()->assertJsonPath('data.message.body', 'Before');
        $send('After it returned')->assertCreated();
    }

    public function test_a_notification_queued_before_its_feature_was_turned_off_is_dropped_when_the_worker_delivers_it(): void
    {
        Queue::fake();
        $this->adminSaves(['events' => true, 'favorites' => true]);
        $owner = $this->account('Owner');
        $actor = $this->account('Actor');
        // Queue one notification now and return the jobs it queued.
        $queue = function () use ($owner, $actor): array {
            $before = Queue::pushed(SendQueuedNotifications::class)->count();
            $owner->notify(new ContentFavorited($actor, 'media', 'Event photo', '/events?media='.Str::ulid()));

            return Queue::pushed(SendQueuedNotifications::class)->slice($before)->values()->all();
        };
        $deliver = function (array $jobs): void {
            $this->assertNotEmpty($jobs);
            foreach ($jobs as $job) {
                $job->handle(app(ChannelManager::class));
            }
        };

        $queuedBefore = $queue();
        // Another server turns Events off before a worker picks the jobs up.
        (new SiteFeatures(app(SettingsService::class)))->save(['events' => false], [], app(SiteFeatures::class)->revision());
        $this->workerStartsNextJob();
        $deliver($queuedBefore);
        $this->assertSame(0, $owner->notifications()->count());

        // While favorites are off nothing is even queued.
        (new SiteFeatures(app(SettingsService::class)))->save(['events' => true, 'favorites' => false], [], app(SiteFeatures::class)->revision());
        $this->workerStartsNextJob();
        $this->assertSame([], $queue());

        (new SiteFeatures(app(SettingsService::class)))->save(['favorites' => true], [], app(SiteFeatures::class)->revision());
        $this->workerStartsNextJob();
        $deliver($queue());
        $this->assertSame(1, $owner->notifications()->count());
    }

    public function test_a_long_running_worker_reads_each_job_s_state_fresh_rather_than_from_its_last_job(): void
    {
        $this->adminSaves(['events' => true]);
        $this->workerStartsNextJob();
        $memo = app(SiteFeatures::class);
        $this->assertTrue($memo->enabled('events'));

        // A web request on another server turns Events off.
        (new SiteFeatures(app(SettingsService::class)))->save(['events' => false], [], $memo->revision());
        $this->assertTrue($memo->enabled('events'), 'A job keeps the state it started with.');

        $this->workerStartsNextJob();
        $this->assertNotSame($memo, app(SiteFeatures::class));
        $this->assertFalse(app(SiteFeatures::class)->enabled('events'));
        $this->assertFalse(app(SiteFeatures::class)->bootstrap()['modules']['events']);
    }

    public function test_with_personas_off_a_separate_persona_s_content_still_never_names_its_owner(): void
    {
        $this->adminSaves(['personas' => true, 'galleries' => true, 'explore' => true, 'following' => true]);
        app(SettingsService::class)->setExploreShowsUploader(true);
        $owner = $this->account('Owner Correlation Sentinel', ['name' => 'Owner Correlation Sentinel']);
        $viewer = $this->account('Viewer');
        $persona = Character::factory()->for($owner)->create(['display_name' => 'Independent Persona', 'is_linked' => false]);
        $personaPhoto = Media::factory()->for($owner)->approved()->create(['character_id' => $persona->id, 'title' => 'Persona photo', 'audience' => Audience::Everyone, 'discoverable' => true]);
        $accountPhoto = Media::factory()->for($owner)->approved()->create(['title' => 'Account photo', 'audience' => Audience::Everyone, 'discoverable' => true]);

        $this->adminSaves(['personas' => false]);
        $this->actingAs($viewer);
        $this->get('/c/'.$persona->ulid)->assertNotFound();
        $this->getJson('/api/c/'.$persona->ulid.'/media')->assertNotFound();
        // The owner's account profile and its counts leave the persona's
        // content out, as they do with personas on.
        $this->assertSame([$accountPhoto->id], array_column($this->getJson('/api/users/'.$owner->id.'/media')->assertOk()->json('data'), 'id'));
        $this->assertSame(1, $this->getJson('/api/users/'.$owner->id.'/content-counts')->assertOk()->json('data.media'));
        $this->assertStringNotContainsString('Persona photo', (string) $this->getJson('/api/users/'.$owner->id.'/recent-content')->assertOk()->getContent());
        // Where the persona's photo is still shown, it is the persona's.
        $detail = $this->getJson('/api/media/by-ulid/'.$personaPhoto->ulid)->assertOk()
            ->assertJsonPath('data.owner.id', null)->assertJsonPath('data.owner.display_name', 'Independent Persona');
        $this->assertStringNotContainsString('Owner Correlation Sentinel', (string) $detail->getContent());
        $explore = collect($this->getJson('/api/explore')->assertOk()->json('data'))->keyBy('ulid');
        $this->assertStringContainsString('Owner Correlation Sentinel', (string) json_encode($explore[$accountPhoto->ulid]['byline']));
        $this->assertStringNotContainsString('Owner Correlation Sentinel', (string) json_encode($explore[$personaPhoto->ulid]));
        $this->assertNotContains('Independent Persona', array_column($this->getJson('/api/users/'.$owner->id.'/favorites')->assertOk()->json('data'), 'label'));
        // Writing as the persona is refused rather than turned into the account.
        $this->actingAs($owner)->postJson('/api/identity', ['character_id' => $persona->id])->assertNotFound();
    }

    public function test_turning_the_library_on_keeps_each_account_s_entitlement(): void
    {
        $this->adminSaves(['library' => false, 'galleries' => true], ['library_access' => 'per_account']);
        $enabled = $this->account('Enabled by an admin', ['library_enabled' => true]);
        $notEnabled = $this->account('Not enabled', ['library_enabled' => false]);
        $photo = Media::factory()->for($this->account('Uploader'))->approved()->create(['audience' => Audience::Everyone]);
        foreach ([$enabled, $notEnabled] as $user) {
            $this->assertFalse($user->canUseLibrary());
            $this->actingAs($user)->getJson('/api/library/items')->assertNotFound();
        }

        $this->adminSaves(['library' => true]);
        $this->assertTrue($enabled->fresh()->canUseLibrary());
        $this->assertFalse($notEnabled->fresh()->canUseLibrary());
        $this->actingAs($enabled)->postJson('/api/library/save', ['media_ulid' => $photo->ulid])->assertCreated();
        $this->actingAs($notEnabled)->postJson('/api/library/save', ['media_ulid' => $photo->ulid])->assertForbidden();

        // Everyone, then back: account choices were never overwritten.
        $this->adminSaves([], ['library_access' => 'everyone']);
        $this->assertTrue($notEnabled->fresh()->canUseLibrary());
        $this->adminSaves([], ['library_access' => 'per_account']);
        $this->assertFalse($notEnabled->fresh()->canUseLibrary());
        $this->assertTrue($enabled->fresh()->canUseLibrary());
        $this->assertSame([true, false], [$enabled->fresh()->library_enabled, $notEnabled->fresh()->library_enabled]);

        // Off and on again keeps what was saved.
        $this->adminSaves(['library' => false]);
        $this->adminSaves(['library' => true]);
        $this->assertSame(1, $enabled->libraryItems()->count());
        $this->actingAs($enabled)->getJson('/api/library/items')->assertOk()->assertJsonCount(1, 'data');
    }
}
