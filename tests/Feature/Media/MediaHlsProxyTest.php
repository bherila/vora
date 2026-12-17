<?php

namespace Tests\Feature\Media;

use App\Enums\MediaPurpose;
use App\Models\Media;
use App\Models\MediaPlaybackAuditLog;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\HlsService;
use App\Services\Media\ShareLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

class MediaHlsProxyTest extends TestCase
{
    use RefreshDatabase;

    private function seedHls(Media $media): void
    {
        Storage::fake('hls');
        Storage::disk('hls')->put('mappings/'.$media->playbackObjectKey().'.json', json_encode(['contentId' => 'sha256:abc']));
        Storage::disk('hls')->put('by-id/sha256:abc/master.m3u8', "#EXTM3U\n720p/index.m3u8\n");
        Storage::disk('hls')->put('by-id/sha256:abc/720p/index.m3u8', "#EXTM3U\nseg_0.m4s\n");

        // get()/exists() run against the fake disk; only presigning is stubbed.
        $this->partialMock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getStableViewUrl')->andReturn('https://r2.example/seg_0.m4s');
        });
    }

    public function test_manifest_is_served_inline_with_rewritten_child_uris(): void
    {
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->video()->preparedForReview()->create(['disk' => 's3']);
        $this->seedHls($media);

        $response = $this->actingAs($owner)
            ->withHeader('User-Agent', 'Vora test player')
            ->get("/api/media/{$media->id}/hls/master.m3u8");

        $response->assertOk();
        $this->assertSame('application/vnd.apple.mpegurl', $response->headers->get('Content-Type'));
        $response->assertSee("/api/media/{$media->id}/hls/720p/index.m3u8", false);
        $this->assertDatabaseHas('media_playback_audit_logs', [
            'media_id' => $media->id,
            'user_id' => $owner->id,
            'action' => 'hls_manifest',
            'path' => 'master.m3u8',
            'user_agent' => 'Vora test player',
        ]);
    }

    public function test_trickplay_is_advertised_only_from_known_metadata_and_rewritten_for_the_viewer(): void
    {
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->video()->preparedForReview()->create(['disk' => 's3']);
        $this->seedHls($media);
        $base = "/api/media/{$media->id}/hls/";
        $disk = Storage::disk('hls');
        $disk->put('by-id/sha256:abc/metadata.json', '{"trickplay":{"vtt":"https://bad.example/track.vtt"}}');
        $hls = app(HlsService::class);
        $this->assertNull($hls->status($media)['thumbnails_url']);
        $disk->put('by-id/sha256:abc/metadata.json', '{"trickplay":{"vtt":"trickplay/thumbnails.vtt"}}');
        $this->travel(8)->days();
        $this->assertNull($hls->status($media, resolve: false)['thumbnails_url']);
        $this->assertSame($base.HlsService::THUMBNAILS, $hls->status($media)['thumbnails_url']);
        $this->assertSame($base.HlsService::THUMBNAILS, $hls->status($media->fresh(), resolve: false)['thumbnails_url']);
        $disk->put('by-id/sha256:abc/'.HlsService::THUMBNAILS, "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nsprite-0.jpg#xywh=160,0,160,90\n\nhttps://bad.example/image.jpg#xywh=0,0,160,90\n");
        $this->actingAs($owner)->get($base.HlsService::THUMBNAILS)->assertOk()
            ->assertSee($base.'trickplay/sprite-0.jpg#xywh=160,0,160,90', false)
            ->assertDontSee('bad.example')->assertHeader('Content-Type', 'text/vtt; charset=utf-8');
        $this->get($base.'trickplay/sprite-0.jpg')->assertRedirect('https://r2.example/seg_0.m4s');
        $this->assertDatabaseHas('media_playback_audit_logs', [
            'media_id' => $media->id, 'action' => 'hls_segment_redirect', 'path' => 'trickplay/sprite-0.jpg',
        ]);
        foreach (['scenes/0.jpg', 'trickplay/other.vtt', 'trickplay/sprite-a.jpg', 'sprite-0.jpg'] as $invalid) {
            $this->get($base.$invalid)->assertNotFound();
        }
        $this->actingAs(User::factory()->approved()->create())->get($base.HlsService::THUMBNAILS)->assertNotFound();
        $this->get($base.'trickplay/sprite-0.jpg')->assertNotFound();
    }

    public function test_trickplay_on_a_public_link_uses_only_that_links_proxy(): void
    {
        $owner = User::factory()->approved()->create(['share_links_enabled' => true]);
        $video = Media::factory()->for($owner)->video()->approved()->create(['hls_content_id' => 'sha256:abc']);
        $this->seedHls($video);
        Storage::disk('hls')->put('by-id/sha256:abc/metadata.json', '{"trickplay":{"vtt":"trickplay/thumbnails.vtt"}}');
        Storage::disk('hls')->put('by-id/sha256:abc/'.HlsService::THUMBNAILS, "WEBVTT\n\n00:00:00.000 --> 00:00:02.000\nsprite-0.jpg#xywh=0,0,160,90\n");
        $link = app(ShareLinkService::class)->create($owner, $video, 1);
        $path = '/s/'.$link['token'];
        $this->assertSame($path.'/hls/'.HlsService::THUMBNAILS, $this->get($path)->assertOk()->viewData('initialData')['share']['thumbnails_url']);
        $this->get($path.'/hls/'.HlsService::THUMBNAILS)->assertOk()
            ->assertSee($path.'/hls/trickplay/sprite-0.jpg#xywh=0,0,160,90', false)->assertDontSee('/api/media/');
        $this->travel(2)->days();
        $this->get($path.'/hls/'.HlsService::THUMBNAILS)->assertNotFound();
        $this->get($path.'/hls/trickplay/sprite-0.jpg')->assertNotFound();
    }

    public function test_segment_is_redirected_to_presigned_url(): void
    {
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->video()->preparedForReview()->create(['disk' => 's3']);
        $this->seedHls($media);

        $this->actingAs($owner)
            ->withHeader('User-Agent', 'Vora test player')
            ->get("/api/media/{$media->id}/hls/720p/seg_0.m4s")
            ->assertRedirect('https://r2.example/seg_0.m4s');

        $this->assertDatabaseHas('media_playback_audit_logs', [
            'media_id' => $media->id,
            'user_id' => $owner->id,
            'action' => 'hls_segment_redirect',
            'path' => '720p/seg_0.m4s',
            'user_agent' => 'Vora test player',
        ]);
    }

    public function test_other_user_can_stream_approved_video_through_hls(): void
    {
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->video()->approved()->create(['disk' => 's3']);
        $this->seedHls($media);

        $response = $this->actingAs($viewer)
            ->get("/api/media/{$media->id}/hls/master.m3u8");

        $response->assertOk();
        $response->assertSee("/api/media/{$media->id}/hls/720p/index.m3u8", false);
    }

    public function test_unsafe_path_is_rejected(): void
    {
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->video()->preparedForReview()->create(['disk' => 's3']);
        $this->seedHls($media);

        $this->actingAs($owner)->get("/api/media/{$media->id}/hls/..%2Fsecret")->assertStatus(422);
    }

    public function test_other_user_cannot_stream_pending_video(): void
    {
        $owner = User::factory()->approved()->create();
        $viewer = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->video()->preparedForReview()->create(['disk' => 's3']); // pending review
        $this->seedHls($media);

        // 404 (not 403): a non-owner can't tell a private/pending video apart
        // from a video that doesn't exist.
        $this->actingAs($viewer)->get("/api/media/{$media->id}/hls/master.m3u8")->assertNotFound();
    }

    /** A real S3 disk with example credentials: presigning needs no network. */
    private function presigningHlsDisk(): void
    {
        config(['filesystems.disks.hls' => [
            'driver' => 's3',
            'key' => 'EXAMPLEACCESSKEY',
            'secret' => 'example-secret',
            'region' => 'auto',
            'bucket' => 'hls-example',
            'endpoint' => 'https://storage.example.test',
            'use_path_style_endpoint' => true,
            'throw' => false,
        ]]);
        Storage::forgetDisk('hls');
    }

    /** @return array<string, string> */
    private function signedQuery(string $location): array
    {
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return $query;
    }

    public function test_segment_redirect_and_segment_are_cacheable_for_a_bucketed_window(): void
    {
        $this->presigningHlsDisk();
        User::factory()->admin()->create(['id' => 1]);
        // Stay eligible at the historical signing clock, without the id-1 admin exemption.
        $owner = User::factory()->approved()->create(['birth_date' => '1990-01-01']);
        $media = Media::factory()->for($owner)->video()->approved()->create(['disk' => 's3', 'hls_content_id' => 'sha256:abc']);
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_123));

        $response = $this->actingAs($owner)->get("/api/media/{$media->id}/hls/720p/seg_0.m4s")
            ->assertStatus(302)
            ->assertHeader('Cache-Control', 'max-age=300, private');
        $location = (string) $response->headers->get('Location');
        $this->assertStringStartsWith('https://storage.example.test/hls-example/by-id/sha256%3Aabc/720p/seg_0.m4s?', $location);
        $query = $this->signedQuery($location);
        $this->assertSame('20231114T221000Z', $query['X-Amz-Date'], 'signed at the start of the 600 s bucket');
        $this->assertSame('1800', $query['X-Amz-Expires']);
        $this->assertSame('private, max-age=1800, immutable', $query['response-cache-control']);
        $this->assertSame('video/mp4', $query['response-content-type']);

        // The same segment in the same bucket gets the same URL, so the
        // browser's cached copy is reused; each request is still audited.
        $this->travelTo(Carbon::createFromTimestamp(1_700_000_399));
        $this->assertSame($location, $this->actingAs($owner)->get("/api/media/{$media->id}/hls/720p/seg_0.m4s")->headers->get('Location'));
        $this->assertSame(2, MediaPlaybackAuditLog::query()->where('media_id', $media->id)->where('action', 'hls_segment_redirect')->count());

        $ts = (string) $this->actingAs($owner)->get("/api/media/{$media->id}/hls/legacy/seg_0.ts")->headers->get('Location');
        $this->assertSame('video/mp2t', $this->signedQuery($ts)['response-content-type']);
    }

    public function test_event_media_segments_get_the_same_cacheable_redirect(): void
    {
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->video()->approved()->create(['disk' => 's3', 'purpose' => MediaPurpose::Event]);
        $this->seedHls($media);

        $this->actingAs($owner)->get("/api/media/{$media->id}/hls/720p/seg_0.m4s")
            ->assertRedirect('https://r2.example/seg_0.m4s')
            ->assertHeader('Cache-Control', 'max-age=300, private');
        // Playlists keep their existing policy.
        $this->actingAs($owner)->get("/api/media/{$media->id}/hls/master.m3u8")
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_segment_lifetimes_are_configurable_and_clamped(): void
    {
        $this->assertSame(
            ['signed_at' => 1_699_999_800, 'expires_at' => 1_700_001_600, 'redirect_max_age' => 300, 'url_max_age' => 1800],
            HlsService::segmentUrlTiming(1_700_000_123),
        );

        config(['media.hls_segments' => ['url_ttl' => 600, 'url_bucket' => 3600, 'redirect_max_age' => 3600]]);
        $this->assertSame(
            ['signed_at' => 1_700_000_100, 'expires_at' => 1_700_000_700, 'redirect_max_age' => 300, 'url_max_age' => 600],
            HlsService::segmentUrlTiming(1_700_000_123),
        );

        config(['media.hls_segments.redirect_max_age' => 0]);
        $owner = User::factory()->approved()->create();
        $media = Media::factory()->for($owner)->video()->approved()->create(['disk' => 's3']);
        $this->seedHls($media);
        $this->actingAs($owner)->get("/api/media/{$media->id}/hls/720p/seg_0.m4s")
            ->assertRedirect()->assertHeader('Cache-Control', 'no-store, private');
    }
}
