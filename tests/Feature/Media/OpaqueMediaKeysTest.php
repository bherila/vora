<?php

namespace Tests\Feature\Media;

use App\Enums\MediaType;
use App\Models\Media;
use App\Models\User;
use App\Services\FileStorageService;
use App\Services\Media\MediaObjectKeys;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * New image and thumbnail keys carry only the media ULID, so they can be
 * served from storage without linking an image to an account id. Video source
 * keys keep the uploader directory the transcoder's contract relies on.
 */
class OpaqueMediaKeysTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $signedKeys = [];

    private function fakeStorage(): void
    {
        $this->mock(FileStorageService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('getSignedUploadUrl')->andReturnUsing(function (string $disk, string $key): array {
                $this->signedKeys[] = $key;

                return ['url' => 'https://storage.example.test/put', 'headers' => ['Content-Type' => 'image/jpeg']];
            });
            $mock->shouldReceive('getSignedViewUrl')->andReturn('https://storage.example.test/view');
            $mock->shouldReceive('get')->andReturn(null);
            $mock->shouldReceive('fileExists')->andReturn(true);
            $mock->shouldReceive('getFileSize')->andReturn(2048);
            $mock->shouldReceive('copyFile')->andReturn(true);
            $mock->shouldReceive('deleteFile')->andReturn(true);
        });
    }

    public function test_new_photo_and_thumbnail_keys_and_their_reviewed_copies_are_opaque(): void
    {
        $this->fakeStorage();
        User::factory()->admin()->create(['id' => 1]);
        $admin = User::factory()->admin()->create();
        $user = User::factory()->approved()->create(['id' => 4242]);

        $this->actingAs($user)->postJson('/api/media', [
            'type' => 'photo',
            'filename' => 'beach.jpg',
            'content_type' => 'image/jpeg',
            'size' => 2048,
            'audience' => 'everyone',
            'has_thumbnail' => true,
            'thumbnail_size' => 1024,
        ])->assertCreated();

        $media = Media::query()->where('user_id', $user->id)->sole();
        $this->assertSame("uploads/{$media->ulid}.jpg", $media->object_key);
        $this->assertSame("uploads/thumbnails/{$media->ulid}.jpg", $media->thumbnail_key);
        foreach ($this->signedKeys as $key) {
            $this->assertStringNotContainsString('4242', $key);
        }

        $media->forceFill(['upload_status' => 'ready'])->save();
        $this->actingAs($admin)->postJson("/api/admin/media/{$media->id}/moderate", ['action' => 'approve'])->assertOk();
        $media->refresh();
        $this->assertSame("uploads/reviewed/{$media->ulid}.jpg", $media->reviewed_object_key);
        $this->assertSame("uploads/reviewed-thumbnails/{$media->ulid}.jpg", $media->reviewed_thumbnail_key);
    }

    public function test_video_source_keys_keep_the_uploader_directory_but_thumbnails_do_not(): void
    {
        $this->fakeStorage();
        $user = User::factory()->approved()->create(['id' => 4243]);

        $this->actingAs($user)->postJson('/api/media', [
            'type' => 'video',
            'filename' => 'clip.mp4',
            'content_type' => 'video/mp4',
            'size' => 2048,
            'audience' => 'everyone',
            'has_thumbnail' => true,
            'thumbnail_size' => 1024,
        ])->assertCreated();

        $media = Media::query()->where('user_id', $user->id)->sole();
        $this->assertSame("uploads/4243/{$media->ulid}.mp4", $media->object_key);
        $this->assertSame("uploads/thumbnails/{$media->ulid}.jpg", $media->thumbnail_key);

        config(['media.reviewed_key_prefix' => 'videos/reviewed']);
        $this->assertSame("videos/reviewed/4243/{$media->ulid}.mp4", MediaObjectKeys::reviewedOriginal(MediaType::Video, 4243, $media->ulid, 'mp4'));
        // The video-only reviewed prefix never applies to photos.
        $this->assertSame('uploads/reviewed/01HZ.jpg', MediaObjectKeys::reviewedOriginal(MediaType::Photo, 4243, '01HZ', 'jpg'));
    }

    public function test_keys_follow_the_configured_prefix(): void
    {
        config(['media.key_prefix' => '/media/']);

        $this->assertSame('media/01HZ.png', MediaObjectKeys::original(MediaType::Photo, 7, '01HZ', 'png'));
        $this->assertSame('media/thumbnails/01HZ.jpg', MediaObjectKeys::thumbnail('01HZ'));
        $this->assertSame('media/reviewed-thumbnails/01HZ.jpg', MediaObjectKeys::reviewedThumbnail('01HZ'));
    }

    /** @return array<string, array{string, bool}> */
    public static function keyShapes(): array
    {
        return [
            'legacy original' => ['uploads/12/01HZ0000000000000000000000.jpg', true],
            'legacy thumbnail' => ['uploads/thumbnails/12/01HZ0000000000000000000000.jpg', true],
            'legacy poster' => ['posters/12/01HZ0000000000000000000000-01hz.jpg', true],
            'user zero' => ['uploads/0/01HZ0000000000000000000000.jpg', true],
            'opaque original' => ['uploads/01HZ0000000000000000000000.jpg', false],
            'opaque reviewed thumbnail' => ['uploads/reviewed-thumbnails/01HZ0000000000000000000000.jpg', false],
            'digits inside a name' => ['uploads/photo-12.jpg', false],
        ];
    }

    #[DataProvider('keyShapes')]
    public function test_a_key_with_an_all_digit_segment_exposes_a_user_id(string $key, bool $exposes): void
    {
        $this->assertSame($exposes, MediaObjectKeys::exposesUserId($key));
    }

    public function test_opaque_equivalent_drops_only_the_user_directory_and_requires_the_row_ulid(): void
    {
        $ulid = '01HZ0000000000000000000000';

        $this->assertSame("uploads/{$ulid}.jpg", MediaObjectKeys::opaqueEquivalent("uploads/12/{$ulid}.jpg", $ulid));
        $this->assertSame("uploads/thumbnails/{$ulid}.jpg", MediaObjectKeys::opaqueEquivalent("uploads/thumbnails/12/{$ulid}.jpg", $ulid));
        $this->assertSame("uploads/reviewed/{$ulid}.heic", MediaObjectKeys::opaqueEquivalent("uploads/reviewed/12/{$ulid}.heic", $ulid));
        $this->assertSame("posters/{$ulid}-01ab.jpg", MediaObjectKeys::opaqueEquivalent("posters/12/{$ulid}-01ab.jpg", strtolower($ulid)));
        // A name that is not the row's ULID could collide across users.
        $this->assertNull(MediaObjectKeys::opaqueEquivalent('uploads/12/avatar.jpg', $ulid));
        $this->assertNull(MediaObjectKeys::opaqueEquivalent("uploads/12/{$ulid}.jpg", ''));
    }
}
