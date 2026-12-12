<?php

namespace App\Support;

/** A deterministic signing time with at least half the URL lifetime left. */
final class SignedUrlWindow
{
    /** @return array{signed_at: int, expires_at: int, bucket: int} */
    public static function at(int $now, int $ttl, int $bucket = 600): array
    {
        $ttl = min(604_800, max(60, $ttl));
        $bucket = max(1, min($bucket, intdiv($ttl, 2)));
        $signedAt = intdiv($now, $bucket) * $bucket;

        return ['signed_at' => $signedAt, 'expires_at' => $signedAt + $ttl, 'bucket' => $bucket];
    }
}
