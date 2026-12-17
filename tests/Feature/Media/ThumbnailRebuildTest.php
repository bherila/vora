<?php

namespace Tests\Feature\Media;

use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Models\MediaDerivativeRebuild;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaObjectKeys;
use App\Support\RateLimits;
use BWH\Auth\Models\AuthAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

/**
 * The admin thumbnail rebuild tool (docs/media/thumbnail-rebuild.md): who may
 * use it, what it lists, and that a rebuild swaps in only a verified JPEG
 * built from the right source, never touching a chosen poster, never
 * publishing anything unreviewed, and cleaning up after itself.
 */
class ThumbnailRebuildTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Storage::fake('s3');
        config(['media.thumbnail_disk' => 'photos', 'media.disks.photo' => 'photos', 'media.disks.video' => 's3']);
        $this->admin = User::factory()->admin()->create();
        // Storage is faked; only the presigner needs an S3 client.
        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturnUsing(fn (string $disk, string $key, string $type, int $length): array => [
                'url' => 'https://storage.example/'.$key.'?length='.$length,
                'headers' => ['Content-Type' => $type],
            ]);
        });
    }

    private function jpeg(int $width = 480, int $height = 320): string
    {
        return UploadedFile::fake()->image('thumbnail.jpg', $width, $height)->getContent();
    }

    /** @param  array<string, mixed>  $attributes */
    private function photo(array $attributes = [], string $original = 'original-photo-bytes'): Media
    {
        $media = Media::factory()->create(['disk' => 'photos', ...$attributes]);
        Storage::disk('photos')->put($media->object_key, $original);

        return $media;
    }

    private function start(Media $media, string $kind = 'thumbnail'): TestResponse
    {
        return $this->actingAs($this->admin)->postJson("/api/admin/media/{$media->id}/derivative-rebuilds", ['kind' => $kind]);
    }

    /** Start, sign and land a derivative, as the page does. */
    private function upload(Media $media, string $bytes, string $kind = 'thumbnail'): MediaDerivativeRebuild
    {
        $ulid = $this->start($media, $kind)->assertCreated()->json('data.rebuild');
        $this->postJson("/api/admin/media/derivative-rebuilds/{$ulid}/upload", ['size' => strlen($bytes)])->assertOk();
        $rebuild = MediaDerivativeRebuild::query()->where('ulid', $ulid)->firstOrFail();
        Storage::disk('photos')->put($rebuild->object_key, $bytes);

        return $rebuild;
    }

    private function complete(MediaDerivativeRebuild $rebuild): TestResponse
    {
        return $this->actingAs($this->admin)->postJson("/api/admin/media/derivative-rebuilds/{$rebuild->ulid}/complete");
    }

    public function test_the_tool_is_admin_only_and_a_rebuild_belongs_to_whoever_started_it(): void
    {
        $member = User::factory()->approved()->create();
        $otherAdmin = User::factory()->admin()->create();
        $media = $this->photo();
        $rebuild = $this->upload($media, $this->jpeg());

        $this->actingAs($member)->get('/admin/media/thumbnails')->assertForbidden();
        $this->getJson('/api/admin/media/thumbnails/scan')->assertForbidden();
        $this->postJson("/api/admin/media/{$media->id}/derivative-rebuilds", ['kind' => 'thumbnail'])->assertForbidden();
        $this->get("/api/admin/media/derivative-rebuilds/{$rebuild->ulid}/source")->assertForbidden();
        $this->postJson("/api/admin/media/derivative-rebuilds/{$rebuild->ulid}/upload", ['size' => 10])->assertForbidden();
        $this->postJson("/api/admin/media/derivative-rebuilds/{$rebuild->ulid}/complete")->assertForbidden();

        $this->actingAs($otherAdmin)->get("/api/admin/media/derivative-rebuilds/{$rebuild->ulid}/source")->assertNotFound();
        $this->postJson("/api/admin/media/derivative-rebuilds/{$rebuild->ulid}/complete")->assertNotFound();

        $this->actingAs($this->admin)->get('/admin/media/thumbnails')->assertOk()->assertSee('admin-media-thumbnails', false);
        $this->assertNull($media->fresh()->thumbnail_key);
    }

    public function test_scan_lists_missing_and_bad_derivatives_with_their_reason_in_bounded_batches(): void
    {
        config(['media.thumbnail.max_bytes' => 100]);
        $disk = Storage::disk('photos');
        $missing = $this->photo();
        $objectMissing = $this->photo(['thumbnail_key' => 'uploads/thumbnails/gone.jpg']);
        $empty = $this->photo(['thumbnail_key' => 'uploads/thumbnails/empty.jpg']);
        $disk->put('uploads/thumbnails/empty.jpg', '');
        $oversized = $this->photo(['thumbnail_key' => 'uploads/thumbnails/big.jpg']);
        $disk->put('uploads/thumbnails/big.jpg', str_repeat('x', 101));
        $heif = $this->photo(['mime_type' => 'image/heic', 'thumbnail_key' => null]);
        $unsnapshotted = $this->photo(['moderation_status' => ModerationStatus::Approved, 'thumbnail_key' => 'uploads/thumbnails/ok.jpg']);
        $disk->put('uploads/thumbnails/ok.jpg', 'ok');
        $disk->put('uploads/thumbnails/healthy.jpg', 'ok');
        $healthy = $this->photo(['moderation_status' => ModerationStatus::Approved, 'thumbnail_key' => 'uploads/thumbnails/healthy.jpg', 'reviewed_thumbnail_key' => 'uploads/reviewed-thumbnails/ok.jpg']);
        $disk->put('uploads/reviewed-thumbnails/ok.jpg', 'ok');
        $this->photo(['moderation_status' => ModerationStatus::Rejected]);
        Media::factory()->pendingUpload()->create(['disk' => 'photos']);
        $video = Media::factory()->video()->create(['disk' => 's3']);
        $poster = Media::factory()->video()->create(['disk' => 's3', 'thumbnail_key' => 'posters/chosen.jpg']);

        $data = collect($this->actingAs($this->admin)->getJson('/api/admin/media/thumbnails/scan?limit=200')
            ->assertOk()
            ->assertJsonPath('meta.next_cursor', null)
            ->assertJsonPath('meta.scanned', 9)
            ->json('data'))->keyBy('id');

        $this->assertSame(['missing'], $data[$missing->id]['issues']);
        $this->assertTrue($data[$missing->id]['rebuildable']);
        $this->assertSame($missing->user->email, $data[$missing->id]['user']['email']);
        $this->assertSame(['object_missing'], $data[$objectMissing->id]['issues']);
        $this->assertSame(['empty'], $data[$empty->id]['issues']);
        $this->assertSame(['oversized'], $data[$oversized->id]['issues']);
        // A HEIC/HEIF photo's thumbnail is an ordinary 480px thumbnail.
        $this->assertSame(['missing'], $data[$heif->id]['issues']);
        $this->assertSame(['reviewed_copy_missing'], $data[$unsnapshotted->id]['issues']);
        $this->assertFalse($data->has($healthy->id));
        $this->assertSame(['missing'], $data[$video->id]['issues']);
        $this->assertSame([false, 'needs_transcoder'], [$data[$video->id]['rebuildable'], $data[$video->id]['blocked_reason']]);
        $this->assertSame([['object_missing'], 'chosen_poster'], [$data[$poster->id]['issues'], $data[$poster->id]['blocked_reason']]);
        $this->assertCount(8, $data);

        $first = $this->getJson('/api/admin/media/thumbnails/scan?limit=3&type=photo')->assertOk()->assertJsonPath('meta.scanned', 3);
        $cursor = $first->json('meta.next_cursor');
        $this->assertSame($empty->id, $cursor);
        $this->getJson("/api/admin/media/thumbnails/scan?limit=3&type=photo&cursor={$cursor}")->assertOk()
            ->assertJsonPath('data.0.id', $oversized->id);
        $this->getJson('/api/admin/media/thumbnails/scan?limit=201')->assertUnprocessable()->assertJsonValidationErrors('limit');
        $this->getJson('/api/admin/media/thumbnails/scan?kind=poster')->assertUnprocessable()->assertJsonValidationErrors('kind');
    }

    public function test_a_pending_photo_gets_a_new_working_thumbnail_and_no_reviewed_copy(): void
    {
        $media = $this->photo(['thumbnail_key' => 'uploads/thumbnails/old.jpg', 'perceptual_hash' => 'phash', 'pdq_hash' => str_repeat('a', 64)]);
        Storage::disk('photos')->put('uploads/thumbnails/old.jpg', str_repeat('x', 10));
        $version = $media->reviewVersion();

        $started = $this->start($media)->assertCreated()
            ->assertJsonPath('data.method', 'photo_thumbnail')
            ->assertJsonPath('data.max_edge', 480)
            ->assertJsonPath('data.media.mime_type', 'image/jpeg');
        $ulid = $started->json('data.rebuild');
        $this->get($started->json('data.source_url'))->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertStreamedContent('original-photo-bytes');
        $bytes = $this->jpeg();
        $this->postJson("/api/admin/media/derivative-rebuilds/{$ulid}/upload", ['size' => strlen($bytes)])->assertOk()
            ->assertJsonPath('data.headers.Content-Type', 'image/jpeg');
        $rebuild = MediaDerivativeRebuild::query()->where('ulid', $ulid)->firstOrFail();
        Storage::disk('photos')->put($rebuild->object_key, $bytes);

        $this->complete($rebuild)->assertOk()->assertJsonPath('data.status', 'completed');

        $media->refresh();
        $this->assertSame($rebuild->object_key, $media->thumbnail_key);
        $this->assertStringStartsWith('uploads/thumbnails/'.$media->ulid.'-', $media->thumbnail_key);
        $this->assertFalse(MediaObjectKeys::exposesUserId($media->thumbnail_key));
        $this->assertNull($media->reviewed_thumbnail_key);
        $this->assertSame(ModerationStatus::Pending, $media->moderation_status);
        $this->assertSame(['phash', str_repeat('a', 64)], [$media->perceptual_hash, $media->pdq_hash]);
        $this->assertNotSame($version, $media->reviewVersion());
        Storage::disk('photos')->assertMissing('uploads/thumbnails/old.jpg');
        $this->assertSame($bytes, Storage::disk('photos')->get($media->thumbnail_key));
        $this->assertSame(MediaDerivativeRebuild::STATUS_COMPLETED, $rebuild->fresh()->status);

        $audit = AuthAuditLog::query()->where('event', 'media_derivative_rebuilt')->sole();
        $this->assertSame($this->admin->id, $audit->acting_user_id);
        $this->assertSame($media->ulid, $audit->metadata['media_ulid']);
        $this->assertSame([], $audit->metadata['issues']);
        $this->assertFalse($audit->metadata['reviewed_copy']);

        // Completing again changes nothing.
        $this->complete($rebuild)->assertOk();
        $this->assertSame(1, AuthAuditLog::query()->where('event', 'media_derivative_rebuilt')->count());
    }

    public function test_approved_media_is_rebuilt_from_its_reviewed_original_into_a_new_reviewed_copy(): void
    {
        $media = $this->photo([
            'moderation_status' => ModerationStatus::Approved,
            'thumbnail_key' => 'uploads/thumbnails/old.jpg',
            'reviewed_thumbnail_key' => 'uploads/reviewed-thumbnails/old.jpg',
            'reviewed_object_key' => 'uploads/reviewed/approved.jpg',
        ], 'overwritten-after-review');
        Storage::disk('photos')->put('uploads/reviewed/approved.jpg', 'approved-bytes');

        $started = $this->start($media)->assertCreated();
        // What was approved, not what the uploader's URL could still overwrite.
        $this->get($started->json('data.source_url'))->assertOk()->assertStreamedContent('approved-bytes');
        $bytes = $this->jpeg(320, 480);
        $this->postJson($started->json('data.upload_url'), ['size' => strlen($bytes)])->assertOk();
        $rebuild = MediaDerivativeRebuild::query()->where('ulid', $started->json('data.rebuild'))->firstOrFail();
        Storage::disk('photos')->put($rebuild->object_key, $bytes);

        $this->complete($rebuild)->assertOk();

        $media->refresh();
        $this->assertSame($rebuild->object_key, $media->thumbnail_key);
        $this->assertStringStartsWith('uploads/reviewed-thumbnails/'.$media->ulid.'-', (string) $media->reviewed_thumbnail_key);
        $this->assertNotSame($media->thumbnail_key, $media->reviewed_thumbnail_key);
        $this->assertSame($media->reviewed_thumbnail_key, $media->playbackThumbnailKey());
        $this->assertSame($bytes, Storage::disk('photos')->get((string) $media->reviewed_thumbnail_key));
        Storage::disk('photos')->assertMissing('uploads/thumbnails/old.jpg');
        Storage::disk('photos')->assertMissing('uploads/reviewed-thumbnails/old.jpg');
        $this->assertSame(ModerationStatus::Approved, $media->moderation_status);
        $this->assertTrue(AuthAuditLog::query()->where('event', 'media_derivative_rebuilt')->sole()->metadata['reviewed_copy']);
    }

    public function test_a_heif_photo_gets_a_display_preview_up_to_2048_pixels_and_a_480_pixel_thumbnail(): void
    {
        $media = $this->photo(['mime_type' => 'image/heic', 'thumbnail_key' => null]);

        $this->start($media, 'display')->assertCreated()->assertJsonPath('data.method', 'heif_preview')->assertJsonPath('data.max_edge', 2048);
        $this->complete($this->upload($media, $this->jpeg(2048, 1024), 'display'))->assertOk();
        $this->assertStringStartsWith('uploads/displays/'.$media->ulid.'-', (string) $media->fresh()->display_key);
        $this->assertSame([2048, 1024], [$media->fresh()->display_width, $media->fresh()->display_height]);
        $this->assertNull($media->fresh()->thumbnail_key);
        $this->complete($this->upload($media->fresh(), $this->jpeg(2049, 10), 'display'))->assertUnprocessable()->assertJsonPath('code', 'too_large_dimensions');

        // Its grid tile is a 480px thumbnail decoded from the original, not the preview.
        $this->start($media->fresh())->assertCreated()->assertJsonPath('data.method', 'heif_thumbnail')->assertJsonPath('data.max_edge', 480);
        $this->complete($this->upload($media->fresh(), $this->jpeg(481, 10)))->assertUnprocessable()->assertJsonPath('code', 'too_large_dimensions');
        $this->complete($this->upload($media->fresh(), $this->jpeg(480, 240)))->assertOk();
        $this->assertNotNull($media->fresh()->thumbnail_key);
    }

    public function test_display_copies_are_scanned_rebuilt_and_counted_for_photos_that_need_one(): void
    {
        $disk = Storage::disk('photos');
        $large = $this->photo(['size_bytes' => 3_000_000]);
        $wide = $this->photo(['size_bytes' => 200_000, 'photo_width' => 4032, 'photo_height' => 3024]);
        $heif = $this->photo(['mime_type' => 'image/heic', 'size_bytes' => 400_000]);
        $small = $this->photo(['size_bytes' => 200_000]);
        $gif = $this->photo(['mime_type' => 'image/gif', 'size_bytes' => 3_000_000]);
        $present = $this->photo(['size_bytes' => 3_000_000, 'display_key' => 'uploads/displays/present.jpg']);
        $disk->put('uploads/displays/present.jpg', 'ok');
        $approved = $this->photo(['size_bytes' => 3_000_000, 'moderation_status' => ModerationStatus::Approved, 'display_key' => 'uploads/displays/approved.jpg']);
        $disk->put('uploads/displays/approved.jpg', 'ok');
        Media::factory()->video()->create(['disk' => 's3', 'size_bytes' => 9_000_000]);

        $data = collect($this->actingAs($this->admin)->getJson('/api/admin/media/thumbnails/scan?kind=display&limit=200')
            ->assertOk()->assertJsonPath('meta.kind', 'display')->assertJsonPath('meta.scanned', 7)
            ->json('data'))->keyBy('id');
        $this->assertSame(['missing'], $data[$large->id]['issues']);
        $this->assertSame(['missing'], $data[$wide->id]['issues']);
        $this->assertSame(['preview_missing'], $data[$heif->id]['issues']);
        $this->assertSame(['reviewed_copy_missing'], $data[$approved->id]['issues']);
        $this->assertFalse($data->has($small->id));
        $this->assertFalse($data->has($gif->id));
        $this->assertFalse($data->has($present->id));
        $this->start($small, 'display')->assertUnprocessable()->assertJsonPath('code', 'not_needed');
        $this->start($gif, 'display')->assertUnprocessable()->assertJsonPath('code', 'not_needed');

        $this->artisan('media:thumbnails:check', ['--kind' => 'display', '--json' => true])->assertSuccessful()
            ->expectsOutputToContain('"kind": "display"')
            ->expectsOutputToContain('"with_issues": 4')
            ->expectsOutputToContain('"missing": 2')
            ->expectsOutputToContain('"preview_missing": 1');
        $this->artisan('media:thumbnails:check', ['--kind' => 'poster'])->assertFailed();

        $this->start($large, 'display')->assertCreated()->assertJsonPath('data.method', 'photo_display')->assertJsonPath('data.max_edge', 2048);
        foreach ([$large, $wide, $heif] as $media) {
            $this->complete($this->upload($media->fresh(), $this->jpeg(2048, 1536), 'display'))->assertOk();
        }
        $rebuild = $this->upload($approved->fresh(), $this->jpeg(1600, 1200), 'display');
        $this->complete($rebuild)->assertOk();
        $approved->refresh();
        $this->assertSame($approved->reviewed_display_key, $approved->playbackDisplayKey());
        $this->assertStringStartsWith('uploads/reviewed-displays/'.$approved->ulid.'-', (string) $approved->reviewed_display_key);
        $disk->assertMissing('uploads/displays/approved.jpg');

        $this->artisan('media:thumbnails:check', ['--kind' => 'display', '--json' => true])->assertSuccessful()
            ->expectsOutputToContain('"with_issues": 0');
    }

    public function test_chosen_posters_and_videos_are_never_rebuilt(): void
    {
        $poster = Media::factory()->video()->approved()->create([
            'disk' => 's3', 'thumbnail_key' => 'posters/chosen.jpg', 'reviewed_thumbnail_key' => 'posters/chosen-reviewed.jpg',
        ]);
        Storage::disk('photos')->put('posters/chosen.jpg', 'poster');
        $video = Media::factory()->video()->create(['disk' => 's3']);

        $this->start($poster)->assertUnprocessable()->assertJsonPath('code', 'chosen_poster');
        $this->start($video)->assertUnprocessable()->assertJsonPath('code', 'needs_transcoder');
        $this->start($this->photo(['moderation_status' => ModerationStatus::Rejected]))->assertUnprocessable()->assertJsonPath('code', 'rejected');
        $this->start($this->photo(['reviewed_thumbnail_key' => 'uploads/reviewed-thumbnails/snapshot.jpg']))
            ->assertUnprocessable()->assertJsonPath('code', 'review_snapshot');
        $this->postJson("/api/admin/media/{$video->id}/derivative-rebuilds", ['kind' => 'poster'])->assertUnprocessable()->assertJsonValidationErrors('kind');

        $this->assertSame(['posters/chosen.jpg', 'posters/chosen-reviewed.jpg'], [$poster->fresh()->thumbnail_key, $poster->fresh()->reviewed_thumbnail_key]);
        Storage::disk('photos')->assertExists('posters/chosen.jpg');
        $this->assertSame(0, MediaDerivativeRebuild::query()->count());
    }

    public function test_a_stale_completion_is_refused_and_its_upload_removed(): void
    {
        $media = $this->photo();
        $first = $this->upload($media, $this->jpeg());
        $second = $this->upload($media, $this->jpeg(200, 100));

        // The first rebuild wins; the second was started against the old state.
        $this->complete($first)->assertOk();
        $this->complete($second)->assertConflict()->assertJsonPath('code', 'stale');
        // The signed PUT could still land until its tombstone expires.
        $this->travel(32)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($second->object_key);
        Storage::disk('photos')->assertExists($first->object_key);
        $this->assertSame($first->object_key, $media->fresh()->thumbnail_key);
        $this->assertSame([MediaDerivativeRebuild::STATUS_FAILED, 'stale'], [$second->fresh()->status, $second->fresh()->error]);
        $this->complete($second)->assertConflict()->assertJsonPath('code', 'closed');

        // Reviewed between start and completion: never published unreviewed.
        $reviewed = $this->photo();
        $rebuild = $this->upload($reviewed, $this->jpeg());
        $reviewed->forceFill(['moderation_status' => ModerationStatus::Approved])->save();
        $this->complete($rebuild)->assertConflict();
        // The signed PUT could still land until its tombstone expires.
        $this->travel(32)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($rebuild->object_key);
        $this->assertNull($reviewed->fresh()->thumbnail_key);

        // Deleted while the browser worked.
        $deleted = $this->photo();
        $rebuild = $this->upload($deleted, $this->jpeg());
        $deleted->delete();
        $this->get("/api/admin/media/derivative-rebuilds/{$rebuild->ulid}/source")->assertConflict();
        $this->complete($rebuild)->assertConflict();
        // The signed PUT could still land until its tombstone expires.
        $this->travel(32)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($rebuild->object_key);
    }

    public function test_wrong_or_oversized_uploads_are_refused_and_removed(): void
    {
        $media = $this->photo();

        $notJpeg = $this->upload($media, 'not-an-image');
        $this->complete($notJpeg)->assertUnprocessable()->assertJsonPath('code', 'not_jpeg');
        // The signed PUT could still land until its tombstone expires.
        $this->travel(32)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($notJpeg->object_key);

        $png = $this->upload($media, UploadedFile::fake()->image('t.png', 10, 10)->getContent());
        $this->complete($png)->assertUnprocessable()->assertJsonPath('code', 'not_jpeg');

        $this->complete($this->upload($media, $this->jpeg(481, 10)))->assertUnprocessable()->assertJsonPath('code', 'too_large_dimensions');

        $mismatch = $this->upload($media, $this->jpeg());
        Storage::disk('photos')->put($mismatch->object_key, $this->jpeg(100, 100));
        $this->complete($mismatch)->assertUnprocessable()->assertJsonPath('code', 'size_mismatch');

        $missing = $this->upload($media, $this->jpeg());
        Storage::disk('photos')->delete($missing->object_key);
        $this->complete($missing)->assertUnprocessable()->assertJsonPath('code', 'upload_missing');

        config(['media.thumbnail.max_bytes' => 50]);
        $ulid = $this->start($media)->json('data.rebuild');
        $this->postJson("/api/admin/media/derivative-rebuilds/{$ulid}/upload", ['size' => 51])->assertUnprocessable()->assertJsonValidationErrors('size');
        $big = $this->upload($media, str_repeat('x', 50));
        Storage::disk('photos')->put($big->object_key, str_repeat('x', 51));
        $this->complete($big)->assertUnprocessable()->assertJsonPath('code', 'too_large');
        // The signed PUT could still land until its tombstone expires.
        $this->travel(32)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($big->object_key);

        $unsigned = MediaDerivativeRebuild::query()->where('ulid', $this->start($media)->json('data.rebuild'))->firstOrFail();
        $this->complete($unsigned)->assertUnprocessable()->assertJsonPath('code', 'not_uploaded');

        $this->assertNull($media->fresh()->thumbnail_key);
        $this->assertSame(0, AuthAuditLog::query()->where('event', 'media_derivative_rebuilt')->count());
    }

    public function test_each_step_has_its_own_admin_limiter(): void
    {
        $steps = [
            'api/admin/media/thumbnails/scan' => 'admin-derivative-scan',
            'api/admin/media/{media}/derivative-rebuilds' => 'admin-derivative-start',
            'api/admin/media/derivative-rebuilds/{rebuild}/source' => 'admin-derivative-source',
            'api/admin/media/derivative-rebuilds/{rebuild}/upload' => 'admin-derivative-upload',
            'api/admin/media/derivative-rebuilds/{rebuild}/complete' => 'admin-derivative-complete',
        ];
        foreach ($steps as $uri => $limiter) {
            $route = collect(Route::getRoutes()->getRoutes())->first(fn ($candidate): bool => $candidate->uri() === $uri);
            $this->assertNotNull($route, $uri);
            $this->assertContains('throttle:'.$limiter, $route->gatherMiddleware(), $uri);
            $this->assertContains('can:admin-only', $route->gatherMiddleware(), $uri);
        }

        $this->actingAs($this->admin);
        for ($i = 0; $i < RateLimits::ADMIN_DERIVATIVE_PER_MINUTE['admin-derivative-scan']; $i++) {
            $this->getJson('/api/admin/media/thumbnails/scan')->assertOk();
        }
        $this->getJson('/api/admin/media/thumbnails/scan')->assertTooManyRequests();
        // Another step's bucket is untouched.
        $this->start($this->photo())->assertCreated();
    }

    public function test_renewing_a_same_size_put_extends_the_rebuild_tombstone(): void
    {
        $bytes = $this->jpeg();
        $rebuild = $this->upload($this->photo(), $bytes);
        $this->travel(25)->minutes();
        $this->postJson("/api/admin/media/derivative-rebuilds/{$rebuild->ulid}/upload", ['size' => strlen($bytes)])->assertOk();
        Storage::disk('photos')->put($rebuild->object_key, 'invalid');
        $this->complete($rebuild)->assertUnprocessable();

        $this->travel(10)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertExists($rebuild->object_key);
        $this->travel(22)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($rebuild->object_key);
    }

    public function test_abandoned_rebuilds_are_closed_and_their_objects_deleted_by_prune(): void
    {
        $media = $this->photo();
        $abandoned = $this->upload($media, $this->jpeg());
        $recent = $this->upload($media, $this->jpeg(100, 50));
        $abandoned->forceFill(['created_at' => now()->subDays(2)])->save();

        $this->artisan('media:prune-orphans', ['--dry-run' => true])->assertSuccessful();
        Storage::disk('photos')->assertExists($abandoned->object_key);

        $this->artisan('media:prune-orphans')->assertSuccessful();
        // The signed PUT could still land until its tombstone expires.
        $this->travel(32)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($abandoned->object_key);
        Storage::disk('photos')->assertExists($recent->object_key);
        $this->assertSame([MediaDerivativeRebuild::STATUS_FAILED, 'abandoned'], [$abandoned->fresh()->status, $abandoned->fresh()->error]);
        $this->assertSame(MediaDerivativeRebuild::STATUS_UPLOADING, $recent->fresh()->status);
    }

    public function test_check_command_counts_reasons_without_writing(): void
    {
        $this->photo();
        $this->photo(['mime_type' => 'image/heic']);
        $this->photo(['thumbnail_key' => 'uploads/thumbnails/gone.jpg']);
        Media::factory()->video()->create(['disk' => 's3']);
        $before = Media::query()->orderBy('id')->get(['id', 'thumbnail_key', 'reviewed_thumbnail_key', 'updated_at'])->toArray();

        $this->artisan('media:thumbnails:check', ['--json' => true])->assertSuccessful()
            ->expectsOutputToContain('"with_issues": 4')
            ->expectsOutputToContain('"rebuildable": 3')
            ->expectsOutputToContain('"needs_transcoder": 1')
            ->expectsOutputToContain('"kind": "thumbnail"')
            ->expectsOutputToContain('"missing": 3');
        $this->artisan('media:thumbnails:check', ['--limit' => 2])->assertSuccessful()->expectsOutputToContain('Resume with --after=');
        $this->artisan('media:thumbnails:check', ['--type' => 'audio'])->assertFailed();

        $this->assertSame($before, Media::query()->orderBy('id')->get(['id', 'thumbnail_key', 'reviewed_thumbnail_key', 'updated_at'])->toArray());
        $this->assertSame(0, MediaDerivativeRebuild::query()->count());
    }

    public function test_the_rebuild_table_migration_creates_the_ledger(): void
    {
        $this->assertTrue(Schema::hasColumns('media_derivative_rebuilds', [
            'ulid', 'media_id', 'user_id', 'kind', 'disk', 'object_key', 'reviewed_key', 'source_key',
            'expected_working_key', 'expected_reviewed_key', 'expected_moderation_status', 'issues', 'size_bytes',
            'status', 'error', 'completed_at',
        ]));
    }
}
