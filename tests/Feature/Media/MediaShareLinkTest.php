<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Models\Character;
use App\Models\FollowRequest;
use App\Models\Media;
use App\Models\MediaShareLink;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\ShareLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

class MediaShareLinkTest extends TestCase
{
    use RefreshDatabase;

    private function sharer(): User
    {
        $user = User::factory()->approved()->create();
        $user->forceFill(['share_links_enabled' => true])->save();

        return $user;
    }

    private function follow(User $follower, User $owner): void
    {
        FollowRequest::query()->create([
            'requester_id' => $follower->id,
            'recipient_id' => $owner->id,
            'status' => FollowRequest::STATUS_ACCEPTED,
            'responded_at' => now(),
        ]);
    }

    /** @return array{url: string, token: string, ulid: string} */
    private function createLink(User $creator, Media $media, int $days = 7): array
    {
        $response = $this->actingAs($creator)
            ->postJson("/api/media/by-ulid/{$media->ulid}/share-links", ['expires_in_days' => $days])
            ->assertCreated();
        $url = (string) $response->json('data.url');
        $this->assertMatchesRegularExpression('#/s/[A-Za-z0-9_-]{43}$#', $url);

        return ['url' => $url, 'token' => basename($url), 'ulid' => (string) $response->json('data.ulid')];
    }

