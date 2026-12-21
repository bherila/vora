<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\EventOriginalDownloads;
use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\AdminMediaResponseService;
use App\Services\Media\MediaModerationService;
use App\Services\Media\MediaNeighbours;
use App\Services\Media\MediaResponseService;
use App\Services\Media\MediaService;
use App\Services\Media\MediaUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * A photo's display copy (docs/media/storage-and-buckets.md, "Display
 * copies"): the ≤2048px JPEG viewers show instead of the original. Uploaded
 * on its own presigned PUT, verified from its bytes, snapshotted on approval,
 * served as the `display` variant under the same authorization as the other
 * variants, and cleaned up wherever the thumbnail is.
 */
class DisplayCopyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Storage::fake('s3');
        config(['media.thumbnail_disk' => 'photos', 'media.disks.photo' => 'photos', 'filesystems.disks.photos.bucket' => 'photos-test']);
    }

    private function jpeg(int $width = 2048, int $height = 1536): string
    {
        return UploadedFile::fake()->image('display.jpg', $width, $height)->getContent();
    }

    /** A ready photo with a landed display copy (and thumbnail). */
    private function photo(?User $owner = null, array $attributes = []): Media
    {
        $media = Media::factory()->for($owner ?? User::factory()->approved()->create())->create(['disk' => 'photos', ...$attributes]);
        $media->forceFill([
            'object_key' => "uploads/{$media->ulid}.jpg",
            'thumbnail_key' => "uploads/thumbnails/{$media->ulid}.jpg",
            'display_key' => "uploads/displays/{$media->ulid}.jpg",
        ])->save();
        Storage::disk('photos')->put($media->object_key, 'original-bytes');
        Storage::disk('photos')->put($media->thumbnail_key, 'thumbnail-bytes');
        Storage::disk('photos')->put($media->display_key, 'display-bytes');

        return $media->refresh();
    }

    private function approve(Media $media): Media
    {
        $this->assertTrue(app(MediaModerationService::class)->approve($media, User::factory()->admin()->create()));

        return $media->refresh();
    }

    public function test_store_reserves_a_display_upload_bound_to_its_size_for_photos_only(): void
    {
        $owner = User::factory()->approved()->create();
        $signed = [];
        $this->partialMock(FileStorageService::class, function (MockInterface $mock) use (&$signed): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturnUsing(function (string $disk, string $key, string $type, int $length) use (&$signed): array {
                $signed[$key] = [$type, $length];

                return ['url' => 'https://storage.example/'.$key, 'headers' => ['Content-Type' => $type]];
            });
        });
        $payload = ['type' => 'photo', 'filename' => 'IMG_1.jpg', 'content_type' => 'image/jpeg', 'size' => 4_000_000, 'audience' => 'everyone'];

        $created = $this->actingAs($owner)->postJson('/api/media', $payload + [
            'has_thumbnail' => true, 'thumbnail_size' => 40_000, 'has_display' => true, 'display_size' => 400_000,
        ])->assertCreated()->assertJsonPath('display_upload_headers.Content-Type', 'image/jpeg');
        $media = Media::findOrFail($created->json('data.id'));
        $this->assertSame("uploads/displays/{$media->ulid}.jpg", $media->display_key);
        $this->assertSame('https://storage.example/'.$media->display_key, $created->json('display_upload_url'));
        $this->assertSame(['image/jpeg', 400_000], $signed[$media->display_key]);

        // Without one, or for a video, nothing is reserved.
        $plain = $this->postJson('/api/media', $payload + ['filename' => 'IMG_2.jpg'])->assertCreated()->assertJsonPath('display_upload_url', null);
        $this->assertNull(Media::findOrFail($plain->json('data.id'))->display_key);
        $video = $this->postJson('/api/media', ['type' => 'video', 'filename' => 'clip.mp4', 'content_type' => 'video/mp4', 'size' => 9_000, 'audience' => 'everyone',
            'has_display' => true, 'display_size' => 400_000])->assertCreated()->assertJsonPath('display_upload_url', null);
        $this->assertNull(Media::findOrFail($video->json('data.id'))->display_key);

        $this->postJson('/api/media', $payload + ['has_display' => true])->assertUnprocessable()->assertJsonValidationErrors('display_size');
        $this->postJson('/api/media', $payload + ['has_display' => true, 'display_size' => (int) config('media.display.max_bytes') + 1])
            ->assertUnprocessable()->assertJsonValidationErrors('display_size');
    }

    public function test_derivatives_stay_within_what_the_quota_charges(): void
    {
        config(['instance.modules.library' => true]);
        $owner = User::factory()->approved()->create(['library_enabled' => true]);
        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example/put', 'headers' => []]);
        });
        $max = (int) config('media.display.max_bytes');

        // An ordinary photo's display copy may not outgrow its charged original.
        $photo = ['type' => 'photo', 'filename' => 'IMG_1.jpg', 'content_type' => 'image/jpeg', 'size' => 1_000, 'audience' => 'everyone', 'has_display' => true];
        $this->actingAs($owner)->postJson('/api/media', $photo + ['display_size' => 1_001])
            ->assertUnprocessable()->assertJsonValidationErrors('display_size');
        $this->postJson('/api/media', $photo + ['display_size' => 1_000])->assertCreated();
        $this->postJson('/api/library/uploads', $photo + ['filename' => 'IMG_2.jpg', 'display_size' => $max])
            ->assertUnprocessable()->assertJsonValidationErrors('display_size');

        // A HEIC photo's preview and thumbnail share the preview's old allowance.
        $heic = ['type' => 'photo', 'filename' => 'IMG_3.HEIC', 'content_type' => 'image/heic', 'size' => 1_000, 'audience' => 'everyone', 'has_display' => true, 'has_thumbnail' => true];
        $this->postJson('/api/media', $heic + ['display_size' => $max - 100, 'thumbnail_size' => 101])
            ->assertUnprocessable()->assertJsonValidationErrors('thumbnail_size');
        $this->postJson('/api/media', $heic + ['display_size' => $max - 100, 'thumbnail_size' => 100])->assertCreated();
    }

    public function test_library_and_event_uploads_reserve_a_display_copy_too(): void
    {
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        $owner = User::factory()->approved()->create(['library_enabled' => true]);
        $event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $event->members()->attach($owner->id);
        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example/put', 'headers' => []]);
        });
        $payload = ['type' => 'photo', 'filename' => 'IMG_1.jpg', 'content_type' => 'image/jpeg', 'size' => 4_000_000, 'has_display' => true, 'display_size' => 300_000];

        $library = $this->actingAs($owner)->postJson('/api/library/uploads', $payload)->assertCreated()->assertJsonPath('display_upload_url', 'https://storage.example/put');
        $this->assertNotNull(Media::findOrFail($library->json('data.id'))->display_key);
        $upload = $this->postJson("/api/events/{$event->ulid}/uploads", $payload + ['filename' => 'IMG_2.jpg'])->assertCreated()->assertJsonPath('display_upload_url', 'https://storage.example/put');
        $this->assertNotNull(Media::findOrFail($upload->json('data.id'))->display_key);
    }

    public function test_completion_keeps_a_valid_display_copy_and_drops_a_bad_one_without_failing(): void
    {
        $uploads = app(MediaUploadService::class);
        $cases = [
            'valid' => [$this->jpeg(2048, 1365), true],
            'not a jpeg' => ['<svg/>', false],
            'too wide' => [$this->jpeg(2049, 100), false],
            'png' => [UploadedFile::fake()->image('d.png', 100, 100)->getContent(), false],
            'missing' => [null, false],
        ];
        foreach ($cases as $label => [$bytes, $kept]) {
            $media = Media::factory()->pendingUpload()->create(['disk' => 'photos', 'display_key' => 'uploads/displays/'.$label.'.jpg']);
            Storage::disk('photos')->put($media->object_key, 'original-bytes');
            if ($bytes !== null) {
                Storage::disk('photos')->put($media->display_key, $bytes);
            }

            $this->assertTrue($uploads->completeUpload($media), $label);
            $media->refresh();
            $this->assertSame('ready', $media->upload_status, $label);
            if ($kept) {
                $this->assertSame([2048, 1365], [$media->display_width, $media->display_height]);
                $this->assertSame('uploads/displays/valid.jpg', $media->display_key);
            } else {
                $this->assertNull($media->display_key, $label);
                $this->assertNull($media->display_width, $label);
                Storage::disk('photos')->assertMissing('uploads/displays/'.$label.'.jpg');
            }
        }

        config(['media.display.max_bytes' => 10]);
        $media = Media::factory()->pendingUpload()->create(['disk' => 'photos', 'display_key' => 'uploads/displays/big.jpg']);
        Storage::disk('photos')->put($media->object_key, 'original-bytes');
        Storage::disk('photos')->put($media->display_key, $this->jpeg(100, 100));
        $this->assertTrue($uploads->completeUpload($media));
        $this->assertNull($media->fresh()->display_key);
    }

    /**
     * WebP and AVIF are shown as they are, like JPEG and PNG: the display
     * copy is optional (an animated one gets none), unlike HEIC's preview.
     */
    public function test_webp_and_avif_complete_with_or_without_a_display_copy_unlike_heic(): void
    {
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example/put', 'headers' => []]);
        });
        $payload = ['type' => 'photo', 'size' => 4_000_000, 'audience' => 'everyone'];

        $this->actingAs($owner)->postJson('/api/media', $payload + ['filename' => 'IMG.HEIC', 'content_type' => 'image/heic'])
            ->assertUnprocessable()->assertJsonValidationErrors('has_display');

        foreach (['image/webp' => 'webp', 'image/avif' => 'avif'] as $mime => $extension) {
            foreach (['without' => false, 'with' => true] as $label => $withDisplay) {
                $case = "{$mime} {$label} a display copy";
                $created = $this->actingAs($owner)->postJson('/api/media', $payload + ['filename' => "IMG.{$extension}", 'content_type' => $mime]
                    + ($withDisplay ? ['has_display' => true, 'display_size' => 400_000] : []))->assertCreated();
                $media = Media::findOrFail($created->json('data.id'));
                $this->assertSame("uploads/{$media->ulid}.{$extension}", $media->object_key, $case);
                $this->assertSame($withDisplay, $media->display_key !== null, $case);
                Storage::disk('photos')->put($media->object_key, "{$extension}-original");
                if ($withDisplay) {
                    Storage::disk('photos')->put((string) $media->display_key, $this->jpeg(2048, 1365));
                }

                $this->postJson("/api/media/{$media->id}/complete")->assertOk();
                $media = $this->approve($media->refresh());
                $this->assertSame('ready', $media->upload_status, $case);
                $this->assertFalse($media->requiresPhotoPreview(), $case);
                $this->assertSame($withDisplay ? [2048, 1365] : [null, null], [$media->display_width, $media->display_height], $case);

                $this->actingAs($viewer)->get("/api/media/by-ulid/{$media->ulid}/asset/original")->assertOk()
                    ->assertHeader('Content-Type', $mime)->assertStreamedContent("{$extension}-original");
                $this->assertSame("/api/media/by-ulid/{$media->ulid}/asset/".($withDisplay ? 'display' : 'original'), app(MediaResponseService::class)->visitorItem($media)['url'], $case);
            }
        }
    }

    public function test_a_rejected_over_quota_upload_removes_its_display_copy(): void
    {
        $media = Media::factory()->pendingUpload()->create(['disk' => 'photos', 'display_key' => 'uploads/displays/quota.jpg']);
        Storage::disk('photos')->put($media->object_key, str_repeat('x', 100));
        Storage::disk('photos')->put($media->display_key, $this->jpeg(10, 10));
        config(['media.photo.max_bytes' => 10, 'media.max_bytes.photo' => 10]);
        $this->partialMock(FileStorageService::class, function (MockInterface $mock) use ($media): void {
            $mock->shouldReceive('getFileSize')->with('photos', $media->object_key)->andReturn(PHP_INT_MAX);
        });

        $this->assertFalse(app(MediaUploadService::class)->completeUpload($media));
        $this->assertNull(Media::withTrashed()->find($media->id));
        Storage::disk('photos')->assertMissing('uploads/displays/quota.jpg');
    }

    public function test_approval_snapshots_the_display_copy_and_review_version_covers_it(): void
    {
        $media = $this->photo();
        $without = Media::factory()->make(['object_key' => $media->object_key, 'thumbnail_key' => $media->thumbnail_key, 'type' => $media->type]);
        $this->assertNotSame($without->reviewVersion(), $media->reviewVersion(), 'the display copy is part of what is reviewed');
        $before = $media->reviewVersion();
        $media->display_key = 'uploads/displays/other.jpg';
        $this->assertNotSame($before, $media->reviewVersion());
        $media->refresh();

        $media = $this->approve($media);
        $this->assertSame("uploads/reviewed-displays/{$media->ulid}.jpg", $media->reviewed_display_key);
        $this->assertSame($media->reviewed_display_key, $media->playbackDisplayKey());
        $this->assertSame('display-bytes', Storage::disk('photos')->get($media->reviewed_display_key));

        // The uploader's display URL can still overwrite the working key; viewers never see it.
        Storage::disk('photos')->put($media->display_key, 'tampered');
        $viewer = User::factory()->approved()->create();
        $this->actingAs($viewer)->get("/api/media/by-ulid/{$media->ulid}/asset/display")->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg')->assertStreamedContent('display-bytes');

        app(MediaModerationService::class)->reject($media->fresh(), User::factory()->admin()->create());
        $media->refresh();
        $this->assertNull($media->reviewed_display_key);
        Storage::disk('photos')->assertMissing("uploads/reviewed-displays/{$media->ulid}.jpg");
        $this->actingAs($viewer)->get("/api/media/by-ulid/{$media->ulid}/asset/display")->assertNotFound();
    }

    public function test_approval_never_overwrites_a_preview_moved_to_the_display_slot(): void
    {
        // A HEIC preview moved from the thumbnail slot keeps its old keys.
        $media = Media::factory()->create(['disk' => 'photos', 'mime_type' => 'image/heic']);
        $media->forceFill([
            'object_key' => "uploads/{$media->ulid}.heic",
            'thumbnail_key' => "uploads/thumbnails/{$media->ulid}-rebuilt.jpg",
            'display_key' => "uploads/thumbnails/{$media->ulid}.jpg",
            'reviewed_display_key' => "uploads/reviewed-thumbnails/{$media->ulid}.jpg",
        ])->save();
        Storage::disk('photos')->put($media->object_key, 'heic');
        Storage::disk('photos')->put($media->thumbnail_key, 'small');
        Storage::disk('photos')->put($media->display_key, 'preview');
        Storage::disk('photos')->put($media->reviewed_display_key, 'reviewed-preview');

        $media = $this->approve($media);
        $this->assertNotSame($media->reviewed_display_key, $media->reviewed_thumbnail_key);
        $this->assertNotSame("uploads/reviewed-thumbnails/{$media->ulid}.jpg", $media->reviewed_thumbnail_key);
        $this->assertSame('small', Storage::disk('photos')->get((string) $media->reviewed_thumbnail_key));
        $this->assertSame('preview', Storage::disk('photos')->get((string) $media->reviewed_display_key));
    }

    public function test_viewers_get_the_display_copy_and_fall_back_to_the_original_without_one(): void
    {
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $media = $this->approve($this->photo($owner));
        $plain = $this->approve($this->photo($owner));
        $plain->forceFill(['display_key' => null, 'reviewed_display_key' => null])->save();
        $responses = app(MediaResponseService::class);

        $visitor = $responses->visitorItem($media);
        $this->assertSame("/api/media/by-ulid/{$media->ulid}/asset/display", $visitor['url']);
        $this->assertSame("/api/media/by-ulid/{$media->ulid}/asset/thumbnail", $visitor['thumbnail_url']);
        $this->assertSame("/api/media/by-ulid/{$media->ulid}/asset/display", $responses->visitorDisplayUrl($media));
        $this->assertSame("/api/media/by-ulid/{$plain->ulid}/asset/original", $responses->visitorItem($plain)['url']);
        $this->assertSame("/api/media/by-ulid/{$plain->ulid}/asset/original", $responses->visitorDisplayUrl($plain));

        // The page's own payload and its neighbours' warming URLs.
        $this->actingAs($viewer)->getJson("/api/media/by-ulid/{$media->ulid}")->assertOk()
            ->assertJsonPath('data.url', "/api/media/by-ulid/{$media->ulid}/asset/display");
        $neighbours = app(MediaNeighbours::class)->around($plain, $viewer);
        $images = collect([$neighbours['previous'] ?? null, $neighbours['next'] ?? null])->filter()->pluck('image_url', 'ulid');
        $this->assertSame("/api/media/by-ulid/{$media->ulid}/asset/display", $images[$media->ulid]);

        // The owner's signed URL is the display copy too; the original stays downloadable.
        $owned = $responses->item($media);
        $this->assertStringContainsString("reviewed-displays/{$media->ulid}.jpg", (string) $owned['url']);
        $this->actingAs($viewer)->get("/api/media/by-ulid/{$plain->ulid}/asset/display")->assertNotFound();
        $this->get("/api/media/by-ulid/{$media->ulid}/asset/original")->assertOk()->assertStreamedContent('original-bytes');
    }

    public function test_display_assets_follow_the_same_authorization_as_the_other_variants(): void
    {
        $owner = User::factory()->approved()->create();
        $stranger = User::factory()->approved()->create();
        $private = $this->approve($this->photo($owner, ['audience' => Audience::SpecificPeople]));
        $pending = $this->photo($owner);

        $this->actingAs($stranger)->get("/api/media/by-ulid/{$private->ulid}/asset/display")->assertNotFound();
        $this->get("/api/media/by-ulid/{$pending->ulid}/asset/display")->assertNotFound();
        $this->actingAs($owner)->get("/api/media/by-ulid/{$pending->ulid}/asset/display")->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertStreamedContent('display-bytes');
        $this->getJson("/api/media/by-ulid/{$pending->ulid}/asset/poster")->assertNotFound();
    }

    public function test_library_items_serve_the_display_copy_until_access_ends(): void
    {
        config(['instance.modules.library' => true]);
        $owner = User::factory()->approved()->create();
        $saver = User::factory()->approved()->create(['library_enabled' => true]);
        $outsider = User::factory()->approved()->create(['library_enabled' => true]);
        $media = $this->approve($this->photo($owner));

        $saved = $this->actingAs($saver)->postJson('/api/library/save', ['media_ulid' => $media->ulid])->assertCreated()->json('data.ulid');
        $this->getJson("/api/library/items/{$saved}")->assertOk()
            ->assertJsonPath('data.media.url', "/api/library/items/{$saved}/assets/display");
        $this->get("/api/library/items/{$saved}/assets/display")->assertOk()->assertStreamedContent('display-bytes');
        $this->actingAs($outsider)->get("/api/library/items/{$saved}/assets/display")->assertNotFound();

        // A durable Save keeps the display copy after the uploader deletes the item.
        app(MediaService::class)->delete($media);
        $this->actingAs($saver)->get("/api/library/items/{$saved}/assets/display")->assertOk()->assertStreamedContent('display-bytes');

        // The last reference removes every derivative.
        $this->deleteJson("/api/library/items/{$saved}")->assertOk();
        Storage::disk('photos')->assertMissing($media->display_key);
        Storage::disk('photos')->assertMissing((string) $media->reviewed_display_key);
    }

    public function test_event_attendees_without_original_downloads_see_the_display_copy_not_the_thumbnail(): void
    {
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        $owner = User::factory()->approved()->create();
        $attendee = User::factory()->approved()->create();
        $event = Event::create(['name' => 'Wedding', 'visibility' => 'specific', 'timezone' => 'UTC', 'original_downloads' => EventOriginalDownloads::OwnersAndOrganizers]);
        $event->members()->attach([$owner->id, $attendee->id]);
        $media = $this->approve($this->photo($owner, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'discoverable' => false]));

        $item = $this->actingAs($attendee)->getJson("/api/events/media/{$media->ulid}")->assertOk();
        $this->assertSame("/api/media/by-ulid/{$media->ulid}/asset/display", $item->json('data.url'));
        $this->assertNull($item->json('data.download_url'));
        $this->get("/api/media/by-ulid/{$media->ulid}/asset/display")->assertOk()->assertStreamedContent('display-bytes');
        $this->get("/api/media/by-ulid/{$media->ulid}/asset/original")->assertNotFound();

        // Leaving the Event ends access to it like any other image.
        $event->members()->detach($attendee->id);
        $this->actingAs($attendee->fresh())->get("/api/media/by-ulid/{$media->ulid}/asset/display")->assertNotFound();
    }

    public function test_admin_review_shows_the_display_copy_beside_the_original(): void
    {
        $media = $this->photo();
        $item = app(AdminMediaResponseService::class)->item($media);
        $this->assertStringContainsString("uploads/{$media->ulid}.jpg", (string) $item['url']);
        $this->assertStringContainsString("displays/{$media->ulid}.jpg", (string) $item['display_url']);
        $this->assertSame($media->reviewVersion(), $item['review_version']);
    }

    public function test_cleanup_removes_display_copies_with_their_upload(): void
    {
        $stale = Media::factory()->pendingUpload()->create(['disk' => 'photos', 'display_key' => 'uploads/displays/stale.jpg', 'created_at' => now()->subDays(2)]);
        Storage::disk('photos')->put($stale->object_key, 'data');
        Storage::disk('photos')->put($stale->display_key, 'display');
        $this->artisan('media:prune-orphans')->assertSuccessful();
        $this->assertDatabaseMissing('media', ['id' => $stale->id]);
        Storage::disk('photos')->assertMissing('uploads/displays/stale.jpg');

        $media = $this->approve($this->photo());
        app(MediaService::class)->delete($media);
        Storage::disk('photos')->assertMissing($media->display_key);
        Storage::disk('photos')->assertMissing((string) $media->reviewed_display_key);
    }

    public function test_rekey_moves_a_legacy_display_key(): void
    {
        $owner = User::factory()->approved()->create(['id' => 7319]);
        $media = Media::factory()->for($owner)->approved()->create(['disk' => 'photos', 'mime_type' => 'image/heic', 'created_at' => now()->subDay()]);
        $ulid = $media->ulid;
        $media->forceFill([
            'object_key' => "uploads/{$ulid}.heic",
            'display_key' => "uploads/thumbnails/7319/{$ulid}.jpg",
            'reviewed_display_key' => "uploads/reviewed-thumbnails/7319/{$ulid}.jpg",
        ])->save();
        Storage::disk('photos')->put($media->object_key, 'heic');
        Storage::disk('photos')->put($media->display_key, 'preview');
        Storage::disk('photos')->put($media->reviewed_display_key, 'reviewed-preview');

        $this->assertSame(0, Artisan::call('media:rekey-opaque', ['--apply' => true]), Artisan::output());
        $fresh = $media->fresh();
        $this->assertSame("uploads/thumbnails/{$ulid}.jpg", $fresh->display_key);
        $this->assertSame("uploads/reviewed-thumbnails/{$ulid}.jpg", $fresh->reviewed_display_key);
        $this->assertSame('reviewed-preview', Storage::disk('photos')->get($fresh->reviewed_display_key));
        $this->assertSame(2, DB::table('media_key_moves')->where('media_id', $media->id)->count());
    }

    public function test_the_migration_moves_heic_previews_out_of_the_thumbnail_slot(): void
    {
        $migration = require database_path('migrations/2026_12_13_010000_add_display_copy_to_media.php');
        $migration->down();
        $this->assertFalse(Schema::hasColumn('media', 'display_key'));

        $heic = Media::factory()->create(['mime_type' => 'image/heic', 'thumbnail_key' => 'uploads/thumbnails/a.jpg', 'reviewed_thumbnail_key' => 'uploads/reviewed-thumbnails/a.jpg']);
        $heif = Media::factory()->pendingUpload()->create(['mime_type' => 'IMAGE/HEIF', 'thumbnail_key' => 'uploads/thumbnails/b.jpg']);
        $jpeg = Media::factory()->create(['thumbnail_key' => 'uploads/thumbnails/c.jpg']);
        $bare = Media::factory()->create(['mime_type' => 'image/heic', 'thumbnail_key' => null]);

        $migration->up();
        $rows = DB::table('media')->get()->keyBy('id');
        $this->assertSame([null, null, 'uploads/thumbnails/a.jpg', 'uploads/reviewed-thumbnails/a.jpg'], [
            $rows[$heic->id]->thumbnail_key, $rows[$heic->id]->reviewed_thumbnail_key, $rows[$heic->id]->display_key, $rows[$heic->id]->reviewed_display_key,
        ]);
        $this->assertSame([null, 'uploads/thumbnails/b.jpg'], [$rows[$heif->id]->thumbnail_key, $rows[$heif->id]->display_key]);
        $this->assertSame(['uploads/thumbnails/c.jpg', null], [$rows[$jpeg->id]->thumbnail_key, $rows[$jpeg->id]->display_key]);
        $this->assertSame([null, null], [$rows[$bare->id]->thumbnail_key, $rows[$bare->id]->display_key]);

        // An approved HEIC photo keeps showing its reviewed preview.
        $moved = Media::findOrFail($heic->id);
        $moved->moderation_status = ModerationStatus::Approved;
        $this->assertSame('uploads/reviewed-thumbnails/a.jpg', $moved->playbackDisplayKey());
        $this->assertNull($moved->playbackThumbnailKey());
    }
}
