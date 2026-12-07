<?php

namespace App\Support;

/**
 * Server-side twin of the browser's perceptual hash (resources/js/media/
 * imageProcessing.ts): blockhash-core's bmvbhash over a 16×16 grid, made
 * invariant to 90° rotations and mirroring by taking the smallest hash of the
 * eight orientations, stored as base64 of 32 bytes. The two sides decode and
 * downscale with different libraries, so their hashes of one photo are equal or
 * a few bits apart, which EventPhotoVersions already tolerates.
 */
final class Blockhash
{
    public const BITS = 16;

    /**
     * Canonical hash of a grid of per-pixel brightness sums (R+G+B, or 765 for a
     * fully transparent pixel), row-major, as the browser computes it.
     *
     * @param  list<int>  $sums
     */
    public static function canonical(array $sums, int $width, int $height): string
    {
        $smallest = null;
        for ($orientation = 0; $orientation < 8; $orientation++) {
            [$grid, $w, $h] = self::orient($sums, $width, $height, $orientation);
            $hex = self::bmvbhash($grid, $w, $h, self::BITS);
            if ($smallest === null || strcmp($hex, $smallest) < 0) {
                $smallest = $hex;
            }
        }

        return base64_encode((string) hex2bin((string) $smallest));
    }

    /**
     * Line-for-line port of blockhash-core 0.1.0's bmvbhash, including its
     * floating-point block weights, so equal input gives the equal hex string.
     *
     * @param  list<int>  $sums
     */
    public static function bmvbhash(array $sums, int $width, int $height, int $bits): string
    {
        $evenX = $width % $bits === 0;
        $evenY = $height % $bits === 0;
        if ($evenX && $evenY) {
            return self::even($sums, $width, $height, $bits);
        }

        $blocks = array_fill(0, $bits, array_fill(0, $bits, 0.0));
        $blockWidth = $width / $bits;
        $blockHeight = $height / $bits;

        for ($y = 0; $y < $height; $y++) {
            if ($evenY) {
                $blockTop = $blockBottom = (int) floor($y / $blockHeight);
                $weightTop = 1.0;
                $weightBottom = 0.0;
            } else {
                $yMod = fmod($y + 1, $blockHeight);
                $yFrac = $yMod - floor($yMod);
                $yInt = $yMod - $yFrac;
                $weightTop = 1 - $yFrac;
                $weightBottom = $yFrac;
                if ($yInt > 0 || ($y + 1) === $height) {
                    $blockTop = $blockBottom = (int) floor($y / $blockHeight);
                } else {
                    $blockTop = (int) floor($y / $blockHeight);
                    $blockBottom = (int) ceil($y / $blockHeight);
                }
            }

            for ($x = 0; $x < $width; $x++) {
                $value = $sums[$y * $width + $x];
                if ($evenX) {
                    $blockLeft = $blockRight = (int) floor($x / $blockWidth);
                    $weightLeft = 1.0;
                    $weightRight = 0.0;
                } else {
                    $xMod = fmod($x + 1, $blockWidth);
                    $xFrac = $xMod - floor($xMod);
                    $xInt = $xMod - $xFrac;
                    $weightLeft = 1 - $xFrac;
                    $weightRight = $xFrac;
                    if ($xInt > 0 || ($x + 1) === $width) {
                        $blockLeft = $blockRight = (int) floor($x / $blockWidth);
                    } else {
                        $blockLeft = (int) floor($x / $blockWidth);
                        $blockRight = (int) ceil($x / $blockWidth);
                    }
                }

                $blocks[$blockTop][$blockLeft] += $value * $weightTop * $weightLeft;
                $blocks[$blockTop][$blockRight] += $value * $weightTop * $weightRight;
                $blocks[$blockBottom][$blockLeft] += $value * $weightBottom * $weightLeft;
                $blocks[$blockBottom][$blockRight] += $value * $weightBottom * $weightRight;
            }
        }

        return self::toHex(self::toBits(array_merge(...$blocks), $blockWidth * $blockHeight));
    }

    /** @param list<int> $sums */
    private static function even(array $sums, int $width, int $height, int $bits): string
    {
        $blockX = intdiv($width, $bits);
        $blockY = intdiv($height, $bits);
        $result = [];
        for ($y = 0; $y < $bits; $y++) {
            for ($x = 0; $x < $bits; $x++) {
                $total = 0;
                for ($iy = 0; $iy < $blockY; $iy++) {
                    $row = ($y * $blockY + $iy) * $width + $x * $blockX;
                    for ($ix = 0; $ix < $blockX; $ix++) {
                        $total += $sums[$row + $ix];
                    }
                }
                $result[] = $total;
            }
        }

        return self::toHex(self::toBits($result, $blockX * $blockY));
    }

    /**
     * @param  list<int|float>  $blocks
     * @return list<int>
     */
    private static function toBits(array $blocks, int|float $pixelsPerBlock): array
    {
        $half = $pixelsPerBlock * 256 * 3 / 2;
        $band = intdiv(count($blocks), 4);
        $bits = [];
        for ($i = 0; $i < 4; $i++) {
            $slice = array_slice($blocks, $i * $band, $band);
            $median = self::median($slice);
            foreach ($slice as $value) {
                $bits[] = ($value > $median || (abs($value - $median) < 1 && $median > $half)) ? 1 : 0;
            }
        }

        return $bits;
    }

    /** @param list<int|float> $values */
    private static function median(array $values): float
    {
        sort($values);
        $count = count($values);

        return $count % 2 === 0
            ? ($values[$count / 2 - 1] + $values[$count / 2]) / 2.0
            : (float) $values[intdiv($count, 2)];
    }

    /** @param list<int> $bits */
    private static function toHex(array $bits): string
    {
        $hex = '';
        foreach (array_chunk($bits, 4) as $nibble) {
            $hex .= dechex(bindec(implode('', $nibble)));
        }

        return $hex;
    }

    /**
     * One of the eight rotations/mirrorings of the grid. Which index is which
     * does not matter: canonical() takes the smallest over all of them.
     *
     * @param  list<int>  $sums
     * @return array{0: list<int>, 1: int, 2: int}
     */
    private static function orient(array $sums, int $width, int $height, int $orientation): array
    {
        $rotation = $orientation % 4;
        $mirror = $orientation >= 4;
        $swap = $rotation === 1 || $rotation === 3;
        $w = $swap ? $height : $width;
        $h = $swap ? $width : $height;
        $out = [];
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                $tx = $mirror ? $w - 1 - $x : $x;
                [$sx, $sy] = match ($rotation) {
                    0 => [$tx, $y],
                    1 => [$y, $height - 1 - $tx],
                    2 => [$width - 1 - $tx, $height - 1 - $y],
                    default => [$width - 1 - $y, $tx],
                };
                $out[] = $sums[$sy * $width + $sx];
            }
        }

        return [$out, $w, $h];
    }
}
