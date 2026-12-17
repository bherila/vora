<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\RestrictionCapability;
use App\Models\Media;
use App\Models\MediaPlaybackAuditLog;
use App\Models\MediaShareLink;
use App\Models\User;
use App\Models\UserRestriction;
use App\Services\Media\HlsKeys;
use App\Services\Media\HlsService;
use App\Services\Media\ShareLinkService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class HlsEncryptionTest extends TestCase
{
    use RefreshDatabase;

    private const ID = 'sha256:abc';

    private const DK = 'abcd1234abcd1234';

    private const ROOT = 'by-id/'.self::ID.'/';

    private const ENVELOPE = self::ROOT.'keys/'.self::DK.'.json';

    private const URI = 'keys/'.self::DK.'.key';

    private User $owner;

    private Media $video;

    private string $key;

    private string $kek;

    private string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = User::factory()->approved()->create(['share_links_enabled' => true]);
        $this->video = Media::factory()->for($this->owner)->video()->approved()->create(['hls_content_id' => self::ID]);
        $this->base = '/api/media/'.$this->video->id.'/hls/';
        $this->key = random_bytes(16);
        $this->kek = random_bytes(32);
        config(['media.hls_keks' => HlsKeys::parse('test:'.base64_encode($this->kek))]);
        $disk = Storage::fake('hls');
        $disk->put(self::ROOT.'metadata.json', json_encode(['encryption' => ['method' => 'AES-128', 'kek' => 'test', 'dk' => self::DK]]));
        $disk->put(self::ROOT.'master.m3u8', "#EXTM3U\n360p/index.m3u8\n");
        $iv = random_bytes(16);
        $disk->put(self::ROOT.'360p/index.m3u8', "#EXTM3U\n#EXT-X-KEY:METHOD=AES-128,URI=\"".self::URI.'",IV=0x'.bin2hex($iv)."\n#EXT-X-MAP:URI=\"init.mp4\"\n#EXTINF:2,\nseg.m4s\n");
        foreach (['init.mp4' => 'ftyp', 'seg.m4s' => 'moof'] as $path => $box) {
            $bytes = pack('N', 12).$box.'test';
            $disk->put(self::ROOT.'360p/'.$path, openssl_encrypt($bytes, 'aes-128-cbc', $this->key, OPENSSL_RAW_DATA, $iv));
        }
        $disk->put(self::ENVELOPE, $this->wrap(self::ID.'|'.self::DK));
    }

    private function wrap(string $aad): string
    {
        $nonce = random_bytes(12);
        $ct = openssl_encrypt($this->key, 'aes-256-gcm', $this->kek, OPENSSL_RAW_DATA, $nonce, $tag, $aad);

        return json_encode(['v' => 1, 'alg' => 'A256GCM', 'kek' => 'test', 'nonce' => base64_encode($nonce), 'ct' => base64_encode($ct.$tag)]);
    }

    public function test_key_and_rendition_switch_use_the_manifest_policy_and_log_fetches(): void
    {
        $this->actingAs($this->owner)->get($this->base.'360p/index.m3u8')->assertOk()
            ->assertSee($this->base.'360p/'.self::URI, false);
        foreach ([$this->owner, User::factory()->approved()->create(), User::factory()->admin()->create()] as $viewer) {
            foreach (['360p', '480p', '720p', 'mobile/1080p'] as $rendition) {
                $response = $this->actingAs($viewer)->get($this->base.$rendition.'/'.self::URI);
                $response->assertOk()->assertHeader('Content-Type', 'application/octet-stream')
                    ->assertHeader('Cache-Control', 'no-store, private')->assertHeaderMissing('Location');
                $this->assertTrue(hash_equals($this->key, $response->getContent()));
            }
        }
        $this->assertSame(12, MediaPlaybackAuditLog::query()->where('action', 'hls_key')->count());
        $cached = Cache::get('hls-wrapped:'.hash('sha256', self::ID.'|'.self::DK));
        $this->assertSame(Storage::disk('hls')->get(self::ENVELOPE), $cached);
        $this->assertStringNotContainsString($this->key, $cached);
    }

    public function test_live_clip_uses_the_clips_own_content_id(): void
    {
        $photo = Media::factory()->for($this->owner)->approved()->create([
            'live_disk' => 's3',
            'live_object_key' => 'clip.mov',
            'live_reviewed_object_key' => 'reviewed/clip.mov',
            'live_hls_content_id' => self::ID,
        ]);
        $this->actingAs($this->owner)->get("/api/media/{$photo->id}/live/360p/".self::URI)->assertOk()->assertContent($this->key);
        $this->get("/api/media/{$photo->id}/hls/360p/".self::URI)->assertNotFound();
    }

    public function test_plain_video_plays_with_no_keys_configured(): void
    {
        config(['media.hls_keks' => []]);
        Storage::disk('hls')->put(self::ROOT.'360p/index.m3u8', "#EXTM3U\nseg.m4s\n");
        $this->actingAs($this->owner)->get($this->base.'360p/index.m3u8')->assertOk()
            ->assertDontSee('EXT-X-KEY')->assertSee($this->base.'360p/seg.m4s', false);
    }

    public function test_only_usable_shares_can_fetch_keys_and_audit_never_contains_the_token(): void
    {
        $link = app(ShareLinkService::class)->create($this->owner, $this->video, 1);
        $base = '/s/'.$link['token'].'/hls/360p/';
        $this->get($base.'index.m3u8')->assertOk()->assertSee($base.self::URI, false);
        $this->get($base.self::URI)->assertOk()->assertContent($this->key)
            ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        $log = MediaPlaybackAuditLog::query()->where('action', 'hls_key')->sole();
        $this->assertSame(substr(MediaShareLink::hashToken($link['token']), 0, 12), $log->metadata['share_link_hash_prefix']);
        $this->assertStringNotContainsString($link['token'], $log->toJson());
        $this->get($base.'keys/'.self::DK.'.json')->assertNotFound();
        $this->get($base.'..%2F'.self::URI)->assertNotFound();
        $this->travel(2)->days();
        $this->get($base.self::URI)->assertNotFound();
        $this->actingAs($this->owner)->get($base.self::URI)->assertNotFound();
        $this->travelBack();
        app(ShareLinkService::class)->revoke($link['link'], $this->owner);
        $this->get($base.self::URI)->assertNotFound();
    }

    public function test_restricted_stranger_and_rejected_media_are_denied_even_when_cached(): void
    {
        $path = $this->base.'360p/'.self::URI;
        $this->actingAs($this->owner)->get($path)->assertOk();
        $restricted = User::factory()->approved()->create();
        UserRestriction::factory()->for($restricted)->capability(RestrictionCapability::MediaView)->create();
        $this->actingAs($restricted)->get($path)->assertNotFound();
        $this->video->forceFill(['audience' => Audience::SpecificPeople])->save();
        $this->actingAs(User::factory()->approved()->create())->get($path)->assertNotFound();
        $this->video->reject(User::factory()->admin()->create());
        $this->actingAs($this->owner)->get($path)->assertNotFound();
    }

    public function test_only_a_strict_key_uri_is_allowed_and_never_presigned(): void
    {
        $this->actingAs($this->owner);
        foreach (['keys/'.self::DK.'.json', '360p/keys/'.self::DK.'.json', '360p/keys/short.key', '360p/keys/foo.m4s', self::URI] as $path) {
            $this->get($this->base.$path)->assertNotFound();
        }
        $this->get($this->base.'360p/..%2F'.self::URI)->assertStatus(422);
        $this->assertNull(app(HlsService::class)->segmentRedirect($this->video, '360p/'.self::URI));
    }

    public function test_bad_or_missing_envelopes_and_wrong_context_return_404_and_rate_limit_error_logs(): void
    {
        $this->actingAs($this->owner);
        Log::spy();
        $path = $this->base.'360p/'.self::URI;
        $disk = Storage::disk('hls');
        $disk->delete(self::ENVELOPE);
        $this->get($path)->assertNotFound();
        $tampered = json_decode($this->wrap(self::ID.'|'.self::DK), true);
        $tampered['ct'] = base64_encode(random_bytes(32));
        foreach (['bad', '{}', json_encode($tampered), $this->wrap('sha256:other|'.self::DK), $this->wrap(self::ID.'|0000000000000000')] as $json) {
            $disk->put(self::ENVELOPE, $json);
            $this->get($path)->assertNotFound();
        }
        $disk->put(self::ENVELOPE, $this->wrap(self::ID.'|'.self::DK));
        config(['media.hls_keks' => []]);
        $this->get($path)->assertNotFound();
        Log::shouldHaveReceived('error')->with('HLS data key unavailable.', ['content_id' => self::ID, 'kek_id' => 'test'])->once();
        $this->assertDatabaseCount('media_playback_audit_logs', 0);
    }

    public function test_configuration_is_optional_strict_and_never_echoes_values(): void
    {
        $this->assertSame([], HlsKeys::parse(''));
        $encoded = base64_encode($this->kek);
        foreach (["a:$encoded,a:$encoded", "A:$encoded", "a:$encoded,", "a: $encoded", 'a:bad', 'a:'.base64_encode(random_bytes(31)), false] as $config) {
            try {
                HlsKeys::parse($config);
                $this->fail('Malformed key set accepted.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringNotContainsString($encoded, $exception->getMessage());
            }
        }
    }

    public function test_read_only_commands_check_current_output_and_only_show_identifiers(): void
    {
        foreach (['old' => [], 'plain' => ['encryption' => ['method' => 'NONE']]] as $id => $metadata) {
            Media::factory()->video()->approved()->create(['hls_content_id' => 'sha256:'.$id]);
            Storage::disk('hls')->put('by-id/sha256:'.$id.'/metadata.json', json_encode($metadata));
        }
        $this->artisan('media:hls-encryption:status')->expectsOutputToContain('plain 1')
            ->expectsOutputToContain('unknown 1')->expectsOutputToContain('KEK test 1')->assertSuccessful();
        foreach (['media:hls-keys:check', 'media:hls-encryption:verify', 'media:hls-encryption:status'] as $command) {
            $this->assertSame(0, Artisan::call($command));
            $output = Artisan::output();
            foreach ([$this->key, $this->kek, base64_encode($this->key), base64_encode($this->kek)] as $material) {
                $this->assertStringNotContainsString($material, $output);
            }
        }
        $this->assertFalse(Cache::has('hls-wrapped:'.hash('sha256', self::ID.'|'.self::DK)));
        Storage::disk('hls')->put(self::ENVELOPE, $this->wrap('wrong'));
        $this->artisan('media:hls-encryption:verify', ['ulid' => $this->video->ulid])->expectsOutputToContain('FAIL')->assertFailed();
        $this->artisan('media:hls-keys:check')->expectsOutputToContain('unwrap failed')->assertFailed();
        config(['media.hls_keks' => []]);
        $this->artisan('media:hls-keys:check')->expectsOutputToContain('missing KEK test')->assertFailed();
        $this->artisan('media:hls-keys:check', ['--limit' => 1])->expectsOutputToContain('Checked 0 encrypted')->assertSuccessful();
    }
}
