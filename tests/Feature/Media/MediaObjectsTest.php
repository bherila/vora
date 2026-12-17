<?php

namespace Tests\Feature\Media;

use App\Enums\MediaDerivativeKind;
use App\Models\Media;
use App\Models\MediaObject;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaDerivativeRebuildService;
use App\Services\Media\MediaModerationService;
use App\Services\Media\MediaObjectService;
use App\Services\Media\MediaService;
use App\Services\Media\ShareLinkService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class MediaObjectsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Storage::fake('s3');
        config(['media.disks.photo' => 'photos', 'media.thumbnail_disk' => 'photos']);
    }

    /** Simulate a future verified copy. No upload path creates or discovers these. */
    private function verified(): MediaObject
    {
        $key = MediaObject::VERIFIED_PREFIX.'test.jpg';
        Storage::disk('photos')->put($key, 'verified');
        $object = app(MediaObjectService::class)->register('photos', $key, 'original', 8);
        $object->forceFill(['sha256' => hash('sha256', 'verified')])->save();

        return $object;
    }

    public function test_another_owner_and_soft_deleted_rows_hold_bytes_until_final_purge(): void
    {
        $object = $this->verified();
        $one = Media::factory()->create(['object_key' => $object->key]);
        $two = Media::factory()->create(['object_key' => $object->key]);
        $this->assertNotSame($one->user_id, $two->user_id);
        $this->assertSame($object->id, $two->original_object_id);
        $this->assertArrayNotHasKey('original_object_id', $two->toArray());
        $two->delete();
        app(MediaService::class)->delete($one);
        Storage::disk('photos')->assertExists($object->key);
        $two->restore();
        $this->assertSame($object->id, $two->fresh()->original_object_id);
        app(MediaService::class)->delete($two);
        Storage::disk('photos')->assertMissing($object->key);
        $this->assertNotNull($object->fresh()->retired_at);
    }

    public function test_stale_delete_job_rechecks_references_and_late_attach_cannot_resurrect_deleted_bytes(): void
    {
        $object = $this->verified();
        $winner = Media::factory()->create(['object_key' => $object->key]);
        $object->forceFill(['delete_after' => now()])->save();
        $this->assertFalse(app(MediaObjectService::class)->runDelete($object->id));
        Storage::disk('photos')->assertExists($object->key);
        $loser = Media::factory()->make(['object_key' => $object->key]);
        $winner->forceDelete();
        Storage::disk('photos')->assertMissing($object->key);
        $this->expectException(\LogicException::class);
        $loser->save();
    }

    public function test_concurrent_delete_cannot_cross_an_uncommitted_attach_in_mariadb(): void
    {
        if (DB::connection()->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('The isolated MariaDB CI job exercises row-lock contention.');
        }
        $object = $this->verified();
        // RefreshDatabase holds the attaching transaction open throughout.
        Media::factory()->create(['object_key' => $object->key]);
        $connection = DB::connection();
        $config = $connection->getConfig();
        unset($config['name'], $config['url']);
        $config['database'] = $connection->getDatabaseName();
        $other = DB::build($config);
        try {
            $other->statement('SET SESSION innodb_lock_wait_timeout = 1');
            DB::usingConnection($other->getName(), function () use ($object): void {
                $this->assertDatabaseIsSafe();
                app(MediaObjectService::class)->runDelete($object->id);
            });
            $this->fail('Concurrent delete passed an uncommitted attach.');
        } catch (QueryException $error) {
            $this->assertSame(1205, $error->errorInfo[1]);
        } finally {
            DB::purge($other->getName());
        }
        Storage::disk('photos')->assertExists($object->key);
    }

    public function test_rollback_preserves_pointer_and_bytes_and_commit_releases_them(): void
    {
        $media = Media::factory()->create();
        Storage::disk('photos')->put($media->object_key, 'bytes');
        DB::beginTransaction();
        $media->forceDelete();
        Storage::disk('photos')->assertExists($media->object_key);
        DB::rollBack();
        $this->assertDatabaseHas('media', ['original_object_id' => $media->original_object_id]);
        $this->assertDatabaseHas('media_objects', ['id' => $media->original_object_id, 'delete_after' => null]);
        Storage::disk('photos')->assertExists($media->object_key);
    }

    public function test_put_tombstone_survives_a_late_upload_and_blocks_reuse(): void
    {
        $media = Media::factory()->pendingUpload()->create();
        DB::transaction(fn () => app(MediaObjectService::class)->signed($media, 30));
        try {
            Media::factory()->create(['object_key' => $media->object_key]);
            $this->fail('Another owner attached a writable key.');
        } catch (\LogicException $error) {
            $this->assertStringContainsString('immutable', $error->getMessage());
        }
        $media->forceDelete();
        Storage::disk('photos')->put($media->object_key, 'late');
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertExists($media->object_key);
        $this->travel(32)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($media->object_key);
    }

    public function test_verified_bytes_cannot_be_overwritten_or_presigned(): void
    {
        $object = $this->verified();
        $storage = app(FileStorageService::class);
        foreach ([
            fn () => $storage->putString('photos', $object->key, 'bad', 'image/jpeg'),
            fn () => $storage->copyFile('photos', 'source', 'photos', $object->key),
            fn () => $storage->getSignedUploadUrl('photos', $object->key, 'image/jpeg', 10),
        ] as $write) {
            try {
                $write();
                $this->fail('Accepted a write to immutable storage.');
            } catch (\LogicException $e) {
                $this->assertStringContainsString('immutable', $e->getMessage());
            }
        }
        $this->assertSame('verified', Storage::disk('photos')->get($object->key));
    }

    public function test_takedown_detaches_reviewed_bytes_without_destroying_another_reference(): void
    {
        $object = $this->verified();
        $first = Media::factory()->approved()->create(['reviewed_object_key' => $object->key]);
        $second = Media::factory()->approved()->create(['reviewed_object_key' => $object->key]);
        $admin = User::factory()->admin()->create();
        $service = app(MediaModerationService::class);
        $service->reject($first, $admin);
        $this->assertNull($first->fresh()->reviewed_object_id);
        Storage::disk('photos')->assertExists($object->key);
        $service->reject($second, $admin);
        Storage::disk('photos')->assertMissing($object->key);
    }

    public function test_shared_source_retains_worker_mapping_until_last_owner_purges(): void
    {
        Storage::fake('hls');
        config(['media.pdq_disk' => 'hls', 'filesystems.disks.hls.bucket' => 'test']);
        $object = $this->verified();
        $mapping = 'image-mappings/'.$object->key.'.json';
        Storage::disk('hls')->put($mapping, '{}');
        $first = Media::factory()->create(['object_key' => $object->key]);
        $last = Media::factory()->create(['object_key' => $object->key]);
        app(MediaService::class)->delete($first);
        Storage::disk('hls')->assertExists($mapping);
        app(MediaService::class)->delete($last);
        Storage::disk('hls')->assertMissing($mapping);
    }

    public function test_link_is_retained_with_its_parent_and_revoked_before_bytes_are_deleted(): void
    {
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->approved()->for($owner)->create();
        $link = app(ShareLinkService::class)->create($owner, $media, 1)['link'];
        Storage::disk('photos')->put($media->object_key, 'source');
        $media->delete();
        $this->assertDatabaseHas('media_share_links', ['id' => $link->id]);
        Storage::disk('photos')->assertExists($media->object_key);
        app(MediaService::class)->delete($media);
        $this->assertDatabaseMissing('media_share_links', ['id' => $link->id]);
        Storage::disk('photos')->assertMissing($media->object_key);
    }

    public function test_open_rebuild_pins_source_until_abandoned(): void
    {
        $media = Media::factory()->create();
        Storage::disk('photos')->put($media->object_key, 'source');
        $rebuilds = app(MediaDerivativeRebuildService::class);
        $rebuilds->start(User::factory()->admin()->create(), $media, MediaDerivativeKind::Thumbnail);
        $media->forceDelete();
        Storage::disk('photos')->assertExists($media->object_key);
        $rebuilds->pruneAbandoned(now()->addDay());
        Storage::disk('photos')->assertMissing($media->object_key);
    }

    public function test_retry_survives_failed_delete_and_does_not_repeat_success(): void
    {
        $media = Media::factory()->create();
        $this->mock(FileStorageService::class, function ($mock) use ($media): void {
            $mock->shouldReceive('deleteFile')->with('photos', $media->object_key)->twice()->andReturn(false, true);
        });
        $media->forceDelete();
        $this->assertDatabaseMissing('media', ['id' => $media->id]);
        $object = MediaObject::findOrFail($media->original_object_id);
        $this->assertSame(1, $object->attempts);
        $this->assertNotNull($object->delete_after);
        $this->travel(2)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        $this->assertNotNull($object->fresh()->retired_at);
    }

    public function test_reconciliation_reports_all_drift_without_writing(): void
    {
        $media = Media::factory()->create();
        Storage::disk('photos')->put($media->object_key, 'source');
        $this->artisan('media:reconcile-objects')->assertSuccessful();
        Storage::disk('photos')->delete($media->object_key);
        Storage::disk('photos')->put('uploads/stray.jpg', 'orphan');
        $orphan = app(MediaObjectService::class)->register('photos', 'uploads/unreferenced.jpg', 'original');
        $this->artisan('media:reconcile-objects')->expectsOutputToContain('missing stored object')
            ->expectsOutputToContain('unreferenced object')->expectsOutputToContain('unregistered stored key')
            ->expectsOutputToContain('discrepancies: 3')->assertFailed();
        $this->assertDatabaseHas('media_objects', ['id' => $orphan->id, 'delete_after' => null]);
        Storage::disk('photos')->assertExists('uploads/stray.jpg');
    }

    public function test_backfill_maps_all_slots_including_legacy_aliases_and_never_trusts_client_hashes(): void
    {
        $media = Media::factory()->create(['thumbnail_key' => 'thumb.jpg', 'display_key' => 'thumb.jpg',
            'reviewed_object_key' => 'reviewed.jpg', 'reviewed_thumbnail_key' => 'reviewed-thumb.jpg',
            'reviewed_display_key' => 'reviewed-display.jpg', 'live_disk' => 's3', 'live_object_key' => 'live.mov',
            'live_reviewed_object_key' => 'live-reviewed.mov', 'file_hash' => str_repeat('a', 64)]);
        $media->delete();
        DB::table('media')->where('id', $media->id)->update(array_fill_keys(array_column(MediaObject::SLOTS, 0), null));
        DB::table('media_objects')->delete();
        $objects = app(MediaObjectService::class);
        DB::transaction(fn () => $objects->backfill(DB::table('media')->where('id', $media->id)->first()));
        $media->refresh();
        $this->assertCount(7, $objects->ids($media));
        $this->assertSame($media->thumbnail_object_id, $media->display_object_id);
        $this->assertSame(7, MediaObject::whereNull('sha256')->count());
    }
}
