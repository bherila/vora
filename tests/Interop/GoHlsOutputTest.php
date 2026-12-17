<?php

namespace Tests\Interop;

use App\Models\Media;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Run explicitly on the disposable output of s3-hls-transcoder's TestEncryptedFixture. */
final class GoHlsOutputTest extends TestCase
{
    use RefreshDatabase;

    public function test_artisan_decrypts_the_go_workers_output(): void
    {
        $root = getenv('HLS_FIXTURE_DIR');
        $this->assertNotEmpty($root);
        config([
            'filesystems.disks.go_fixture' => ['driver' => 'local', 'root' => $root],
            'media.hls_disk' => 'go_fixture',
            'media.hls_keks' => ['test' => base64_encode(str_repeat('k', 32))],
        ]);
        $video = Media::factory()->video()->approved()->create(['hls_content_id' => 'sha256:'.str_repeat('a', 64)]);
        $this->artisan('media:hls-keys:check')->expectsOutputToContain('Checked 1 encrypted')->assertSuccessful();
        $master = file($root.'/by-id/'.$video->hls_content_id.'/master.m3u8', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $variants = array_filter($master, fn (string $line) => ! str_starts_with($line, '#'));
        $this->assertCount(2, $variants);
        $verify = $this->artisan('media:hls-encryption:verify', ['ulid' => $video->ulid]);
        foreach ($variants as $variant) {
            $verify->expectsOutputToContain($variant.' PASS');
        }
        $verify->assertSuccessful();
    }
}
