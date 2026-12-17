<?php

namespace Tests\Feature\Uploads;

use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Rules\SourcePath;
use App\Services\FileStorageService;
use App\Services\Media\MediaService;
use App\Support\MediaPresenter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Where an upload came from (issue #463): the folder-relative `source_path`
 * and the capture time as the browser read it are kept for every destination
 * and shown to the uploader alone, in `uploader_only`.
 */
class UploadSourcePathTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = 'Source Path Sentinel/Day 1/IMG_0001.jpg';

    private const CAPTURED = '2019-03-04T05:06:07';

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        // The first account is the administrator; keep it out of the way.
        User::factory()->admin()->create(['id' => 100]);
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Queue::fake();
        Storage::fake('photos');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturn(['url' => 'https://storage.example.test/upload', 'headers' => []]);
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
        $this->owner = User::factory()->approved()->create(['library_enabled' => true]);
    }

    /** @param  array<string, mixed>  $overrides */
    private function reserve(array $overrides = []): TestResponse
    {
        return $this->actingAs($this->owner)->postJson('/api/uploads', [
            'type' => 'photo', 'filename' => 'IMG_0001.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'upload_batch' => (string) Str::uuid(), 'destination' => ['kind' => 'profile'],
            ...$overrides,
        ]);
    }

    /** @return array<string, array{mixed}> */
    public static function refusedPaths(): array
    {
        return [
            'leading slash' => ['/Trip/IMG_0001.jpg'],
            'parent segment' => ['Trip/../IMG_0001.jpg'],
            'current segment' => ['Trip/./IMG_0001.jpg'],
            'empty segment' => ['Trip//IMG_0001.jpg'],
            'trailing slash' => ['Trip/'],
            'backslash' => ['Trip\\IMG_0001.jpg'],
            'leading control' => ["\tTrip/IMG.jpg"],
            'trailing control' => ["Trip/IMG.jpg\n"],
            'control only' => ["\n"],
            'control character' => ["Trip/IMG\x07.jpg"],
            'C1 control character' => ["Trip/IMG\u{0085}.jpg"],
            'not NFC' => ["Cafe\u{0301}/IMG_0001.jpg"],
            'too long' => [str_repeat('a', 1020).'/b.jpg'],
            'too many segments' => [implode('/', array_fill(0, 33, 'a'))],
            'not a string' => [['Trip', 'IMG_0001.jpg']],
        ];
    }

    #[DataProvider('refusedPaths')]
    public function test_reserve_refuses_a_source_path_that_is_not_a_plain_relative_nfc_path(mixed $path): void
    {
        $this->reserve(['source_path' => $path])->assertUnprocessable()->assertJsonValidationErrors('source_path');
        $this->assertSame(0, Media::query()->count());
    }

    public function test_the_rule_refuses_bytes_that_are_not_utf8(): void
    {
        // JSON cannot carry them, but a form-encoded request could.
        $this->assertTrue(Validator::make(['path' => "Trip/\xC3\x28.jpg"], ['path' => [new SourcePath]])->fails());
        $this->assertFalse(Validator::make(['path' => 'Trip/IMG_0001.jpg'], ['path' => [new SourcePath]])->fails());
    }

    public function test_reserve_keeps_a_bounded_source_path_as_sent(): void
    {
        $paths = [
            self::PATH,
            ' Trip/IMG.jpg ',
            "Caf\u{00E9}/IMG_0001.jpg",
            implode('/', array_fill(0, 32, 'a')),
            str_repeat('a', 1018).'/b.jpg',
        ];
        foreach ($paths as $path) {
            $ulid = $this->reserve(['source_path' => $path])->assertCreated()
                ->assertJsonPath('data.uploader_only.source_path', $path)
                ->json('data.ulid');
            $this->assertSame($path, Media::query()->where('ulid', $ulid)->sole()->source_path);
        }

        // A loose file has none.
        $ulid = $this->reserve()->assertCreated()->assertJsonPath('data.uploader_only.source_path', null)->json('data.ulid');
        $this->assertNull(Media::query()->where('ulid', $ulid)->sole()->source_path);
    }

    public function test_the_old_upload_route_ignores_a_source_path(): void
    {
        $ulid = $this->actingAs($this->owner)->postJson('/api/media', [
            'type' => 'photo', 'filename' => 'IMG_0001.jpg', 'content_type' => 'image/jpeg', 'size' => 8,
            'audience' => 'everyone', 'source_path' => self::PATH,
        ])->assertCreated()->json('data.ulid');

        $this->assertNull(Media::query()->where('ulid', $ulid)->sole()->source_path);
    }

    public function test_only_the_uploader_sees_the_source_path_and_capture_time(): void
    {
        $batch = (string) Str::uuid();
        $reserved = $this->reserve([
            'upload_batch' => $batch, 'source_path' => self::PATH, 'captured_at' => self::CAPTURED,
        ])->assertCreated()
            ->assertJsonPath('data.uploader_only', ['source_path' => self::PATH, 'captured_at' => self::CAPTURED]);
        $media = Media::query()->where('ulid', $reserved->json('data.ulid'))->sole();
        // A time without an offset is kept as sent: no destination time zone yet.
        $this->assertSame(self::CAPTURED, $media->reported_captured_at);
        $this->assertNull($media->captured_at);
        $this->assertArrayNotHasKey('source_path', $media->toArray());
        $this->assertArrayNotHasKey('reported_captured_at', $media->toArray());
        $media->forceFill(['upload_status' => 'ready'])->save();
        $media->approve(User::factory()->admin()->create());

        // The uploader's own surfaces.
        $this->actingAs($this->owner)->getJson("/api/uploads/batches/{$batch}")->assertOk()
            ->assertJsonPath('data.0.uploader_only.source_path', self::PATH);
        $this->getJson('/api/media')->assertOk()
            ->assertJsonPath('data.0.uploader_only', ['source_path' => self::PATH, 'captured_at' => self::CAPTURED]);
        $this->getJson("/api/media/{$media->id}")->assertOk()->assertJsonPath('data.uploader_only.source_path', self::PATH);
        $this->getJson("/api/media/by-ulid/{$media->ulid}")->assertOk()->assertJsonPath('data.uploader_only.source_path', self::PATH);
        $this->assertStringContainsString('Source Path Sentinel', $this->get("/m/{$media->ulid}")->assertOk()->getContent());

        // Shared with everyone, then viewed by others.
        $this->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $batch, 'destination' => ['kind' => 'profile'],
            'audience' => 'everyone', 'discoverable' => true, 'media_ulids' => [$media->ulid],
        ])->assertOk();
        $this->assertSame(self::PATH, $media->fresh()->source_path);

        $visitor = User::factory()->approved()->create();
        $admin = User::factory()->admin()->create();
        $payloads = [
            'visitor detail' => $this->actingAs($visitor)->getJson("/api/media/by-ulid/{$media->ulid}")->assertOk()->getContent(),
            'visitor page' => $this->get("/m/{$media->ulid}")->assertOk()->getContent(),
            'visitor profile media' => $this->getJson("/api/users/{$this->owner->id}/media")->assertOk()->assertJsonPath('data.0.ulid', $media->ulid)->getContent(),
            'admin detail' => $this->actingAs($admin)->getJson("/api/media/by-ulid/{$media->ulid}")->assertOk()->assertJsonPath('data.original_filename', 'IMG_0001.jpg')->getContent(),
            'admin by id' => $this->getJson("/api/media/{$media->id}")->assertOk()->getContent(),
            'admin page' => $this->get("/m/{$media->ulid}")->assertOk()->getContent(),
            'admin review' => $this->getJson('/api/admin/media?status=approved')->assertOk()->assertJsonPath('data.0.ulid', $media->ulid)->getContent(),
        ];
        foreach ($payloads as $surface => $payload) {
            $this->assertStringNotContainsString('uploader_only', $payload, $surface);
            $this->assertStringNotContainsString('Source Path Sentinel', $payload, $surface);
            $this->assertStringNotContainsString('2019-03-04', $payload, $surface);
        }
    }

    public function test_capture_time_is_kept_for_collection_uploads_and_shown_to_the_uploader_alone(): void
    {
        $batch = (string) Str::uuid();
        $ulid = $this->reserve([
            'upload_batch' => $batch, 'destination' => ['kind' => 'collection', 'ulid' => null], 'captured_at' => self::CAPTURED,
        ])->assertCreated()->assertJsonPath('data.uploader_only.captured_at', self::CAPTURED)->json('data.ulid');

        $media = Media::query()->where('ulid', $ulid)->sole();
        $this->assertSame(self::CAPTURED, $media->reported_captured_at);
        $this->assertNull($media->captured_at);
        $this->actingAs($this->owner)->getJson("/api/uploads/batches/{$batch}")->assertOk()
            ->assertJsonPath('data.0.uploader_only.captured_at', self::CAPTURED);
    }

    public function test_event_media_shows_its_interpreted_time_instead(): void
    {
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'America/Los_Angeles']);
        $event->members()->attach($this->owner->id);
        $batch = (string) Str::uuid();
        $ulid = $this->reserve([
            'upload_batch' => $batch, 'destination' => ['kind' => 'event', 'ulid' => $event->ulid],
            'source_path' => self::PATH, 'captured_at' => self::CAPTURED,
        ])->assertCreated()->json('data.ulid');
        $media = Media::query()->where('ulid', $ulid)->sole();
        // Not interpreted until Submit sends it to the Event.
        $this->assertNull($media->captured_at);
        $media->forceFill(['upload_status' => 'ready'])->save();
        $media->approve(User::factory()->admin()->create());

        $this->actingAs($this->owner)->postJson('/api/uploads/commit', [
            'request_id' => (string) Str::uuid(), 'upload_batch' => $batch,
            'destination' => ['kind' => 'event', 'ulid' => $event->ulid], 'media_ulids' => [$ulid],
        ])->assertOk();

        $media->refresh();
        $this->assertSame(MediaPurpose::Event, $media->purpose);
        $this->assertSame('2019-03-04 13:06:07', $media->captured_at?->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(['source_path' => self::PATH, 'captured_at' => null], MediaPresenter::uploaderOnly($media));

        $attendee = User::factory()->approved()->create();
        $event->members()->attach($attendee->id);
        $gallery = $this->actingAs($attendee)->getJson("/api/events/media/{$media->ulid}")->assertOk()->getContent();
        $this->assertStringContainsString($media->ulid, $gallery);
        $this->assertStringNotContainsString('Source Path Sentinel', $gallery);
        $this->assertStringNotContainsString('uploader_only', $gallery);
    }

    public function test_anonymising_a_row_clears_what_only_its_uploader_could_see(): void
    {
        $media = Media::factory()->for($this->owner)->approved()->create([
            'source_path' => self::PATH, 'reported_captured_at' => self::CAPTURED,
        ]);
        // Another account's saved copy keeps the row after the uploader leaves.
        $saver = User::factory()->approved()->create(['library_enabled' => true]);
        $saver->libraryItems()->create(['source' => 'saved', 'media_id' => $media->id]);

        app(MediaService::class)->delete($media);

        $row = Media::withTrashed()->findOrFail($media->id);
        $this->assertNull($row->user_id);
        $this->assertNull($row->source_path);
        $this->assertNull($row->reported_captured_at);
    }
}
