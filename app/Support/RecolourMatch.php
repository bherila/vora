<?php

namespace App\Support;

/**
 * Tells whether one photo is a recoloured copy of another: a black-and-white
 * conversion, a colour grade or a tone curve over the same pixels. Brightness
 * hashes miss these, because a conversion mixes the colour channels
 * differently in skin, sky and fabric and so moves block brightness unevenly.
 *
 * Instead, the target's luminance is fitted as a quadratic mix of the source's
 * red, green and blue channels on a 64 px sample, and the fit's R² is the
 * score. A recolour is close to such a mix; a different frame of the same
 * scene, even a burst neighbour shot a fraction of a second later, is not,
 * because the subject has moved. On a 453-pair wedding delivery every true
 * pair scored at least 0.9959 and no other candidate exceeded 0.9492.
 */
final class RecolourMatch
{
    /** At or above this, the pair is a recolour of the same photo. */
    public const THRESHOLD = 0.985;

    /** Long edge of the sample, in pixels. */
    private const SAMPLE_EDGE = 64;

    /** Thumbnails are 480 px; anything larger is not decoded. */
    private const MAX_DECODE_EDGE = 2048;

    /** A flatter image (a black frame, say) cannot be told from another. */
    private const MIN_LUMINANCE_STDDEV = 0.02;

    /**
     * A sample of an encoded image: width, height and per-pixel RGB in 0–1.
     *
     * @return array{width: int, height: int, rgb: list<array{float, float, float}>}|null
     */
    public static function sample(string $bytes): ?array
    {
        // Thumbnails are JPEG or PNG; anything else is not decoded at all.
        if (! function_exists('imagecreatefromstring') || (! str_starts_with($bytes, "\xFF\xD8\xFF") && ! str_starts_with($bytes, "\x89PNG\r\n\x1A\n"))) {
            return null;
        }
        // Read the header first: a small, highly compressed file can declare
        // dimensions whose decoded bitmap would exhaust the worker's memory.
        $declared = @getimagesizefromstring($bytes);
        if ($declared === false || ! in_array($declared[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)
            || $declared[0] < 1 || $declared[1] < 1 || max($declared[0], $declared[1]) > self::MAX_DECODE_EDGE) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image instanceof \GdImage) {
            return null;
        }
        $width = imagesx($image);
        $height = imagesy($image);
        if ($width < 8 || $height < 8) {
            return null;
        }
        $sampleWidth = $width >= $height ? self::SAMPLE_EDGE : max(1, (int) round(self::SAMPLE_EDGE * $width / $height));
        $sampleHeight = $width >= $height ? max(1, (int) round(self::SAMPLE_EDGE * $height / $width)) : self::SAMPLE_EDGE;
        $small = imagecreatetruecolor($sampleWidth, $sampleHeight);
        imagecopyresampled($small, $image, 0, 0, 0, 0, $sampleWidth, $sampleHeight, $width, $height);
        $rgb = [];
        for ($y = 0; $y < $sampleHeight; $y++) {
            for ($x = 0; $x < $sampleWidth; $x++) {
                $colour = imagecolorat($small, $x, $y);
                $rgb[] = [(($colour >> 16) & 255) / 255, (($colour >> 8) & 255) / 255, ($colour & 255) / 255];
            }
        }

        return ['width' => $sampleWidth, 'height' => $sampleHeight, 'rgb' => $rgb];
    }

    /**
     * Mean RGB channel spread on a 0–255 scale. Ignore low JPEG chroma noise
     * when ranking, and never rank by saturation within colour photos.
     *
     * @param  array{width:int,height:int,rgb:list<array{float,float,float}>}  $sample
     */
    public static function colourScore(array $sample): int
    {
        $sum = 0.0;
        foreach ($sample['rgb'] as $pixel) {
            $sum += max($pixel) - min($pixel);
        }

        return (int) round(255 * $sum / count($sample['rgb']));
    }

