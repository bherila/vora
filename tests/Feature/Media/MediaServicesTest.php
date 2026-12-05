<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\MediaType;
use App\Models\Interest;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\HlsService;
use App\Services\Media\MediaModerationService;
use App\Services\Media\MediaService;
use App\Services\Media\MediaUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

class MediaServicesTest extends TestCase
{
    use RefreshDatabase;

    public function test_soft_delete_aborts_pending_multipart_upload(): void
    {
        $media = Media::factory()->pendingUpload()->create([
            'disk' => 'photos',
            'multipart_upload_id' => 'upload-123',
            'multipart_part_size_bytes' => 16 * 1024 * 1024,
            'multipart_initiated_at' => now(),
        ]);

        $this->mock(FileStorageService::class, function ($mock) use ($media): void {
            $mock->shouldReceive('abortMultipartUpload')
                ->once()
                ->with('photos', $media->object_key, 'upload-123');
        });

        app(MediaService::class)->softDelete($media);

        $fresh = Media::withTrashed()->findOrFail($media->id);
        $this->assertTrue($fresh->trashed());
        $this->assertNull($fresh->multipart_upload_id);
        $this->assertNull($fresh->multipart_part_size_bytes);
        $this->assertNull($fresh->multipart_initiated_at);
    }

    public function test_create_pending_upload_persists_record_and_interests(): void
    {
        $this->mock(FileStorageService::class, function ($mock): void {
            // The declared size is bound into the presigned PUT.
            $mock->shouldReceive('getSignedUploadUrl')->once()->withArgs(fn (string $disk, string $key, string $type, int $length): bool => $length === 2048)->andReturn([
                'url' => 'https://r2.example/signed-put',
                'headers' => ['Content-Type' => 'image/jpeg'],
            ]);
        });

        $user = User::factory()->approved()->create();
        $interest = Interest::query()->create(['name' => 'Cycling']);

        $result = app(MediaUploadService::class)->createPendingUpload(
            $user,
            MediaType::Photo,
            'My Vacation.JPG',
            'image/jpeg',
            'Vacation',
            Audience::Everyone,
            [$interest->id],
            expectedSizeBytes: 2048,
        );

        $media = $result['media'];
        $this->assertSame('https://r2.example/signed-put', $result['upload_url']);
        $this->assertSame('pending', $media->upload_status);
        $this->assertSame('photos', $media->disk);
        $this->assertStringStartsWith('uploads/'.$user->id.'/', $media->object_key);
        $this->assertStringEndsWith('.jpg', $media->object_key);
        $this->assertTrue($media->interests->contains($interest));
        $this->assertSame([$interest->id], $user->fresh()->last_media_interest_ids);
    }

    public function test_complete_upload_marks_ready_with_real_size(): void
    {
        Storage::fake('photos');
        $media = Media::factory()->pendingUpload()->create(['disk' => 'photos']);
        Storage::disk('photos')->put($media->object_key, str_repeat('x', 1234));

        $ok = app(MediaUploadService::class)->completeUpload($media);

        $this->assertTrue($ok);
        $this->assertSame('ready', $media->fresh()->upload_status);
        $this->assertSame(1234, $media->fresh()->size_bytes);
    }

    public function test_complete_upload_returns_false_when_object_missing(): void
    {
        Storage::fake('photos');
        $media = Media::factory()->pendingUpload()->create(['disk' => 'photos']);

        $this->assertFalse(app(MediaUploadService::class)->completeUpload($media));
        $this->assertSame('pending', $media->fresh()->upload_status);
    }

    public function test_complete_upload_rejects_oversized_object(): void
    {
        Storage::fake('photos');
        config(['media.photo.max_bytes' => 10]);
        $media = Media::factory()->pendingUpload()->create(['disk' => 'photos']);
        Storage::disk('photos')->put($media->object_key, str_repeat('x', 100));

        $this->assertFalse(app(MediaUploadService::class)->completeUpload($media));
        Storage::disk('photos')->assertMissing($media->object_key);
        $this->assertDatabaseMissing('media', ['id' => $media->id]);
    }

