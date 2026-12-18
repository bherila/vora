<?php

namespace Tests\Feature\Events;

use App\Enums\Audience;
use App\Enums\EventOriginalDownloads;
use App\Enums\MediaPurpose;
use App\Enums\OriginalDownloadOverride;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use App\Services\Events\EventAccess;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Who may download an Event item's original: the Event's default, the
 * uploader's per-item allow/block, and the uploader and organizers always.
 * Every path that hands out the original file follows the same answer.
 */
class EventOriginalDownloadTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Every route that transfers an original file. Each must require a
     * signed-in session and apply EventAccess::canDownloadOriginal.
     */
    private const ORIGINAL_ROUTES = [
        'events.media.download',
        'media.asset',
        'library.asset',
        'bulk-transfer.events.prepare',
        'bulk-transfer.events.save',
        'bulk-transfer.library.prepare',
        'bulk-transfer.library.save',
        'bulk-transfer.download',
        'library.download',
    ];

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'instance.modules.library' => true, 'instance.modules.galleries' => true, 'instance.modules.following' => true, 'instance.modules.feed' => true, 'instance.modules.explore' => true]);
        Notification::fake();
        $this->admin = User::factory()->admin()->create(['id' => 100, 'library_enabled' => true]);
        Storage::fake('photos');
        config(['filesystems.disks.photos.bucket' => 'photos-test']);
        Storage::fake('s3');
        Storage::fake('hls');
    }

    private function account(): User
    {
        return User::factory()->approved()->create(['library_enabled' => true]);
    }

    private function event(EventOriginalDownloads $downloads = EventOriginalDownloads::Everyone): Event
    {
        return Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC', 'original_downloads' => $downloads]);
    }

    private function media(User $owner, Event $event, bool $video = true): Media
    {
        $factory = Media::factory()->for($owner)->approved();
        $media = ($video ? $factory->video() : $factory)->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'audience' => Audience::Everyone,
            'discoverable' => false, 'size_bytes' => 8, 'reviewed_object_key' => 'reviewed/'.uniqid().($video ? '.mp4' : '.jpg'),
        ]);
        Storage::disk($media->disk)->put($media->object_key, 'original');
        Storage::disk($media->disk)->put($media->reviewed_object_key, 'reviewed');

        return $media->refresh();
    }

    private function assertDownloads(User $viewer, Media $media, bool $allowed): void
    {
        $this->actingAs($viewer);
        $download = $this->get('/api/events/media/'.$media->ulid.'/download');
        $allowed ? $download->assertOk()->assertStreamedContent('reviewed') : $download->assertForbidden();
        $item = $this->getJson('/api/events/media/'.$media->ulid)->assertOk();
        $this->assertSame($allowed, $item->json('data.download_url') !== null, 'download_url');
        $zip = $this->postJson('/api/events/media/bulk-downloads', ['ulids' => [$media->ulid]]);
        $allowed ? $zip->assertOk() : $zip->assertNotFound();
        if ($viewer->id !== $media->user_id) {
            $this->assertSame($allowed, $item->json('data.can_save_to_library'), 'can_save_to_library');
            $save = $this->postJson('/api/library/save', ['media_ulid' => $media->ulid]);
            $allowed ? $save->assertCreated() : $save->assertNotFound();
            $bulkSave = $this->postJson('/api/events/media/bulk-save', ['ulids' => [$media->ulid]]);
            $allowed ? $bulkSave->assertSuccessful() : $bulkSave->assertNotFound();
            $viewer->libraryItems()->where('media_id', $media->id)->delete();
        }
    }

    public function test_event_default_everyone_and_the_uploader_can_block_one_item(): void
    {
        $owner = $this->account();
        $attendee = $this->account();
        $media = $this->media($owner, $this->event());

        $this->assertDownloads($attendee, $media, true);

        $this->actingAs($owner)->putJson('/api/events/media/'.$media->ulid.'/original-download', ['mode' => 'block'])
            ->assertOk()->assertJsonPath('data.original_download', 'block');
        $this->assertSame(OriginalDownloadOverride::Block, $media->refresh()->original_download);

        $this->assertDownloads($attendee->refresh(), $media, false);
        // Still viewable and streamable: only the original file is withheld.
        $this->actingAs($attendee)->getJson('/api/events/media/'.$media->ulid)->assertOk()->assertJsonPath('data.original_download', null);
        $this->assertDownloads($owner, $media, true);
        $this->assertDownloads($this->admin, $media, true);
    }

    public function test_owners_and_organizers_default_and_the_uploader_can_allow_one_item(): void
    {
        $owner = $this->account();
        $attendee = $this->account();
        $event = $this->event(EventOriginalDownloads::OwnersAndOrganizers);
        $media = $this->media($owner, $event);
        $other = $this->media($owner, $event);

        $this->actingAs($attendee)->getJson('/api/events')->assertOk()->assertJsonPath('data.0.original_downloads', 'owners_and_organizers');
        $this->assertDownloads($attendee, $media, false);
        $this->assertDownloads($owner, $media, true);
        $this->assertDownloads($this->admin, $media, true);

        $this->actingAs($owner)->putJson('/api/events/media/'.$media->ulid.'/original-download', ['mode' => 'allow'])->assertOk();
        $this->assertDownloads($attendee, $media, true);
        $this->assertDownloads($attendee, $other, false);

        $this->actingAs($owner)->putJson('/api/events/media/'.$media->ulid.'/original-download', ['mode' => 'inherit'])->assertOk();
        $this->assertDownloads($attendee, $media, false);
    }

    public function test_a_restricted_event_original_is_unavailable_even_without_a_thumbnail(): void
    {
        $owner = $this->account();
        $media = $this->media($owner, $this->event(EventOriginalDownloads::OwnersAndOrganizers), video: false);
        $media->forceFill(['thumbnail_key' => null, 'reviewed_thumbnail_key' => null])->save();
        $asset = '/api/media/by-ulid/'.$media->ulid.'/asset/original';
        $this->actingAs($this->account())->getJson($asset)->assertNotFound();
        $this->getJson('/api/events/media/'.$media->ulid)->assertOk()->assertJsonPath('data.url', null);
        foreach ([$owner, $this->admin] as $viewer) {
            $this->actingAs($viewer)->get($asset)->assertOk()->assertStreamedContent('reviewed');
        }
    }

    public function test_a_saved_copy_stays_viewable_but_stops_downloading_when_blocked(): void
    {
        $owner = $this->account();
        $attendee = $this->account();
        $media = $this->media($owner, $this->event(), video: false);
        $media->forceFill(['reviewed_thumbnail_key' => 'reviewed/thumb.jpg'])->save();
        Storage::disk(config('media.thumbnail_disk'))->put('reviewed/thumb.jpg', 'preview');
        $saved = $this->actingAs($attendee)->postJson('/api/library/save', ['media_ulid' => $media->ulid])->assertCreated()->json('data.ulid');
        $this->getJson('/api/library/items/'.$saved)->assertOk()->assertJsonPath('data.downloadable', true);
        $this->get('/api/library/items/'.$saved.'/download')->assertOk();

        $this->actingAs($owner)->putJson('/api/events/media/'.$media->ulid.'/original-download', ['mode' => 'block'])->assertOk();

        $this->actingAs($attendee->refresh());
        $this->getJson('/api/library/items/'.$saved)->assertOk()->assertJsonPath('data.available', true)->assertJsonPath('data.downloadable', false);
        $this->get('/api/library/items/'.$saved.'/assets/original')->assertNotFound();
        $this->get('/api/media/by-ulid/'.$media->ulid.'/asset/original')->assertNotFound();
        $preview = '/api/library/items/'.$saved.'/assets/thumbnail';
        $this->getJson('/api/library/items/'.$saved)->assertJsonPath('data.media.url', $preview);
        $this->get($preview)->assertOk()->assertStreamedContent('preview');
        $this->getJson('/api/events/media/'.$media->ulid)->assertJsonPath('data.url', '/api/media/by-ulid/'.$media->ulid.'/asset/thumbnail');
        $this->get('/api/library/items/'.$saved.'/download')->assertNotFound();
        $this->postJson('/api/library/items/bulk-downloads', ['ulids' => [$saved]])->assertNotFound();
    }

    public function test_listing_saved_event_items_reads_their_events_in_one_query(): void
    {
        $attendee = $this->account();
        // Inherit, so each item's answer comes from its Event's setting.
        $save = function () use ($attendee): void {
            $media = $this->media($this->account(), $this->event(), video: false);
            $this->actingAs($attendee)->postJson('/api/library/save', ['media_ulid' => $media->ulid])->assertCreated();
        };
        $queries = function () use ($attendee): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->actingAs($attendee)->getJson('/api/library/items')->assertOk()->assertJsonPath('data.0.downloadable', true);
            $count = count(DB::getQueryLog());
            DB::disableQueryLog();

            return $count;
        };

        $save();
        $one = $queries();
        $save();
        $save();
        $this->assertSame($one, $queries(), 'each saved Event item must not load its Event separately');
    }

    public function test_a_shared_library_item_cannot_be_saved_once_its_original_is_blocked(): void
    {
        $owner = $this->account();
        $attendee = $this->account();
        $media = $this->media($owner, $this->event());
        $shared = $owner->libraryItems()->create(['source' => 'upload', 'media_id' => $media->id]);
        $shared->members()->attach($attendee);
        $this->actingAs($attendee)->postJson('/api/library/save', ['item_ulid' => $shared->ulid])->assertCreated();
        $attendee->libraryItems()->where('media_id', $media->id)->delete();

        $media->forceFill(['original_download' => 'block'])->save();

        $this->actingAs($attendee->refresh())->postJson('/api/library/save', ['item_ulid' => $shared->ulid])->assertNotFound();
        $this->assertFalse($attendee->libraryItems()->where('media_id', $media->id)->exists());
    }

    public function test_only_the_uploader_sets_the_per_item_choice(): void
    {
        $owner = $this->account();
        $attendee = $this->account();
        $media = $this->media($owner, $this->event());
        $url = '/api/events/media/'.$media->ulid.'/original-download';

        $this->putJson($url, ['mode' => 'block'])->assertUnauthorized();
        $this->actingAs($attendee)->putJson($url, ['mode' => 'block'])->assertNotFound();
        $this->actingAs($this->admin)->putJson($url, ['mode' => 'block'])->assertNotFound();
        $this->actingAs($owner)->putJson($url, ['mode' => 'nobody'])->assertUnprocessable();
        $this->assertSame(OriginalDownloadOverride::Inherit, $media->refresh()->original_download);
        $this->actingAs($owner)->getJson('/api/events/media/'.$media->ulid)->assertJsonPath('data.original_download', 'inherit');
    }

    public function test_organizers_set_the_event_default(): void
    {
        $event = $this->event();
        $this->actingAs($this->admin)->patchJson('/api/admin/events/'.$event->ulid, ['original_downloads' => 'owners_and_organizers'])->assertOk();
        $this->assertSame(EventOriginalDownloads::OwnersAndOrganizers, $event->refresh()->original_downloads);
        $this->patchJson('/api/admin/events/'.$event->ulid, ['original_downloads' => 'guests'])->assertUnprocessable();
        $this->actingAs($this->account())->patchJson('/api/admin/events/'.$event->ulid, ['original_downloads' => 'everyone'])->assertForbidden();
    }

    public function test_media_outside_events_is_not_affected(): void
    {
        $viewer = $this->account();
        $gallery = Media::factory()->for($this->account())->approved()->create(['purpose' => MediaPurpose::Gallery, 'original_download' => 'block']);
        $this->assertTrue(app(EventAccess::class)->canDownloadOriginal($viewer, $gallery));
    }

    /**
     * Originals are never available without signing in, whatever the Event or
     * the uploader chose. Public share links (gallery only) serve no Event
     * media and no video original.
     */
    public function test_every_route_that_serves_an_original_requires_a_signed_in_session(): void
    {
        foreach (self::ORIGINAL_ROUTES as $name) {
            $route = Route::getRoutes()->getByName($name);
            $this->assertNotNull($route, $name.' is not registered');
            $this->assertContains('auth', $route->gatherMiddleware(), $name.' must require a signed-in session');
        }

        $media = $this->media($this->account(), $this->event());
        $this->get('/api/events/media/'.$media->ulid.'/download')->assertRedirect();
        $this->getJson('/api/events/media/'.$media->ulid.'/download')->assertUnauthorized();
        $this->postJson('/api/events/media/bulk-downloads', ['ulids' => [$media->ulid]])->assertUnauthorized();
    }
}