    /**
     * The better of the two directions, since either photo may be the copy:
     * a black-and-white target is fitted from a colour source, never the
     * reverse. Null when the samples differ in shape or are too flat to judge.
     *
     * @param  array{width: int, height: int, rgb: list<array{float, float, float}>}  $a
     * @param  array{width: int, height: int, rgb: list<array{float, float, float}>}  $b
     */
    public static function score(array $a, array $b): ?float
    {
        if ($a['width'] !== $b['width'] || $a['height'] !== $b['height']) {
            return null;
        }
        $forward = self::fit($a['rgb'], $b['rgb']);
        $backward = self::fit($b['rgb'], $a['rgb']);
        if ($forward === null && $backward === null) {
            return null;
        }

        return max($forward ?? 0.0, $backward ?? 0.0);
    }

    /**
     * R² of the target's luminance fitted from the source's channels, their
     * squares and products, and a constant.
     *
     * @param  list<array{float, float, float}>  $source
     * @param  list<array{float, float, float}>  $target
     */
    private static function fit(array $source, array $target): ?float
    {
        $count = count($target);
        $luminance = array_map(fn (array $pixel): float => 0.299 * $pixel[0] + 0.587 * $pixel[1] + 0.114 * $pixel[2], $target);
        $mean = array_sum($luminance) / $count;
        $total = 0.0;
        foreach ($luminance as $value) {
            $total += ($value - $mean) ** 2;
        }
        if (sqrt($total / $count) < self::MIN_LUMINANCE_STDDEV) {
            return null;
        }

        $features = array_map(fn (array $pixel): array => [
            1.0, $pixel[0], $pixel[1], $pixel[2],
            $pixel[0] * $pixel[0], $pixel[1] * $pixel[1], $pixel[2] * $pixel[2],
            $pixel[0] * $pixel[1], $pixel[0] * $pixel[2], $pixel[1] * $pixel[2],
        ], $source);
        $size = count($features[0]);
        $normal = array_fill(0, $size, array_fill(0, $size, 0.0));
        $moment = array_fill(0, $size, 0.0);
        foreach ($features as $index => $row) {
            for ($i = 0; $i < $size; $i++) {
                $moment[$i] += $row[$i] * $luminance[$index];
                for ($j = $i; $j < $size; $j++) {
                    $normal[$i][$j] += $row[$i] * $row[$j];
                }
            }
        }
        for ($i = 0; $i < $size; $i++) {
            for ($j = 0; $j < $i; $j++) {
                $normal[$i][$j] = $normal[$j][$i];
            }
        }
        $weights = self::solve($normal, $moment);
        $residual = 0.0;
        foreach ($features as $index => $row) {
            $predicted = 0.0;
            foreach ($row as $i => $feature) {
                $predicted += $weights[$i] * $feature;
            }
            $residual += ($luminance[$index] - $predicted) ** 2;
        }

        return max(0.0, 1 - $residual / $total);
    }

    /**
     * Gaussian elimination with partial pivoting and a small ridge, which
     * keeps a grey source (whose three channels are equal) solvable.
     *
     * @param  list<list<float>>  $matrix
     * @param  list<float>  $vector
     * @return list<float>
     */
    private static function solve(array $matrix, array $vector): array
    {
        $size = count($vector);
        for ($i = 0; $i < $size; $i++) {
            $matrix[$i][$i] += 1e-6;
        }
        for ($column = 0; $column < $size; $column++) {
            $pivot = $column;
            for ($row = $column + 1; $row < $size; $row++) {
                if (abs($matrix[$row][$column]) > abs($matrix[$pivot][$column])) {
                    $pivot = $row;
                }
            }
            [$matrix[$column], $matrix[$pivot]] = [$matrix[$pivot], $matrix[$column]];
            [$vector[$column], $vector[$pivot]] = [$vector[$pivot], $vector[$column]];
            for ($row = $column + 1; $row < $size; $row++) {
                $factor = $matrix[$row][$column] / $matrix[$column][$column];
                for ($k = $column; $k < $size; $k++) {
                    $matrix[$row][$k] -= $factor * $matrix[$column][$k];
                }
                $vector[$row] -= $factor * $vector[$column];
            }
        }
        $solution = array_fill(0, $size, 0.0);
        for ($row = $size - 1; $row >= 0; $row--) {
            $sum = $vector[$row];
            for ($k = $row + 1; $k < $size; $k++) {
                $sum -= $matrix[$row][$k] * $solution[$k];
            }
            $solution[$row] = $sum / $matrix[$row][$row];
        }

        return $solution;
    }
}
