<?php

namespace Tests\Feature\Media;

use App\Enums\ReportStatus;
use App\Models\Media;
use App\Models\Report;
use App\Models\User;
use App\Models\VideoMoment;
use App\Notifications\AbuseReportFiled;
use App\Services\FileStorageService;
use App\Services\Privacy\BlockService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery\MockInterface;
use Tests\TestCase;

class VideoMomentReportTest extends TestCase
{
    use RefreshDatabase;

    private const CONTENT = 'sha256:abc';

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create();
        foreach (['s3', 'photos', 'hls'] as $disk) {
            Storage::fake($disk);
        }
        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedViewUrl')->andReturnUsing(fn (string $disk, string $key): string => "https://signed.example/{$disk}/{$key}");
            $mock->shouldReceive('getSignedUploadUrl')->andReturnUsing(fn (string $disk, string $key): array => [
                'url' => "https://upload.example/{$disk}/{$key}", 'headers' => ['Content-Type' => 'image/jpeg'],
            ]);
        });
    }

    private function video(User $owner): Media
    {
        $media = Media::factory()->for($owner)->video()->approved()->create(['disk' => 's3', 'title' => 'Christmas 1994']);
        Storage::disk('hls')->put('mappings/'.$media->playbackObjectKey().'.json', json_encode(['contentId' => self::CONTENT]));
        Storage::disk('hls')->put('by-id/'.self::CONTENT.'/master.m3u8', "#EXTM3U\n");
        Storage::disk('hls')->put('by-id/'.self::CONTENT.'/metadata.json', json_encode(['source' => ['durationSeconds' => 600]]));

        return $media;
    }

    private function moment(User $author, Media $video, string $visibility = 'shared', bool $withCapture = true): VideoMoment
    {
        $this->actingAs($author)->postJson("/api/media/by-ulid/{$video->ulid}/moments", [
            'time_ms' => 61_068, 'caption' => 'Look at this', 'visibility' => $visibility,
            ...($withCapture ? ['wants_provisional' => true, 'capture_bytes' => 2048] : []),
        ])->assertCreated();

        return VideoMoment::query()->latest('id')->firstOrFail();
    }

    private function report(User $reporter, VideoMoment $moment): TestResponse
    {
        return $this->actingAs($reporter)->postJson('/api/reports', ['type' => 'video_moment', 'id' => $moment->ulid, 'reason' => 'harassment']);
    }

    public function test_a_viewer_reports_a_shared_moment_with_its_evidence(): void
    {
        Notification::fake();
        $owner = User::factory()->approved()->create();
        $author = User::factory()->approved()->create(['display_name' => 'Cousin Al']);
        $viewer = User::factory()->approved()->create();
        $video = $this->video($owner);
        $moment = $this->moment($author, $video);

        $this->actingAs($viewer)->getJson("/api/media/by-ulid/{$video->ulid}/moments")->assertJsonPath('data.0.can_report', true);
        $this->actingAs($author)->getJson("/api/media/by-ulid/{$video->ulid}/moments")->assertJsonPath('data.0.can_report', false);

        // Upper case is accepted: the ulid rule is case-insensitive.
        $this->actingAs($viewer)->postJson('/api/reports', ['type' => 'video_moment', 'id' => strtoupper($moment->ulid), 'reason' => 'harassment'])->assertCreated();
        $this->report($viewer, $moment)->assertCreated();

        $report = Report::query()->sole();
        $this->assertSame('video_moment', $report->reportable_type);
        $this->assertSame($moment->id, $report->reportable_id);
        $this->assertSame([
            'moment_id' => $moment->ulid,
            'caption' => 'Look at this',
            'time_ms' => 61_068,
            'saved_at' => $moment->created_at?->toIso8601String(),
            'media_id' => $video->ulid,
            'media_title' => 'Christmas 1994',
            'content_id' => self::CONTENT,
            'author_user_id' => $author->id,
            'author' => ['display_name' => 'Cousin Al'],
        ], $report->evidence);
        Notification::assertSentTo($this->admin, AbuseReportFiled::class);
    }

    public function test_only_visible_moments_by_others_can_be_reported(): void
    {
        $owner = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $video = $this->video($owner);
        $private = $this->moment($author, $video, 'private');
        $shared = $this->moment($author, $video);

        $this->report($author, $shared)->assertNotFound();
        $this->report($viewer, $private)->assertNotFound();
        $this->actingAs($viewer)->postJson('/api/reports', ['type' => 'video_moment', 'id' => '01HZZZZZZZZZZZZZZZZZZZZZZZ', 'reason' => 'spam'])->assertNotFound();
        $this->actingAs($viewer)->postJson('/api/reports', ['type' => 'video_moment', 'id' => 12, 'reason' => 'spam'])
            ->assertUnprocessable()->assertJsonValidationErrors('id');

        app(BlockService::class)->block($viewer, $author);
        $this->report($viewer, $shared)->assertNotFound();

        // The uploader can report a moment on their own video.
        $this->report($owner, $shared)->assertCreated();
        $this->assertSame(1, Report::query()->count());
    }

    public function test_admins_see_the_frame_and_removing_the_moment_cleans_it_up(): void
    {
        $owner = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $other = User::factory()->approved()->create();
        $video = $this->video($owner);
        $moment = $this->moment($author, $video);
        $capture = (string) $moment->provisional_key;
        Storage::disk('photos')->put($capture, 'capture');
        $this->report($viewer, $moment)->assertCreated();
        $this->report($other, $moment)->assertCreated();
        $report = Report::query()->where('reporter_user_id', $viewer->id)->sole();

        // No server frame yet: the admin never sees the author's capture.
        $this->actingAs($this->admin)->getJson('/api/admin/reports')->assertOk()
            ->assertJsonPath('data.0.moment_frame_url', null)
            ->assertJsonPath('data.0.reportable.type', 'video_moment')
            ->assertJsonPath('data.0.reportable.id', $moment->ulid)
            ->assertJsonPath('data.0.reportable.label', 'Moment at 1:01 in Christmas 1994')
            ->assertJsonPath('data.0.reportable.href', "/m/{$video->ulid}#t=61.069")
            ->assertJsonPath('data.0.reportable.owner.id', $author->id);

        Storage::disk('hls')->put('by-id/'.self::CONTENT.'/frames/61068.jpg', 'frame');
        $this->actingAs($this->admin)->getJson('/api/admin/reports')
            ->assertJsonPath('data.0.moment_frame_url', 'https://signed.example/hls/by-id/'.self::CONTENT.'/frames/61068.jpg');

        $this->actingAs($this->admin)->postJson("/api/admin/reports/{$report->id}/act", ['action' => 'delete_item'])->assertOk()
            ->assertJsonPath('data.status', ReportStatus::Resolved->value)
            ->assertJsonPath('data.evidence.caption', 'Look at this');

        $this->assertNull(VideoMoment::query()->find($moment->id));
        $this->travel(17)->minutes();
        $this->artisan('media:retry-object-deletes')->assertSuccessful();
        Storage::disk('photos')->assertMissing($capture);
        Storage::disk('s3')->assertMissing('frame-requests/'.self::CONTENT.'/61068.json');
        $this->assertSame(0, Report::query()->open()->count(), 'the other report on the same moment is resolved too');
    }

    public function test_deleting_a_reported_moment_does_not_shield_its_author(): void
    {
        $owner = User::factory()->approved()->create();
        $author = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $video = $this->video($owner);
        $moment = $this->moment($author, $video);
        $this->report($viewer, $moment)->assertCreated();
        $report = Report::query()->sole();

        $this->actingAs($author)->deleteJson("/api/moments/{$moment->ulid}")->assertOk();
        $this->assertNull(VideoMoment::query()->find($moment->id));

        $this->actingAs($this->admin)->getJson('/api/admin/reports')->assertOk()
            ->assertJsonPath('data.0.reportable.type', 'video_moment')
            ->assertJsonPath('data.0.reportable.id', $moment->ulid)
            ->assertJsonPath('data.0.reportable.deleted', true)
            ->assertJsonPath('data.0.reportable.label', 'Moment at 1:01 in Christmas 1994')
            ->assertJsonPath('data.0.reportable.owner.id', $author->id);

        $this->actingAs($this->admin)->postJson("/api/admin/reports/{$report->id}/act", ['action' => 'suspend_owner', 'notes' => 'Repeated'])->assertOk()
            ->assertJsonPath('data.status', ReportStatus::Resolved->value);
        $this->assertTrue($author->refresh()->isBanned());
    }
}
