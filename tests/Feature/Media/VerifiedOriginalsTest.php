<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Models\Media;
use App\Models\MediaObject;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\AccountStorageUsage;
use App\Services\Media\MediaModerationService;
use App\Services\Media\MediaObjectService;
use App\Services\Media\MediaResponseService;
use App\Services\Media\MediaService;
use App\Services\Media\VerifiedOriginals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class VerifiedOriginalsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Storage::fake('s3');
        Storage::fake('hls');
        config([
            'media.deduplicate_originals' => false, 'media.deduplicate_videos' => false,
            'media.reviewed_key_prefix' => 'videos', 'media.thumbnail_disk' => 'photos',
        ]);
    }

    /** @param array<string,mixed> $attributes */
    private function upload(string $bytes, array $attributes = [], bool $video = false): Media
    {
        $factory = Media::factory()->approved();
        $item = ($video ? $factory->video() : $factory)->preparedForReview()->create([
            'size_bytes' => strlen($bytes),
            ...$attributes,
        ]);
        Storage::disk($item->disk)->put($item->object_key, $bytes);
        Storage::disk($item->disk)->put($item->reviewed_object_key, $bytes);

        return $item;
    }

    private function enable(): void
    {
        config(['media.deduplicate_originals' => true]);
        $this->artisan('media:deduplicate-originals --enable')->assertSuccessful();
    }

    public function test_opt_in_requires_clean_reconciliation_and_sweep_is_bounded(): void
    {
        $a = $this->upload('photo');
        $b = $this->upload('photo');
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('disabled')->assertSuccessful();
        $this->assertSame($a->object_key, $a->fresh()->object_key);
        config(['media.deduplicate_originals' => true]);
        $this->artisan('media:deduplicate-originals')->assertFailed();
        Storage::disk('photos')->put('uploads/stray', 'unknown');
        $this->artisan('media:deduplicate-originals --enable')->expectsOutputToContain('drift')->assertFailed();
        $this->artisan('media:deduplicate-originals')->assertFailed();
        Storage::disk('photos')->delete('uploads/stray');
        $this->enable();
        $this->artisan('media:deduplicate-originals --limit=1')->expectsOutputToContain('Verified 1')->assertSuccessful();
        $this->assertNotSame($a->object_key, $a->fresh()->object_key);
        $this->assertSame($b->object_key, $b->fresh()->object_key);
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 1')->assertSuccessful();
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 0')->assertSuccessful();
        $this->artisan('media:reconcile-objects')->assertSuccessful();
    }

    public function test_changed_bucket_needs_a_fresh_check_and_older_oversize_rows_do_not_block_the_sweep(): void
    {
        $old = $this->upload('older file');
        $small = $this->upload('photo');
        $this->enable();
        config(['filesystems.disks.photos.bucket' => 'another-test-bucket', 'media.photo.max_bytes' => 5]);
        $this->artisan('media:deduplicate-originals')->assertFailed();
        $this->enable();
        $this->artisan('media:deduplicate-originals --limit=1')->expectsOutputToContain('Verified 1')->assertSuccessful();
        $this->assertSame($old->original_object_id, $old->fresh()->original_object_id);
        $this->assertNotSame($small->original_object_id, $small->fresh()->original_object_id);
    }

    public function test_client_hash_is_irrelevant_and_quota_privacy_and_reviewed_copies_remain_independent(): void
    {
        $claim = str_repeat('a', 64);
        $a = $this->upload('photo', ['file_hash' => $claim]);
        $b = $this->upload('photo', ['audience' => Audience::SpecificPeople, 'title' => 'Private']);
        $different = $this->upload('other', ['file_hash' => $claim]);
        $this->assertNotSame($a->user_id, $b->user_id);
        $this->assertNotSame($a->original_object_id, $b->original_object_id);
        $this->enable();
        $this->travel(1)->minute();
        $this->artisan('media:deduplicate-originals')->assertSuccessful();

        $aNow = $a->fresh();
        $bNow = $b->fresh();
        $shared = MediaObject::findOrFail($aNow->original_object_id);
        $this->assertTrue($shared->shareable());
        $this->assertSame(hash('sha256', 'photo'), $shared->sha256);
        $this->assertSame($shared->id, $bNow->original_object_id);
        $this->assertNotSame($shared->id, $different->fresh()->original_object_id);
        $this->assertSame($a->reviewed_object_id, $aNow->reviewed_object_id);
        $this->assertSame($b->reviewed_object_id, $bNow->reviewed_object_id);
        $this->assertNotSame($aNow->playbackObjectKey(), $bNow->playbackObjectKey());
        $this->assertSame($b->title, $bNow->title);
        $this->assertTrue($b->updated_at->equalTo($bNow->updated_at));
        $this->assertSame(Audience::SpecificPeople, $bNow->audience);
        $this->assertArrayNotHasKey('object_key', $bNow->toArray());
        foreach ([$aNow, $bNow] as $owner) {
            $this->assertSame(5, app(AccountStorageUsage::class)->forUser($owner->user)['used_bytes']);
        }
        Storage::disk('photos')->assertMissing([$a->object_key, $b->object_key]);
        app(MediaService::class)->delete($aNow);
        Storage::disk('photos')->assertExists([$shared->key, $bNow->reviewed_object_key]);
        app(MediaService::class)->delete($bNow);
        Storage::disk('photos')->assertMissing($shared->key);
        $this->assertNull($shared->fresh()->dedup_identity);
    }

    public function test_expiry_and_reviewed_byte_equality_are_required(): void
    {
        $a = $this->upload('photo');
        app(MediaObjectService::class)->signed($a, 10);
        $this->enable();
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 0')->assertSuccessful();
        $this->assertFalse(app(VerifiedOriginals::class)->verify($a));
        $this->travel(12)->minutes();
        Storage::disk('photos')->put($a->object_key, 'other');
        $this->artisan('media:deduplicate-originals')->assertFailed();
        $this->assertSame($a->original_object_id, $a->fresh()->original_object_id);
        Storage::disk('photos')->put($a->object_key, 'photo');
        $this->travel(61)->minutes();
        $this->artisan('media:deduplicate-originals')->assertSuccessful();
        $this->assertNotSame($a->original_object_id, $a->fresh()->original_object_id);
    }

    public function test_failed_copy_verification_keeps_original_and_discards_staged_key(): void
    {
        $a = $this->upload('photo');
        $this->enable();
        $this->partialMock(FileStorageService::class, function ($storage): void {
            $storage->shouldReceive('copyOriginalOnce')->once()->andReturnUsing(
                fn (string $source, MediaObject $target): bool => Storage::disk($target->disk)->put($target->key, 'other')
            );
        });
        $this->artisan('media:deduplicate-originals')->assertFailed();
        $this->assertSame($a->object_key, $a->refresh()->object_key);
        $this->assertSame('photo', Storage::disk('photos')->get($a->object_key));
        $this->assertSame([], Storage::disk('photos')->allFiles(MediaObject::VERIFIED_PREFIX));
        $this->assertSame(0, MediaObject::whereNotNull('dedup_identity')->count());
    }

    public function test_racing_put_renewal_prevents_publication_even_after_readback(): void
    {
        $a = $this->upload('photo');
        $this->enable();
        $this->partialMock(FileStorageService::class, function ($storage) use ($a): void {
            $storage->shouldReceive('copyOriginalOnce')->once()->andReturnUsing(
                function (string $source, MediaObject $target) use ($a): bool {
                    app(MediaObjectService::class)->signed($a, 30);

                    return Storage::disk($target->disk)->copy($source, $target->key);
                }
            );
        });
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 0')->assertSuccessful();
        $this->assertSame($a->original_object_id, $a->fresh()->original_object_id);
        Storage::disk('photos')->assertExists($a->object_key);
        $this->assertSame([], Storage::disk('photos')->allFiles(MediaObject::VERIFIED_PREFIX));
    }

    public function test_takedown_includes_retained_rows_and_fences_new_attachments_even_after_disabling_sweep(): void
    {
        $a = $this->upload('photo');
        $b = $this->upload('photo');
        $unrelated = $this->upload('other');
        $this->enable();
        $this->artisan('media:deduplicate-originals')->assertSuccessful();
        config(['media.deduplicate_originals' => false]);
        $b->refresh()->delete();
        app(MediaModerationService::class)->reject($a, User::factory()->admin()->create(), 'Moderation note');
        $this->assertTrue($a->isRejected());
        $this->assertTrue($b->refresh()->isRejected());
        $this->assertNull($b->moderation_notes);
        $this->assertTrue($unrelated->fresh()->isApprovedContent());
        $this->assertNull($a->reviewed_object_id);
        $this->assertNull($b->reviewed_object_id);
        $this->assertFalse(MediaObject::findOrFail($a->original_object_id)->shareable());
        $this->assertSame(route('media.asset', [$a->ulid, 'original'], false), app(MediaResponseService::class)->extras($a)['url']);
        $this->expectException(\LogicException::class);
        Media::factory()->create(['object_key' => $a->object_key]);
    }

    public function test_multipart_video_uses_measured_bytes_and_retains_per_output_hls_until_takedown(): void
    {
        $a = $this->upload('video', ['hls_content_id' => 'same', 'file_hash' => str_repeat('a', 64)], true);
        $b = $this->upload('video', ['hls_content_id' => 'same', 'file_hash' => str_repeat('b', 64)], true);
        $other = $this->upload('other', ['hls_content_id' => 'same', 'file_hash' => str_repeat('a', 64)], true);
        $this->enable();
        $this->artisan('media:deduplicate-originals')->expectsOutputToContain('Verified 0')->assertSuccessful();
        config(['media.deduplicate_videos' => true, 'media.hls_keks' => []]);
        $this->artisan('media:deduplicate-originals --enable')->assertFailed();
        config(['media.hls_keks' => ['ephemeral' => random_bytes(32)]]);
        $this->artisan('media:deduplicate-originals')->assertFailed();
        $this->enable();
        $this->artisan('media:deduplicate-originals')->assertSuccessful();
        $this->assertSame($a->refresh()->original_object_id, $b->refresh()->original_object_id);
        $this->assertNotSame($a->original_object_id, $other->refresh()->original_object_id);
        $this->assertSame('same', $b->hls_content_id);
        Storage::disk('hls')->put('by-id/same/keys/test.json', 'wrapped');
        app(MediaModerationService::class)->reject($b, User::factory()->admin()->create());
        $this->assertNull($a->refresh()->hls_content_id);
        $this->assertNull($b->hls_content_id);
        $this->assertSame('same', $other->refresh()->hls_content_id);
        Storage::disk('hls')->assertExists('by-id/same/keys/test.json');
    }
}