    private function visitAsGuest(string $token): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        return $this->get("/s/{$token}");
    }

    private function assertUnavailable(TestResponse $response): void
    {
        $response->assertNotFound();
        $response->assertSee('This link is not available');
        $this->assertSame('noindex, nofollow, noarchive', $response->headers->get('X-Robots-Tag'));
    }

    public function test_owner_creates_a_link_a_guest_can_open(): void
    {
        $owner = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->audience(Audience::Followers)->create(['title' => 'Sunset walk']);

        $link = $this->createLink($owner, $media);
        $stored = MediaShareLink::query()->where('ulid', $link['ulid'])->firstOrFail();
        $this->assertSame(hash('sha256', $link['token']), $stored->token_hash);
        $this->assertTrue($stored->expires_at->between(now()->addDays(7)->subMinute(), now()->addDays(7)->addMinute()));

        $expiresAt = $stored->expires_at;
        $response = $this->visitAsGuest($link['token']);
        $response->assertOk();
        $response->assertSee('Sunset walk');
        $response->assertSee('id="share-view"', false);
        $this->assertSame('noindex, nofollow, noarchive', $response->headers->get('X-Robots-Tag'));
        $this->assertSame('no-referrer', $response->headers->get('Referrer-Policy'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame(1, $stored->refresh()->view_count);
        $this->assertTrue($stored->expires_at->equalTo($expiresAt), 'Recording a view must leave the chosen expiry unchanged.');
        $this->visitAsGuest($link['token'])->assertOk();
        $this->assertSame(2, $stored->refresh()->view_count);
        $this->assertTrue($stored->expires_at->equalTo($expiresAt));
    }

    private function mockSignedUrls(): void
    {
        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://r2.example/item');
        });
    }

    public function test_creating_requires_the_admin_granted_permission(): void
    {
        $this->mockSignedUrls();
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->create();

        $this->actingAs($owner)->getJson("/api/media/by-ulid/{$media->ulid}")
            ->assertOk()
            ->assertJsonPath('data.share_links.can_create', false)
            ->assertJsonPath('data.share_links.available', false);
        $this->actingAs($owner)->postJson("/api/media/by-ulid/{$media->ulid}/share-links", ['expires_in_days' => 7])
            ->assertForbidden();
        $this->assertDatabaseCount('media_share_links', 0);
    }

    public function test_admin_grants_and_removes_the_permission(): void
    {
        $admin = User::factory()->admin()->create();
        $user = User::factory()->approved()->create();

        $this->actingAs($admin)->patchJson("/api/admin/users/{$user->id}", ['share_links_enabled' => true])->assertOk();
        $this->assertTrue($user->refresh()->share_links_enabled);
        $this->actingAs($admin)->patchJson("/api/admin/users/{$user->id}", ['share_links_enabled' => false])->assertOk();
        $this->assertFalse($user->refresh()->share_links_enabled);
    }

    public function test_others_media_can_be_shared_only_while_shared_with_everyone(): void
    {
        $this->mockSignedUrls();
        $owner = User::factory()->approved()->create();
        $sharer = $this->sharer();
        $this->follow($sharer, $owner);
        $public = Media::factory()->for($owner)->approved()->create();
        $followersOnly = Media::factory()->for($owner)->approved()->audience(Audience::Followers)->create();

        $this->actingAs($sharer)->getJson("/api/media/by-ulid/{$followersOnly->ulid}")
            ->assertOk()
            ->assertJsonPath('data.share_links.can_create', false);
        $this->actingAs($sharer)->postJson("/api/media/by-ulid/{$followersOnly->ulid}/share-links", ['expires_in_days' => 7])
            ->assertForbidden();

        $link = $this->createLink($sharer, $public);
        $this->visitAsGuest($link['token'])->assertOk();

        // Narrowing the audience later stops the link working.
        $public->forceFill(['audience' => Audience::Followers])->save();
        $this->assertUnavailable($this->visitAsGuest($link['token']));
    }

    public function test_expiry_must_be_one_seven_or_thirty_days(): void
    {
        $owner = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->create();

        foreach ([0, 3, 31, 365] as $days) {
            $this->actingAs($owner)->postJson("/api/media/by-ulid/{$media->ulid}/share-links", ['expires_in_days' => $days])
                ->assertUnprocessable()
                ->assertJsonValidationErrors('expires_in_days');
        }
        $this->actingAs($owner)->postJson("/api/media/by-ulid/{$media->ulid}/share-links", [])
            ->assertUnprocessable();

        foreach ([1, 30] as $days) {
            $this->createLink($owner, $media, $days);
        }
        $this->actingAs($owner)->getJson("/api/media/by-ulid/{$media->ulid}/share-links")
            ->assertOk()
            ->assertJsonPath('meta.expiry_days', [1, 7, 30])
            ->assertJsonPath('meta.default_expiry_days', 7);
    }

    public function test_live_links_remain_visible_beyond_the_recent_history_window(): void
    {
        $owner = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->create();
        $service = app(ShareLinkService::class);
        $active = $service->create($owner, $media, 30)['link'];
        for ($i = 0; $i < 101; $i++) {
            $service->create($owner, $media, 1);
        }
        $this->travel(2)->days();
        $visible = $service->visibleLinks($owner, $media);
        $this->assertCount(101, $visible);
        $this->assertTrue($visible->contains($active));
    }

    public function test_active_links_per_item_are_capped(): void
    {
        $owner = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->create();

        for ($i = 0; $i < 10; $i++) {
            $this->createLink($owner, $media);
        }
        $this->actingAs($owner)->postJson("/api/media/by-ulid/{$media->ulid}/share-links", ['expires_in_days' => 1])
            ->assertUnprocessable();
    }

    public function test_link_stops_working_when_it_expires(): void
    {
        $owner = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->create();
        $link = $this->createLink($owner, $media, 1);

        $this->travel(25)->hours();

        $this->assertUnavailable($this->visitAsGuest($link['token']));
    }

    public function test_creator_and_owner_can_revoke_but_others_cannot(): void
    {
        $owner = $this->sharer();
        $sharer = $this->sharer();
        $stranger = $this->sharer();
        $admin = User::factory()->admin()->create();
        $media = Media::factory()->for($owner)->approved()->create();

        $byOwner = $this->createLink($owner, $media);
        $bySharer = $this->createLink($sharer, $media);
        $another = $this->createLink($sharer, $media);

        $this->actingAs($stranger)->deleteJson("/api/share-links/{$bySharer['ulid']}")->assertNotFound();
        $this->actingAs($sharer)->deleteJson("/api/share-links/{$byOwner['ulid']}")->assertNotFound();

        $this->actingAs($sharer)->deleteJson("/api/share-links/{$bySharer['ulid']}")
            ->assertOk()
            ->assertJsonPath('data.active', false)
            ->assertJsonPath('data.url', null);
        $this->actingAs($owner)->deleteJson("/api/share-links/{$another['ulid']}")->assertOk();
        $this->actingAs($admin)->deleteJson("/api/share-links/{$byOwner['ulid']}")->assertOk();

        foreach ([$byOwner, $bySharer, $another] as $link) {
            $this->assertUnavailable($this->visitAsGuest($link['token']));
        }
    }

    public function test_owner_sees_every_link_and_other_creators_only_their_own(): void
    {
        $owner = $this->sharer();
        $sharer = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->create();
        $this->createLink($owner, $media);
        $this->createLink($sharer, $media);

        $ownerView = $this->actingAs($owner)->getJson("/api/media/by-ulid/{$media->ulid}/share-links")->assertOk();
        $this->assertCount(2, $ownerView->json('data'));
        // Only a link's creator can copy it again.
        $foreign = collect($ownerView->json('data'))->firstWhere('created_by.is_self', false);
        $this->assertNull($foreign['url']);

        $sharerView = $this->actingAs($sharer)->getJson("/api/media/by-ulid/{$media->ulid}/share-links")->assertOk();
        $this->assertCount(1, $sharerView->json('data'));
        $this->assertTrue($sharerView->json('data.0.created_by.is_self'));
        $this->assertNotNull($sharerView->json('data.0.url'));
    }

    public function test_hidden_media_cannot_be_listed_or_shared(): void
    {
        $owner = User::factory()->approved()->create();
        $sharer = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->audience(Audience::Followers)->create();

        $this->actingAs($sharer)->getJson("/api/media/by-ulid/{$media->ulid}/share-links")->assertNotFound();
        $this->actingAs($sharer)->postJson("/api/media/by-ulid/{$media->ulid}/share-links", ['expires_in_days' => 7])->assertNotFound();
    }

    public function test_links_stop_working_when_the_item_or_people_change(): void
    {
        $cases = [
            'rejected' => fn (Media $media, User $owner) => $media->forceFill(['moderation_status' => 'rejected'])->save(),
            'deleted' => fn (Media $media, User $owner) => $media->delete(),
            'permission removed' => fn (Media $media, User $owner) => $owner->forceFill(['share_links_enabled' => false])->save(),
            'owner deactivated' => fn (Media $media, User $owner) => $owner->forceFill(['deactivated_at' => now()])->save(),
            'owner disabled' => fn (Media $media, User $owner) => $owner->forceFill(['is_disabled' => true])->save(),
        ];

        foreach ($cases as $name => $change) {
            $owner = $this->sharer();
            $media = Media::factory()->for($owner)->approved()->create();
            $link = $this->createLink($owner, $media);
            $this->visitAsGuest($link['token'])->assertOk();

            $change($media, $owner);

            $response = $this->visitAsGuest($link['token']);
            $this->assertSame(404, $response->status(), $name);
            $response->assertSee('This link is not available');
        }
    }

    public function test_unreviewed_media_cannot_be_shared(): void
    {
        $owner = $this->sharer();
        $pending = Media::factory()->for($owner)->create();

        $this->actingAs($owner)->postJson("/api/media/by-ulid/{$pending->ulid}/share-links", ['expires_in_days' => 7])
            ->assertForbidden();
    }

    public function test_unknown_tokens_show_the_unavailable_page(): void
    {
        $this->assertUnavailable($this->get('/s/'.str_repeat('a', 43)));
        // A malformed token matches no share route at all.
        $this->assertNotSame(200, $this->get('/s/short')->status());
    }

    public function test_a_signed_in_viewer_who_can_see_the_item_is_sent_to_it_even_after_expiry_or_revocation(): void
    {
        $owner = $this->sharer();
        $follower = User::factory()->approved()->create();
        $this->follow($follower, $owner);
        $media = Media::factory()->for($owner)->approved()->audience(Audience::Followers)->create();
        $expiring = $this->createLink($owner, $media, 1);
        $revoked = $this->createLink($owner, $media);
        $this->actingAs($owner)->deleteJson("/api/share-links/{$revoked['ulid']}")->assertOk();

        $this->travel(2)->days();

        foreach ([$expiring, $revoked] as $link) {
            $this->actingAs($follower)->get("/s/{$link['token']}")
                ->assertRedirect("/m/{$media->ulid}");
        }
    }

    public function test_a_signed_in_viewer_without_access_sees_the_shared_page_while_it_works(): void
    {
        $owner = $this->sharer();
        $other = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->approved()->audience(Audience::Followers)->create();
        $link = $this->createLink($owner, $media, 1);

        $this->actingAs($other)->get("/s/{$link['token']}")->assertOk()->assertSee('id="share-view"', false);

        $this->travel(2)->days();
        $this->actingAs($other)->get("/s/{$link['token']}")->assertNotFound();
    }

    public function test_a_guest_who_signs_in_from_an_unavailable_link_returns_to_it(): void
    {
        $owner = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->create();
        $link = $this->createLink($owner, $media, 1);
        $this->travel(2)->days();

        $response = $this->visitAsGuest($link['token']);
        $this->assertUnavailable($response);
        $response->assertSee('Log in');
        $this->assertSame(url("/s/{$link['token']}"), session('url.intended'));
    }

    public function test_separate_persona_media_names_only_the_persona(): void
    {
        $owner = $this->sharer();
        $owner->forceFill(['display_name' => 'Owner Realname'])->save();
        $persona = Character::factory()->for($owner)->create(['is_linked' => false, 'display_name' => 'Night Owl']);
        $media = Media::factory()->for($owner)->approved()->create(['character_id' => $persona->id]);
        $link = $this->createLink($owner, $media);

        $response = $this->visitAsGuest($link['token'])->assertOk();
        $response->assertSee('Night Owl');
        $response->assertDontSee('Owner Realname');

        $persona->delete();
        $this->assertUnavailable($this->visitAsGuest($link['token']));
    }

    public function test_only_the_owner_can_opt_in_and_unfurling_does_not_count_as_a_view(): void
    {
        $owner = $this->sharer();
        $other = $this->sharer();
        $this->follow($other, $owner);
        $media = Media::factory()->for($owner)->approved()->create([
            'title' => 'Trees & "sky"', 'thumbnail_key' => 'thumb.jpg', 'reviewed_thumbnail_key' => 'approved.jpg',
        ]);
        $endpoint = "/api/media/by-ulid/{$media->ulid}/share-links";
        $options = ['expires_in_days' => 1, 'include_preview' => true];
        $this->actingAs($other)->getJson($endpoint)->assertOk()->assertJsonPath('meta.can_include_preview', false);
        $this->postJson($endpoint, $options)->assertForbidden();
        $this->actingAs($owner)->postJson($endpoint, ['include_preview' => 'wrong'] + $options)->assertUnprocessable();

        $plain = $this->createLink($owner, $media);
        $this->visitAsGuest($plain['token'])->assertOk()->assertDontSee('og:')->assertDontSee('twitter:');
        $this->get($plain['url'].'/image/preview')->assertNotFound();

        $this->actingAs($owner)->getJson($endpoint)->assertOk()->assertJsonPath('meta.can_include_preview', true);
        $created = $this->postJson($endpoint, $options)->assertCreated()->assertJsonPath('data.include_preview', true);
        $url = $created->json('data.url');
        $image = $url.'/image/preview';
        $link = MediaShareLink::where('ulid', $created->json('data.ulid'))->firstOrFail();
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->get($url, ['User-Agent' => 'Slackbot-LinkExpanding 1.0'])->assertOk()
            ->assertSee('<meta property="og:title" content="Trees &amp; &quot;sky&quot;">', false)
            ->assertSee('<meta property="og:image" content="'.$image.'">', false)
            ->assertSee('<meta name="twitter:card" content="summary_large_image">', false)
            ->assertDontSee('og:description')->assertDontSee('approved.jpg');
        $this->head($url)->assertOk();
        $this->assertSame(0, $link->refresh()->view_count);
        $this->assertNull($link->last_viewed_at);
        $this->get($url)->assertOk();
        $this->assertSame(1, $link->refresh()->view_count);

        $this->travel(2)->days();
        $this->get($url)->assertNotFound()->assertDontSee('og:')->assertDontSee('twitter:');
        $this->get($image)->assertNotFound();
    }

    public function test_preview_uses_the_reviewed_thumbnail_and_respects_crop_override_and_revocation(): void
    {
        config(['media.thumbnail_disk' => 'photos', 'media.photo_borders' => 'on']);
        Storage::fake('photos');
        $owner = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->create([
            'thumbnail_key' => 'working.jpg', 'reviewed_thumbnail_key' => 'approved.jpg',
            'photo_border' => ['crop' => ['x' => 0.125, 'y' => 0.1, 'width' => 0.75, 'height' => 0.8], 'aspect_ratio' => 1.5],
        ]);
        $created = app(ShareLinkService::class)->create($owner, $media, 7, includePreview: true);
        $url = '/s/'.$created['token'].'/image/preview';
        Storage::disk('photos')->put('approved.jpg', 'invalid');
        $this->get($url)->assertNotFound();
        $source = imagecreatetruecolor(80, 50);
        ob_start();
        imagepng($source);
        Storage::disk('photos')->put('approved.jpg', ob_get_clean().'private-metadata');
        $response = $this->get($url)->assertOk()->assertHeader('Content-Type', 'image/jpeg');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('private-metadata', $response->getContent());
        $this->assertSame([60, 40], array_slice(getimagesizefromstring($response->getContent()), 0, 2));
        config(['media.photo_borders' => 'detect']);
        $this->assertSame([80, 50], array_slice(getimagesizefromstring($this->get($url)->assertOk()->getContent()), 0, 2));
        config(['media.photo_borders' => 'on']);
        $media->forceFill(['photo_border_ignored_at' => now()])->save();
        $this->assertSame([80, 50], array_slice(getimagesizefromstring($this->get($url)->assertOk()->getContent()), 0, 2));

        app(ShareLinkService::class)->revoke($created['link'], $owner);
        $this->get($url)->assertNotFound();
        $this->visitAsGuest($created['token'])->assertNotFound()->assertDontSee('og:');
    }

    public function test_missing_poster_gives_only_a_neutral_title_and_never_the_original(): void
    {
        $owner = $this->sharer();
        Storage::fake('hls');
        $video = Media::factory()->for($owner)->approved()->video()->create(['title' => null]);
        $created = app(ShareLinkService::class)->create($owner, $video, 7, includePreview: true);
        $this->visitAsGuest($created['token'])->assertOk()
            ->assertSee('<meta property="og:title" content="Shared video">', false)
            ->assertDontSee('og:image')->assertDontSee('twitter:image');
        $this->get('/s/'.$created['token'].'/image/preview')->assertNotFound();
    }

    public function test_image_is_streamed_only_while_the_link_works(): void
    {
        $owner = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->create();
        Storage::fake($media->disk);
        Storage::disk($media->disk)->put($media->playbackObjectKey(), 'photo-bytes');
        $link = $this->createLink($owner, $media);

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $response = $this->get("/s/{$link['token']}/image/display");
        $response->assertOk();
        $this->assertSame('photo-bytes', $response->streamedContent());
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame('noindex, nofollow, noarchive', $response->headers->get('X-Robots-Tag'));

        $this->actingAs($owner)->deleteJson("/api/share-links/{$link['ulid']}")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get("/s/{$link['token']}/image/display")->assertNotFound();
    }

    public function test_a_photo_with_a_display_copy_is_shown_from_it_not_from_the_original(): void
    {
        $owner = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->create(['display_key' => 'uploads/displays/shared.jpg', 'reviewed_display_key' => 'uploads/reviewed-displays/shared.jpg']);
        Storage::fake($media->disk);
        Storage::fake('photos');
        config(['media.thumbnail_disk' => 'photos']);
        Storage::disk($media->disk)->put($media->playbackObjectKey(), 'original-bytes');
        Storage::disk('photos')->put('uploads/reviewed-displays/shared.jpg', 'display-bytes');
        $link = $this->createLink($owner, $media);

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $response = $this->get("/s/{$link['token']}/image/display")->assertOk();
        $this->assertSame('display-bytes', $response->streamedContent());
        $this->assertSame('image/jpeg', $response->headers->get('Content-Type'));
    }

    public function test_a_videos_original_file_is_never_served(): void
    {
        $owner = $this->sharer();
        $video = Media::factory()->for($owner)->approved()->video()->create(['disk' => 's3']);
        Storage::fake('s3');
        Storage::disk('s3')->put($video->playbackObjectKey(), 'video-bytes');
        $link = $this->createLink($owner, $video);

        $this->app['auth']->forgetGuards();
        $this->get("/s/{$link['token']}/image/display")->assertNotFound();
    }

    public function test_only_the_owner_can_opt_a_new_link_into_live_playback_and_revocation_stops_it(): void
    {
        User::factory()->admin()->create(['id' => 1]);
        $owner = $this->sharer();
        $photo = Media::factory()->for($owner)->approved()->create([
            'live_disk' => 's3', 'live_object_key' => 'clip.mov', 'live_reviewed_object_key' => 'reviewed/clip.mov',
            'live_hls_content_id' => 'clip', 'live_duration_ms' => 2200,
        ]);
        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('get')->once()->with('hls', 'by-id/clip/master.m3u8')
                ->andReturn("#EXTM3U\n720p/index.m3u8\n");
            $mock->shouldReceive('getStableViewUrl')->andReturn('https://storage.example.test/segment');
        });
        $endpoint = "/api/media/by-ulid/{$photo->ulid}/share-links";
        $options = ['expires_in_days' => 7, 'include_live' => true];
        $still = $this->createLink($owner, $photo);
        $this->visitAsGuest($still['token'])->assertOk()->assertViewHas('initialData', fn ($data) => empty($data['share']['live']));
        $this->get('/s/'.$still['token'].'/hls/master.m3u8')->assertNotFound();
        $this->actingAs($this->sharer())->postJson($endpoint, $options)->assertForbidden();
        $this->actingAs($owner)->getJson($endpoint)->assertJsonPath('meta.can_include_live', true);
        $created = $this->postJson($endpoint, $options)->assertCreated()->assertJsonPath('data.include_live', true);
        $token = basename($created->json('data.url'));
        $base = "/s/{$token}/hls";
        $this->visitAsGuest($token)->assertOk()->assertViewHas('initialData', fn ($data) => $data['share']['live']['master_url'] === $base.'/master.m3u8');
        $this->get($base.'/master.m3u8')->assertOk()->assertSee($base.'/720p/index.m3u8', false);
        $this->get($base.'/720p/seg_0.m4s')->assertRedirect('https://storage.example.test/segment');
        $this->get($base.'/scenes.json')->assertNotFound();
        $this->actingAs($owner)->deleteJson('/api/share-links/'.$created->json('data.ulid'))->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get($base.'/master.m3u8')->assertNotFound();
        $this->get($base.'/720p/seg_0.m4s')->assertNotFound();
    }

    public function test_video_plays_through_the_link_and_stops_when_revoked(): void
    {
        $owner = $this->sharer();
        $video = Media::factory()->for($owner)->approved()->video()->create(['disk' => 's3']);
        Storage::fake('hls');
        Storage::disk('hls')->put('mappings/'.$video->playbackObjectKey().'.json', json_encode(['contentId' => 'sha256:abc']));
        Storage::disk('hls')->put('by-id/sha256:abc/master.m3u8', "#EXTM3U\n720p/index.m3u8\n");
        Storage::disk('hls')->put('by-id/sha256:abc/720p/index.m3u8', "#EXTM3U\nseg_0.m4s\n");
        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getStableViewUrl')->andReturn('https://r2.example/seg_0.m4s');
        });
        $link = $this->createLink($owner, $video);

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $manifest = $this->get("/s/{$link['token']}/hls/master.m3u8");
        $manifest->assertOk();
        $manifest->assertSee("/s/{$link['token']}/hls/720p/index.m3u8", false);
        $this->assertSame('noindex, nofollow, noarchive', $manifest->headers->get('X-Robots-Tag'));
        $this->get("/s/{$link['token']}/hls/720p/seg_0.m4s")->assertRedirect('https://r2.example/seg_0.m4s');
        $this->assertDatabaseHas('media_playback_audit_logs', [
            'media_id' => $video->id,
            'user_id' => null,
            'action' => 'hls_manifest',
        ]);

        $this->actingAs($owner)->deleteJson("/api/share-links/{$link['ulid']}")->assertOk();
        $this->app['auth']->forgetGuards();
        $this->get("/s/{$link['token']}/hls/master.m3u8")->assertNotFound();
        $this->get("/s/{$link['token']}/hls/720p/seg_0.m4s")->assertNotFound();
    }

    public function test_media_page_offers_the_dialog_to_a_permitted_owner(): void
    {
        $this->mockSignedUrls();
        $owner = $this->sharer();
        $media = Media::factory()->for($owner)->approved()->create();

        $this->actingAs($owner)->getJson("/api/media/by-ulid/{$media->ulid}")
            ->assertOk()
            ->assertJsonPath('data.share_links.can_create', true)
            ->assertJsonPath('data.share_links.available', true);
    }
}
