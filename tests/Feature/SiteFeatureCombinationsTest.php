<?php

namespace Tests\Feature;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\SiteFeature;
use App\Models\Event;
use App\Models\Favorite;
use App\Models\Media;
use App\Models\User;
use App\Notifications\PostCommentedOn;
use App\Services\FileStorageService;
use App\Support\SiteFeatures;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The site shapes Admin → Features is for, each saved as an admin would save
 * it: a single wedding, a family site with two restricted weddings whose guest
 * lists partly overlap, a community without Events, and a mixed site with
 * Events and member galleries but no feed or personas. In each, a viewer
 * without access cannot learn a restricted Event's name, guests, thumbnails,
 * counts or originals from any list, search, profile or direct link.
 */
class SiteFeatureCombinationsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // Account 1 is the administrator; nobody under test is.
        $this->admin = User::factory()->admin()->create();
        Notification::fake();
        Storage::fake('photos');
        $this->partialMock(FileStorageService::class, fn ($mock) => $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view'));
    }

    /**
     * Save exactly these features on, every other off, as one admin save.
     *
     * @param  list<string>  $on
     * @param  array<string, string>  $preferences
     */
    private function site(array $on, array $preferences = []): void
    {
        $features = array_fill_keys(array_column(SiteFeature::cases(), 'value'), false);
        foreach ($on as $key) {
            $features[SiteFeatures::feature($key)->value] = true;
        }
        $site = app(SiteFeatures::class);
        $site->save($features, $preferences, $site->revision());
        app()->forgetScopedInstances();
        $this->assertSame($features, app(SiteFeatures::class)->all());
    }

    private function account(string $name, array $attributes = []): User
    {
        return User::factory()->approved()->create(['display_name' => $name, 'library_enabled' => true, ...$attributes]);
    }

    /** @param  list<User>  $guests */
    private function event(string $name, array $guests = [], string $visibility = 'specific'): Event
    {
        $event = Event::create(['name' => $name, 'visibility' => $visibility, 'timezone' => 'UTC']);
        $event->members()->attach(array_map(fn (User $guest): int => $guest->id, $guests));

        return $event;
    }

    private function eventPhoto(User $owner, Event $event, string $title): Media
    {
        $media = Media::factory()->for($owner)->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'title' => $title,
            'audience' => Audience::Everyone, 'discoverable' => false, 'size_bytes' => 8,
            'reviewed_object_key' => 'reviewed/'.uniqid().'.jpg', 'thumbnail_key' => 'thumbs/'.uniqid().'.jpg',
        ]);
        foreach ([$media->object_key, $media->reviewed_object_key, $media->thumbnail_key] as $key) {
            Storage::disk($media->disk)->put($key, 'bytes of '.$title);
        }

        return $media;
    }

    private function galleryPhoto(User $owner, string $title, array $attributes = []): Media
    {
        return Media::factory()->for($owner)->approved()->create(['title' => $title, 'audience' => Audience::Everyone, 'discoverable' => true, ...$attributes]);
    }

    /** @return array{nav: list<string>, account: list<string>} */
    private function navigation(User $user): array
    {
        app()->forgetScopedInstances();
        preg_match('/<script id="initial-data"[^>]*>\s*(.*?)\s*<\/script>/s', (string) $this->actingAs($user)->get('/user/settings')->assertOk()->getContent(), $matches);
        $navbar = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR)['navbar'];

        return ['nav' => array_column($navbar['navItems'], 'label'), 'account' => array_column($navbar['accountMenu']['items'], 'label')];
    }

    /** The response names and links none of the hidden things. */
    private function assertConceals(TestResponse $response, string ...$secrets): TestResponse
    {
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, (string) $response->getContent(), 'Revealed '.$secret.' at '.$response->baseResponse->headers->get('Content-Type'));
        }

        return $response;
    }

    /** Every way to reach one Event item directly is the same not-found. */
    private function assertUnreachable(Media $media, string ...$secrets): void
    {
        foreach ([
            '/api/events/media/'.$media->ulid,
            '/api/events/media/'.$media->ulid.'/variants',
            '/api/events/media/'.$media->ulid.'/download',
            '/api/events/media/'.$media->ulid.'/comments',
            '/api/media/by-ulid/'.$media->ulid,
            '/api/media/by-ulid/'.$media->ulid.'/asset/original',
            '/api/media/by-ulid/'.$media->ulid.'/asset/display',
            '/api/media/by-ulid/'.$media->ulid.'/asset/thumbnail',
            '/api/media/'.$media->id,
            '/m/'.$media->ulid,
        ] as $path) {
            $this->assertConceals($this->get($path, ['Accept' => 'application/json'])->assertNotFound(), ...$secrets);
        }
        $this->postJson('/api/library/save', ['media_ulid' => $media->ulid])->assertNotFound();
        $this->assertFalse(Media::query()->viewableBy(auth()->user())->whereKey($media->id)->exists());
    }

    public function test_a_single_wedding_runs_on_events_the_library_and_favorites_alone(): void
    {
        $this->site(['events', 'library', 'favorites'], ['guest_home' => 'event_welcome', 'signed_in_home' => 'events', 'library_access' => 'everyone', 'library_name' => 'my_collection']);
        $couple = $this->account('Couple');
        $guest = $this->account('Guest', ['library_enabled' => false]);
        $wedding = $this->event('Ana and Ben', [], 'everyone');
        $photo = $this->eventPhoto($couple, $wedding, 'First dance');

        $this->get('/')->assertOk()->assertSee('Share photos and videos from your events');
        $this->actingAs($guest)->get('/')->assertRedirect('/events');
        $navigation = $this->navigation($guest);
        $this->assertSame(['Events', 'Attendees'], $navigation['nav']);
        $this->assertContains('My collection', $navigation['account']);
        $this->assertNotContains('Library', $navigation['account']);

        $this->actingAs($guest)->getJson('/api/events')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.name', 'Ana and Ben')->assertJsonMissingPath('data.0.member_ids')->assertJsonMissingPath('data.0.member_count');
        $this->getJson('/api/events/media')->assertOk()->assertJsonPath('data.0.ulid', $photo->ulid);
        $this->get('/api/events/media/'.$photo->ulid.'/download')->assertOk();
        $this->get('/m/'.$photo->ulid)->assertRedirect('/events?media='.$photo->ulid);
        // Everyone may use the Library, whatever their own account says.
        $this->postJson('/api/library/save', ['media_ulid' => $photo->ulid])->assertCreated();
        $this->postJson('/api/favorites', ['type' => 'media', 'id' => $photo->id])->assertCreated();
        $this->getJson('/api/events/settings')->assertOk()->assertJsonPath('data.pending_review_count', null);

        foreach (['/feed', '/explore', '/stories', '/messages', '/me', '/users', '/users/'.$couple->id, '/personas/new'] as $page) {
            $this->get($page)->assertNotFound();
        }
        foreach (['/api/feed', '/api/explore', '/api/characters', '/api/stories', '/api/users', '/api/users/'.$couple->id, '/api/users/'.$couple->id.'/media', '/api/chat/conversations', '/api/side-rail'] as $api) {
            $this->getJson($api)->assertNotFound();
        }

        // An account still waiting for approval learns nothing about the wedding.
        $pending = User::factory()->pendingApproval()->create();
        $this->actingAs($pending);
        foreach (['/api/events', '/api/events/media', '/api/events/media/'.$photo->ulid, '/api/media/by-ulid/'.$photo->ulid.'/asset/thumbnail'] as $path) {
            $response = $this->getJson($path);
            $this->assertContains($response->status(), [403, 404], $path);
            $this->assertConceals($response, 'Ana and Ben', 'First dance', $photo->ulid);
        }
    }

    public function test_a_family_site_keeps_two_restricted_weddings_apart_for_guests_of_only_one(): void
    {
        $this->site(['events', 'library', 'favorites', 'discussions']);
        $onlyA = $this->account('Guest of A only');
        $both = $this->account('Guest of both');
        $onlyB = $this->account('Guest of B only');
        $weddingA = $this->event('Ana and Ben', [$onlyA, $both]);
        $weddingB = $this->event('Cara and Dev', [$both, $onlyB]);
        $bouquet = $this->eventPhoto($both, $weddingA, 'Bouquet toss');
        $toast = $this->eventPhoto($both, $weddingB, 'Toast at Cara and Dev');
        $sparklers = $this->eventPhoto($onlyB, $weddingB, 'Sparkler exit');
        foreach ([[$onlyB, $sparklers], [$both, $toast]] as [$curator, $media]) {
            Favorite::create(['user_id' => $curator->id, 'favoritable_type' => $media->getMorphClass(), 'favoritable_id' => $media->id]);
        }
        $this->actingAs($both)->postJson('/api/events/media/'.$sparklers->ulid.'/comments', ['body' => 'Lovely evening'])->assertCreated();
        $secrets = ['Cara and Dev', $weddingB->ulid, 'Toast at Cara and Dev', $toast->ulid, 'Sparkler exit', $sparklers->ulid, 'Lovely evening'];

        // A guest of A only sees A, and from B learns nothing at all.
        $this->actingAs($onlyA);
        $this->assertSame(['Ana and Ben'], array_column($this->assertConceals($this->getJson('/api/events')->assertOk(), ...$secrets)->json('data'), 'name'));
        $this->assertConceals($this->getJson('/api/events')->assertJsonMissingPath('data.0.member_ids')->assertJsonMissingPath('data.0.member_count'), 'Guest of B only');
        $this->assertSame([$bouquet->ulid], array_column($this->assertConceals($this->getJson('/api/events/media')->assertOk(), ...$secrets)->json('data'), 'ulid'));
        foreach ([
            '?event_ulid='.$weddingB->ulid,
            '?attendee_id='.$onlyB->id,
            '?favorites_of='.$onlyB->id,
            '?favorites_of='.$both->id,
            '?event_ulid='.$weddingB->ulid.'&title=Sparkler',
            '?event_ulid='.$weddingA->ulid.'&title=Sparkler',
            '?event_ulid='.$weddingA->ulid.'&title=Toast',
        ] as $query) {
            $this->assertConceals($this->getJson('/api/events/media'.$query)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.total', 0), ...$secrets);
        }
        // The review queue is for organizers only.
        $this->assertConceals($this->getJson('/api/events/media?review=1')->assertForbidden(), ...$secrets);
        // A guest of both appears to them only with what they share.
        $this->assertSame([$bouquet->ulid], array_column($this->getJson('/api/events/media?attendee_id='.$both->id)->assertOk()->json('data'), 'ulid'));
        $this->assertSame(0, $this->assertConceals($this->getJson('/api/notifications/unread-count')->assertOk(), ...$secrets)->json('data.count'));
        $this->assertConceals($this->getJson('/api/events/settings')->assertOk()->assertJsonPath('data.pending_review_count', null), ...$secrets);
        // The attendee directory names people, never the Events they belong to.
        $this->assertConceals($this->getJson('/api/events/attendees')->assertOk(), ...$secrets);
        $this->assertConceals($this->get('/attendees/'.$onlyB->id)->assertOk(), ...$secrets);
        foreach ([$toast, $sparklers] as $hidden) {
            $this->assertUnreachable($hidden, ...$secrets);
        }
        // A joining link, an upload or a bulk download names nothing either:
        // B answers exactly as an Event that does not exist.
        $missing = '01JZZZZZZZZZZZZZZZZZZZZZZZ';
        $this->get('/events/join/'.$weddingB->ulid)->assertRedirect(route('events.join.continue'));
        $hiddenJoin = $this->assertConceals($this->get('/events/join/continue')->assertNotFound(), ...$secrets);
        $this->get('/events/join/'.$missing);
        $this->assertSame($this->get('/events/join/continue')->assertNotFound()->getContent(), $hiddenJoin->getContent());
        config(['app.debug' => false]);
        $upload = ['type' => 'photo', 'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size' => 8];
        $this->assertSame(
            $this->postJson('/api/events/'.$missing.'/uploads', $upload)->assertNotFound()->json(),
            $this->postJson('/api/events/'.$weddingB->ulid.'/uploads', $upload)->assertNotFound()->json(),
        );
        foreach (['bulk-downloads', 'bulk-save'] as $bulk) {
            $this->assertConceals($this->postJson('/api/events/media/'.$bulk, ['ulids' => [$sparklers->ulid]])->assertNotFound(), ...$secrets);
        }
        $this->assertSame(0, $onlyA->libraryItems()->count());

        // The guest of both sees both weddings; the guest of B only, just B.
        $this->actingAs($both);
        $this->assertEqualsCanonicalizing(['Ana and Ben', 'Cara and Dev'], array_column($this->getJson('/api/events')->assertOk()->json('data'), 'name'));
        $this->assertEqualsCanonicalizing([$bouquet->ulid, $toast->ulid, $sparklers->ulid], array_column($this->getJson('/api/events/media')->assertOk()->json('data'), 'ulid'));
        $this->get('/api/events/media/'.$sparklers->ulid.'/download')->assertOk();
        $this->actingAs($onlyB);
        $this->assertSame(['Cara and Dev'], array_column($this->assertConceals($this->getJson('/api/events')->assertOk(), 'Ana and Ben', 'Bouquet toss')->json('data'), 'name'));
        $this->assertEqualsCanonicalizing([$toast->ulid, $sparklers->ulid], array_column($this->getJson('/api/events/media')->assertOk()->json('data'), 'ulid'));
        $this->assertSame([$toast->ulid], array_column($this->getJson('/api/events/media?attendee_id='.$both->id)->assertOk()->json('data'), 'ulid'));
        $this->assertUnreachable($bouquet, 'Ana and Ben', 'Bouquet toss');
        // The administrators, as organizers, see both guest lists.
        $this->actingAs($this->admin);
        $members = collect($this->getJson('/api/events')->assertOk()->json('data'))->pluck('member_ids', 'name');
        $this->assertEqualsCanonicalizing([$onlyA->id, $both->id], $members['Ana and Ben']);
        $this->assertEqualsCanonicalizing([$both->id, $onlyB->id], $members['Cara and Dev']);
    }

    public function test_a_community_without_events_keeps_event_uploads_out_of_every_community_surface(): void
    {
        $this->site(['galleries', 'personas', 'stories', 'chat', 'discussions', 'feed', 'explore', 'following', 'interests', 'library', 'favorites']);
        $member = $this->account('Member');
        $viewer = $this->account('Viewer');
        $retreat = $this->event('Board retreat', [$member, $viewer], 'everyone');
        $eventPhoto = $this->eventPhoto($member, $retreat, 'Retreat group photo');
        $galleryPhoto = $this->galleryPhoto($member, 'Garden in spring');
        $this->storedNotification($viewer, '/events?media='.$eventPhoto->ulid);
        $secrets = ['Board retreat', $retreat->ulid, 'Retreat group photo', $eventPhoto->ulid];

        $this->assertSame('/feed', app(SiteFeatures::class)->homePath());
        $navigation = $this->navigation($viewer);
        $this->assertNotContains('Events', $navigation['nav']);
        $this->assertNotContains('Attendees', $navigation['nav']);
        foreach (['/events', '/attendees', '/attendees/'.$member->id, '/events/new', '/events/join/'.$retreat->ulid] as $page) {
            $this->actingAs($viewer)->get($page)->assertNotFound();
        }
        foreach (['/api/events', '/api/events/attendees', '/api/events/media', '/api/events/settings'] as $api) {
            $this->getJson($api)->assertNotFound();
        }
        $this->assertUnreachable($eventPhoto, ...$secrets);

        // The community itself works, and never lists the Event upload.
        $this->assertSame([$galleryPhoto->ulid], array_column($this->assertConceals($this->getJson('/api/explore')->assertOk(), ...$secrets)->json('data'), 'ulid'));
        $this->assertSame([$galleryPhoto->id], array_column($this->assertConceals($this->getJson('/api/users/'.$member->id.'/media')->assertOk(), ...$secrets)->json('data'), 'id'));
        $this->assertSame(1, $this->getJson('/api/users/'.$member->id.'/content-counts')->assertOk()->json('data.media'));
        $this->assertConceals($this->getJson('/api/users/'.$member->id.'/recent-content')->assertOk(), ...$secrets);
        $this->assertConceals($this->getJson('/api/users')->assertOk(), ...$secrets);
        $this->assertConceals($this->getJson('/api/notifications')->assertOk()->assertJsonCount(0, 'data'), ...$secrets);
        $this->assertSame(0, $this->getJson('/api/notifications/unread-count')->assertOk()->json('data.count'));

        // Nothing is deleted, and its owner keeps access to their own upload.
        $this->assertTrue(Media::query()->viewableBy($member)->whereKey($eventPhoto->id)->exists());
        $this->assertSame([$viewer->id, $member->id], $retreat->members()->orderByDesc('users.id')->pluck('users.id')->all());
    }

    public function test_a_mixed_site_with_events_and_galleries_but_no_feed_or_personas_keeps_restricted_events_off_profiles(): void
    {
        $this->site(['events', 'galleries', 'following', 'explore', 'library', 'favorites', 'discussions']);
        $uploader = $this->account('Uploader');
        $guest = $this->account('Invited guest');
        $outsider = $this->account('Outsider');
        $shower = $this->event('Private shower', [$uploader, $guest]);
        $eventPhoto = $this->eventPhoto($uploader, $shower, 'Cake at the shower');
        $galleryPhoto = $this->galleryPhoto($uploader, 'Hiking trail');
        Favorite::create(['user_id' => $guest->id, 'favoritable_type' => $eventPhoto->getMorphClass(), 'favoritable_id' => $eventPhoto->id]);
        $secrets = ['Private shower', $shower->ulid, 'Cake at the shower', $eventPhoto->ulid];

        $this->actingAs($outsider);
        $navigation = $this->navigation($outsider);
        foreach (['Events', 'Attendees', 'Profile', 'People', 'Explore'] as $item) {
            $this->assertContains($item, $navigation['nav']);
        }
        foreach (['Feed', 'Messages'] as $item) {
            $this->assertNotContains($item, $navigation['nav']);
        }
        foreach (['/feed', '/personas/new', '/stories'] as $page) {
            $this->get($page)->assertNotFound();
        }
        foreach (['/api/feed', '/api/characters', '/api/explore/personas', '/api/posts'] as $api) {
            $this->getJson($api)->assertNotFound();
        }

        // Profiles, People, favorites, search and Explore show the gallery
        // and never the restricted Event's upload, name or count.
        $this->assertSame([$galleryPhoto->id], array_column($this->assertConceals($this->getJson('/api/users/'.$uploader->id.'/media')->assertOk(), ...$secrets)->json('data'), 'id'));
        $this->assertSame(1, $this->getJson('/api/users/'.$uploader->id.'/content-counts')->assertOk()->json('data.media'));
        $this->assertSame(0, $this->getJson('/api/users/'.$guest->id.'/content-counts')->assertOk()->json('data.favorites'));
        foreach (['/api/users/'.$uploader->id, '/api/users/'.$uploader->id.'/recent-content', '/api/users/'.$guest->id, '/api/users/'.$guest->id.'/favorites', '/api/users', '/api/explore', '/api/events/attendees'] as $api) {
            $this->assertConceals($this->getJson($api)->assertOk(), ...$secrets);
        }
        $this->assertSame([$galleryPhoto->ulid], array_column($this->getJson('/api/explore')->assertOk()->json('data'), 'ulid'));
        $this->assertSame([], $this->getJson('/api/events')->assertOk()->json('data'));
        $this->assertConceals($this->get('/users/'.$uploader->id)->assertOk(), ...$secrets);
        $this->assertUnreachable($eventPhoto, ...$secrets);

        // The invited guest sees the upload in the Event, and the uploader's
        // profile still shows only the gallery to them too.
        $this->actingAs($guest)->getJson('/api/events/media/'.$eventPhoto->ulid)->assertOk()->assertJsonPath('data.event.name', 'Private shower');
        $this->assertSame([$galleryPhoto->id], array_column($this->getJson('/api/users/'.$uploader->id.'/media')->assertOk()->json('data'), 'id'));
    }

    private function storedNotification(User $user, string $url): void
    {
        $user->notifications()->create([
            'id' => (string) Str::uuid(), 'type' => PostCommentedOn::class,
            'data' => ['actor_id' => $this->admin->id, 'url' => $url], 'read_at' => null,
        ]);
    }
}