    public function test_complete_upload_keeps_thumbnail_within_size_limit(): void
    {
        Storage::fake('photos');
        config(['media.thumbnail.max_bytes' => 1000]);
        $media = Media::factory()->pendingUpload()->create([
            'disk' => 'photos',
            'thumbnail_key' => 'uploads/thumbnails/0/thumb.jpg',
        ]);
        Storage::disk('photos')->put($media->object_key, str_repeat('x', 100));
        Storage::disk('photos')->put($media->thumbnail_key, str_repeat('t', 500));

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));

        $fresh = $media->fresh();
        $this->assertSame('uploads/thumbnails/0/thumb.jpg', $fresh->thumbnail_key);
        Storage::disk('photos')->assertExists('uploads/thumbnails/0/thumb.jpg');
    }

    public function test_complete_upload_drops_oversized_thumbnail_but_keeps_source(): void
    {
        Storage::fake('photos');
        config(['media.thumbnail.max_bytes' => 100]);
        $media = Media::factory()->pendingUpload()->create([
            'disk' => 'photos',
            'thumbnail_key' => 'uploads/thumbnails/0/thumb.jpg',
        ]);
        Storage::disk('photos')->put($media->object_key, str_repeat('x', 50));
        // The client PUT a multi-megabyte image to the thumbnail URL.
        Storage::disk('photos')->put($media->thumbnail_key, str_repeat('t', 5000));

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));

        $fresh = $media->fresh();
        // Source upload still succeeds and is reviewable...
        $this->assertSame('ready', $fresh->upload_status);
        // ...but the oversized thumbnail is discarded, not served.
        $this->assertNull($fresh->thumbnail_key);
        Storage::disk('photos')->assertMissing('uploads/thumbnails/0/thumb.jpg');
    }

    public function test_complete_upload_drops_thumbnail_key_when_object_missing(): void
    {
        Storage::fake('photos');
        $media = Media::factory()->pendingUpload()->create([
            'disk' => 'photos',
            'thumbnail_key' => 'uploads/thumbnails/0/thumb.jpg',
        ]);
        Storage::disk('photos')->put($media->object_key, 'data');
        // Thumbnail was never PUT.

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));
        $this->assertNull($media->fresh()->thumbnail_key);
    }

    public function test_complete_upload_resets_premature_approval_to_pending(): void
    {
        Storage::fake('photos');
        $admin = User::factory()->admin()->create();
        $media = Media::factory()->pendingUpload()->create(['disk' => 'photos']);
        // Simulate the bypass: approved before the object was uploaded.
        $media->approve($admin, 'too soon');
        Storage::disk('photos')->put($media->object_key, 'data');

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));

        $fresh = $media->fresh();
        $this->assertTrue($fresh->isPendingReview());
        $this->assertNull($fresh->moderated_by_user_id);
    }

    public function test_complete_upload_aborts_active_multipart_session_before_marking_ready(): void
    {
        $this->mock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('fileExists')->with('s3', 'uploads/0/video.mp4')->andReturn(true);
            $mock->shouldReceive('getFileSize')->with('s3', 'uploads/0/video.mp4')->andReturn(1024);
            $mock->shouldReceive('abortMultipartUpload')->once()->with('s3', 'uploads/0/video.mp4', 'upload-123')->andReturn(true);
        });

        $media = Media::factory()->video()->pendingUpload()->create([
            'disk' => 's3',
            'object_key' => 'uploads/0/video.mp4',
            'multipart_upload_id' => 'upload-123',
            'multipart_part_size_bytes' => 16 * 1024 * 1024,
            'multipart_initiated_at' => now(),
        ]);

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));

        $fresh = $media->fresh();
        $this->assertSame('ready', $fresh->upload_status);
        $this->assertNull($fresh->multipart_upload_id);
    }

    public function test_multipart_presign_rejects_parts_beyond_media_size_limit(): void
    {
        $this->mock(FileStorageService::class, function ($mock): void {
            $mock->shouldNotReceive('getSignedMultipartUploadPartUrl');
        });

        $media = Media::factory()->video()->pendingUpload()->create([
            'multipart_upload_id' => 'upload-123',
            'multipart_part_size_bytes' => 16 * 1024 * 1024,
            'multipart_max_part_number' => 2,
            'multipart_initiated_at' => now(),
        ]);

        $service = app(MediaUploadService::class);

        // A part number beyond the server-tracked max is rejected.
        $this->assertNull($service->signedMultipartPartUrls($media, 'upload-123', [3], [3 => 1024]));

        // A part whose declared size exceeds the session part size is rejected.
        $this->assertNull($service->signedMultipartPartUrls(
            $media,
            'upload-123',
            [1],
            [1 => 16 * 1024 * 1024 + 1],
        ));
    }

    public function test_complete_upload_is_idempotent_and_keeps_review_when_already_ready(): void
    {
        Storage::fake('photos');
        $media = Media::factory()->approved()->create(['disk' => 'photos']); // ready + approved

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));
        $this->assertTrue($media->fresh()->isApprovedContent());
    }

    public function test_approval_copies_reviewed_source_and_thumbnail_before_serving(): void
    {
        Storage::fake('photos');
        $admin = User::factory()->admin()->create();
        $media = Media::factory()->create([
            'disk' => 'photos',
            'object_key' => 'uploads/0/source.jpg',
            'thumbnail_key' => 'uploads/thumbnails/0/source.jpg',
            'mime_type' => 'image/jpeg',
        ]);
        Storage::disk('photos')->put($media->object_key, 'benign source');
        Storage::disk('photos')->put($media->thumbnail_key, 'benign thumbnail');

        $this->assertTrue(app(MediaModerationService::class)->approve($media, $admin));

        $fresh = $media->fresh();
        $this->assertTrue($fresh->isApprovedContent());
        $this->assertSame($fresh->reviewed_object_key, $fresh->playbackObjectKey());
        $this->assertSame($fresh->reviewed_thumbnail_key, $fresh->playbackThumbnailKey());
        $this->assertSame('benign source', Storage::disk('photos')->get($fresh->reviewed_object_key));
        $this->assertSame('benign thumbnail', Storage::disk('photos')->get($fresh->reviewed_thumbnail_key));

        Storage::disk('photos')->put($media->object_key, 'swapped source');
        Storage::disk('photos')->put($media->thumbnail_key, 'swapped thumbnail');

        $this->assertSame('benign source', Storage::disk('photos')->get($fresh->reviewed_object_key));
        $this->assertSame('benign thumbnail', Storage::disk('photos')->get($fresh->reviewed_thumbnail_key));
    }

    public function test_reviewed_video_prefix_keeps_raw_uploads_photos_and_thumbnails_outside_the_scan_prefix(): void
    {
        config(['media.key_prefix' => 'uploads', 'media.reviewed_key_prefix' => 'videos/reviewed']);
        Storage::fake('s3');
        Storage::fake('photos');
        $admin = User::factory()->admin()->create();
        $video = Media::factory()->video()->create([
            'disk' => 's3', 'object_key' => 'uploads/raw.mp4', 'thumbnail_key' => 'uploads/poster.jpg',
        ]);
        $photo = Media::factory()->create(['disk' => 'photos', 'object_key' => 'uploads/raw.jpg']);
        Storage::disk('s3')->put($video->object_key, 'video');
        Storage::disk('photos')->put($video->thumbnail_key, 'poster');
        Storage::disk('photos')->put($photo->object_key, 'photo');

        $moderation = app(MediaModerationService::class);
        $this->assertTrue($moderation->approve($video, $admin));
        $this->assertTrue($moderation->approve($photo, $admin));
        $this->assertStringStartsWith('videos/reviewed/', $video->reviewed_object_key);
        $this->assertStringStartsWith('uploads/reviewed/', $photo->reviewed_object_key);
        $this->assertStringStartsWith('uploads/reviewed-thumbnails/', $video->reviewed_thumbnail_key);
        Storage::disk('s3')->assertExists('uploads/raw.mp4');
        Storage::disk('s3')->assertExists($video->reviewed_object_key);
        $this->assertSame('video', Storage::disk('s3')->get($video->playbackObjectKey()));
    }

    public function test_reviewed_video_prefix_defaults_to_the_existing_source_prefix(): void
    {
        config(['media.key_prefix' => 'uploads', 'media.reviewed_key_prefix' => null]);
        Storage::fake('s3');
        $media = Media::factory()->video()->create(['disk' => 's3']);
        Storage::disk('s3')->put($media->object_key, 'video');
        $this->assertTrue(app(MediaModerationService::class)->approve($media, User::factory()->admin()->create()));
        $this->assertStringStartsWith('uploads/reviewed/', $media->reviewed_object_key);
    }

    public function test_completion_clears_previous_reviewed_copies_when_reentering_review(): void
    {
        Storage::fake('photos');
        $media = Media::factory()->pendingUpload()->create([
            'disk' => 'photos',
            'reviewed_object_key' => 'uploads/reviewed/0/old.jpg',
            'reviewed_thumbnail_key' => 'uploads/reviewed-thumbnails/0/old.jpg',
        ]);
        Storage::disk('photos')->put($media->object_key, 'new source');

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));

        $fresh = $media->fresh();
        $this->assertNull($fresh->reviewed_object_key);
        $this->assertNull($fresh->reviewed_thumbnail_key);
        $this->assertTrue($fresh->isPendingReview());
    }

    public function test_hls_status_processing_then_ready_with_proxy_url(): void
    {
        Storage::fake('hls');
        URL::forceRootUrl('https://configured-host.example');
        $media = Media::factory()->video()->preparedForReview()->create(['disk' => 's3']);
        $service = app(HlsService::class);

        $this->assertSame('processing', $service->status($media)['status']);

        Storage::disk('hls')->put(
            'mappings/'.$media->playbackObjectKey().'.json',
            json_encode(['contentId' => 'sha256:abc']),
        );

        // The recheck guard caches the last lookup, so move past its window.
        $this->travel(3)->minutes();
        $resolved = $service->status($media->fresh());
        $this->assertSame('ready', $resolved['status']);
        $this->assertSame("/api/media/{$media->id}/hls/master.m3u8", $resolved['master_url']);
        $this->assertSame('sha256:abc', $media->fresh()->hls_content_id);
    }

    public function test_hls_resolves_approved_video_from_reviewed_copy_key(): void
    {
        Storage::fake('hls');
        $media = Media::factory()->video()->approved()->create([
            'disk' => 's3',
            'object_key' => 'uploads/0/original.mp4',
            'reviewed_object_key' => 'uploads/reviewed/0/original.mp4',
        ]);
        Storage::disk('hls')->put('mappings/uploads/0/original.mp4.json', json_encode(['contentId' => 'sha256:source']));
        Storage::disk('hls')->put('mappings/uploads/reviewed/0/original.mp4.json', json_encode(['contentId' => 'sha256:reviewed']));

        $resolved = app(HlsService::class)->status($media);

        $this->assertSame('ready', $resolved['status']);
        $this->assertSame('sha256:reviewed', $media->fresh()->hls_content_id);
    }

    public function test_hls_manifest_rewrites_child_uris_and_segments_presign(): void
    {
        Storage::fake('hls');
        $media = Media::factory()->video()->preparedForReview()->create(['disk' => 's3']);
        Storage::disk('hls')->put('mappings/'.$media->playbackObjectKey().'.json', json_encode(['contentId' => 'sha256:abc']));
        Storage::disk('hls')->put('by-id/sha256:abc/master.m3u8', "#EXTM3U\n720p/index.m3u8\n");

        $service = app(HlsService::class);
        $this->assertTrue($service->ensureResolved($media->fresh()));

        $manifest = $service->manifest($media->fresh(), 'master.m3u8', fn (string $p): string => 'https://app.test/proxy/'.$p);
        $this->assertNotNull($manifest);
        $this->assertStringContainsString('https://app.test/proxy/720p/index.m3u8', $manifest['body']);

        $this->assertFalse($service->isSafeRelativePath('../secret'));
        $this->assertTrue($service->isManifestPath('720p/index.m3u8'));
    }

    public function test_delete_removes_source_object_and_row(): void
    {
        Storage::fake('photos');
        Storage::fake('hls');
        config(['media.pdq_disk' => 'hls', 'filesystems.disks.hls.bucket' => 'hls-test']);
        $media = Media::factory()->create(['disk' => 'photos']);
        Storage::disk('photos')->put($media->object_key, 'data');
        Storage::disk('hls')->put('image-mappings/'.$media->object_key.'.json', json_encode(['pdqHash' => str_repeat('0', 64)]));

        app(MediaService::class)->delete($media);

        Storage::disk('photos')->assertMissing($media->object_key);
        Storage::disk('hls')->assertMissing('image-mappings/'.$media->object_key.'.json');
        $this->assertDatabaseMissing('media', ['id' => $media->id]);
    }

    public function test_delete_removes_sources_and_leaves_hls_output_to_the_transcoder(): void
    {
        Storage::fake('videos');
        Storage::fake('hls');
        config(['media.hls_disk' => 'hls']);
        $media = Media::factory()->video()->approved()->create([
            'disk' => 'videos',
            'object_key' => 'uploads/0/video.mp4',
            'reviewed_object_key' => 'videos/reviewed/0/video.mp4',
            'hls_content_id' => 'sha256:abc',
        ]);
        Storage::disk('videos')->put($media->object_key, 'video');
        Storage::disk('videos')->put($media->reviewed_object_key, 'video');
        Storage::disk('hls')->put('mappings/videos/reviewed/0/video.mp4.json', json_encode(['contentId' => 'sha256:abc']));
        Storage::disk('hls')->put('by-id/sha256:abc/master.m3u8', '#EXTM3U');

        app(MediaService::class)->delete($media);

        // Deleting the sources is what lets the transcoder's cleanup find the
        // orphaned mapping and drop the output if nothing else maps to it.
        Storage::disk('videos')->assertMissing('uploads/0/video.mp4');
        Storage::disk('videos')->assertMissing('videos/reviewed/0/video.mp4');
        Storage::disk('hls')->assertExists('mappings/videos/reviewed/0/video.mp4.json');
        Storage::disk('hls')->assertExists('by-id/sha256:abc/master.m3u8');
        $this->assertDatabaseMissing('media', ['id' => $media->id]);
    }

    public function test_purging_one_duplicate_keeps_output_another_video_maps_to_before_it_is_played(): void
    {
        Storage::fake('videos');
        Storage::fake('hls');
        config(['media.hls_disk' => 'hls']);
        $played = Media::factory()->video()->approved()->create(['disk' => 'videos', 'object_key' => 'uploads/0/a.mp4', 'hls_content_id' => 'sha256:same']);
        // The transcoder deduplicated this upload onto the same output, but
        // nobody has played it yet, so its row has no content id.
        $unplayed = Media::factory()->video()->approved()->create(['disk' => 'videos', 'object_key' => 'uploads/0/b.mp4']);
        foreach ([$played, $unplayed] as $video) {
            Storage::disk('videos')->put($video->object_key, 'same bytes');
            Storage::disk('hls')->put('mappings/'.$video->object_key.'.json', json_encode(['contentId' => 'sha256:same']));
        }
        Storage::disk('hls')->put('by-id/sha256:same/master.m3u8', '#EXTM3U');

        app(MediaService::class)->delete($played);

        // The transcoder treats a mapped source as done and never rebuilds
        // missing output, so deleting this tree would break the other video.
        Storage::disk('hls')->assertExists('by-id/sha256:same/master.m3u8');
        $this->assertTrue(app(HlsService::class)->ensureResolved($unplayed->fresh()));
        $this->assertNotNull(app(HlsService::class)->manifest($unplayed->fresh(), 'master.m3u8', fn (string $path): string => $path));
    }
}
