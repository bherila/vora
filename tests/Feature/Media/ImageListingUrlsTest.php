<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\OriginalDownloadOverride;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventPresenter;
use App\Services\Library\LibraryPresenter;
use App\Services\Media\AdminMediaResponseService;
use App\Services\Media\MediaAssetResponder;
use App\Services\Media\MediaResponseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImageListingUrlsTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->admin()->create(['id' => 1, 'name' => 'Example reviewer', 'email' => 'reviewer@example.test']);
        $this->owner = User::factory()->approved()->create(['birth_date' => '1990-01-01', 'name' => 'Example uploader', 'email' => 'uploader@example.test']);
        config(['media.view_url_ttl' => 20]);
        foreach (['photos', 's3'] as $disk) {
            config(['filesystems.disks.'.$disk => [
                'driver' => 's3', 'key' => 'EXAMPLEACCESSKEY', 'secret' => 'example-secret',
                'region' => 'auto', 'bucket' => 'example-'.$disk,
                'endpoint' => 'https://storage.example.test', 'use_path_style_endpoint' => true,
            ]]);
            Storage::forgetDisk($disk);
        }
    }

    /** @param array<string, mixed> $attributes */
    private function photo(array $attributes = []): Media
    {
        $media = Media::factory()->for($this->owner)->approved()->create($attributes);
        $media->forceFill(['object_key' => 'uploads/'.$media->ulid.'.jpg', 'thumbnail_key' => 'uploads/thumbnails/'.$media->ulid.'.jpg'])->save();

        return $media;
    }

    /** @return array<string, string> */
    private function signedQuery(string $url): array
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_owner_and_admin_images_keep_the_same_url_in_a_bucket_and_change_at_its_boundary(): void
    {
        $media = $this->photo();
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_123));
        $owner = app(MediaResponseService::class)->extras($media, resolveHls: false);
        $admin = app(AdminMediaResponseService::class)->extras($media);
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_399));
        $ownerAgain = app(MediaResponseService::class)->extras($media, resolveHls: false);
        $adminAgain = app(AdminMediaResponseService::class)->extras($media);

        foreach (['url', 'thumbnail_url'] as $field) {
            self::assertNotNull($owner[$field]);
            self::assertSame($owner[$field], $ownerAgain[$field]);
            self::assertSame($admin[$field], $adminAgain[$field]);
            self::assertSame($owner[$field], $admin[$field]);
            $query = $this->signedQuery($owner[$field]);
            self::assertSame('20231114T221000Z', $query['X-Amz-Date']);
            self::assertSame('1200', $query['X-Amz-Expires']);
            self::assertSame('private, max-age=1200', $query['response-cache-control']);
        }

        $this->travelTo(Carbon::createFromTimestamp(1_700_000_400));
        $nextOwner = app(MediaResponseService::class)->extras($media, resolveHls: false);
        $nextAdmin = app(AdminMediaResponseService::class)->extras($media);
        foreach (['url', 'thumbnail_url'] as $field) {
            self::assertNotSame($owner[$field], $nextOwner[$field]);
            self::assertNotSame($admin[$field], $nextAdmin[$field]);
        }
    }

    public function test_short_owner_url_still_has_half_its_lifetime_at_the_end_of_a_bucket(): void
    {
        config(['media.view_url_ttl' => 1]);
        $media = $this->photo(['moderation_status' => 'pending']);
        // 1_700_000_010 starts a 30-second bucket; this is its final second.
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_039));
        foreach ([app(MediaResponseService::class)->extras($media), app(AdminMediaResponseService::class)->extras($media)] as $payload) {
            foreach (['url', 'thumbnail_url'] as $field) {
                self::assertNotNull($payload[$field]);
                $query = $this->signedQuery($payload[$field]);
                $signedAt = Carbon::createFromFormat('Ymd\THis\Z', $query['X-Amz-Date'], 'UTC')->getTimestamp();
                self::assertSame(1_700_000_010, $signedAt);
                self::assertSame('60', $query['X-Amz-Expires']);
                self::assertGreaterThanOrEqual(30, $signedAt + (int) $query['X-Amz-Expires'] - now()->getTimestamp());
                self::assertSame('private, max-age=60', $query['response-cache-control']);
            }
        }
    }

    public function test_video_originals_and_downloads_keep_per_request_signing(): void
    {
        $media = Media::factory()->for($this->owner)->approved()->video()->create(['thumbnail_key' => 'uploads/thumbnails/example-video.jpg']);
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_123));
        $first = app(AdminMediaResponseService::class)->extras($media);
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_124));
        $next = app(AdminMediaResponseService::class)->extras($media);
        self::assertNotNull($first['url']);
        self::assertNotNull($first['download_url']);
        self::assertNotSame($first['url'], $next['url']);
        self::assertNotSame($first['download_url'], $next['download_url']);
        self::assertSame($first['thumbnail_url'], $next['thumbnail_url']);
        self::assertArrayNotHasKey('response-cache-control', $this->signedQuery($first['url']));
    }

    public function test_visitor_listing_emits_direct_opaque_images_and_their_authorized_fallback_routes(): void
    {
        $media = $this->photo();
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_123));
        $payload = app(MediaResponseService::class)->visitorItem($media, resolveHls: false);
        self::assertStringStartsWith('https://storage.example.test/example-photos/uploads/'.$media->ulid.'.jpg?', $payload['url']);
        self::assertStringStartsWith('https://storage.example.test/example-photos/uploads/thumbnails/'.$media->ulid.'.jpg?', $payload['thumbnail_url']);
        self::assertSame('/api/media/by-ulid/'.$media->ulid.'/asset/original', $payload['url_fallback']);
        self::assertSame('/api/media/by-ulid/'.$media->ulid.'/asset/thumbnail', $payload['thumbnail_url_fallback']);
        self::assertArrayNotHasKey('object_key', $payload);
        self::assertArrayNotHasKey('original_filename', $payload);
        self::assertArrayNotHasKey('moderation_status', $payload);

        $preview = app(MediaResponseService::class)->visitorPreview($media);
        self::assertSame($payload['thumbnail_url'], $preview['thumbnail_url']);
        self::assertSame($payload['thumbnail_url_fallback'], $preview['thumbnail_url_fallback']);
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_399));
        $again = app(MediaResponseService::class)->visitorItem($media, resolveHls: false);
        self::assertSame($payload['url'], $again['url']);
        self::assertSame($payload['thumbnail_url'], $again['thumbnail_url']);
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_400));
        self::assertNotSame($payload['url'], app(MediaResponseService::class)->visitorItem($media, resolveHls: false)['url']);
    }

    public function test_listing_never_signs_legacy_or_unapproved_images_and_can_disable_direct_serving(): void
    {
        $responder = app(MediaResponseService::class);
        foreach (['pending', 'rejected'] as $state) {
            $media = $this->photo(['moderation_status' => $state]);
            $payload = $responder->visitorItem($media, resolveHls: false);
            self::assertSame('/api/media/by-ulid/'.$media->ulid.'/asset/original', $payload['url']);
            self::assertSame('/api/media/by-ulid/'.$media->ulid.'/asset/thumbnail', $payload['thumbnail_url']);
        }
        $legacy = $this->photo();
        $legacy->forceFill(['object_key' => 'uploads/123/example.jpg', 'thumbnail_key' => 'uploads/thumbnails/123/example.jpg'])->save();
        $payload = $responder->visitorItem($legacy, resolveHls: false);
        self::assertStringStartsWith('/api/media/', $payload['url']);
        self::assertStringStartsWith('/api/media/', $payload['thumbnail_url']);
        self::assertStringNotContainsString('/123/', json_encode($payload, JSON_THROW_ON_ERROR));

        config(['media.direct_assets.enabled' => false]);
        $opaque = $this->photo();
        self::assertSame('/api/media/by-ulid/'.$opaque->ulid.'/asset/original', $responder->visitorItem($opaque, resolveHls: false)['url']);
    }

    public function test_local_storage_and_video_originals_keep_application_routes(): void
    {
        Storage::fake('photos');
        $photo = $this->photo();
        self::assertSame('/api/media/by-ulid/'.$photo->ulid.'/asset/original', app(MediaResponseService::class)->visitorItem($photo, resolveHls: false)['url']);
        $video = Media::factory()->for($this->owner)->approved()->video()->create();
        $payload = app(MediaResponseService::class)->visitorItem($video, resolveHls: false);
        self::assertNull($payload['url']);
    }

    public function test_reloading_a_listing_and_its_expiry_fallback_rechecks_access(): void
    {
        $viewer = User::factory()->approved()->create(['name' => 'Example viewer', 'email' => 'viewer@example.test']);
        $photo = $this->photo(['audience' => Audience::Everyone]);
        $listing = $this->actingAs($viewer)->getJson('/api/explore')->assertOk()->assertJsonPath('data.0.ulid', $photo->ulid);
        self::assertStringStartsWith('https://storage.example.test/', $listing->json('data.0.thumbnail_url'));
        $listing->assertJsonPath('data.0.thumbnail_url_fallback', '/api/media/by-ulid/'.$photo->ulid.'/asset/thumbnail');
        $photo->forceFill(['audience' => Audience::SpecificPeople])->save();
        $this->actingAs($viewer)->getJson('/api/explore')->assertOk()->assertJsonMissing(['ulid' => $photo->ulid]);
        $this->actingAs($viewer)->get('/api/media/by-ulid/'.$photo->ulid.'/asset/original')->assertNotFound()->assertHeaderMissing('Location');
    }

    public function test_the_expiry_fallback_issues_a_fresh_signed_url(): void
    {
        $viewer = User::factory()->approved()->create(['birth_date' => '1990-01-01', 'name' => 'Example visitor', 'email' => 'visitor@example.test']);
        $photo = $this->photo();
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_123));
        $payload = app(MediaResponseService::class)->visitorItem($photo, resolveHls: false);
        // The first signature expires at 1_700_001_000.
        $this->travelTo(Carbon::createFromTimestamp(1_700_001_001));
        $response = $this->actingAs($viewer)->get($payload['url_fallback'])->assertStatus(302);
        $renewed = (string) $response->headers->get('Location');
        self::assertNotSame($payload['url'], $renewed);
        self::assertSame('20231114T223000Z', $this->signedQuery($renewed)['X-Amz-Date']);
    }

    private function eventPhoto(string $visibility): Media
    {
        $event = Event::create(['name' => 'Example Event', 'visibility' => $visibility, 'timezone' => 'UTC']);

        return $this->photo(['purpose' => MediaPurpose::Event, 'event_id' => $event->id])->load('event');
    }

    public function test_private_event_previews_remain_revocable_after_listing(): void
    {
        config(['instance.modules.events' => true]);
        $viewer = User::factory()->approved()->create();
        $photo = $this->eventPhoto('specific');
        $photo->event->members()->attach($viewer->id);
        $photo->forceFill(['mime_type' => 'image/heic'])->save();
        $payload = app(EventPresenter::class)->media($photo, $viewer);
        $preview = '/api/media/by-ulid/'.$photo->ulid.'/asset/thumbnail';
        self::assertSame($preview, $payload['url']);
        self::assertSame($preview, $payload['thumbnail_url']);
        self::assertSame(0, app(MediaAssetResponder::class)->cacheMaxAge($photo, 'thumbnail'));
        $photo->event->members()->detach($viewer->id);
        $this->actingAs($viewer)->get($preview)->assertNotFound()->assertHeaderMissing('Location');
    }

    public function test_direct_thumbnails_do_not_make_event_originals_cacheable(): void
    {
        $photo = $this->eventPhoto('everyone');
        $payload = app(MediaResponseService::class)->visitorItem($photo, resolveHls: false);
        self::assertSame('/api/media/by-ulid/'.$photo->ulid.'/asset/original', $payload['url']);
        self::assertNull($payload['url_fallback'] ?? null);
        self::assertStringStartsWith('https://storage.example.test/', $payload['thumbnail_url']);
        self::assertSame('/api/media/by-ulid/'.$photo->ulid.'/asset/thumbnail', $payload['thumbnail_url_fallback']);
    }

    public function test_event_preview_renews_the_thumbnail_when_original_downloads_are_off(): void
    {
        $viewer = User::factory()->approved()->create();
        $photo = $this->eventPhoto('everyone');
        $photo->original_download = OriginalDownloadOverride::Block;
        $payload = app(EventPresenter::class)->media($photo, $viewer);
        self::assertStringStartsWith('https://storage.example.test/', $payload['url']);
        self::assertSame($payload['thumbnail_url'], $payload['url']);
        self::assertSame('/api/media/by-ulid/'.$photo->ulid.'/asset/thumbnail', $payload['url_fallback']);
    }

    public function test_library_direct_urls_keep_the_library_fallback_after_the_original_media_is_deleted(): void
    {
        $viewer = User::factory()->approved()->create(['name' => 'Example saver', 'email' => 'saver@example.test', 'library_enabled' => true]);
        $outsider = User::factory()->approved()->create(['name' => 'Example outsider', 'email' => 'outsider@example.test', 'library_enabled' => true]);
        $photo = $this->photo();
        $saved = $viewer->libraryItems()->create(['media_id' => $photo->id, 'source' => 'saved', 'title' => 'Example saved photo']);
        $payload = app(LibraryPresenter::class)->item($saved, $viewer);
        self::assertTrue($payload['available']);
        self::assertIsArray($payload['media']);
        self::assertStringStartsWith('https://storage.example.test/', $payload['media']['url']);
        $fallback = '/api/library/items/'.$saved->ulid.'/assets/original';
        self::assertSame($fallback, $payload['media']['url_fallback']);
        $this->actingAs($outsider)->get($fallback)->assertNotFound()->assertHeaderMissing('Location');

        // A retained Library item is deliberately independent of the original
        // gallery policy. Its expiry retry must not go through the gallery.
        $photo->delete();
        $this->actingAs($viewer)->get('/api/media/by-ulid/'.$photo->ulid.'/asset/original')->assertNotFound();
        $this->actingAs($viewer)->get($fallback)->assertRedirect();
    }
}
