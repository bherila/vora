<?php

namespace Tests\Feature\Media;

use App\Enums\Audience;
use App\Enums\ModerationStatus;
use App\Models\Block;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\MediaAssetResponder;
use App\Services\Media\ReviewedPhotoFingerprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class PhotoDisplayUpgradeTest extends TestCase
{
    use RefreshDatabase;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('photos');
        Storage::fake('s3');
        User::factory()->admin()->create(['id' => 1]);
        $this->viewer = User::factory()->approved()->create();
        $this->actingAs($this->viewer);
        config(['media.direct_assets.enabled' => false]);
    }

    private function photo(int $width, int $height, int $color = 0x406080, bool $display = true): Media
    {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, $color);
        ob_start();
        imagejpeg($image, null, 96);
        $bytes = (string) ob_get_clean();
        $marker = "Exif\0\0owner-location";
        $bytes = substr($bytes, 0, 2)."\xff\xe1".pack('n', strlen($marker) + 2).$marker.substr($bytes, 2);
        $id = (string) Str::ulid();
        $media = Media::factory()->for(User::factory()->approved())->approved()->create([
            'reviewed_object_key' => "reviewed/$id.jpg", 'size_bytes' => strlen($bytes),
            'reviewed_thumbnail_key' => "reviewed/$id-small.jpg", 'thumbnail_key' => "$id-small.jpg",
            'reviewed_display_key' => $display ? "reviewed/$id-display.jpg" : null,
            'display_key' => $display ? "$id-display.jpg" : null,
        ]);
        Storage::disk('photos')->put($media->reviewed_object_key, $bytes);
        Storage::disk(config('media.thumbnail_disk'))->put($media->reviewed_thumbnail_key, "thumbnail $id");
        if ($display) {
            Storage::disk(config('media.thumbnail_disk'))->put($media->reviewed_display_key, "display $id");
        }
        app(ReviewedPhotoFingerprint::class)->verify($media);

        return $media->refresh();
    }

    private function url(Media $media, string $kind): string
    {
        return route('media.asset', ['ulid' => $media->ulid, 'variant' => $kind], false);
    }

    public function test_best_render_is_reencoded_without_exif_or_redirect_and_never_replaces_originals(): void
    {
        $target = $this->photo(128, 128);
        $this->photo(256, 256);
        $best = $this->photo(768, 768);
        $this->assertSame($target->version_group_ulid, $best->version_group_ulid);
        $urls = app(MediaAssetResponder::class)->imageUrls($target);
        $this->assertSame($this->url($target, 'display'), $urls['url']);
        foreach (['display' => 768, 'thumbnail' => 480] as $variant => $width) {
            $response = $this->get($this->url($target, $variant))->assertOk()
                ->assertHeader('Cache-Control', 'no-store, private')->assertHeaderMissing('Location')
                ->assertHeaderMissing('ETag')->assertHeader('Content-Type', 'image/jpeg');
            $bytes = $response->getContent();
            $this->assertSame($width, getimagesizefromstring($bytes)[0]);
            $this->assertStringNotContainsString('owner-location', $bytes);
        }
        $this->assertSame(Storage::disk('photos')->get($target->reviewed_object_key),
            $this->get($this->url($target, 'original'))->assertOk()->streamedContent());
    }

    public function test_revoking_the_donor_immediately_falls_back_at_the_same_url(): void
    {
        $target = $this->photo(128, 128);
        $better = $this->photo(256, 256);
        $url = $this->url($target, 'display');
        $own = Storage::disk(config('media.thumbnail_disk'))->get($target->reviewed_display_key);
        foreach ([
            ['audience' => Audience::SpecificPeople], ['discoverable' => false],
            ['moderation_status' => ModerationStatus::Rejected], ['deleted_at' => now()],
        ] as $change) {
            $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
            $before = $better->only(array_keys($change));
            $better->forceFill($change)->save();
            $this->assertSame($own, $this->get($url)->assertOk()->streamedContent());
            $better->forceFill($before)->save();
        }
        // Hiding the better version never leaves its pixels behind the other one.
        $hide = $this->postJson('/api/hidden-items', ['media' => $better->ulid, 'scope' => 'version'])->assertCreated()->json('data.ulid');
        $this->assertSame($own, $this->get($url)->assertOk()->streamedContent());
        $this->deleteJson("/api/hidden-items/{$hide}")->assertOk();
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        Block::create(['blocker_id' => $better->user_id, 'blocked_user_id' => $this->viewer->id]);
        $this->assertSame($own, $this->get($url)->assertOk()->streamedContent());
    }

    public function test_same_hash_hint_cannot_upgrade_a_crop_recolour_or_inherited_variant(): void
    {
        $target = $this->photo(128, 128);
        $other = $this->photo(256, 256, 0x606060);
        $crop = $this->photo(256, 230);
        $variant = $this->photo(512, 512);
        foreach ([$other, $crop, $variant] as $photo) {
            $photo->forceFill(['version_group_ulid' => $target->version_group_ulid,
                'version_hash' => $target->version_hash, 'version_inherited' => $photo === $variant])->save();
        }
        $this->assertSame(Storage::disk(config('media.thumbnail_disk'))->get($target->reviewed_thumbnail_key),
            $this->get($this->url($target, 'thumbnail'))->assertOk()->streamedContent());
    }

    public function test_small_gallery_photo_uses_its_own_source_if_a_better_copy_is_lost(): void
    {
        $target = $this->photo(128, 128, display: false);
        $better = $this->photo(512, 512);
        $url = app(MediaAssetResponder::class)->imageUrls($target)['url'];
        $this->assertSame($this->url($target, 'display'), $url);
        $this->get($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        Storage::disk('photos')->delete($better->reviewed_object_key);
        $this->assertSame(Storage::disk('photos')->get($target->reviewed_object_key),
            $this->get($url)->assertOk()->streamedContent());
    }
}
