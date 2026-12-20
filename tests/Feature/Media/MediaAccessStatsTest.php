<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\MediaAccessEvent;
use App\Models\MediaPlaybackAuditLog;
use App\Models\User;
use App\Services\Media\BulkDownloadArchive;
use App\Services\Media\MediaAccessLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Views and downloads: counted for everyone to see, recorded by name for admins only. */
class MediaAccessStatsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.library' => true]);
        Notification::fake();
        Storage::fake('photos');
        config(['filesystems.disks.photos.bucket' => 'photos-test']);
        Storage::fake('s3');
    }

    public function test_views_count_once_per_person_and_day_and_never_for_the_uploader(): void
    {
        [$owner, $guest, $other] = $this->accounts(3);
        $photo = $this->photo($owner, $this->event('everyone'));
        $view = fn (User $user) => $this->actingAs($user)->postJson("/api/events/media/{$photo->ulid}/view")->assertOk();

        $view($guest)->assertJsonPath('data.views', 1);
        $view($guest)->assertJsonPath('data.views', 1);
        $view($owner)->assertJsonPath('data.views', 1);
        $view($other)->assertJsonPath('data.views', 2);
        $this->travel(1)->days();
        $view($guest)->assertJsonPath('data.views', 3);

        // Everyone who can see the item sees the totals; nobody sees names here.
        $item = $this->actingAs($other)->getJson("/api/events/media/{$photo->ulid}")->assertOk();
        $item->assertJsonPath('data.stats', ['views' => 3, 'downloads' => 0]);
        $this->assertStringNotContainsString($guest->name, json_encode($item->json('data.stats')) ?: '');
        $this->assertSame(3, MediaAccessEvent::query()->where('kind', 'view')->count());
        $this->assertSame(0, MediaAccessEvent::query()->where('user_id', $owner->id)->count());
    }

    public function test_someone_who_cannot_see_the_item_records_nothing(): void
    {
        [$owner, $outsider] = $this->accounts(2);
        $event = $this->event('specific');
        $event->members()->attach($owner);
        $photo = $this->photo($owner, $event);

        $this->actingAs($outsider)->postJson("/api/events/media/{$photo->ulid}/view")->assertNotFound();
        $this->assertSame(0, MediaAccessEvent::query()->count());
        $this->assertSame(0, DB::table('media_daily_stats')->count());
    }

    public function test_a_download_records_who_how_many_bytes_and_whether_it_finished(): void
    {
        [$owner, $guest] = $this->accounts(2);
        $photo = $this->photo($owner, $this->event('everyone'));

        $this->actingAs($guest)->get("/api/events/media/{$photo->ulid}/download")->assertOk()->assertStreamedContent('reviewed');
        $this->actingAs($owner)->get("/api/events/media/{$photo->ulid}/download")->assertOk()->assertStreamedContent('reviewed');

        $event = MediaAccessEvent::query()->sole();
        $this->assertSame([$guest->id, 'download', 8, true], [$event->user_id, $event->kind, $event->bytes_sent, $event->completed]);
        $stats = DB::table('media_daily_stats')->sole();
        $this->assertSame([1, 8], [(int) $stats->downloads, (int) $stats->bytes_sent]);
        $this->actingAs($guest)->getJson("/api/events/media/{$photo->ulid}")->assertJsonPath('data.stats.downloads', 1);
    }

    public function test_a_zip_records_one_download_per_item_with_its_bytes(): void
    {
        [$owner, $guest] = $this->accounts(2);
        $event = $this->event('everyone');
        $first = $this->photo($owner, $event);
        $second = $this->photo($owner, $event);
        $archive = app(BulkDownloadArchive::class);

        $entries = $archive->preflight($guest, 'events', [$first->ulid, $second->ulid]);
        $archive->write($guest, 'events', $entries, static function (string $data): void {});

        $events = MediaAccessEvent::query()->orderBy('media_id')->get();
        $this->assertSame([$first->id, $second->id], $events->pluck('media_id')->all());
        $this->assertSame(['archive_download', 'archive_download'], $events->pluck('kind')->all());
        $this->assertSame([8, 8], $events->pluck('bytes_sent')->all());
        $this->assertSame([true, true], $events->pluck('completed')->all());
    }

    public function test_a_saved_library_item_download_is_recorded_against_the_media(): void
    {
        [$owner, $guest] = $this->accounts(2);
        $photo = $this->photo($owner, $this->event('everyone'));
        $item = $this->actingAs($guest)->postJson('/api/library/save', ['media_ulid' => $photo->ulid])->assertCreated()->json('data.ulid');

        $this->get("/api/library/items/{$item}/download")->assertOk()->assertStreamedContent('reviewed');

        $event = MediaAccessEvent::query()->sole();
        $this->assertSame([$photo->id, $guest->id, 'download', 8, true], [$event->media_id, $event->user_id, $event->kind, $event->bytes_sent, $event->completed]);
    }

    public function test_plays_count_once_per_person_and_day(): void
    {
        [$owner, $guest] = $this->accounts(2);
        $video = $this->photo($owner, $this->event('everyone'));
        $log = app(MediaAccessLog::class);

        $log->played($guest, $video);
        $log->played($guest, $video);
        $log->played($owner, $video);

        $this->assertSame(1, (int) DB::table('media_daily_stats')->sum('plays'));
        $this->assertSame(1, MediaAccessEvent::query()->where('kind', 'play')->count());
    }

    public function test_old_access_records_and_playback_logs_are_pruned_but_counts_stay(): void
    {
        [$owner, $guest] = $this->accounts(2);
        $photo = $this->photo($owner, $this->event('everyone'));
        $this->actingAs($guest)->postJson("/api/events/media/{$photo->ulid}/view")->assertOk();
        MediaPlaybackAuditLog::query()->create(['media_id' => $photo->id, 'user_id' => $guest->id, 'action' => 'hls_manifest', 'path' => 'master.m3u8', 'ip_address' => '192.0.2.1']);

        $this->travel(91)->days();
        $this->actingAs($guest)->postJson("/api/events/media/{$photo->ulid}/view")->assertOk();
        $this->artisan('media:prune-access-logs')->assertSuccessful();

        $this->assertSame(1, MediaAccessEvent::query()->count());
        $this->assertSame(0, MediaPlaybackAuditLog::query()->count());
        $this->getJson("/api/events/media/{$photo->ulid}")->assertJsonPath('data.stats.views', 2);
    }

    /** @return list<User> */
    private function accounts(int $count): array
    {
        return User::factory()->approved()->count($count)->create(['library_enabled' => true])->all();
    }

    private function event(string $visibility): Event
    {
        return Event::create(['name' => 'Wedding', 'visibility' => $visibility, 'timezone' => 'UTC', 'original_downloads' => 'everyone']);
    }

    private function photo(User $owner, Event $event): Media
    {
        $media = Media::factory()->for($owner)->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'audience' => Audience::Everyone,
            'discoverable' => false, 'size_bytes' => 8, 'reviewed_object_key' => 'reviewed/'.uniqid().'.jpg',
        ]);
        Storage::disk($media->disk)->put($media->object_key, 'original');
        Storage::disk($media->disk)->put($media->reviewed_object_key, 'reviewed');

        return $media->refresh();
    }
}
