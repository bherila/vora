<?php

namespace Tests\Feature\Uploads;

use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Many guests upload to one Event at once (docs/wedding-readiness.md), so an
 * upload must not make the others wait for its storage checks, and must not
 * take a lock that two guests can deadlock on.
 */
class UploadLockScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true]);
        Queue::fake();
        Storage::fake('photos');
    }

    /** @return array<string, array{MediaPurpose}> */
    public static function purposes(): array
    {
        return ['a draft' => [MediaPurpose::Gallery], 'a direct Event upload' => [MediaPurpose::Event]];
    }

    #[DataProvider('purposes')]
    public function test_completion_reads_storage_before_it_locks_anything(MediaPurpose $purpose): void
    {
        $media = $this->landed($purpose);
        $levels = [];
        $this->observeStorage(function () use (&$levels): void {
            $levels[] = DB::transactionLevel();
        });
        $outside = DB::transactionLevel();

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));

        $this->assertNotEmpty($levels);
        $this->assertSame([$outside], array_values(array_unique($levels)));
        $media->refresh();
        $this->assertTrue($media->isReady());
        $this->assertSame(14, $media->size_bytes);
        $this->assertSame([64, 48], [$media->display_width, $media->display_height]);
        $this->assertNotNull($media->thumbnail_key);
    }

    public function test_completion_looks_again_when_the_file_moved_while_it_waited(): void
    {
        $media = $this->landed(MediaPurpose::Gallery);
        $moved = 'uploads/'.Str::lower((string) Str::ulid()).'.jpg';
        $done = false;
        $this->observeStorage(function () use ($media, $moved, &$done): void {
            if (! $done) {
                $done = true;
                Storage::disk('photos')->put($moved, 'longer original bytes');
                Media::query()->findOrFail($media->id)->forceFill(['object_key' => $moved])->save();
            }
        });

        $this->assertTrue(app(MediaUploadService::class)->completeUpload($media));

        $this->assertSame($moved, $media->refresh()->object_key);
        $this->assertSame(strlen('longer original bytes'), $media->size_bytes);
    }

    public function test_reserve_and_submit_never_lock_a_record_that_may_not_exist_in_mariadb(): void
    {
        if (DB::connection()->getDriverName() !== 'mariadb') {
            $this->markTestSkipped('Only MariaDB locks the gap a missing row would fill.');
        }
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/upload', 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
        User::factory()->admin()->create();
        $guest = User::factory()->approved()->create();
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'UTC']);
        $event->members()->attach($guest->id);
        $batch = (string) Str::uuid();
        $destination = ['kind' => 'event', 'ulid' => $event->ulid];
        $reserve = [
            'type' => 'photo', 'filename' => 'photo.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'upload_batch' => $batch, 'upload_request_id' => (string) Str::uuid(), 'destination' => $destination,
        ];
        $locking = [];
        DB::listen(function ($query) use (&$locking): void {
            if (preg_match('/upload_submit_requests|`upload_request_id` = /', $query->sql) && str_contains($query->sql, 'for update')) {
                $locking[] = $query->sql;
            }
        });

        $ulid = $this->actingAs($guest)->postJson('/api/uploads', $reserve)->assertCreated()->json('data.ulid');
        $this->postJson('/api/uploads', $reserve)->assertCreated()->assertJsonPath('data.ulid', $ulid);
        Media::query()->where('ulid', $ulid)->firstOrFail()->forceFill(['upload_status' => 'ready'])->save();
        $submit = ['request_id' => (string) Str::uuid(), 'upload_batch' => $batch, 'destination' => $destination, 'media_ulids' => [$ulid]];
        $first = $this->postJson('/api/uploads/commit', $submit)->assertOk()->json('data');
        $this->assertSame($first, $this->postJson('/api/uploads/commit', $submit)->assertOk()->json('data'));

        $this->assertSame([], $locking);
    }

    /** A pending photo whose original, thumbnail and display copy are all in storage. */
    private function landed(MediaPurpose $purpose): Media
    {
        $owner = User::factory()->approved()->create();
        $event = $purpose === MediaPurpose::Event ? Event::create(['name' => 'Reception', 'visibility' => 'everyone', 'timezone' => 'UTC']) : null;
        $media = Media::factory()->for($owner)->pendingUpload()->create(['disk' => 'photos', 'purpose' => $purpose, 'event_id' => $event?->id]);
        $media->forceFill([
            'thumbnail_key' => "uploads/thumbnails/{$media->ulid}.jpg", 'display_key' => "uploads/displays/{$media->ulid}.jpg",
            'multipart_expected_size_bytes' => 14,
        ])->save();
        $jpeg = UploadedFile::fake()->image('display.jpg', 64, 48)->getContent();
        Storage::disk('photos')->put($media->object_key, 'original-bytes');
        Storage::disk((string) config('media.thumbnail_disk'))->put($media->thumbnail_key, $jpeg);
        Storage::disk('photos')->put($media->display_key, $jpeg);

        return $media->refresh();
    }

    private function observeStorage(\Closure $seen): void
    {
        $this->app->instance(FileStorageService::class, new class($seen) extends FileStorageService
        {
            public function __construct(private readonly \Closure $seen) {}

            public function fileExists(string $disk, string $key): bool
            {
                ($this->seen)();

                return parent::fileExists($disk, $key);
            }

            public function getFileSize(string $disk, string $key): ?int
            {
                ($this->seen)();

                return parent::getFileSize($disk, $key);
            }

            public function readStream(string $disk, string $key)
            {
                ($this->seen)();

                return parent::readStream($disk, $key);
            }
        });
    }
}
