<?php

namespace Tests\Feature\Media;

use App\Console\Commands\ResolveDerivedMedia;
use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Models\Character;
use App\Models\Event;
use App\Models\Favorite;
use App\Models\LibraryItem;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Library\LibraryPresenter;
use App\Services\Media\MediaResponseService;
use App\Services\Media\PdqImageService;
use App\Support\MediaPresenter;
use App\Support\UserPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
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

    /** The worker's PDQ hash of the picture inside the border. */
    private const PICTURE_HASH = 'cdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcdcd';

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
        return ['detectorVersion' => 1, 'width' => 1920, 'height' => 1080, 'crop' => ['x' => 0, 'y' => 138, 'width' => 1920, 'height' => 804], 'pdqHash' => self::PICTURE_HASH, 'quality' => 100];
    }

    /**
     * A letterbox measured before the worker hashed the picture inside it.
     *
     * @return array<string, mixed>
     */
    private function unhashedLetterbox(): array
    {
        return array_diff_key($this->letterbox(), ['pdqHash' => true, 'quality' => true]);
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
        $this->assertSame(0.744444, $fresh->photo_border_kept);
        $this->assertArrayNotHasKey('photo_border_kept', $fresh->toArray());
    }

    public function test_the_picture_hash_is_read_with_the_border(): void
    {
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create();
        $this->writeMapping($photo, $this->letterbox());

        app(PdqImageService::class)->ensureResolved($photo);

        $fresh = $photo->fresh();
        $this->assertSame(self::PICTURE_HASH, $fresh->border_pdq_hash);
        $this->assertFalse($fresh->border_pdq_pending);
        $this->assertSame([self::HASH, self::PICTURE_HASH], $fresh->pdqHashes());
    }

    public function test_a_border_without_a_picture_hash_is_read_again_until_it_has_one(): void
    {
        $owner = User::factory()->approved()->create();
        // The same picture, uploaded without its border earlier.
        $original = Media::factory()->for($owner)->approved()->create(['pdq_hash' => self::PICTURE_HASH, 'photo_border' => ['crop' => null]]);
        $photo = Media::factory()->for($owner)->approved()->create();
        $this->writeMapping($photo, $this->unhashedLetterbox());

        app(PdqImageService::class)->ensureResolved($photo);
        $fresh = $photo->fresh();
        $this->assertNotNull(PdqImageService::borderCrop($fresh));
        $this->assertNull($fresh->border_pdq_hash);
        $this->assertTrue($fresh->border_pdq_pending);
        $this->assertNull($fresh->duplicate_of_media_id);

        // Not read again within the hour.
        $this->writeMapping($photo, $this->letterbox());
        $this->artisan('media:resolve-derived')->expectsOutputToContain('photo borders: 0 read of 0 checked')->assertSuccessful();

        $this->travel(PdqImageService::BORDER_RECHECK_AFTER_MINUTES + 1)->minutes();
        $this->artisan('media:resolve-derived')->expectsOutputToContain('photo borders: 1 read of 1 checked')->assertSuccessful();
        $fresh = $photo->fresh();
        $this->assertSame(self::PICTURE_HASH, $fresh->border_pdq_hash);
        $this->assertFalse($fresh->border_pdq_pending);
        // The picture hash finds the borderless upload.
        $this->assertSame($original->id, $fresh->duplicate_of_media_id);

        $this->travel(PdqImageService::BORDER_RECHECK_AFTER_MINUTES + 1)->minutes();
        $this->artisan('media:resolve-derived')->expectsOutputToContain('photo borders: 0 read of 0 checked')->assertSuccessful();
    }

    public function test_a_picture_the_worker_could_not_hash_is_not_read_again(): void
    {
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create();
        $this->writeMapping($photo, $this->unhashedLetterbox() + ['pdqError' => 'pdq: exit status 1']);

        app(PdqImageService::class)->ensureResolved($photo);

        $fresh = $photo->fresh();
        $this->assertNotNull(PdqImageService::borderCrop($fresh));
        $this->assertNull($fresh->border_pdq_hash);
        $this->assertFalse($fresh->border_pdq_pending);
        $this->assertSame([self::HASH], $fresh->pdqHashes());
    }

    public function test_photos_without_a_border_wait_for_no_picture_hash(): void
    {
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create();
        $this->writeMapping($photo, ['detectorVersion' => 1, 'width' => 1920, 'height' => 1080, 'crop' => null]);

        app(PdqImageService::class)->ensureResolved($photo);

        $this->assertFalse($photo->fresh()->border_pdq_pending);
        $this->assertNull($photo->fresh()->border_pdq_hash);
    }

    public function test_borders_read_before_picture_hashes_wait_for_one(): void
    {
        $migration = require database_path('migrations/2026_12_10_020000_add_border_pdq_hash_to_media.php');
        $migration->down();
        $owner = User::factory()->approved()->create();
        $cropped = Media::factory()->for($owner)->approved()->create(['photo_border' => ['crop' => ['x' => 0, 'y' => 0.1, 'width' => 1, 'height' => 0.8], 'aspect_ratio' => 2.0]]);
        $whole = Media::factory()->for($owner)->approved()->create(['photo_border' => ['crop' => null]]);
        $unmeasured = Media::factory()->for($owner)->approved()->create();

        $migration->up();

        $this->assertTrue($cropped->fresh()->border_pdq_pending);
        $this->assertFalse($whole->fresh()->border_pdq_pending);
        $this->assertFalse($unmeasured->fresh()->border_pdq_pending);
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
            [['detectorVersion' => 1, 'width' => 800, 'height' => 600, 'crop' => null], ['crop' => null]],
            // Kept apart so the border report can count it.
            [['detectorVersion' => 1, 'crop' => null, 'error' => 'imagemagick decode failed'], ['crop' => null, 'failed' => true]],
            [['detectorVersion' => 1, 'width' => 800, 'height' => 600, 'crop' => ['x' => 0, 'y' => 0, 'width' => 800, 'height' => 600]], ['crop' => null]],
        ] as [$border, $stored]) {
            $photo = Media::factory()->for(User::factory()->approved())->approved()->create(['pdq_hash' => self::HASH]);
            $this->writeMapping($photo, $border);

            $this->assertTrue(app(PdqImageService::class)->ensureBorderResolved($photo));
            $this->assertSame($stored, $photo->fresh()->photo_border);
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
            'narrow crop' => ['detectorVersion' => 1, 'width' => 800, 'height' => 600, 'crop' => ['x' => 0, 'y' => 0, 'width' => 12, 'height' => 60]],
            'tall crop' => ['detectorVersion' => 1, 'width' => 800, 'height' => 600, 'crop' => ['x' => 0, 'y' => 0, 'width' => 45, 'height' => 600]],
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

    public function test_photos_without_a_border_keep_nothing_to_sort_by(): void
    {
        $photo = Media::factory()->for(User::factory()->approved())->approved()->create();
        $this->writeMapping($photo, ['detectorVersion' => 1, 'width' => 1920, 'height' => 1080, 'crop' => null]);

        app(PdqImageService::class)->ensureResolved($photo);

        $this->assertNull($photo->fresh()->photo_border_kept);
    }

    public function test_borders_read_before_the_kept_share_get_one(): void
    {
        $migration = require database_path('migrations/2026_12_11_010000_add_photo_border_kept_to_media.php');
        $migration->down();
        $owner = User::factory()->approved()->create();
        $cropped = Media::factory()->for($owner)->approved()->create(['photo_border' => ['crop' => ['x' => 0, 'y' => 0.1, 'width' => 1, 'height' => 0.8], 'aspect_ratio' => 2.0]]);
        $whole = Media::factory()->for($owner)->approved()->create(['photo_border' => ['crop' => null]]);

        $migration->up();

        $this->assertSame(0.8, $cropped->fresh()->photo_border_kept);
        $this->assertNull($whole->fresh()->photo_border_kept);
    }

    private function fakeStorage(): void
    {
        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example/view');
            $mock->shouldReceive('getSignedDownloadUrl')->andReturn('https://storage.example/download');
            $mock->shouldReceive('get')->andReturn(null);
        });
    }

    /** @param  array<string, mixed>  $attributes */
    private function bordered(float $kept, array $attributes = []): Media
    {
        return Media::factory()->for(User::factory()->approved())->approved()->create($attributes + [
            'photo_border' => ['crop' => ['x' => 0, 'y' => (1 - $kept) / 2, 'width' => 1, 'height' => $kept], 'aspect_ratio' => round(1 / $kept, 6)],
            'photo_border_kept' => $kept,
        ]);
    }

    public function test_admin_review_lists_bordered_photos_boldest_crop_first(): void
    {
        $this->fakeStorage();
        $admin = User::factory()->admin()->create();
        $mild = $this->bordered(0.9);
        $bold = $this->bordered(0.5, ['photo_border_ignored_at' => now()]);
        $pending = $this->bordered(0.7, ['moderation_status' => 'pending']);
        // Not listed: no border, rejected, not uploaded.
        Media::factory()->for(User::factory()->approved())->approved()->create(['photo_border' => ['crop' => null]]);
        $this->bordered(0.3, ['moderation_status' => 'rejected']);
        $this->bordered(0.2, ['upload_status' => 'pending']);

        $response = $this->actingAs($admin)->getJson('/api/admin/media?status=borders')->assertOk();

        $this->assertSame([$bold->id, $pending->id, $mild->id], array_column($response->json('data'), 'id'));
        $this->assertSame([true, false, false], array_column($response->json('data'), 'border_ignored'));
        $this->assertSame('detect', $response->json('photo_border_mode'));
        $this->assertSame(0, $response->json('preparing_videos'));

        // Pages continue in the same order.
        config(['media.page_size' => 2]);
        $this->assertSame([$mild->id], array_column($this->actingAs($admin)->getJson('/api/admin/media?status=borders&offset=2')->json('data'), 'id'));
    }

    public function test_admin_review_lists_no_borders_while_off(): void
    {
        $this->fakeStorage();
        $admin = User::factory()->admin()->create();
        $this->bordered(0.5);
        config(['media.photo_borders' => 'off']);

        $response = $this->actingAs($admin)->getJson('/api/admin/media?status=borders')->assertOk();

        $this->assertSame([], $response->json('data'));
        $this->assertSame('off', $response->json('photo_border_mode'));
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

    /** A photo with a stored border: 10% bars above and below a 2:1 picture. */
    private function borderedPhoto(User $owner, string $audience = 'everyone'): Media
    {
        return Media::factory()->for($owner)->approved()->audience(Audience::from($audience))->create([
            'photo_border' => ['crop' => ['x' => 0, 'y' => 0.1, 'width' => 1, 'height' => 0.8], 'aspect_ratio' => 2.0],
        ]);
    }

    private const SHOWN = ['x' => 0.0, 'y' => 0.1, 'width' => 1.0, 'height' => 0.8, 'aspect_ratio' => 2.0];

    public function test_photos_are_shown_cropped_only_when_on(): void
    {
        $photo = $this->borderedPhoto(User::factory()->approved()->create());

        // detect: stored and previewed for admins, never shown cropped.
        $this->assertNull(MediaPresenter::ownerView($photo)['display_crop']);
        $this->assertNull(MediaPresenter::visitorView($photo)['display_crop']);

        config(['media.photo_borders' => 'on']);
        $this->assertSame(self::SHOWN, MediaPresenter::ownerView($photo)['display_crop']);
        $this->assertSame(self::SHOWN, MediaPresenter::visitorView($photo)['display_crop']);
        // Review judges the whole image; border_crop previews the crop there.
        $admin = MediaPresenter::adminView($photo);
        $this->assertNull($admin['display_crop']);
        $this->assertSame(self::SHOWN, $admin['border_crop']);

        // No border, or not measured yet: the whole image.
        foreach ([['crop' => null], null] as $border) {
            $photo->forceFill(['photo_border' => $border])->saveQuietly();
            $this->assertNull(MediaPresenter::visitorView($photo->fresh())['display_crop']);
        }
    }

    public function test_an_admin_can_show_a_photo_whole_and_crop_it_again(): void
    {
        config(['media.photo_borders' => 'on']);
        $admin = User::factory()->admin()->create();
        $photo = $this->borderedPhoto(User::factory()->approved()->create());
        $url = "/api/admin/media/{$photo->id}/photo-border";

        $this->actingAs($admin)->putJson($url, ['show_whole' => true])
            ->assertOk()->assertJsonPath('data.border_ignored', true);
        $fresh = $photo->fresh();
        $this->assertNotNull($fresh->photo_border_ignored_at);
        $this->assertSame($admin->id, $fresh->photo_border_ignored_by_user_id);
        // Shown whole everywhere; review still sees what was detected.
        $this->assertNull(MediaPresenter::visitorView($fresh)['display_crop']);
        $this->assertNull(MediaPresenter::ownerView($fresh)['display_crop']);
        $adminView = MediaPresenter::adminView($fresh);
        $this->assertSame(self::SHOWN, $adminView['border_crop']);
        $this->assertTrue($adminView['border_ignored']);

        // Asking again changes nothing, and keeps who decided first.
        $ignoredAt = $fresh->photo_border_ignored_at;
        $this->travel(5)->minutes();
        $this->actingAs(User::factory()->admin()->create())->putJson($url, ['show_whole' => true])->assertOk();
        $this->assertSame($admin->id, $photo->fresh()->photo_border_ignored_by_user_id);
        $this->assertTrue($ignoredAt->equalTo($photo->fresh()->photo_border_ignored_at));

        $this->actingAs($admin)->putJson($url, ['show_whole' => false])
            ->assertOk()->assertJsonPath('data.border_ignored', false);
        $fresh = $photo->fresh();
        $this->assertNull($fresh->photo_border_ignored_at);
        $this->assertNull($fresh->photo_border_ignored_by_user_id);
        $this->assertSame(self::SHOWN, MediaPresenter::visitorView($fresh)['display_crop']);
        $this->assertFalse(MediaPresenter::adminView($fresh)['border_ignored']);
    }

    public function test_only_admins_can_change_a_photo_border_and_only_for_photos(): void
    {
        // User 1 is always an admin.
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->approved()->create();
        $photo = $this->borderedPhoto($owner);

        $this->actingAs($owner)->putJson("/api/admin/media/{$photo->id}/photo-border", ['show_whole' => true])->assertForbidden();
        $this->assertNull($photo->fresh()->photo_border_ignored_at);

        $this->actingAs($admin)->putJson("/api/admin/media/{$photo->id}/photo-border", [])->assertUnprocessable();
        $video = Media::factory()->for($owner)->video()->approved()->create();
        $this->actingAs($admin)->putJson("/api/admin/media/{$video->id}/photo-border", ['show_whole' => true])->assertUnprocessable();
        $this->assertNull($video->fresh()->photo_border_ignored_at);
    }

    public function test_media_pages_carry_the_crop_when_on(): void
    {
        config(['media.photo_borders' => 'on']);
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $photo = $this->borderedPhoto($owner);

        $this->actingAs($viewer)->getJson("/api/media/by-ulid/{$photo->ulid}")
            ->assertOk()->assertJsonPath('data.display_crop.aspect_ratio', 2);
    }

    public function test_post_attachments_carry_the_crop_when_on(): void
    {
        config(['media.photo_borders' => 'on']);
        $author = User::factory()->approved()->create();
        $photo = $this->borderedPhoto($author);
        $post = Post::factory()->for($author)->approved()->create(['audience' => Audience::Everyone]);
        $post->attachments()->create(['attachable_type' => $photo->getMorphClass(), 'attachable_id' => $photo->id]);

        $this->actingAs(User::factory()->approved()->create())->getJson("/api/posts/by-ulid/{$post->ulid}")
            ->assertOk()->assertJsonPath('data.attachments.0.display_crop.height', 0.8);

        config(['media.photo_borders' => 'detect']);
        $this->actingAs($author)->getJson("/api/posts/by-ulid/{$post->ulid}")
            ->assertOk()->assertJsonPath('data.attachments.0.display_crop', null);
    }

    public function test_library_items_carry_the_crop_when_on(): void
    {
        config(['media.photo_borders' => 'on']);
        $owner = User::factory()->approved()->create();
        $photo = $this->borderedPhoto($owner);
        $item = new LibraryItem(['media_id' => $photo->id, 'source' => 'upload', 'title' => 'Scan']);
        $item->user_id = $owner->id;
        $item->save();

        $this->assertSame(self::SHOWN, app(LibraryPresenter::class)->item($item->fresh(), $owner)['media']['display_crop']);
    }

    public function test_share_links_carry_the_crop_when_on(): void
    {
        config(['media.photo_borders' => 'on']);
        $owner = User::factory()->approved()->create();
        $owner->forceFill(['share_links_enabled' => true])->save();
        $photo = $this->borderedPhoto($owner, 'followers');
        $url = (string) $this->actingAs($owner)->postJson("/api/media/by-ulid/{$photo->ulid}/share-links", ['expires_in_days' => 7])
            ->assertCreated()->json('data.url');

        $this->app['auth']->forgetGuards();
        $this->flushSession();
        // JSON turns 0.0 and 1.0 into 0 and 1.
        $this->assertEquals(self::SHOWN, $this->initialData($this->get('/s/'.basename($url))->assertOk())['share']['display_crop']);
    }

    /** Gives the user a bordered, approved profile picture. */
    private function withBorderedAvatar(User $user): User
    {
        $picture = Media::factory()->for($user)->profilePicture()->approved()->create([
            'photo_border' => ['crop' => ['x' => 0, 'y' => 0.1, 'width' => 1, 'height' => 0.8], 'aspect_ratio' => 2.0],
        ]);
        $user->forceFill(['profile_picture_media_id' => $picture->id])->save();

        return $user;
    }

    private function fakeSignedUrls(): void
    {
        $this->mock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
    }

    public function test_avatars_carry_the_crop_when_on(): void
    {
        $this->fakeSignedUrls();
        User::factory()->create(); // spacer so nobody here is the admin (id 1)
        $viewer = User::factory()->approved()->create();
        $target = $this->withBorderedAvatar(User::factory()->approved()->create());
        $entry = fn (): array => collect($this->actingAs($viewer)->getJson('/api/users')->assertOk()->json('data'))->firstWhere('id', $target->id);

        // detect: the whole picture.
        $this->assertNotNull($entry()['avatar_url']);
        $this->assertNull($entry()['avatar_crop']);

        config(['media.photo_borders' => 'on']);
        $this->assertEquals(self::SHOWN, $entry()['avatar_crop']);

        // The navbar shows the owner's own avatar cropped too.
        $navbar = $this->initialData($this->actingAs($target)->get('/me')->assertOk())['navbar'];
        $this->assertEquals(self::SHOWN, $navbar['accountMenu']['avatarCrop']);

        // A persona's avatar comes from the same rule.
        $character = Character::factory()->for($target)->create(['profile_picture_media_id' => $target->profile_picture_media_id]);
        $this->assertSame(self::SHOWN, UserPresenter::picture($character->profilePicture, app(MediaResponseService::class), $viewer)['avatar_crop']);

        // A picture others may not see yet reports nothing about itself.
        $target->profilePicture->forceFill(['moderation_status' => 'pending'])->saveQuietly();
        $this->assertNull($entry()['avatar_url']);
        $this->assertNull($entry()['avatar_crop']);
    }

    public function test_favorites_carry_the_crop_when_on(): void
    {
        config(['instance.modules.favorites' => true, 'instance.modules.galleries' => true, 'instance.modules.following' => true]);
        $this->fakeSignedUrls();
        User::factory()->create();
        $owner = User::factory()->approved()->create();
        $photo = $this->borderedPhoto(User::factory()->approved()->create());
        $person = $this->withBorderedAvatar(User::factory()->approved()->create());
        foreach ([$photo, $person] as $item) {
            Favorite::create(['user_id' => $owner->id, 'favoritable_type' => $item->getMorphClass(), 'favoritable_id' => $item->id]);
        }
        $cards = fn (): array => collect($this->actingAs($owner)->getJson("/api/users/{$owner->id}/favorites")->assertOk()->json('data'))
            ->keyBy('type')->map(fn (array $card): ?array => $card['display_crop'])->all();

        $this->assertSame(['media' => null, 'user' => null], $cards());

        config(['media.photo_borders' => 'on']);
        $this->assertEquals(['media' => self::SHOWN, 'user' => self::SHOWN], $cards());
    }

    public function test_profile_content_lists_carry_the_crop_when_on(): void
    {
        $this->fakeSignedUrls();
        User::factory()->create();
        $owner = User::factory()->approved()->create();
        $this->borderedPhoto($owner);
        $recent = fn () => $this->actingAs(User::factory()->approved()->create())->getJson("/api/users/{$owner->id}/recent-content")->assertOk();

        $recent()->assertJsonPath('data.0.type', 'media')->assertJsonPath('data.0.display_crop', null);

        config(['media.photo_borders' => 'on']);
        $recent()->assertJsonPath('data.0.display_crop.height', 0.8);
    }

    public function test_event_photo_versions_carry_the_crop_when_on(): void
    {
        config(['instance.modules.events' => true]);
        $this->fakeSignedUrls();
        User::factory()->create();
        $owner = User::factory()->approved()->create();
        $event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $event = ['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'discoverable' => false];
        $first = $this->borderedPhoto($owner);
        $first->forceFill($event)->save();
        Media::factory()->for($owner)->approved()->create([...$event, 'photo_group_ulid' => $first->ulid]);
        $versions = fn () => $this->actingAs(User::factory()->approved()->create())->getJson("/api/events/media/{$first->ulid}/variants")
            ->assertOk()->assertJsonCount(2, 'data');

        $this->assertSame([null, null], array_column($versions()->json('data'), 'display_crop'));

        config(['media.photo_borders' => 'on']);
        $crops = array_column($versions()->json('data'), 'display_crop', 'ulid');
        $this->assertEquals(self::SHOWN, $crops[$first->ulid]);
        $this->assertCount(1, array_filter($crops));
    }

    /** @return array<string, mixed> */
    private function initialData(TestResponse $response): array
    {
        $this->assertSame(1, preg_match('#<script id="initial-data"[^>]*>(.*?)</script>#s', (string) $response->getContent(), $match));

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
