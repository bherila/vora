<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\RestrictionCapability;
use App\Models\Media;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\FileStorageService;
use App\Services\Media\MediaAssetResponder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Approved images with opaque keys are redirected to a presigned storage URL
 * that is stable within a time bucket; everything else is streamed.
 */
class DirectMediaAssetTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->admin()->create(['id' => 1]);
        // Signing checks freeze to 2023; random present-day adults may be minors then.
        $this->owner = User::factory()->approved()->create(['birth_date' => '1990-01-01']);
        $this->viewer = User::factory()->approved()->create(['birth_date' => '1990-01-01']);
    }

    /** A real S3 disk with example credentials: presigning needs no network. */
    private function presigningPhotoDisk(): void
    {
        config(['filesystems.disks.photos' => [
            'driver' => 's3',
            'key' => 'EXAMPLEACCESSKEY',
            'secret' => 'example-secret',
            'region' => 'auto',
            'bucket' => 'photos-example',
            'endpoint' => 'https://storage.example.test',
            'use_path_style_endpoint' => true,
            'throw' => false,
        ]]);
        Storage::forgetDisk('photos');
    }

    private function opaquePhoto(array $attributes = []): Media
    {
        $media = Media::factory()->for($this->owner)->approved()->create($attributes);
        $media->forceFill([
            'object_key' => "uploads/{$media->ulid}.png",
            'mime_type' => 'image/png',
            'thumbnail_key' => "uploads/thumbnails/{$media->ulid}.jpg",
        ])->save();

        return $media;
    }

    private function url(Media $media, string $variant): string
    {
        return "/api/media/by-ulid/{$media->ulid}/asset/{$variant}";
    }

    /** @return array<string, string> */
    private function signedQuery(string $location): array
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_an_opaque_approved_image_redirects_to_a_bucketed_presigned_url(): void
    {
        $this->presigningPhotoDisk();
        $media = $this->opaquePhoto();
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_123));

        $response = $this->actingAs($this->viewer)->get($this->url($media, 'original'))
            ->assertStatus(302)
            ->assertHeader('Cache-Control', 'max-age=300, private');

        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith("https://storage.example.test/photos-example/uploads/{$media->ulid}.png?", $location);
        $this->assertStringNotContainsString('/'.$this->owner->id.'/', $location);
        $query = $this->signedQuery($location);
        $this->assertSame('20231114T221000Z', $query['X-Amz-Date'], 'signed at the start of the 600 s bucket');
        $this->assertSame('1200', $query['X-Amz-Expires']);
        $this->assertSame('image/png', $query['response-content-type']);
        $this->assertSame('inline', $query['response-content-disposition']);
        $this->assertSame('private, max-age=1200', $query['response-cache-control']);

        // Same bucket, same URL: the browser reuses the image it cached.
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_399));
        $this->assertSame($location, $this->actingAs($this->viewer)->get($this->url($media, 'original'))->headers->get('Location'));

        $this->travelTo(Carbon::createFromTimestamp(1_700_000_400));
        $next = (string) $this->actingAs($this->viewer)->get($this->url($media, 'original'))->headers->get('Location');
        $this->assertNotSame($location, $next);
        $this->assertSame('20231114T222000Z', $this->signedQuery($next)['X-Amz-Date']);

        $thumbnail = (string) $this->actingAs($this->viewer)->get($this->url($media, 'thumbnail'))
            ->assertStatus(302)->headers->get('Location');
        $this->assertStringContainsString("/uploads/thumbnails/{$media->ulid}.jpg?", $thumbnail);
        $this->assertSame('image/jpeg', $this->signedQuery($thumbnail)['response-content-type']);
    }

    public function test_authorization_and_restrictions_run_before_any_redirect(): void
    {
        $this->presigningPhotoDisk();
        $hidden = $this->opaquePhoto(['audience' => Audience::SpecificPeople]);

        $this->actingAs($this->viewer)->get($this->url($hidden, 'original'))
            ->assertNotFound()->assertHeaderMissing('Location');

        $visible = $this->opaquePhoto();
        $restricted = User::factory()->approved()->create();
        UserRestriction::factory()->for($restricted)->capability(RestrictionCapability::MediaView)->create([
            'reason' => 'Capability restricted for testing.',
        ]);
        $this->actingAs($restricted)->get($this->url($visible, 'thumbnail'))
            ->assertForbidden()->assertHeaderMissing('Location');
    }

    /**
     * @param  callable(MockInterface): void  $expectations
     */
    private function storageThatCouldPresign(callable $expectations): void
    {
        Storage::fake('photos');
        Storage::fake('s3');
        $this->partialMock(FileStorageService::class, function (MockInterface $mock) use ($expectations): void {
            $mock->shouldReceive('providesDirectUrls')->andReturn(true);
            $expectations($mock);
        });
    }

    public function test_legacy_keys_pending_media_and_video_originals_are_streamed(): void
    {
        $this->storageThatCouldPresign(function (MockInterface $mock): void {
            $mock->shouldReceive('getStableViewUrl')->never();
        });
        $legacy = Media::factory()->for($this->owner)->approved()->create(['object_key' => "uploads/{$this->owner->id}/legacy.jpg"]);
        Storage::disk('photos')->put($legacy->object_key, 'legacy');
        $pending = $this->opaquePhoto(['moderation_status' => 'pending']);
        Storage::disk('photos')->put($pending->object_key, 'pending');
        $video = Media::factory()->for($this->owner)->approved()->video()->create(['disk' => 's3']);
        $video->forceFill(['object_key' => "uploads/{$video->ulid}.mp4"])->save();
        Storage::disk('s3')->put($video->object_key, 'video');

        $this->assertSame('legacy', $this->actingAs($this->viewer)->get($this->url($legacy, 'original'))
            ->assertOk()->assertHeader('Cache-Control', 'max-age=300, private')->streamedContent());
        $this->assertSame('pending', $this->actingAs($this->owner)->get($this->url($pending, 'original'))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->streamedContent());
        $this->assertSame('video', $this->actingAs($this->owner)->get($this->url($video, 'original'))
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->streamedContent());
    }

    public function test_direct_serving_can_be_turned_off(): void
    {
        config(['media.direct_assets.enabled' => false]);
        $this->storageThatCouldPresign(function (MockInterface $mock): void {
            $mock->shouldReceive('getStableViewUrl')->never();
        });
        $media = $this->opaquePhoto();
        Storage::disk('photos')->put($media->object_key, 'bytes');

        $this->actingAs($this->viewer)->get($this->url($media, 'original'))->assertOk();
    }

    public function test_library_assets_redirect_by_the_same_rule(): void
    {
        $this->storageThatCouldPresign(function (MockInterface $mock): void {
            // The save response signs the original and thumbnail; the explicit
            // authorized fallback below signs the requested original again.
            $mock->shouldReceive('getStableViewUrl')->times(3)
                ->withArgs(fn (string $disk, string $key): bool => $disk === 'photos' && ! str_contains($key, '/'.$this->owner->id.'/'))
                ->andReturn('https://storage.example.test/signed');
        });
        $saver = User::factory()->approved()->create(['library_enabled' => true]);
        $outsider = User::factory()->approved()->create(['library_enabled' => true]);
        $media = $this->opaquePhoto();
        $media->forceFill(['reviewed_object_key' => "uploads/reviewed/{$media->ulid}.png"])->save();
        Storage::disk('photos')->put((string) $media->reviewed_object_key, 'reviewed');
        $ulid = $this->actingAs($saver)->postJson('/api/library/save', ['media_ulid' => $media->ulid])->assertCreated()->json('data.ulid');

        $this->actingAs($outsider)->get("/api/library/items/{$ulid}/assets/original")->assertNotFound();
        $this->actingAs($saver)->get("/api/library/items/{$ulid}/assets/original")
            ->assertRedirect('https://storage.example.test/signed')
            ->assertHeader('Cache-Control', 'max-age=300, private');
    }

    public function test_url_timing_keeps_a_cached_redirect_inside_the_url_lifetime(): void
    {
        $this->assertSame(
            ['signed_at' => 1_699_999_800, 'expires_at' => 1_700_001_000, 'redirect_max_age' => 300, 'image_max_age' => 1200],
            MediaAssetResponder::directUrlTiming(1_700_000_123),
        );

        // A bucket longer than half the lifetime is shortened, and the redirect
        // is never cached past the shortest life a URL can have left.
        config(['media.direct_assets' => ['enabled' => true, 'url_ttl' => 600, 'url_bucket' => 3600, 'redirect_max_age' => 3600]]);
        $timing = MediaAssetResponder::directUrlTiming(1_700_000_123);
        $this->assertSame(1_700_000_100, $timing['signed_at']);
        $this->assertSame(1_700_000_700, $timing['expires_at']);
        $this->assertSame(300, $timing['redirect_max_age']);

        config(['media.direct_assets.redirect_max_age' => 0]);
        $this->assertSame(0, MediaAssetResponder::directUrlTiming(1)['redirect_max_age']);
    }
}
