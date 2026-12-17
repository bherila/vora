<?php

namespace Tests\Feature\Media;

use App\Enums\MediaDerivativeKind;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaDerivativeRebuildService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Mockery\MockInterface;
use Tests\TestCase;

class RekeyOpaqueMediaTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        config(['filesystems.disks.hls.bucket' => 'hls-test', 'media.pdq_disk' => 'hls']);
        $this->owner = User::factory()->approved()->create(['id' => 7319]);
    }

    /** A photo with every legacy key the app has ever written for one. */
    private function legacyPhoto(): Media
    {
        $media = Media::factory()->for($this->owner)->approved()->create(['created_at' => now()->subDay()]);
        $ulid = $media->ulid;
        $media->forceFill([
            'object_key' => "uploads/7319/{$ulid}.jpg",
            'reviewed_object_key' => "uploads/reviewed/7319/{$ulid}.jpg",
            'thumbnail_key' => "uploads/thumbnails/7319/{$ulid}.jpg",
            'reviewed_thumbnail_key' => "uploads/reviewed-thumbnails/7319/{$ulid}.jpg",
        ])->save();
        foreach (['object_key' => 'original', 'reviewed_object_key' => 'reviewed', 'thumbnail_key' => 'thumb', 'reviewed_thumbnail_key' => 'reviewed-thumb'] as $column => $bytes) {
            Storage::disk('photos')->put($media->{$column}, $bytes);
        }

        return $media;
    }

    /** @return array{int, string} */
    private function rekey(string ...$options): array
    {
        $parameters = [];
        foreach ($options as $option) {
            [$name, $value] = array_pad(explode('=', $option, 2), 2, true);
            $parameters[$name] = $value;
        }
        $code = Artisan::call('media:rekey-opaque', $parameters);

        return [$code, Artisan::output()];
    }

    public function test_closing_a_rebuild_does_not_bypass_the_legacy_rollback_window(): void
    {
        $media = $this->legacyPhoto();
        $rebuilds = app(MediaDerivativeRebuildService::class);
        $rebuilds->start(User::factory()->admin()->create(), $media, MediaDerivativeKind::Thumbnail);

        $this->assertSame(0, $this->rekey('--apply')[0]);
        $this->assertNotSame($media->reviewed_object_key, $media->fresh()->reviewed_object_key);
        $rebuilds->pruneAbandoned(now()->addDay());
        Storage::disk('photos')->assertExists([$media->reviewed_object_key, $media->thumbnail_key, $media->reviewed_thumbnail_key]);
        $this->travel(25)->hours();
        $this->assertSame(0, $this->rekey('--delete-old', '--apply')[0]);
        Storage::disk('photos')->assertMissing([$media->reviewed_object_key, $media->thumbnail_key, $media->reviewed_thumbnail_key]);
    }

    public function test_dry_run_is_the_default_and_writes_nothing(): void
    {
        $media = $this->legacyPhoto();
        $before = Storage::disk('photos')->allFiles();

        [$code, $output] = $this->rekey();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('dry run', $output);
        $this->assertStringContainsString('objects to copy: 4', $output);
        $this->assertStringContainsString('rows that would switch: 1', $output);
        $this->assertSame($before, Storage::disk('photos')->allFiles());
        $this->assertSame("uploads/7319/{$media->ulid}.jpg", $media->fresh()->object_key);
        $this->assertSame(0, DB::table('media_key_moves')->count());
        $this->assertStringNotContainsString('uploads/', $output);
        $this->assertStringNotContainsString('7319', $output);
    }

    public function test_apply_copies_verifies_and_switches_without_deleting_the_old_objects(): void
    {
        $media = $this->legacyPhoto();
        $ulid = $media->ulid;

        [$code, $output] = $this->rekey('--apply');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('objects copied: 4', $output);
        $this->assertStringContainsString('rows switched: 1', $output);
        $this->assertStringNotContainsString('uploads/', $output);
        $fresh = $media->fresh();
        $this->assertSame("uploads/{$ulid}.jpg", $fresh->object_key);
        $this->assertSame("uploads/reviewed/{$ulid}.jpg", $fresh->reviewed_object_key);
        $this->assertSame("uploads/thumbnails/{$ulid}.jpg", $fresh->thumbnail_key);
        $this->assertSame("uploads/reviewed-thumbnails/{$ulid}.jpg", $fresh->reviewed_thumbnail_key);
        $this->assertSame('reviewed', Storage::disk('photos')->get($fresh->reviewed_object_key));
        $this->assertSame('reviewed-thumb', Storage::disk('photos')->get($fresh->reviewed_thumbnail_key));
        // The legacy objects stay until the separate delete pass.
        Storage::disk('photos')->assertExists("uploads/7319/{$ulid}.jpg");
        Storage::disk('photos')->assertExists("uploads/thumbnails/7319/{$ulid}.jpg");
        $this->assertSame(4, DB::table('media_key_moves')->where('media_id', $media->id)->whereNull('old_deleted_at')->count());

        // Idempotent: a second run finds nothing left to move.
        [$again, $output] = $this->rekey('--apply');
        $this->assertSame(0, $again);
        $this->assertStringNotContainsString('rows switched', $output);
        $this->assertSame(4, DB::table('media_key_moves')->count());
    }

    public function test_video_sources_stay_put_while_their_thumbnails_move(): void
    {
        $video = Media::factory()->for($this->owner)->approved()->video()->create(['disk' => 's3', 'created_at' => now()->subDay()]);
        $source = "uploads/7319/{$video->ulid}.mp4";
        $video->forceFill([
            'object_key' => $source,
            'reviewed_object_key' => "uploads/reviewed/7319/{$video->ulid}.mp4",
            'thumbnail_key' => "posters/7319/{$video->ulid}-01abc.jpg",
        ])->save();
        Storage::disk('s3')->put($source, 'video');
        Storage::disk('photos')->put($video->thumbnail_key, 'poster');

        [$code] = $this->rekey('--apply');

        $this->assertSame(0, $code);
        $fresh = $video->fresh();
        $this->assertSame($source, $fresh->object_key);
        $this->assertSame("uploads/reviewed/7319/{$video->ulid}.mp4", $fresh->reviewed_object_key);
        $this->assertSame("posters/{$video->ulid}-01abc.jpg", $fresh->thumbnail_key);
        $this->assertSame('poster', Storage::disk('photos')->get($fresh->thumbnail_key));
    }

    public function test_an_existing_identical_copy_is_reused_and_a_different_one_blocks_the_row(): void
    {
        $resumed = $this->legacyPhoto();
        Storage::disk('photos')->put("uploads/{$resumed->ulid}.jpg", 'original');
        $conflicted = $this->legacyPhoto();
        Storage::disk('photos')->put("uploads/thumbnails/{$conflicted->ulid}.jpg", 'something else');

        [$code, $output] = $this->rekey('--apply');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('objects reused: 1', $output);
        $this->assertStringContainsString('objects in conflict: 1', $output);
        $this->assertStringContainsString($conflicted->ulid, $output);
        $this->assertSame("uploads/{$resumed->ulid}.jpg", $resumed->fresh()->object_key);
        $this->assertSame("uploads/7319/{$conflicted->ulid}.jpg", $conflicted->fresh()->object_key);
        $this->assertSame('something else', Storage::disk('photos')->get("uploads/thumbnails/{$conflicted->ulid}.jpg"));
    }

    public function test_a_missing_source_or_failed_verification_leaves_the_row_alone(): void
    {
        $missing = $this->legacyPhoto();
        Storage::disk('photos')->delete($missing->thumbnail_key);
        $corrupted = $this->legacyPhoto();
        $this->partialMock(FileStorageService::class, function (MockInterface $mock) use ($corrupted): void {
            $mock->shouldReceive('copyFile')->andReturnUsing(function (string $disk, string $from, string $toDisk, string $to) use ($corrupted): bool {
                Storage::disk($toDisk)->put($to, str_contains($from, $corrupted->ulid) && str_contains($from, 'reviewed-thumbnails') ? 'truncated' : Storage::disk($disk)->get($from));

                return true;
            });
        });

        [$code, $output] = $this->rekey('--apply');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('objects missing: 1', $output);
        $this->assertStringContainsString('objects failing verification: 1', $output);
        $this->assertSame("uploads/7319/{$missing->ulid}.jpg", $missing->fresh()->object_key);
        $this->assertSame("uploads/reviewed-thumbnails/7319/{$corrupted->ulid}.jpg", $corrupted->fresh()->reviewed_thumbnail_key);
        Storage::disk('photos')->assertMissing("uploads/reviewed-thumbnails/{$corrupted->ulid}.jpg");
        $this->assertSame(0, DB::table('media_key_moves')->count());
    }

    public function test_rows_still_uploading_and_unrecognised_keys_are_skipped(): void
    {
        $recent = $this->legacyPhoto();
        $recent->forceFill(['created_at' => now()])->save();
        $odd = Media::factory()->for($this->owner)->approved()->create(['object_key' => 'uploads/7319/avatar.jpg', 'created_at' => now()->subDay()]);
        Storage::disk('photos')->put('uploads/7319/avatar.jpg', 'odd');

        [$code, $output] = $this->rekey('--apply');

        $this->assertSame(0, $code);
        $this->assertStringContainsString('rows skipped until their upload settles: 1', $output);
        $this->assertStringContainsString('keys with an unrecognised shape (left as they are): 1', $output);
        $this->assertSame("uploads/7319/{$recent->ulid}.jpg", $recent->fresh()->object_key);
        $this->assertSame('uploads/7319/avatar.jpg', $odd->fresh()->object_key);
    }

    public function test_delete_old_has_its_own_dry_run_and_only_removes_unreferenced_switched_objects(): void
    {
        $media = $this->legacyPhoto();
        $ulid = $media->ulid;
        Storage::disk('hls')->put("image-mappings/uploads/7319/{$ulid}.jpg.json", '{}');
        $this->rekey('--apply');

        [$code, $output] = $this->rekey('--delete-old', '--apply');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('old objects held (moved too recently): 4', $output);
        Storage::disk('photos')->assertExists("uploads/7319/{$ulid}.jpg");

        $this->travel(25)->hours();
        [$code, $output] = $this->rekey('--delete-old');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('old objects to delete: 4', $output);
        Storage::disk('photos')->assertExists("uploads/7319/{$ulid}.jpg");

        // A row that points at a legacy key again keeps that object.
        DB::table('media')->where('id', $media->id)->update(['thumbnail_key' => "uploads/thumbnails/7319/{$ulid}.jpg"]);
        [$code, $output] = $this->rekey('--delete-old', '--apply');
        $this->assertSame(0, $code);
        $this->assertStringContainsString('old objects deleted: 3', $output);
        $this->assertStringContainsString('old objects still referenced by a row (kept): 1', $output);
        $this->assertStringNotContainsString('uploads/', $output);
        Storage::disk('photos')->assertMissing("uploads/7319/{$ulid}.jpg");
        Storage::disk('photos')->assertMissing("uploads/reviewed-thumbnails/7319/{$ulid}.jpg");
        Storage::disk('photos')->assertExists("uploads/thumbnails/7319/{$ulid}.jpg");
        Storage::disk('photos')->assertExists("uploads/{$ulid}.jpg");
        Storage::disk('hls')->assertMissing("image-mappings/uploads/7319/{$ulid}.jpg.json");

        [, $output] = $this->rekey('--delete-old', '--apply');
        $this->assertStringNotContainsString('deleted', $output);
    }

    public function test_delete_old_retries_failed_object_and_mapping_deletes_without_repeating_completed_moves(): void
    {
        $media = $this->legacyPhoto();
        $photos = Storage::disk('photos');
        $hls = Storage::disk('hls');
        $originalMapping = 'image-mappings/'.$media->object_key.'.json';
        $hls->put($originalMapping, '{}');
        $mapping = 'image-mappings/'.$media->reviewed_object_key.'.json';
        $hls->put($mapping, '{}');
        $this->rekey('--apply');
        $this->travel(25)->hours();

        // One object fails, while another is removed but its mapping fails.
        $objects = Mockery::mock($photos);
        $objects->shouldReceive('delete')->andReturnUsing($photos->delete(...))->byDefault();
        $objects->shouldReceive('delete')->once()->with($media->object_key)->andReturnFalse();
        Storage::set('photos', $objects);
        $mappings = Mockery::mock($hls);
        $mappings->shouldReceive('delete')->andReturnUsing($hls->delete(...))->byDefault();
        $mappings->shouldReceive('delete')->once()->with($mapping)->andReturnFalse();
        Storage::set('hls', $mappings);

        [$code, $output] = $this->rekey('--delete-old', '--apply');

        $this->assertSame(1, $code, $output);
        $this->assertStringContainsString('old objects that failed to delete: 2', $output);
        $this->assertStringNotContainsString('uploads/', $output);
        $this->assertEqualsCanonicalizing(
            [$media->object_key, $media->reviewed_object_key],
            DB::table('media_key_moves')->whereNull('old_deleted_at')->pluck('old_key')->all(),
        );
        $photos->assertExists($media->object_key);
        $photos->assertMissing($media->reviewed_object_key);
        $hls->assertExists([$originalMapping, $mapping]);

        Storage::set('photos', $photos);
        Storage::set('hls', $hls);
        [$code, $output] = $this->rekey('--delete-old', '--apply');

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('old objects checked: 2', $output);
        $this->assertSame(4, DB::table('media_key_moves')->whereNotNull('old_deleted_at')->count());
        $photos->assertMissing($media->object_key);
        $hls->assertMissing([$originalMapping, $mapping]);
    }

    public function test_delete_old_keeps_a_legacy_object_whose_opaque_copy_is_gone(): void
    {
        $media = $this->legacyPhoto();
        $this->rekey('--apply');
        Storage::disk('photos')->delete("uploads/{$media->ulid}.jpg");

        [, $output] = $this->rekey('--delete-old', '--min-age=0', '--apply');

        $this->assertStringContainsString('old objects whose opaque copy is missing (kept): 1', $output);
        Storage::disk('photos')->assertExists("uploads/7319/{$media->ulid}.jpg");
    }
}
