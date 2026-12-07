<?php

namespace Tests\Unit\Support;

use App\Support\Blockhash;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BlockhashTest extends TestCase
{
    /**
     * Expected values are blockhash-core 0.1.0's bmvbhash(imageData, 16) of the
     * same pixels (R, G, B below, alpha 255), computed with the browser bundle's
     * own package, so the server's hash agrees with the upload client's.
     *
     * @return array<string, array{int, int, string}>
     */
    public static function grids(): array
    {
        return [
            'even' => [64, 48, '17b816723de47718f0f703e01f8307373e0778fc6078e1e1abc12f896e0ff80c'],
            'uneven' => [50, 37, '03f70b8f0b9e1eb03ac3fa1fc07c02f81fe012c31f837f073a3f7007707ec07c'],
            'even width only' => [48, 37, '01f70b870f9f1e3838e1781fc03e0bfc1bf01bc11f897e831a9f7807723ec03e'],
            'even height only' => [37, 48, '025f06f10fd71ed4fc05401f0ffe0cf81ff03c837c02f8af89af09fe19e0fb80'],
            'hash-sized' => [256, 171, '649a4a55b56a6ab5a54a5aa5a95a56ad285656aaaa5565bb6c93956a2ad5b54a'],
        ];
    }

    #[DataProvider('grids')]
    public function test_it_matches_the_browser_library(int $width, int $height, string $expected): void
    {
        $this->assertSame($expected, Blockhash::bmvbhash(self::grid($width, $height), $width, $height, 16));
    }

    public function test_the_canonical_hash_ignores_rotation_and_mirroring(): void
    {
        [$width, $height] = [50, 37];
        $grid = self::grid($width, $height);
        $canonical = Blockhash::canonical($grid, $width, $height);
        $this->assertSame(32, strlen((string) base64_decode($canonical, true)));

        $rotated = [];
        for ($y = 0; $y < $width; $y++) {
            for ($x = 0; $x < $height; $x++) {
                $rotated[] = $grid[($height - 1 - $x) * $width + $y];
            }
        }
        $mirrored = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $mirrored[] = $grid[$y * $width + ($width - 1 - $x)];
            }
        }

        $this->assertSame($canonical, Blockhash::canonical($rotated, $height, $width));
        $this->assertSame($canonical, Blockhash::canonical($mirrored, $width, $height));
        $this->assertNotSame($canonical, Blockhash::canonical(self::grid($width, $height, 1), $width, $height));
    }

    /** @return list<int> */
    private static function grid(int $width, int $height, int $shift = 0): array
    {
        $sums = [];
        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $sums[] = (($x * 7 + $y * 13 + (($x * $y) % 31)) % 256)
                    + (($x * $x + 3 * $y + $shift * 97) % 256)
                    + ((5 * $x + $y * $y) % 256);
            }
        }

        return $sums;
    }
}
