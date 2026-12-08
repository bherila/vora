<?php

namespace Tests\Unit\Support;

use App\Enums\MediaType;
use App\Models\Media;
use App\Support\VideoQuality;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VideoQualityTest extends TestCase
{
    public function test_frame_rates_parse_as_rationals(): void
    {
        $this->assertSame(59.94, VideoQuality::fps('60000/1001'));
        $this->assertSame(47.952, VideoQuality::fps('48000/1001'));
        $this->assertSame(30.0, VideoQuality::fps('30/1'));
        foreach ([null, '', '0/0', '30', '30/0', '-30/1', 'abc/1'] as $bad) {
            $this->assertNull(VideoQuality::fps($bad), var_export($bad, true));
        }
    }

    /** @return iterable<string, array{?int, ?int, ?float, bool, bool, ?int}> */
    public static function videos(): iterable
    {
        yield 'iPhone 4K60 landscape' => [3840, 2160, 59.94, true, true, 60];
        yield 'iPhone 4K portrait' => [2160, 3840, 30.0, true, false, 30];
        yield 'cinema-crop UHD is not 4K tall enough' => [3840, 1600, 24.0, false, false, 24];
        yield '1080p 120 fps slow motion' => [1920, 1080, 120.0, false, true, 120];
        yield '48000/1001 counts as high frame rate' => [1920, 1080, 47.952, false, true, 48];
        yield 'size unknown, rate known' => [null, null, 60.0, false, true, 60];
    }

    #[DataProvider('videos')]
    public function test_badges_describe_the_original(?int $width, ?int $height, ?float $fps, bool $uhd, bool $hfr, ?int $rounded): void
    {
        $media = new Media(['type' => MediaType::Video]);
        $media->video_width = $width;
        $media->video_height = $height;
        $media->video_fps = $fps;

        $payload = VideoQuality::payload($media);

        $this->assertNotNull($payload);
        $this->assertSame($uhd, $payload['uhd']);
        $this->assertSame($hfr, $payload['high_frame_rate']);
        $this->assertSame($rounded, $payload['fps']);
    }

    public function test_photos_and_unread_videos_have_no_badges(): void
    {
        $this->assertNull(VideoQuality::payload(new Media(['type' => MediaType::Photo])));
        $this->assertNull(VideoQuality::payload(new Media(['type' => MediaType::Video])));
    }
}
