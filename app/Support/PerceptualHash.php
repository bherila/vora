<?php

namespace App\Support;

/**
 * Helpers for comparing the client-generated perceptual (blockhash) hashes,
 * stored base64-encoded over 32 bytes (256 bits). Two images are "near
 * duplicates" when their hashes differ in only a few bits.
 */
class PerceptualHash
{
    /**
     * Hamming distance (number of differing bits) between two base64-encoded
     * hashes of equal byte length. Null when either input is missing or the two
     * cannot be compared (decode failure or length mismatch).
     */
    public static function hammingDistance(?string $a, ?string $b): ?int
    {
        return self::distance(self::decode($a), self::decode($b));
    }

    public static function decode(?string $hash): ?string
    {
        $bytes = $hash === null ? false : base64_decode($hash, true);

        return $bytes === false || $bytes === '' ? null : $bytes;
    }

    /**
     * Compare decoded hashes once per pair. Count even malformed candidates
     * towards the recent window, just as the SQL LIMIT did. Ties prefer the
     * oldest id within that window.
     *
     * @param  array<int, ?string>  $recent  Decoded bytes by descending media id
     */
    public static function nearest(?string $bytes, array $recent, int $threshold, int $limit, ?int $exclude = null): ?int
    {
        if ($bytes === null) {
            return null;
        }
        $best = null;
        foreach ($recent as $id => $candidate) {
            if ($id === $exclude) {
                continue;
            }
            if ($limit-- <= 0) {
                break;
            }
            $distance = self::distance($bytes, $candidate, $threshold);
            if ($distance !== null && ($distance < $threshold || $best === null || $id < $best)) {
                $best = $id;
                $threshold = $distance;
            }
        }

        return $best;
    }

    /**
     * Hamming distance between two hex-encoded hashes of equal length (e.g. the
     * 64-char / 256-bit PDQ hashes produced by the image worker). Null when
     * either input is missing or the two cannot be compared (non-hex or length
     * mismatch).
     */
    public static function hammingDistanceHex(?string $a, ?string $b): ?int
    {
        if ($a === null || $b === null) {
            return null;
        }

        return self::distance(self::hexToBytes($a), self::hexToBytes($b));
    }

    /** Stop comparing as soon as this pair cannot beat or tie the best one. */
    private static function distance(?string $a, ?string $b, int $maximum = PHP_INT_MAX): ?int
    {
        if ($a === null || $b === null || strlen($a) !== strlen($b)) {
            return null;
        }

        static $counts = array_map(self::popcount(...), range(0, 255));
        $different = $a ^ $b;
        $distance = 0;
        $length = strlen($different);
        for ($i = 0; $i < $length; $i++) {
            $distance += $counts[ord($different[$i])];
            if ($distance > $maximum) {
                return null;
            }
        }

        return $distance;
    }

    /**
     * The smallest hammingDistanceHex() between any hash of one list and any
     * of the other (a photo's own PDQ hash and the one of the picture inside
     * its border). Null when no pair can be compared.
     *
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    public static function closestHammingDistanceHex(array $a, array $b): ?int
    {
        $closest = null;
        foreach ($a as $left) {
            foreach ($b as $right) {
                $distance = self::hammingDistanceHex($left, $right);
                if ($distance !== null && ($closest === null || $distance < $closest)) {
                    $closest = $distance;
                }
            }
        }

        return $closest;
    }

    /**
     * Decode an even-length hex string to raw bytes, or null when it is not
     * valid hex.
     */
    private static function hexToBytes(string $hex): ?string
    {
        if ($hex === '' || strlen($hex) % 2 !== 0 || preg_match('/[^0-9a-fA-F]/', $hex) === 1) {
            return null;
        }

        $bytes = hex2bin($hex);

        return $bytes === false ? null : $bytes;
    }

    private static function popcount(int $byte): int
    {
        $count = 0;
        while ($byte !== 0) {
            $count += $byte & 1;
            $byte >>= 1;
        }

        return $count;
    }
}
