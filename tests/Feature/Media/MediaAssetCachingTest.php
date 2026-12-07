<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\RestrictionCapability;
use App\Models\Media;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * Approved images are privately cacheable for a short window and revalidated
 * with an ETag; a 304 is only ever sent after authorization ran again.
 */
class MediaAssetCachingTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Storage::fake('s3');
        User::factory()->admin()->create(['id' => 1]);
        $this->owner = User::factory()->approved()->create();
        $this->viewer = User::factory()->approved()->create();
    }

    private function photo(array $attributes = [], string $bytes = 'original-bytes', ?string $thumbnail = 'thumbnail-bytes'): Media
    {
        $media = Media::factory()->for($this->owner)->approved()->create($attributes + [
            'thumbnail_key' => $thumbnail === null ? null : 'uploads/thumbnails/0/'.uniqid().'.jpg',
        ]);
        Storage::disk('photos')->put($media->object_key, $bytes);
        if ($thumbnail !== null) {
            Storage::disk('photos')->put((string) $media->thumbnail_key, $thumbnail);
        }

        return $media;
    }

    private function url(Media $media, string $variant): string
    {
        return "/api/media/by-ulid/{$media->ulid}/asset/{$variant}";
    }

    public function test_approved_thumbnail_is_privately_cacheable_with_a_strong_etag(): void
    {
        $media = $this->photo();

        $response = $this->actingAs($this->viewer)->get($this->url($media, 'thumbnail'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')
            ->assertHeader('Cache-Control', 'max-age=300, private')
            ->assertHeader('Vary', 'Cookie')
            ->assertHeader('Content-Length', (string) strlen('thumbnail-bytes'));

        $this->assertSame('thumbnail-bytes', $response->streamedContent());
        $etag = (string) $response->headers->get('ETag');
        $this->assertMatchesRegularExpression('/^"[0-9a-f]{32}"$/', $etag);
        // Keyed with the app key, so it cannot confirm guesses about a legacy
        // key's user-id segment.
        config(['app.key' => 'base64:'.base64_encode(str_repeat('k', 32))]);
        $this->assertNotSame($etag, $this->actingAs($this->viewer)->get($this->url($media, 'thumbnail'))->headers->get('ETag'));

        $original = $this->actingAs($this->viewer)->get($this->url($media, 'original'))
            ->assertOk()->assertHeader('Cache-Control', 'max-age=300, private');
        $this->assertNotSame($etag, $original->headers->get('ETag'));
    }

    public function test_matching_if_none_match_answers_304_without_reading_the_object(): void
    {
        $media = $this->photo();
        $etag = (string) $this->actingAs($this->viewer)->get($this->url($media, 'thumbnail'))->headers->get('ETag');

        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('readStream')->never();
        });

        $response = $this->actingAs($this->viewer)
            ->get($this->url($media, 'thumbnail'), ['If-None-Match' => $etag])
            ->assertStatus(304)
            ->assertHeader('ETag', $etag)
            ->assertHeader('Cache-Control', 'max-age=300, private')
            ->assertHeader('Vary', 'Cookie');
        $this->assertSame('', $response->getContent());

        // Weak and list forms match too.
        $this->actingAs($this->viewer)
            ->get($this->url($media, 'thumbnail'), ['If-None-Match' => '"other", W/'.$etag])
            ->assertStatus(304);
    }

    public function test_changed_bytes_change_the_etag_and_a_stale_validator_gets_the_new_bytes(): void
    {
        $media = $this->photo();
        $etag = (string) $this->actingAs($this->viewer)->get($this->url($media, 'thumbnail'))->headers->get('ETag');

        Storage::disk('photos')->put((string) $media->thumbnail_key, 'replacement-thumbnail');

        $response = $this->actingAs($this->viewer)
            ->get($this->url($media, 'thumbnail'), ['If-None-Match' => $etag])
            ->assertOk();
        $this->assertSame('replacement-thumbnail', $response->streamedContent());
        $this->assertNotSame($etag, $response->headers->get('ETag'));
    }

    public function test_revalidation_reruns_authorization_before_any_304(): void
    {
        $media = $this->photo();
        $etag = (string) $this->actingAs($this->viewer)->get($this->url($media, 'thumbnail'))->headers->get('ETag');

        $media->update(['audience' => Audience::SpecificPeople]);
        $this->actingAs($this->viewer)
            ->get($this->url($media, 'thumbnail'), ['If-None-Match' => $etag])
            ->assertNotFound()
            ->assertHeaderMissing('ETag');

        // The validator is not viewer-specific, so a restricted account
        // presenting one it obtained elsewhere is still refused.
        $media->update(['audience' => Audience::Everyone]);
        $restricted = User::factory()->approved()->create();
        UserRestriction::factory()->for($restricted)->capability(RestrictionCapability::MediaView)->create([
            'reason' => 'Capability restricted for testing.',
        ]);
        $this->actingAs($restricted)
            ->get($this->url($media, 'thumbnail'), ['If-None-Match' => $etag])
            ->assertForbidden();
    }

    public function test_media_that_is_not_approved_stays_no_store(): void
    {
        $pending = $this->photo(['moderation_status' => 'pending']);

        $response = $this->actingAs($this->owner)->get($this->url($pending, 'thumbnail'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('ETag');
        $this->assertSame('thumbnail-bytes', $response->streamedContent());

        $this->actingAs($this->owner)->get($this->url($pending, 'thumbnail'), ['If-None-Match' => '*'])
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_video_originals_stay_no_store_and_owner_or_admin_only(): void
    {
        $video = Media::factory()->for($this->owner)->approved()->video()->create(['disk' => 's3']);
        Storage::disk('s3')->put($video->object_key, 'video-bytes');

        $this->actingAs($this->viewer)->get($this->url($video, 'original'))->assertNotFound();
        $this->actingAs($this->owner)->get($this->url($video, 'original'))
            ->assertOk()
            ->assertHeader('Content-Type', 'video/mp4')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('ETag');
    }

    public function test_a_zero_max_age_restores_no_store(): void
    {
        config(['media.asset_cache_max_age' => 0]);
        $media = $this->photo();

        $this->actingAs($this->viewer)->get($this->url($media, 'thumbnail'))
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeaderMissing('ETag');
    }

    public function test_missing_object_is_not_found(): void
    {
        $media = $this->photo();
        Storage::disk('photos')->delete((string) $media->thumbnail_key);

        $this->actingAs($this->viewer)->get($this->url($media, 'thumbnail'))->assertNotFound();
    }

    public function test_library_assets_follow_the_same_caching_rules(): void
    {
        $saver = User::factory()->approved()->create(['library_enabled' => true]);
        $outsider = User::factory()->approved()->create(['library_enabled' => true]);
        $media = $this->photo(['reviewed_object_key' => 'reviewed/photo.jpg']);
        Storage::disk('photos')->put('reviewed/photo.jpg', 'reviewed');
        $ulid = $this->actingAs($saver)->postJson('/api/library/save', ['media_ulid' => $media->ulid])
            ->assertCreated()->json('data.ulid');
        $url = "/api/library/items/{$ulid}/assets/original";

        $response = $this->actingAs($saver)->get($url)
            ->assertOk()->assertHeader('Cache-Control', 'max-age=300, private')->assertHeader('Vary', 'Cookie');
        $this->assertSame('reviewed', $response->streamedContent());
        $etag = (string) $response->headers->get('ETag');

        $this->actingAs($saver)->get($url, ['If-None-Match' => $etag])->assertStatus(304);
        $this->actingAs($outsider)->get($url, ['If-None-Match' => $etag])->assertNotFound();
    }
}
