<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Models\Event;
use App\Models\Media;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The original's display size and frame rate come from the transcoder's
 * metadata.json, are read for videos nobody has opened, and drive the 4K and
 * high-frame-rate badges and the Event gallery's filters.
 */
class VideoQualityBadgesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['instance.modules.events' => true, 'filesystems.disks.hls.bucket' => 'hls-test']);
        Notification::fake();
        Storage::fake('hls');
        Storage::fake('s3');
    }

    /** @param array<string, mixed>|null $source */
    private function video(User $owner, Event $event, string $contentId, ?array $source): Media
    {
        $media = Media::factory()->for($owner)->video()->approved()->create([
            'purpose' => MediaPurpose::Event, 'event_id' => $event->id, 'audience' => Audience::Everyone,
            'discoverable' => false, 'hls_content_id' => $contentId,
        ]);
        if ($source !== null) {
            Storage::disk('hls')->put('by-id/'.$contentId.'/metadata.json', json_encode(['contentId' => $contentId, 'source' => $source]));
        }

        return $media;
    }

    public function test_unopened_videos_get_their_size_and_rate_and_the_gallery_filters_on_them(): void
    {
        $owner = User::factory()->approved()->create();
        $event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $uhd60 = $this->video($owner, $event, 'sha256:uhd60', ['width' => 2160, 'height' => 3840, 'frameRate' => '60000/1001', 'durationSeconds' => 4]);
        $hd30 = $this->video($owner, $event, 'sha256:hd30', ['width' => 1920, 'height' => 1080, 'frameRate' => '30/1', 'durationSeconds' => 4]);
        $uhd24 = $this->video($owner, $event, 'sha256:uhd24', ['width' => 3840, 'height' => 2160, 'frameRate' => '24/1', 'durationSeconds' => 4]);
        $unread = $this->video($owner, $event, 'sha256:missing', null);

        $this->artisan('media:resolve-derived')->expectsOutputToContain('video sizes: 3 read of 4 checked')->assertSuccessful();

        $this->assertSame([2160, 3840, 59.94], [$uhd60->fresh()->video_width, $uhd60->fresh()->video_height, $uhd60->fresh()->video_fps]);
        $this->assertNull($unread->fresh()->video_width);
        $this->assertNotNull($unread->fresh()->video_metadata_checked_at);

        $this->actingAs($owner);
        $all = collect($this->getJson('/api/events/media')->assertOk()->json('data'))->keyBy('ulid');
        $this->assertSame(['width' => 2160, 'height' => 3840, 'fps' => 60, 'uhd' => true, 'high_frame_rate' => true], $all[$uhd60->ulid]['video_quality']);
        $this->assertFalse($all[$hd30->ulid]['video_quality']['uhd']);
        $this->assertNull($all[$unread->ulid]['video_quality']);

        $ulids = fn (string $filter): array => collect($this->getJson('/api/events/media?video='.$filter)->assertOk()->json('data'))->pluck('ulid')->sort()->values()->all();
        $this->assertSame(collect([$uhd60->ulid, $uhd24->ulid])->sort()->values()->all(), $ulids('4k'));
        $this->assertSame([$uhd60->ulid], $ulids('hfr'));
        $this->getJson('/api/events/media?video=8k')->assertUnprocessable();
    }

    public function test_rows_read_before_sizes_were_copied_are_read_again_after_a_day(): void
    {
        $owner = User::factory()->approved()->create();
        $event = Event::create(['name' => 'Wedding', 'visibility' => 'everyone', 'timezone' => 'UTC']);
        $legacy = $this->video($owner, $event, 'sha256:legacy', ['width' => 3840, 'height' => 2160, 'frameRate' => '30/1']);
        $legacy->forceFill(['video_frame_rate' => '30/1', 'video_metadata_checked_at' => now()->subHours(2)])->save();

        $this->artisan('media:resolve-derived')->expectsOutputToContain('video sizes: 0 read of 0 checked')->assertSuccessful();
        $this->travel(1)->days();
        $this->artisan('media:resolve-derived')->expectsOutputToContain('video sizes: 1 read of 1 checked')->assertSuccessful();
        $this->assertSame([3840, 2160, 30.0], [$legacy->fresh()->video_width, $legacy->fresh()->video_height, $legacy->fresh()->video_fps]);
    }
}
