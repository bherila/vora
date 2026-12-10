<?php

namespace Tests\Unit\Support;

use App\Support\RecolourMatch;
use PHPUnit\Framework\TestCase;

class RecolourMatchTest extends TestCase
{
    public function test_recolours_score_above_the_threshold_and_a_moved_frame_well_below(): void
    {
        $colour = self::sample(self::scene());
        $grey = self::scene();
        imagefilter($grey, IMG_FILTER_GRAYSCALE);
        imagefilter($grey, IMG_FILTER_CONTRAST, -25);
        $warm = self::scene();
        imagefilter($warm, IMG_FILTER_COLORIZE, 40, 20, -20);
        imagefilter($warm, IMG_FILTER_BRIGHTNESS, 15);
        $burst = self::scene(shift: 40);

        $this->assertGreaterThan(RecolourMatch::THRESHOLD, RecolourMatch::score($colour, self::sample($grey)));
        // Either argument may be the copy.
        $this->assertSame(RecolourMatch::score($colour, self::sample($grey)), RecolourMatch::score(self::sample($grey), $colour));
        $this->assertGreaterThan(RecolourMatch::THRESHOLD, RecolourMatch::score($colour, self::sample($warm)));
        $this->assertLessThan(0.9, RecolourMatch::score($colour, self::sample($burst)));
    }

    public function test_it_declines_shapes_that_differ_flat_frames_and_unreadable_bytes(): void
    {
        $this->assertNull(RecolourMatch::score(self::sample(self::scene()), self::sample(self::scene(width: 320, height: 480))));
        $flat = imagecreatetruecolor(480, 320);
        imagefill($flat, 0, 0, (int) imagecolorallocate($flat, 10, 10, 10));
        $this->assertNull(RecolourMatch::score(self::sample($flat), self::sample($flat)));
        $this->assertNull(RecolourMatch::sample('not an image'));
        // A tiny file declaring a huge bitmap is refused before it is decoded.
        $huge = imagecreate(4096, 64);
        imagecolorallocate($huge, 0, 0, 0);
        ob_start();
        imagepng($huge, null, 9);
        $this->assertLessThan(20_000, strlen($png = (string) ob_get_clean()));
        $this->assertNull(RecolourMatch::sample($png));
        $this->assertNotNull(RecolourMatch::sample(self::jpeg(self::scene(width: 2048, height: 1365))));
        $this->assertNull(RecolourMatch::sample(''));
    }

    /** A textured scene with a face-toned oval and a dark suit-blue block; $shift moves both, as a burst would. */
    public static function scene(int $shift = 0, int $width = 480, int $height = 320): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        for ($y = 0; $y < $height; $y += 4) {
            for ($x = 0; $x < $width; $x += 4) {
                $colour = (int) imagecolorallocate($image, (int) (128 + 100 * sin($x / 37)), (int) (128 + 90 * cos($y / 23)), (int) (128 + 80 * sin(($x + $y) / 51)));
                imagefilledrectangle($image, $x, $y, $x + 3, $y + 3, $colour);
            }
        }
        imagefilledellipse($image, (int) ($width * 0.3) + $shift, (int) ($height / 2), 150, 200, (int) imagecolorallocate($image, 220, 170, 140));
        imagefilledrectangle($image, (int) ($width * 0.62) - $shift, 60, (int) ($width * 0.87) - $shift, $height - 40, (int) imagecolorallocate($image, 30, 60, 160));

        return $image;
    }

    public static function jpeg(\GdImage $image): string
    {
        ob_start();
        imagejpeg($image, null, 85);

        return (string) ob_get_clean();
    }

    /** @return array{width: int, height: int, rgb: list<array{float, float, float}>} */
    private static function sample(\GdImage $image): array
    {
        $sample = RecolourMatch::sample(self::jpeg($image));
        self::assertNotNull($sample);

        return $sample;
    }
}
