<?php

namespace Tests\Feature\Media;

use App\Console\Commands\ResolveDerivedMedia;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\PdqImageService;
use App\Support\MediaPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Solid photo borders (MEDIA_PHOTO_BORDERS): the image-hashing worker records
 * the picture inside a flat-colour border in its mapping, and the app keeps it
 * on the row as fractions of the image.
 */
class PhotoBorderTest extends TestCase
{
    use RefreshDatabase;

    private const HASH = 'abababababababababababababababababababababababababababababababab';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('hls');
        config(['filesystems.disks.hls.bucket' => 'hls-test', 'media.photo_borders' => 'detect']);
    }

    /** @param  array<string, mixed>|null  $border */
    private function writeMapping(Media $photo, ?array $border): void
    {
        $mapping = ['pdqHash' => self::HASH, 'quality' => 90];
        if ($border !== null) {
            $mapping['border'] = $border;
        }
        Storage::disk('hls')->put('image-mappings/'.$photo->playbackObjectKey().'.json', json_encode($mapping));
    }

    /** @return array<string, mixed> */
    private function letterbox(): array
    {
        return ['detectorVersion' => 1, 'width' => 1920, 'height' => 1080, 'crop' => ['x' => 0, 'y' => 138, 'width' => 1920, 'height' => 804]];
    }

    public function test_the_border_is_read_with_the_hash(): void
    {
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create();
        $this->writeMapping($photo, $this->letterbox());

        $this->assertTrue(app(PdqImageService::class)->ensureResolved($photo));

        $fresh = $photo->fresh();
        $this->assertSame(self::HASH, $fresh->pdq_hash);
        $this->assertNotNull($fresh->photo_border_checked_at);
        $this->assertSame(['x' => 0.0, 'y' => 0.127778, 'width' => 1.0, 'height' => 0.744444, 'aspect_ratio' => 2.38806], PdqImageService::borderCrop($fresh));
    }

    public function test_borders_are_not_read_when_off(): void
    {
        config(['media.photo_borders' => 'off']);
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create();
        $this->writeMapping($photo, $this->letterbox());

        app(PdqImageService::class)->ensureResolved($photo);
        $this->assertNull($photo->fresh()->photo_border);
        $this->assertFalse(app(PdqImageService::class)->ensureBorderResolved($photo->fresh()));

        // Stored borders are not shown once turned off again either.
        $photo->forceFill(['photo_border' => ['crop' => ['x' => 0, 'y' => 0.1, 'width' => 1, 'height' => 0.8], 'aspect_ratio' => 2.0]])->saveQuietly();
        $this->assertNull(PdqImageService::borderCrop($photo->fresh()));
    }

    public function test_an_unknown_mode_counts_as_off(): void
    {
        config(['media.photo_borders' => 'yes']);
        $this->assertSame('off', PdqImageService::photoBorderMode());
        config(['media.photo_borders' => ' ON ']);
        $this->assertSame('on', PdqImageService::photoBorderMode());
    }

    public function test_hashed_photos_get_their_border_from_the_scheduled_run(): void
    {
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create(['pdq_hash' => self::HASH]);
        $this->writeMapping($photo, null);

        // Hashed before the worker measured borders: nothing yet.
        $this->artisan('media:resolve-derived')->expectsOutputToContain('photo borders: 0 read of 1 checked')->assertSuccessful();
        $this->assertNull($photo->fresh()->photo_border);

        // Not read again within the hour.
        $this->writeMapping($photo, $this->letterbox());
        $this->artisan('media:resolve-derived')->expectsOutputToContain('photo borders: 0 read of 0 checked')->assertSuccessful();

        $this->travel(PdqImageService::BORDER_RECHECK_AFTER_MINUTES + 1)->minutes();
        $this->artisan('media:resolve-derived')->expectsOutputToContain('photo borders: 1 read of 1 checked')->assertSuccessful();
        $this->assertNotNull(PdqImageService::borderCrop($photo->fresh()));

        // Known now: never picked again.
        $this->travel(PdqImageService::BORDER_RECHECK_AFTER_MINUTES + 1)->minutes();
        $this->artisan('media:resolve-derived')->expectsOutputToContain('photo borders: 0 read of 0 checked')->assertSuccessful();
    }

    public function test_the_scheduled_run_skips_borders_when_off(): void
    {
        config(['media.photo_borders' => 'off']);
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create(['pdq_hash' => self::HASH]);
        $this->writeMapping($photo, $this->letterbox());

        $this->artisan('media:resolve-derived')->expectsOutputToContain('photo borders: 0 read of 0 checked')->assertSuccessful();
        $this->assertNull($photo->fresh()->photo_border_checked_at);
    }

    public function test_a_border_that_never_appears_raises_no_alert(): void
    {
        Exceptions::fake();
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create(['pdq_hash' => self::HASH, 'created_at' => now()->subDays(2)]);
        $this->writeMapping($photo, null);

        foreach (range(1, ResolveDerivedMedia::STUCK_AFTER_ATTEMPTS + 1) as $run) {
            $this->artisan('media:resolve-derived')->assertSuccessful();
            $this->travel(PdqImageService::BORDER_RECHECK_AFTER_MINUTES + 1)->minutes();
        }

        Exceptions::assertNothingReported();
        $this->assertNull($photo->fresh()->derived_lookup_alerted_at);
        $this->assertSame(0, $photo->fresh()->derived_lookup_attempts);
    }

    public function test_no_border_and_unmeasurable_images_are_recorded_without_a_crop(): void
    {
        foreach ([
            ['detectorVersion' => 1, 'width' => 800, 'height' => 600, 'crop' => null],
            ['detectorVersion' => 1, 'crop' => null, 'error' => 'imagemagick decode failed'],
            ['detectorVersion' => 1, 'width' => 800, 'height' => 600, 'crop' => ['x' => 0, 'y' => 0, 'width' => 800, 'height' => 600]],
        ] as $border) {
            $photo = Media::factory()->for(User::factory()->approved())->approved()->create(['pdq_hash' => self::HASH]);
            $this->writeMapping($photo, $border);

            $this->assertTrue(app(PdqImageService::class)->ensureBorderResolved($photo));
            $this->assertSame(['crop' => null], $photo->fresh()->photo_border);
            $this->assertNull(PdqImageService::borderCrop($photo->fresh()));
        }
    }

    public function test_malformed_borders_are_ignored(): void
    {
        foreach ([
            'outside the image' => ['detectorVersion' => 1, 'width' => 800, 'height' => 600, 'crop' => ['x' => 0, 'y' => 100, 'width' => 800, 'height' => 600]],
            'no size' => ['detectorVersion' => 1, 'crop' => ['x' => 0, 'y' => 100, 'width' => 800, 'height' => 400]],
            'no version' => ['width' => 800, 'height' => 600, 'crop' => ['x' => 0, 'y' => 100, 'width' => 800, 'height' => 400]],
            'fractional pixels' => ['detectorVersion' => 1, 'width' => 800, 'height' => 600, 'crop' => ['x' => 0, 'y' => 0.5, 'width' => 800, 'height' => 400]],
            'empty crop' => ['detectorVersion' => 1, 'width' => 800, 'height' => 600, 'crop' => ['x' => 0, 'y' => 0, 'width' => 0, 'height' => 400]],
        ] as $case => $border) {
            $photo = Media::factory()->for(User::factory()->approved())->approved()->create(['pdq_hash' => self::HASH]);
            $this->writeMapping($photo, $border);

            $this->assertFalse(app(PdqImageService::class)->ensureBorderResolved($photo), $case);
            $this->assertNull($photo->fresh()->photo_border, $case);
        }
    }

    public function test_videos_have_no_border(): void
    {
        $video = Media::factory()->for(User::factory()->approved())->video()->approved()->create();
        $this->assertFalse(app(PdqImageService::class)->ensureBorderResolved($video));
        $this->assertNull(PdqImageService::borderCrop($video));
    }

    public function test_admins_see_the_detected_crop_and_nobody_else_does(): void
    {
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create([
            'photo_border' => ['crop' => ['x' => 0, 'y' => 0.1, 'width' => 1, 'height' => 0.8], 'aspect_ratio' => 2.0],
        ]);

        $admin = MediaPresenter::adminView($photo);
        $this->assertSame(['x' => 0.0, 'y' => 0.1, 'width' => 1.0, 'height' => 0.8, 'aspect_ratio' => 2.0], $admin['border_crop']);
        $this->assertArrayNotHasKey('border_crop', MediaPresenter::ownerView($photo));
        $this->assertArrayNotHasKey('border_crop', MediaPresenter::visitorView($photo));
        $this->assertArrayNotHasKey('photo_border', $photo->toArray());

        config(['media.photo_borders' => 'off']);
        $this->assertNull(MediaPresenter::adminView($photo)['border_crop']);
    }

    public function test_the_review_page_polls_the_border_read_with_the_hash(): void
    {
        $admin = User::factory()->admin()->create();
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create();
        $poll = fn () => $this->actingAs($admin)->getJson('/api/admin/media/processing-state?ids[]='.$photo->id)->assertOk()->json('data.0');

        $this->assertNull($poll()['border_crop']);

        // The background refresh resolves the hash and, with it, the border.
        $this->writeMapping($photo, $this->letterbox());
        app(PdqImageService::class)->ensureResolved($photo);

        $state = $poll();
        $this->assertFalse($state['pending']);
        $this->assertSame(['x' => 0, 'y' => 0.127778, 'width' => 1, 'height' => 0.744444, 'aspect_ratio' => 2.38806], $state['border_crop']);
    }
}
