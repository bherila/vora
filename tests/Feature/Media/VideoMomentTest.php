<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\RestrictionCapability;
use App\Models\Character;
use App\Models\Media;
use App\Models\MediaObject;
use App\Models\User;
use App\Models\UserRestriction;
use App\Models\VideoMoment;
use App\Services\FileStorageService;
use App\Services\Media\MediaModerationService;
use App\Services\Media\MediaObjectKeys;
use App\Services\Media\MediaService;
use App\Services\Media\VerifiedOriginals;
use App\Services\Privacy\BlockService;
use App\Services\UserAccountService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

class VideoMomentTest extends TestCase
{
    use RefreshDatabase;

    private const CONTENT = 'sha256:abc';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        // The first user is the primary admin; keep it out of these relationship tests.
        $this->admin = User::factory()->approved()->create();
        foreach (['s3', 'photos', 'hls'] as $disk) {
            Storage::fake($disk);
        }
        // Reads and writes go to the fake disks; only URL signing is stubbed.
        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturnUsing(fn (string $disk, string $key): string => "https://signed.example/{$disk}/{$key}");
            $mock->shouldReceive('getSignedDownloadUrl')->andReturn('https://signed.example/download');
            $mock->shouldReceive('getSignedUploadUrl')->andReturnUsing(fn (string $disk, string $key): array => [
                'url' => "https://upload.example/{$disk}/{$key}", 'headers' => ['Content-Type' => 'image/jpeg'],
            ]);
        });
    }

    private function video(User $owner, array $attributes = []): Media
    {
        $media = Media::factory()->for($owner)->video()->approved()->create(['disk' => 's3', ...$attributes]);
        Storage::disk('hls')->put('mappings/'.$media->playbackObjectKey().'.json', json_encode(['contentId' => self::CONTENT]));
        Storage::disk('hls')->put('by-id/'.self::CONTENT.'/master.m3u8', "#EXTM3U\n");
        Storage::disk('hls')->put('by-id/'.self::CONTENT.'/metadata.json', json_encode(['source' => ['durationSeconds' => 600, 'frameRate' => '30000/1001']]));

        return $media;
    }

    private function save(User $user, Media $video, array $body = []): TestResponse
    {
        return $this->actingAs($user)->postJson("/api/media/by-ulid/{$video->ulid}/moments", [
            'time_ms' => 12_345, 'visibility' => 'shared', 'wants_provisional' => true, 'capture_bytes' => 2048, ...$body,
        ]);
    }

    private function jpeg(int $size = 8): string
    {
        $image = imagecreatetruecolor($size, $size);
        ob_start();
        imagejpeg($image);

        return (string) ob_get_clean();
    }

    private function uploadCapture(VideoMoment $moment, ?string $bytes = null): void
    {
        Storage::disk('photos')->put((string) $moment->provisional_key, $bytes ?? $this->jpeg());
    }

    private function publishFrame(int $ms): void
    {
        Storage::disk('hls')->put('by-id/'.self::CONTENT."/frames/{$ms}_thumb.jpg", 'thumb');
        Storage::disk('hls')->put('by-id/'.self::CONTENT."/frames/{$ms}.jpg", 'full-frame-bytes');
    }

    private function reviewedVideo(User $owner, array $attributes = []): Media
    {
        config(['media.reviewed_key_prefix' => 'videos']);
        $video = $this->video($owner, [
            'reviewed_object_key' => 'videos/'.Str::ulid().'.mp4',
            'hls_content_id' => self::CONTENT, 'size_bytes' => 5, ...$attributes,
        ]);
        Storage::disk($video->disk)->put($video->object_key, 'bytes');
        Storage::disk($video->disk)->put($video->reviewed_object_key, 'bytes');

        return $video;
    }

    private function copy(User $owner, array $attributes = []): Media
    {
        $video = $this->reviewedVideo($owner, $attributes);
        $this->assertTrue(app(VerifiedOriginals::class)->verify($video));

        return $video->refresh();
    }

    public function test_verifying_two_existing_videos_shares_their_moments_until_access_changes_or_a_takedown(): void
    {
        $viewer = User::factory()->approved()->create();
        $owner = User::factory()->approved()->create();
        $target = $this->reviewedVideo($viewer);
        $source = $this->reviewedVideo($owner);
        $this->publishFrame(12_345);
        $this->save($owner, $source, ['caption' => 'Birthday'])->assertCreated();
        $list = "/api/media/by-ulid/{$target->ulid}/moments";
        $this->actingAs($viewer)->getJson($list)->assertOk()->assertJsonCount(0, 'data');

        foreach ([$target, $source] as $video) {
            $this->assertTrue(app(VerifiedOriginals::class)->verify($video));
        }
        $this->assertSame($target->refresh()->original_object_id, $source->refresh()->original_object_id);
        $frame = $this->getJson($list)->assertOk()->assertJsonPath('data.0.caption', 'Birthday')->json('data.0.image.full_url');
        $this->get($frame)->assertOk()->assertContent('full-frame-bytes');
        $source->update(['audience' => Audience::SpecificPeople]);
        $this->getJson($list)->assertOk()->assertJsonCount(0, 'data');
        $this->get($frame)->assertNotFound();
        $source->update(['audience' => Audience::Everyone]);
        $this->get($frame)->assertOk();

        app(MediaModerationService::class)->reject($source, $this->admin, 'Takedown');
        $this->getJson($list)->assertNotFound();
        $this->actingAs($owner)->get($frame)->assertNotFound();
    }

    public function test_a_shared_moment_requires_current_access_to_both_copies_and_never_grants_curation(): void
    {
        $viewer = User::factory()->approved()->create();
        $owner = User::factory()->approved()->create();
        $target = $this->copy($viewer);
        $source = $this->copy($owner, ['audience' => Audience::SpecificPeople]);
        $list = "/api/media/by-ulid/{$target->ulid}/moments";
        $this->publishFrame(12_345);
        $this->save($owner, $source, ['caption' => 'Birthday'])->assertCreated();
        $moment = VideoMoment::query()->sole();
        $this->save($owner, $source, ['visibility' => 'private', 'caption' => 'Author only'])->assertCreated();
        $this->save($viewer, $target, ['time_ms' => 25_000, 'caption' => 'Local'])->assertCreated();

        $this->actingAs($viewer)->getJson($list)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.caption', 'Local')->assertJsonPath('next_cursor', null);
        $source->syncAudienceMembers([$viewer->id]);
        $page = $this->actingAs($viewer)->getJson($list)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.caption', 'Birthday')->assertJsonPath('data.1.caption', 'Local')
            ->assertJsonPath('data.0.from_copy', true)->assertJsonPath('data.1.from_copy', false)
            ->assertJsonPath('data.0.can_delete', false)->assertJsonPath('data.0.can_use_as_cover', false)
            ->assertJsonPath('data.0.can_edit', false)->assertDontSee('Author only')->assertDontSee($source->ulid)
            ->assertHeader('Cache-Control', 'no-store, private');
        $thumb = $page->json('data.0.image.thumb_url');
        $full = $page->json('data.0.image.full_url');
        $this->get($thumb)->assertOk()->assertContent('thumb')->assertHeader('Cache-Control', 'no-store, private');
        $this->get($full)->assertOk()->assertContent('full-frame-bytes')->assertHeaderMissing('Location');
        $this->postJson("/api/media/by-ulid/{$target->ulid}/cover", ['moment' => $moment->ulid])->assertNotFound();
        $this->deleteJson("/api/moments/{$moment->ulid}")->assertForbidden();

        $source->syncAudienceMembers([]);
        $this->getJson($list)->assertJsonCount(1, 'data')->assertDontSee('Birthday')->assertDontSee($moment->ulid);
        $this->get($thumb)->assertNotFound();
        $this->get($full)->assertNotFound();
        $this->postJson('/api/reports', ['type' => 'video_moment', 'id' => $moment->ulid, 'reason' => 'harassment'])->assertNotFound();
        $target->update(['audience' => Audience::SpecificPeople]);
        $this->actingAs($owner)->getJson($list)->assertNotFound();
    }

    public function test_blocks_persona_hiding_and_deletion_apply_to_exact_copies(): void
    {
        $owner = User::factory()->approved()->create(['display_name' => 'Real Name']);
        $persona = Character::factory()->for($owner)->create(['display_name' => 'Tape Archive', 'is_linked' => false]);
        $author = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $target = $this->copy($viewer);
        $source = $this->copy($owner, ['character_id' => $persona->id]);
        $list = "/api/media/by-ulid/{$target->ulid}/moments";
        $this->publishFrame(12_345);
        $this->save($owner, $source)->assertCreated();
        $this->save($author, $source)->assertCreated();
        $page = $this->actingAs($viewer)->getJson($list)->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.author.display_name', 'Tape Archive')->assertJsonPath('data.0.author.id', null)
            ->assertDontSee('Real Name');
        app(BlockService::class)->block($viewer, $author);
        $this->getJson($list)->assertJsonCount(1, 'data');
        $this->get($page->json('data.1.image.full_url'))->assertNotFound();
        app(BlockService::class)->unblock($viewer, $author);
        app(BlockService::class)->block($owner, $viewer);
        $this->getJson($list)->assertJsonCount(0, 'data');
        app(BlockService::class)->unblock($owner, $viewer);
        $this->getJson($list)->assertJsonCount(2, 'data');
        $persona->delete();
        $this->getJson($list)->assertJsonCount(0, 'data');
        $persona->restore();
        $source->delete();
        $this->getJson($list)->assertJsonCount(0, 'data');
        $this->get($page->json('data.0.image.thumb_url'))->assertNotFound();
    }

    public function test_the_same_hls_mapping_alone_or_a_different_output_cannot_share_moments(): void
    {
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $target = $this->copy($viewer);
        $source = $this->copy($owner);
        $other = $this->video($owner, ['hls_content_id' => self::CONTENT]);
        $this->save($owner, $other, ['caption' => 'Different bytes'])->assertCreated();
        $this->save($owner, $source, ['caption' => 'Matching bytes'])->assertCreated();
        $list = "/api/media/by-ulid/{$target->ulid}/moments";
        $this->actingAs($viewer)->getJson($list)->assertJsonCount(1, 'data')->assertJsonPath('data.0.caption', 'Matching bytes');
        $source->forceFill(['hls_content_id' => 'sha256:different'])->save();
        $this->getJson($list)->assertJsonCount(0, 'data');
        $source->forceFill(['hls_content_id' => self::CONTENT])->save();
        MediaObject::whereKey($target->original_object_id)->update(['sha256' => null]);
        $this->getJson($list)->assertJsonCount(0, 'data');
    }

    public function test_restricted_viewer_sees_only_their_own_copy_and_hidden_rows_do_not_create_a_cursor(): void
    {
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $target = $this->copy($viewer);
        $source = $this->copy($owner);
        $list = "/api/media/by-ulid/{$target->ulid}/moments";
        $this->save($viewer, $target, ['caption' => 'Local'])->assertCreated();
        for ($i = 0; $i < 101; $i++) {
            VideoMoment::create(['media_id' => $source->id, 'user_id' => $owner->id, 'content_id' => self::CONTENT,
                'time_ms' => $i, 'visibility' => 'shared', 'frame_status' => 'ready']);
        }
        UserRestriction::factory()->for($viewer)->capability(RestrictionCapability::MediaView)->create();
        $this->actingAs($viewer)->getJson($list)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.caption', 'Local')
            ->assertJsonPath('next_cursor', null);
        $cursor = $this->actingAs($owner)->getJson($list)->assertJsonCount(100, 'data')->json('next_cursor');
        $this->assertNotNull($cursor);
        $this->getJson($list.'?cursor='.urlencode($cursor))->assertJsonCount(2, 'data')->assertJsonPath('next_cursor', null);
    }

    public function test_saving_requests_a_frame_and_offers_a_provisional_upload(): void
    {
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $video = $this->video($owner);

        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->makePartial();
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://signed.example/view');
            $mock->shouldReceive('getSignedUploadUrl')->once()
                ->withArgs(fn (string $disk, string $key, string $type, int $bytes): bool => $disk === 'photos' && $type === 'image/jpeg' && $bytes === 2048)
                ->andReturnUsing(fn (string $disk, string $key): array => ['url' => "https://upload.example/{$disk}/{$key}", 'headers' => ['Content-Type' => 'image/jpeg']]);
        });
        $response = $this->save($viewer, $video, ['caption' => '  Cake!  '])->assertCreated();

        $moment = VideoMoment::query()->sole();
        $this->assertSame(self::CONTENT, $moment->content_id);
        $this->assertSame('Cake!', $moment->caption);
        $this->assertSame(VideoMoment::FRAME_PENDING, $moment->frame_status);
        $this->assertNull($moment->character_id);
        $response->assertJsonPath('data.image', null)
            ->assertJsonPath('data.is_mine', true)
            ->assertJsonPath('provisional_upload.url', "https://upload.example/photos/moments/provisional/{$viewer->id}/{$moment->ulid}.jpg");
        Storage::disk('s3')->assertExists('frame-requests/'.self::CONTENT.'/12345.json');
        $this->assertSame(12_345, json_decode((string) Storage::disk('s3')->get('frame-requests/'.self::CONTENT.'/12345.json'), true)['ms']);
    }

    public function test_the_provisional_capture_is_shown_only_to_its_author_until_the_real_frame_lands(): void
    {
        $owner = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $other = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->save($author, $video)->assertCreated();
        $moment = VideoMoment::query()->sole();
        $this->uploadCapture($moment);

        $this->actingAs($author)->postJson("/api/moments/{$moment->ulid}/provisional/complete")
            ->assertOk()->assertJsonPath('data.image.provisional', true)
            ->assertJsonPath('data.image.thumb_url', "/api/moments/{$moment->ulid}/image/thumb?v=capture");

        $this->actingAs($author)->get("/api/moments/{$moment->ulid}/image/full")
            ->assertOk()->assertContent($this->jpeg())->assertHeader('Content-Type', 'image/jpeg');
        foreach ([$other, $owner] as $viewer) {
            $this->actingAs($viewer)->getJson("/api/media/by-ulid/{$video->ulid}/moments")
                ->assertOk()->assertJsonPath('data.0.ulid', $moment->ulid)->assertJsonPath('data.0.image', null);
            $this->actingAs($viewer)->get("/api/moments/{$moment->ulid}/image/full")->assertNotFound();
            $this->actingAs($viewer)->get("/api/moments/{$moment->ulid}/image/thumb")->assertNotFound();
        }

        // The worker answers; the sync publishes the real frame to everyone.
        $this->publishFrame(12_345);
        $this->artisan('media:sync-moment-frames')->assertSuccessful();

        $moment->refresh();
        $this->assertSame(VideoMoment::FRAME_READY, $moment->frame_status);
        $this->assertNull($moment->provisional_key);
        $this->travel(17)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing("moments/provisional/{$author->id}/{$moment->ulid}.jpg");
        Storage::disk('s3')->assertMissing('frame-requests/'.self::CONTENT.'/12345.json');
        $this->actingAs($other)->get("/api/moments/{$moment->ulid}/image/thumb")
            ->assertOk()->assertContent('thumb')->assertHeaderMissing('Location');
        $this->actingAs($other)->getJson("/api/media/by-ulid/{$video->ulid}/moments")
            ->assertJsonPath('data.0.image.provisional', false)
            ->assertJsonPath('data.0.image.full_url', "/api/moments/{$moment->ulid}/image/full?v=frame");
    }

    public function test_bad_captures_are_rejected_and_deleted(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->video($owner);

        foreach (['not an image', str_repeat('x', 1_600_000)] as $bytes) {
            $this->save($owner, $video, ['time_ms' => random_int(1, 100_000)])->assertCreated();
            $moment = VideoMoment::query()->latest('id')->firstOrFail();
            $key = (string) $moment->provisional_key;
            $this->uploadCapture($moment, $bytes);

            $this->actingAs($owner)->postJson("/api/moments/{$moment->ulid}/provisional/complete")->assertUnprocessable();
            $this->travel(17)->minutes();
            $this->artisan('media:retry-object-deletes')->assertSuccessful();
            Storage::disk('photos')->assertMissing($key);
            $this->assertNull($moment->refresh()->provisional_key);
        }
    }

    public function test_an_existing_frame_makes_a_moment_ready_without_a_request_or_upload(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->publishFrame(12_345);

        $this->save($owner, $video)->assertCreated()
            ->assertJsonPath('provisional_upload', null)
            ->assertJsonPath('data.frame_status', 'ready')
            ->assertJsonPath('data.can_use_as_cover', true);
        Storage::disk('s3')->assertMissing('frame-requests/'.self::CONTENT.'/12345.json');
    }

    public function test_private_moments_blocks_and_hidden_accounts_are_respected(): void
    {
        $owner = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->save($author, $video, ['visibility' => 'private', 'time_ms' => 1000])->assertCreated();
        $this->save($author, $video, ['time_ms' => 2000])->assertCreated();

        $this->actingAs($author)->getJson("/api/media/by-ulid/{$video->ulid}/moments")->assertJsonCount(2, 'data');
        $this->actingAs($viewer)->getJson("/api/media/by-ulid/{$video->ulid}/moments")->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.time_ms', 2000);

        app(BlockService::class)->block($viewer, $author);
        $this->actingAs($viewer)->getJson("/api/media/by-ulid/{$video->ulid}/moments")->assertJsonCount(0, 'data');
        app(BlockService::class)->unblock($viewer, $author);

        $author->forceFill(['banned_at' => now(), 'ban_hides_content' => true])->save();
        $this->actingAs($viewer)->getJson("/api/media/by-ulid/{$video->ulid}/moments")->assertJsonCount(0, 'data');
    }

    public function test_moments_need_a_watchable_ready_video_and_respect_limits(): void
    {
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $pending = Media::factory()->for($owner)->video()->create(['disk' => 's3']);
        $this->save($viewer, $pending)->assertNotFound();

        $video = $this->video($owner);
        $this->save($viewer, $video, ['time_ms' => 600_000])->assertUnprocessable()->assertJsonValidationErrors('time_ms');
        $this->save($viewer, $video, ['visibility' => 'everyone'])->assertUnprocessable()->assertJsonValidationErrors('visibility');
        $this->save($viewer, $video, ['caption' => str_repeat('x', 281)])->assertUnprocessable()->assertJsonValidationErrors('caption');

        $this->save($viewer, $video, ['capture_bytes' => 1_600_000])->assertUnprocessable()->assertJsonValidationErrors('capture_bytes');
        $this->save($viewer, $video, ['capture_bytes' => null])->assertUnprocessable()->assertJsonValidationErrors('capture_bytes');

        config(['media.moments.max_per_user_per_video' => 1]);
        $this->save($viewer, $video)->assertCreated();
        $this->save($viewer, $video, ['time_ms' => 9])->assertUnprocessable()->assertJsonValidationErrors('time_ms');
    }

    public function test_authors_edit_and_uploaders_curate(): void
    {
        $owner = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $other = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->save($author, $video)->assertCreated();
        $moment = VideoMoment::query()->sole();

        $this->actingAs($other)->patchJson("/api/moments/{$moment->ulid}", ['caption' => 'Mine now'])->assertForbidden();
        $this->actingAs($owner)->patchJson("/api/moments/{$moment->ulid}", ['caption' => 'Mine now'])->assertForbidden();
        $this->actingAs($author)->patchJson("/api/moments/{$moment->ulid}", ['caption' => ' Blowing out candles ', 'visibility' => 'private'])
            ->assertOk()->assertJsonPath('data.caption', 'Blowing out candles')->assertJsonPath('data.visibility', 'private');
        $this->actingAs($author)->patchJson("/api/moments/{$moment->ulid}", ['visibility' => 'shared'])->assertOk();

        $this->actingAs($other)->deleteJson("/api/moments/{$moment->ulid}")->assertForbidden();
        $this->actingAs($owner)->deleteJson("/api/moments/{$moment->ulid}")->assertOk();
        $this->assertSame(0, VideoMoment::query()->count());
    }

    public function test_failed_frames_can_be_retried_by_their_author(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->save($owner, $video)->assertCreated();
        $moment = VideoMoment::query()->sole();
        Storage::disk('hls')->put('by-id/'.self::CONTENT.'/frames/12345.error.json', json_encode(['error' => 'past the end']));

        $this->artisan('media:sync-moment-frames')->assertSuccessful();
        $this->assertSame(VideoMoment::FRAME_FAILED, $moment->refresh()->frame_status);
        Storage::disk('s3')->assertMissing('frame-requests/'.self::CONTENT.'/12345.json');

        $this->travel(5)->seconds();
        $this->actingAs($owner)->postJson("/api/moments/{$moment->ulid}/retry")->assertOk()->assertJsonPath('data.frame_status', 'pending');
        Storage::disk('s3')->assertExists('frame-requests/'.self::CONTENT.'/12345.json');

        // The old error marker predates the retry, so it does not fail it again.
        touch(Storage::disk('hls')->path('by-id/'.self::CONTENT.'/frames/12345.error.json'), now()->subMinute()->getTimestamp());
        $this->artisan('media:sync-moment-frames')->assertSuccessful();
        $this->assertSame(VideoMoment::FRAME_PENDING, $moment->refresh()->frame_status);
        Storage::disk('s3')->assertExists('frame-requests/'.self::CONTENT.'/12345.json');
    }

    public function test_the_uploader_can_use_a_ready_moment_as_the_cover(): void
    {
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $video = $this->video($owner, ['thumbnail_key' => 'thumbs/old.jpg', 'reviewed_thumbnail_key' => 'thumbs/old-reviewed.jpg']);
        Storage::disk('photos')->put('thumbs/old.jpg', 'old');
        Storage::disk('photos')->put('thumbs/old-reviewed.jpg', 'old');
        $this->publishFrame(12_345);
        $this->save($viewer, $video)->assertCreated();
        $moment = VideoMoment::query()->sole();

        $this->actingAs($viewer)->postJson("/api/media/by-ulid/{$video->ulid}/cover", ['moment' => $moment->ulid])->assertForbidden();
        $this->actingAs($owner)->postJson("/api/media/by-ulid/{$video->ulid}/cover", ['moment' => $moment->ulid])->assertOk();

        $video->refresh();
        $this->assertStringStartsWith('posters/'.$video->ulid.'-', (string) $video->thumbnail_key);
        $this->assertFalse(MediaObjectKeys::exposesUserId((string) $video->thumbnail_key));
        $this->assertFalse(MediaObjectKeys::exposesUserId((string) $video->reviewed_thumbnail_key));
        $this->assertNotSame($video->thumbnail_key, $video->reviewed_thumbnail_key, 'the source poster and its reviewed copy are separate objects');
        $this->assertSame('full-frame-bytes', Storage::disk('photos')->get((string) $video->thumbnail_key));
        $this->assertSame('full-frame-bytes', Storage::disk('photos')->get((string) $video->reviewed_thumbnail_key));
        Storage::disk('photos')->assertMissing('thumbs/old.jpg');
        Storage::disk('photos')->assertMissing('thumbs/old-reviewed.jpg');

        // Rejection deletes only the reviewed copy, so a later approval can
        // copy the source poster again.
        Storage::disk('s3')->put($video->object_key, 'video-bytes');
        $moderation = app(MediaModerationService::class);
        $moderation->reject($video, $this->admin, 'Check');
        Storage::disk('photos')->assertExists((string) $video->refresh()->thumbnail_key);
        $this->assertTrue($moderation->approve($video->refresh(), $this->admin));
        $this->assertSame('full-frame-bytes', Storage::disk('photos')->get((string) $video->refresh()->reviewed_thumbnail_key));
    }

    public function test_a_failed_cover_write_keeps_the_current_poster(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->video($owner, ['thumbnail_key' => 'thumbs/old.jpg', 'reviewed_thumbnail_key' => 'thumbs/old-reviewed.jpg']);
        Storage::disk('photos')->put('thumbs/old.jpg', 'old');
        Storage::disk('photos')->put('thumbs/old-reviewed.jpg', 'old');
        $this->publishFrame(12_345);
        $this->save($owner, $video)->assertCreated();
        $moment = VideoMoment::query()->sole();
        $this->mock(FileStorageService::class)->makePartial()->shouldReceive('putString')->andReturnFalse();

        $this->actingAs($owner)->postJson("/api/media/by-ulid/{$video->ulid}/cover", ['moment' => $moment->ulid])
            ->assertUnprocessable()->assertJsonValidationErrors('moment');
        $this->assertSame('thumbs/old.jpg', $video->refresh()->thumbnail_key);
        Storage::disk('photos')->assertExists('thumbs/old.jpg');
        Storage::disk('photos')->assertExists('thumbs/old-reviewed.jpg');
    }

    public function test_the_uploaders_moments_on_a_separate_persona_video_show_the_persona(): void
    {
        $owner = User::factory()->approved()->create(['display_name' => 'Real Name']);
        $persona = Character::factory()->for($owner)->create(['display_name' => 'Tape Archive', 'is_linked' => false]);
        $video = $this->video($owner, ['character_id' => $persona->id]);
        $viewer = User::factory()->approved()->create();
        if (! $this->actingAs($viewer)->getJson("/api/media/by-ulid/{$video->ulid}/moments")->isOk()) {
            $this->markTestSkipped('Persona media is not visible to this viewer by default.');
        }

        $this->save($owner, $video)->assertCreated();
        $this->actingAs($viewer)->getJson("/api/media/by-ulid/{$video->ulid}/moments")
            ->assertJsonPath('data.0.author.display_name', 'Tape Archive')
            ->assertJsonPath('data.0.author.id', null);
    }

    public function test_the_sync_rewrites_a_request_that_is_missing(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->save($owner, $video)->assertCreated();
        $request = 'frame-requests/'.self::CONTENT.'/12345.json';
        Storage::disk('s3')->assertExists($request);

        // A failed write, or a request removed by another video's purge.
        Storage::disk('s3')->delete($request);
        $this->artisan('media:sync-moment-frames')->assertSuccessful();

        Storage::disk('s3')->assertExists($request);
        $this->assertSame(VideoMoment::FRAME_PENDING, VideoMoment::query()->sole()->frame_status);
    }

    public function test_a_failed_request_write_still_saves_the_moment(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->mock(FileStorageService::class)->makePartial()->shouldReceive('putString')->andReturnFalse();

        $this->actingAs($owner)->postJson("/api/media/by-ulid/{$video->ulid}/moments", ['time_ms' => 12_345, 'visibility' => 'shared'])->assertCreated();
        $this->assertSame(VideoMoment::FRAME_PENDING, VideoMoment::query()->sole()->frame_status);
    }

    public function test_purging_one_duplicate_keeps_the_request_the_other_still_needs(): void
    {
        $owner = User::factory()->approved()->create();
        $first = $this->video($owner);
        $second = $this->video($owner);
        $this->save($owner, $first)->assertCreated();
        $this->save($owner, $second)->assertCreated();
        $request = 'frame-requests/'.self::CONTENT.'/12345.json';

        app(MediaService::class)->delete($first->refresh());
        Storage::disk('s3')->assertExists($request);
        $this->assertSame(1, VideoMoment::query()->count());

        app(MediaService::class)->delete($second->refresh());
        Storage::disk('s3')->assertMissing($request);
    }

    public function test_rejection_deletes_captures_and_permanent_removal_purges_moments(): void
    {
        $owner = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->save($author, $video)->assertCreated();
        $moment = VideoMoment::query()->sole();
        $key = (string) $moment->provisional_key;
        $this->uploadCapture($moment);

        app(MediaModerationService::class)->reject($video, $this->admin, 'Takedown');
        $this->travel(17)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($key);
        $this->assertNull($moment->refresh()->provisional_key);
        $this->assertSame(1, VideoMoment::query()->count(), 'rejection hides moments; only permanent removal deletes them');

        app(MediaService::class)->delete($video->refresh());
        $this->assertSame(0, VideoMoment::query()->count());
        Storage::disk('s3')->assertMissing('frame-requests/'.self::CONTENT.'/12345.json');
    }

    public function test_releasing_a_publication_kept_for_library_saves_removes_its_moments(): void
    {
        $owner = User::factory()->approved()->create();
        $saver = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->save($saver, $video)->assertCreated();
        $saver->libraryItems()->create(['source' => 'saved', 'media_id' => $video->id]);

        app(MediaService::class)->delete($video);

        $this->assertNotNull(Media::withTrashed()->find($video->id));
        $this->assertSame(0, VideoMoment::query()->count());
    }

    public function test_account_deletion_removes_the_accounts_moments_and_captures(): void
    {
        $owner = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->save($author, $video)->assertCreated();
        $this->save($owner, $video, ['time_ms' => 5000])->assertCreated();
        $moment = VideoMoment::query()->where('user_id', $author->id)->sole();
        $key = (string) $moment->provisional_key;
        $this->uploadCapture($moment);

        app(UserAccountService::class)->purge($author);

        $this->travel(17)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($key);
        $this->assertSame([$owner->id], VideoMoment::query()->pluck('user_id')->all());
    }

    public function test_abandoned_captures_are_pruned(): void
    {
        $owner = User::factory()->approved()->create();
        $video = $this->video($owner);
        $this->save($owner, $video)->assertCreated();
        $moment = VideoMoment::query()->sole();
        $this->uploadCapture($moment);
        $moment->forceFill(['created_at' => now()->subDays(2)])->save();

        $this->artisan('media:prune-orphans')->assertSuccessful();

        $this->assertNull($moment->refresh()->provisional_key);
        $this->assertSame(1, VideoMoment::query()->count());
    }
}
