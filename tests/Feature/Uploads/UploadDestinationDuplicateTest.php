<?php

namespace Tests\Feature\Uploads;

use App\Enums\MediaPurpose;
use App\Enums\UploadDestinationKind;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The behavioural half of the upload census (docs/media/invariants.md, rule
 * 2): POST /api/uploads dispatches the duplicate scope to each destination's
 * strategy, which a textual census cannot follow. For every destination kind,
 * bytes the owner already has in that destination's scope are refused with
 * 409 before anything is reserved or presigned, and the same bytes outside the
 * scope are presigned. The superseded per-destination route, kept for one
 * release, is held to the same rule. UploadSurfaceCensusTest checks that
 * destinations() covers every UploadDestinationKind.
 */
class UploadDestinationDuplicateTest extends TestCase
{
    use RefreshDatabase;

    private const IN_SCOPE = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const OUT_OF_SCOPE = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** Upload presigner calls, of every kind. */
    private int $presigned = 0;

    /** @return array<string, array{string}> keyed by UploadDestinationKind value */
    public static function destinations(): array
    {
        return ['profile' => ['profile'], 'event' => ['event'], 'collection' => ['collection']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        User::factory()->admin()->create(['id' => 100]);
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Queue::fake();
        Storage::fake('photos');
        $this->partialMock(FileStorageService::class, function ($mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturnUsing(function (): array {
                $this->presigned++;

                return ['url' => 'https://storage.example.test/upload', 'headers' => []];
            });
            $mock->shouldReceive('getSignedMultipartUploadPartUrl')->andReturnUsing(function (): string {
                $this->presigned++;

                return 'https://storage.example.test/part';
            });
            $mock->shouldReceive('createMultipartUpload')->andReturnUsing(function (): string {
                $this->presigned++;

                return 'upload-id';
            });
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
        });
    }

    #[DataProvider('destinations')]
    public function test_a_duplicate_in_scope_is_refused_before_presigning_and_one_outside_is_presigned(string $kind): void
    {
        $owner = User::factory()->approved()->create(['library_enabled' => true]);
        $destination = $this->arrange(UploadDestinationKind::from($kind), $owner);
        $media = Media::query()->count();

        $this->reserve($owner, $destination, self::IN_SCOPE)
            ->assertStatus(409)->assertJsonPath('success', false)->assertJsonMissingPath('upload_url');
        $this->assertSame(0, $this->presigned, "A {$kind} duplicate was presigned.");
        $this->assertSame($media, Media::query()->count(), "A {$kind} duplicate reserved a media row.");

        $this->actingAs($owner)->postJson('/api/uploads/duplicates', [
            'hashes' => [self::IN_SCOPE, self::OUT_OF_SCOPE], 'destination' => $destination,
        ])->assertOk()->assertJsonPath('duplicates', [self::IN_SCOPE]);

        $this->reserve($owner, $destination, self::OUT_OF_SCOPE)->assertCreated()->assertJsonPath('upload_url', 'https://storage.example.test/upload');
        $this->assertGreaterThan(0, $this->presigned, "A {$kind} upload outside the duplicate scope was not presigned.");
    }

    #[DataProvider('destinations')]
    public function test_the_superseded_route_refuses_the_same_duplicate_before_presigning(string $kind): void
    {
        $owner = User::factory()->approved()->create(['library_enabled' => true]);
        $destination = $this->arrange(UploadDestinationKind::from($kind), $owner);
        $media = Media::query()->count();

        $this->legacy($owner, $destination, self::IN_SCOPE)->assertStatus(409)->assertJsonMissingPath('upload_url');
        $this->assertSame(0, $this->presigned, "A {$kind} duplicate was presigned by the superseded route.");
        $this->assertSame($media, Media::query()->count());

        $this->legacy($owner, $destination, self::OUT_OF_SCOPE)->assertCreated()->assertJsonPath('upload_url', 'https://storage.example.test/upload');
        $this->assertGreaterThan(0, $this->presigned);
    }

    /**
     * The owner's media with IN_SCOPE in the destination's duplicate scope,
     * and media with OUT_OF_SCOPE that only another destination's scope (or
     * another account's) would count.
     *
     * @return array{kind: string, ulid?: string}
     */
    private function arrange(UploadDestinationKind $kind, User $owner): array
    {
        return match ($kind) {
            UploadDestinationKind::Profile => $this->arrangeProfile($owner),
            UploadDestinationKind::Event => $this->arrangeEvent($owner),
            UploadDestinationKind::Collection => $this->arrangeCollection($owner),
        };
    }

    /**
     * Every one of the owner's ready uploads; never another account's.
     *
     * @return array{kind: string}
     */
    private function arrangeProfile(User $owner): array
    {
        $this->ready($owner, self::IN_SCOPE);
        $this->ready(User::factory()->approved()->create(), self::OUT_OF_SCOPE);

        return ['kind' => 'profile'];
    }

    /**
     * That event only: the same bytes on the profile may still be shared there.
     *
     * @return array{kind: string, ulid: string}
     */
    private function arrangeEvent(User $owner): array
    {
        $event = Event::create(['name' => 'Reception', 'visibility' => 'specific', 'timezone' => 'America/Los_Angeles']);
        $event->members()->attach($owner->id);
        $this->ready($owner, self::IN_SCOPE, ['purpose' => MediaPurpose::Event, 'event_id' => $event->id]);
        $this->ready($owner, self::OUT_OF_SCOPE);

        return ['kind' => 'event', 'ulid' => $event->ulid];
    }

    /**
     * The owner's own uploads in their Library, not their profile's.
     *
     * @return array{kind: string}
     */
    private function arrangeCollection(User $owner): array
    {
        $library = $this->ready($owner, self::IN_SCOPE, ['purpose' => MediaPurpose::Library]);
        $owner->libraryItems()->create(['media_id' => $library->id, 'source' => 'upload']);
        $this->ready($owner, self::OUT_OF_SCOPE);

        return ['kind' => 'collection'];
    }

    /** @param  array<string, mixed>  $attributes */
    private function ready(User $owner, string $hash, array $attributes = []): Media
    {
        return Media::factory()->for($owner)->approved()->create(['file_hash' => $hash, 'upload_status' => 'ready', ...$attributes]);
    }

    /** @param  array{kind: string, ulid?: string}  $destination */
    private function reserve(User $owner, array $destination, string $hash): TestResponse
    {
        return $this->actingAs($owner)->postJson('/api/uploads', [
            ...$this->photo($hash), 'upload_batch' => (string) Str::uuid(), 'destination' => $destination,
        ]);
    }

    /** @param  array{kind: string, ulid?: string}  $destination */
    private function legacy(User $owner, array $destination, string $hash): TestResponse
    {
        $this->actingAs($owner);

        return match ($destination['kind']) {
            'profile' => $this->postJson('/api/media', [...$this->photo($hash), 'audience' => 'everyone']),
            'event' => $this->postJson('/api/events/'.$destination['ulid'].'/uploads', $this->photo($hash)),
            'collection' => $this->postJson('/api/library/uploads', $this->photo($hash)),
        };
    }

    /** @return array<string, mixed> */
    private function photo(string $hash): array
    {
        return ['type' => 'photo', 'filename' => 'photo.jpg', 'content_type' => 'image/jpeg', 'size' => 8, 'file_hash' => $hash];
    }
}
