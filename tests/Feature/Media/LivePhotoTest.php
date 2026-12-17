<?php

namespace Tests\Feature\Media;

use App\Enums\ModerationStatus;
use App\Jobs\PrepareVideoForReview;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\AccountStorageUsage;
use App\Services\Media\MediaModerationService;
use App\Services\Media\MediaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;
use Tests\Unit\Support\LivePhotoTest as Bytes;
use ZipArchive;

/**
 * An Apple Live Photo uploads as one item: the still is the photo row and its
 * clip a companion object on it, verified at completion, reviewed, played,
 * downloaded, counted and deleted together.
 */
class LivePhotoTest extends TestCase
{
    use RefreshDatabase;

    private const ID = '0A1B2C3D-1111-2222-3333-444455556666';

    private const OTHER = 'FFFFFFFF-1111-2222-3333-444455556666';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.library' => true, 'filesystems.disks.hls.bucket' => 'hls-test']);
        Notification::fake();
        foreach (['photos', 's3', 'hls'] as $disk) {
            Storage::fake($disk);
        }
        config(['filesystems.disks.photos.bucket' => 'photos-test']);
        $this->admin = User::factory()->admin()->create(['id' => 100]);
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturnUsing(fn (string $disk, string $key) => ['url' => 'https://example.test/'.$disk.'/'.$key, 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://example.test/view');
            $mock->shouldReceive('getStableViewUrl')->andReturn('https://example.test/segment');
        });
    }

    private function event(User ...$members): Event
    {
        $event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $event->members()->attach(array_map(fn (User $user) => $user->id, $members));

        return $event;
    }

    /**
     * Reserve, upload both halves and complete, as the browser does.
     *
     * @param  array<string, mixed>  $clip
     */
    private function upload(User $owner, Event $event, string $still, string $movie, array $clip = []): Media
    {
        $response = $this->actingAs($owner)->postJson('/api/events/'.$event->ulid.'/uploads', [
            'type' => 'photo', 'filename' => 'IMG_0001.JPG', 'content_type' => 'image/jpeg', 'size' => strlen($still),
            'file_hash' => hash('sha256', $still),
            'live_clip' => ['filename' => 'IMG_0001.MOV', 'content_type' => 'video/quicktime', 'size' => strlen($movie), 'content_id' => self::ID, ...$clip],
        ])->assertCreated();
        $media = Media::findOrFail($response->json('data.id'));
        $this->assertStringEndsWith($media->live_object_key, (string) $response->json('live_upload_url'));
        Storage::disk($media->disk)->put($media->object_key, $still);
        Storage::disk((string) $media->live_disk)->put((string) $media->live_object_key, $movie);
        $this->postJson('/api/media/'.$media->id.'/complete')->assertOk();

        return $media->refresh();
    }

    public function test_library_saves_both_halves_and_plays_only_through_the_saved_item(): void
    {
        $owner = User::factory()->approved()->create();
        $saver = User::factory()->approved()->create(['library_enabled' => true]);
        $other = User::factory()->approved()->create(['library_enabled' => true]);
        $still = Bytes::still(self::ID);
        $movie = Bytes::clip(self::ID, 2.4);
        $media = $this->upload($owner, $this->event($owner, $saver), $still, $movie);
        $this->artisan('media:prepare-videos-for-review')->assertSuccessful();
        $media->refresh();
        Storage::disk('hls')->put('mappings/'.$media->live_reviewed_object_key.'.json', json_encode(['contentId' => 'library-clip']));
        Storage::disk('hls')->put('by-id/library-clip/master.m3u8', "#EXTM3U\n360p/index.m3u8\n");
        $this->travel(5)->minutes();
        $this->actingAs($owner)->getJson('/api/events/media/'.$media->ulid)->assertOk();
        $this->assertTrue(app(MediaModerationService::class)->approve($media->refresh(), $this->admin));

        $ulid = $this->actingAs($saver)->postJson('/api/library/save', ['media_ulid' => $media->ulid])->assertCreated()->json('data.ulid');
        $this->assertSame(strlen($still) + strlen($movie), app(AccountStorageUsage::class)->forUser($saver)['saved_bytes']);
        $item = '/api/library/items/'.$ulid;
        $master = $item.'/live/master.m3u8';
        $this->getJson($item)->assertOk()->assertJsonPath('data.media.live.master_url', $master)
            ->assertJsonPath('data.media.live.duration_ms', 2400);
        $this->get($master)->assertOk()->assertSee($item.'/live/360p/index.m3u8', false)->assertDontSee('/api/media/');
        $this->get($item.'/live/360p/seg_0.m4s')->assertRedirect('https://example.test/segment');
        $this->get($item.'/hls/master.m3u8')->assertNotFound();
        $this->get($item.'/live/scenes.json')->assertNotFound();
        $zip = $this->get($item.'/download')->assertOk();
        $this->assertSame(['media-'.$media->ulid.'.jpg' => $still, 'media-'.$media->ulid.'.MOV' => $movie], $this->zipEntries($zip->streamedContent()));
        $this->actingAs($other)->getJson($master)->assertNotFound();
        $this->actingAs($saver)->deleteJson($item)->assertOk();
        $this->getJson($master)->assertNotFound();
    }

    public function test_a_pair_becomes_one_reviewed_playable_item(): void
    {
        $owner = User::factory()->approved()->create();
        $event = $this->event($owner);
        $still = Bytes::still(self::ID);
        $movie = Bytes::clip(self::ID, 2.4);

        $this->actingAs($owner)->postJson('/api/events/'.$event->ulid.'/uploads', [
            'type' => 'photo', 'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size' => 10,
            'live_clip' => ['filename' => 'a.mov', 'content_type' => 'video/quicktime', 'size' => 10],
        ])->assertCreated();
        $this->assertSame(20, Media::query()->latest('id')->value('multipart_expected_size_bytes'), 'the reservation holds both halves');
        Media::query()->forceDelete();

        config(['media.transcode_exclude_prefix' => 'transcode-exclusions']);
        $media = $this->upload($owner, $event, $still, $movie);
        $this->assertTrue($media->hasLiveClip());
        $marker = 'transcode-exclusions/'.$media->live_object_key.'.json';
        Storage::disk('s3')->assertExists($marker);
        $this->assertSame('s3', $media->live_disk);
        $this->assertSame([strlen($movie), 2400, self::ID], [$media->live_size_bytes, $media->live_duration_ms, $media->live_content_id]);
        $this->assertSame(strlen($still) + strlen($movie), app(AccountStorageUsage::class)->forUser($owner)['active_bytes']);

        // Reviewed and transcoded from the clip's own copy, before approval.
        $this->artisan('media:prepare-videos-for-review')->assertSuccessful();
        $media->refresh();
        $this->assertNotNull($media->live_reviewed_object_key);
        $this->assertNull($media->reviewed_object_key, 'the still is copied on approval, like any photo');
        Storage::disk('s3')->assertExists($media->live_reviewed_object_key);

        $this->actingAs($owner)->getJson('/api/events/media/'.$media->ulid)->assertOk()
            ->assertJsonPath('data.live.status', 'processing')->assertJsonPath('data.live.duration_ms', 2400);
        Storage::disk('hls')->put('mappings/'.$media->live_reviewed_object_key.'.json', json_encode(['contentId' => 'sha256:live']));
        Storage::disk('hls')->put('by-id/sha256:live/master.m3u8', "#EXTM3U\n#EXT-X-STREAM-INF:BANDWIDTH=1\n360p/index.m3u8\n");
        $this->travel(5)->minutes();
        $master = $this->actingAs($owner)->getJson('/api/events/media/'.$media->ulid)->assertOk()->json('data.live.master_url');
        $this->assertSame('/api/media/'.$media->id.'/live/master.m3u8', $master);
        $this->get($master)->assertOk()->assertSee('/api/media/'.$media->id.'/live/360p/index.m3u8', false);
        $this->get('/api/media/'.$media->id.'/live/360p/seg_0.m4s')->assertRedirect('https://example.test/segment');

        $this->assertTrue(app(MediaModerationService::class)->approve($media->refresh(), $this->admin));
        $this->assertSame(ModerationStatus::Approved, $media->refresh()->moderation_status);
        $this->assertSame('sha256:live', $media->live_hls_content_id, 'approval publishes the copy the reviewer played');

        // A guest sees it as one item, with both files in its download.
        $guest = User::factory()->approved()->create();
        $event->members()->attach($guest->id);
        $listing = $this->actingAs($guest)->getJson('/api/events/media?event_ulid='.$event->ulid)->assertOk();
        $listing->assertJsonCount(1, 'data')->assertJsonPath('data.0.live.status', 'ready');
        $zip = $this->get('/api/events/media/'.$media->ulid.'/download')->assertOk();
        $this->assertSame(['media-'.$media->ulid.'.jpg' => $still, 'media-'.$media->ulid.'.MOV' => $movie], $this->zipEntries($zip->streamedContent()));

        // Byte-identical re-upload is a duplicate of the item.
        $this->actingAs($owner)->postJson('/api/events/'.$event->ulid.'/uploads', [
            'type' => 'photo', 'filename' => 'again.jpg', 'content_type' => 'image/jpeg', 'size' => strlen($still), 'file_hash' => hash('sha256', $still),
            'live_clip' => ['filename' => 'again.mov', 'content_type' => 'video/quicktime', 'size' => strlen($movie)],
        ])->assertStatus(409);

        // Deleting the item removes both halves and their reviewed copies.
        $keys = [$media->live_object_key, $media->live_reviewed_object_key];
        app(MediaService::class)->delete($media->refresh());
        $this->travel(32)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        foreach ([...$keys, $marker] as $key) {
            Storage::disk('s3')->assertMissing($key);
        }
    }

    public function test_a_clip_that_is_not_the_stills_motion_is_dropped_and_the_photo_kept(): void
    {
        $owner = User::factory()->approved()->create();
        $event = $this->event($owner);

        $mismatch = $this->upload($owner, $event, Bytes::still(self::ID), Bytes::clip(self::OTHER, 2));
        $long = $this->upload($owner, $event, Bytes::still(self::ID).'b', Bytes::clip(self::ID, 12));
        $notMovie = $this->upload($owner, $event, Bytes::still(self::ID).'c', 'not a movie');
        // A claim that neither half carries is the client's invention.
        $unbacked = $this->upload($owner, $event, 'a still without a MakerNote', Bytes::clip(null, 2));

        // Paired by name, as the browser does it: the clip carries no
        // identifier, and the browser claims the still's.
        $byName = $this->upload($owner, $event, Bytes::still(self::ID).'d', Bytes::clip(null, 2));
        // The same with no claim at all: the still still supplies it.
        $unclaimed = $this->upload($owner, $event, Bytes::still(self::ID).'e', Bytes::clip(null, 2), ['content_id' => null]);

        foreach ([$mismatch, $long, $notMovie, $unbacked] as $media) {
            $this->assertTrue($media->isReady());
            $this->assertFalse($media->hasLiveClip());
            $this->assertNull($media->live_size_bytes);
        }
        $this->travel(32)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        $kept = array_filter(Storage::disk('s3')->allFiles(), fn (string $key): bool => ! str_contains($key, $byName->ulid) && ! str_contains($key, $unclaimed->ulid));
        $this->assertSame([], array_values($kept), 'refused clips are deleted');
        foreach ([$byName, $unclaimed] as $media) {
            $this->assertTrue($media->hasLiveClip());
            $this->assertSame(self::ID, $media->live_content_id, 'the still supplies the identifier');
        }
    }

    public function test_a_reviewer_cannot_approve_a_clip_before_its_review_copy_exists(): void
    {
        $owner = User::factory()->approved()->create();
        // The review-copy job has not run yet.
        Bus::fake([PrepareVideoForReview::class]);
        $media = $this->upload($owner, $this->event($owner), Bytes::still(self::ID), Bytes::clip(self::ID, 2));
        Bus::assertDispatched(PrepareVideoForReview::class);

        // Held back from the queue like a video, and counted as being prepared.
        $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk()
            ->assertJsonCount(0, 'data')->assertJsonPath('preparing_videos', 1);
        $this->postJson("/api/admin/media/{$media->id}/moderate", ['action' => 'approve'])
            ->assertStatus(409)->assertJsonPath('code', 'review_copy_pending');
        $this->assertTrue($media->refresh()->isPendingReview());
        $this->assertNull($media->live_reviewed_object_key, 'approval did not make an unseen copy');

        $this->artisan('media:prepare-videos-for-review')->assertSuccessful();
        $version = $this->getJson('/api/admin/media?status=pending')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('preparing_videos', 0)->json('data.0.review_version');
        $this->postJson("/api/admin/media/{$media->id}/moderate", ['action' => 'approve', 'review_version' => $version])->assertOk();
        $this->assertSame(ModerationStatus::Approved, $media->refresh()->moderation_status);
    }

    public function test_the_scheduled_resolver_makes_a_clip_playable_for_its_reviewer(): void
    {
        $owner = User::factory()->approved()->create();
        $media = $this->upload($owner, $this->event($owner), Bytes::still(self::ID), Bytes::clip(self::ID, 2));
        $this->artisan('media:prepare-videos-for-review')->assertSuccessful();
        $media->refresh();
        Storage::disk('hls')->put('mappings/'.$media->live_reviewed_object_key.'.json', json_encode(['contentId' => 'sha256:live']));

        // Nobody has opened the item: the review queue reads stored state only.
        $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk()
            ->assertJsonPath('data.0.live.status', 'processing');

        $this->artisan('media:resolve-derived')->expectsOutputToContain('live clips: 1 resolved of 1 checked')->assertSuccessful();

        $this->assertSame('sha256:live', $media->refresh()->live_hls_content_id);
        $this->actingAs($this->admin)->getJson('/api/admin/media?status=pending')->assertOk()
            ->assertJsonPath('data.0.live.status', 'ready')
            ->assertJsonPath('data.0.live.master_url', '/api/media/'.$media->id.'/live/master.m3u8');
        $this->artisan('media:resolve-derived')->expectsOutputToContain('live clips: 0 resolved of 0 checked')->assertSuccessful();
    }

    public function test_the_request_only_accepts_a_short_quicktime_clip_on_a_photo(): void
    {
        $owner = User::factory()->approved()->create();
        $url = '/api/events/'.$this->event($owner)->ulid.'/uploads';
        $clip = ['filename' => 'a.mov', 'content_type' => 'video/quicktime', 'size' => 10];
        $this->actingAs($owner);
        $this->postJson($url, ['type' => 'video', 'filename' => 'v.mov', 'content_type' => 'video/quicktime', 'size' => 10, 'live_clip' => $clip])
            ->assertUnprocessable()->assertJsonValidationErrors('live_clip');
        $this->postJson($url, ['type' => 'photo', 'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size' => 10, 'live_clip' => [...$clip, 'content_type' => 'video/mp4']])
            ->assertUnprocessable()->assertJsonValidationErrors('live_clip.content_type');
        $this->postJson($url, ['type' => 'photo', 'filename' => 'a.jpg', 'content_type' => 'image/jpeg', 'size' => 10, 'live_clip' => [...$clip, 'size' => 64 * 1024 * 1024]])
            ->assertUnprocessable()->assertJsonValidationErrors('live_clip.size');
    }

    public function test_rejection_withdraws_the_clips_rendition_and_review_copy(): void
    {
        $owner = User::factory()->approved()->create();
        $media = $this->upload($owner, $this->event($owner), Bytes::still(self::ID), Bytes::clip(self::ID, 2));
        $this->artisan('media:prepare-videos-for-review')->assertSuccessful();
        $media->refresh()->forceFill(['live_hls_content_id' => 'sha256:live'])->save();
        $reviewed = (string) $media->live_reviewed_object_key;

        app(MediaModerationService::class)->reject($media, $this->admin, 'No');

        $media->refresh();
        $this->assertNull($media->live_hls_content_id);
        $this->assertNull($media->live_reviewed_object_key);
        Storage::disk('s3')->assertMissing($reviewed);
        $this->actingAs($owner)->get('/api/media/'.$media->id.'/live/master.m3u8')->assertNotFound();
    }

    /** @return array<string, string> */
    private function zipEntries(string $bytes): array
    {
        $path = tempnam(sys_get_temp_dir(), 'live');
        file_put_contents($path, $bytes);
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entries[(string) $zip->getNameIndex($i)] = (string) $zip->getFromIndex($i);
        }
        $zip->close();
        unlink($path);

        return $entries;
    }
}
