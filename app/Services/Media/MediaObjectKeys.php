<?php

namespace App\Services\Media;

use App\Enums\MediaType;

/**
 * Builds the storage keys of uploaded media and their derivatives.
 *
 * Image keys and every thumbnail/poster key are opaque: they carry only the
 * media ULID, never the uploader's numeric user id, so the asset routes may
 * redirect a viewer to a presigned URL for them without linking the image to
 * an account (personas are pseudonymous). Video source keys, and their
 * reviewed copies, keep the `<user-id>/` directory: the external transcoder
 * scans those buckets and its mappings and content ids are keyed by them, and
 * a video original is never redirected to (it is owner/admin-only).
 *
 * Keys stored before this rule keep working: every reader uses the key on the
 * row.
 */
final class MediaObjectKeys
{
    public static function prefix(): string
    {
        return trim((string) config('media.key_prefix', 'uploads'), '/');
    }

    public static function original(MediaType $type, int $userId, string $ulid, string $extension): string
    {
        return $type->isVideo()
            ? self::prefix().'/'.$userId.'/'.$ulid.'.'.$extension
            : self::prefix().'/'.$ulid.'.'.$extension;
    }

    public static function reviewedOriginal(MediaType $type, int $userId, string $ulid, string $extension): string
    {
        if (! $type->isVideo()) {
            return self::prefix().'/reviewed/'.$ulid.'.'.$extension;
        }
        $reviewedPrefix = config('media.reviewed_key_prefix');
        $reviewedPrefix = $reviewedPrefix ? trim((string) $reviewedPrefix, '/') : self::prefix().'/reviewed';

        return $reviewedPrefix.'/'.$userId.'/'.$ulid.'.'.$extension;
    }

    /**
     * A Live Photo's clip, on the video disk in the video key layout so its
     * reviewed copy falls inside the transcoder's source prefix.
     */
    public static function liveClip(int $userId, string $ulid, string $extension): string
    {
        return self::original(MediaType::Video, $userId, $ulid.'-live', $extension);
    }

    public static function reviewedLiveClip(int $userId, string $ulid, string $extension): string
    {
        return self::reviewedOriginal(MediaType::Video, $userId, $ulid.'-live', $extension);
    }

    /** JPEG thumbnail/poster on the thumbnail disk, whatever the source type. */
    public static function thumbnail(string $ulid): string
    {
        return self::prefix().'/thumbnails/'.$ulid.'.jpg';
    }

    public static function reviewedThumbnail(string $ulid): string
    {
        return self::prefix().'/reviewed-thumbnails/'.$ulid.'.jpg';
    }

    /**
     * A thumbnail rebuilt by an administrator (docs/media/thumbnail-rebuild.md).
     * Each rebuild gets a new key, so the asset routes' presigned URLs and
     * ETags change and no browser keeps showing the bytes it replaced.
     */
    public static function rebuiltThumbnail(string $ulid, string $unique): string
    {
        return self::prefix().'/thumbnails/'.$ulid.'-'.$unique.'.jpg';
    }

    public static function rebuiltReviewedThumbnail(string $ulid, string $unique): string
    {
        return self::prefix().'/reviewed-thumbnails/'.$ulid.'-'.$unique.'.jpg';
    }

    /**
     * A photo's display copy (at most 2048 pixels) on the thumbnail disk.
     * Opaque like the thumbnail: only the media ULID.
     */
    public static function display(string $ulid): string
    {
        return self::prefix().'/displays/'.$ulid.'.jpg';
    }

    public static function reviewedDisplay(string $ulid): string
    {
        return self::prefix().'/reviewed-displays/'.$ulid.'.jpg';
    }

    /** A display copy rebuilt by an administrator; a new key each time. */
    public static function rebuiltDisplay(string $ulid, string $unique): string
    {
        return self::prefix().'/displays/'.$ulid.'-'.$unique.'.jpg';
    }

    public static function rebuiltReviewedDisplay(string $ulid, string $unique): string
    {
        return self::prefix().'/reviewed-displays/'.$ulid.'-'.$unique.'.jpg';
    }

    /** Stem of a poster chosen from a video moment; callers add a unique suffix. */
    public static function posterStem(string $videoUlid, string $unique): string
    {
        return 'posters/'.$videoUlid.'-'.$unique;
    }

    /** Whether a key is a poster chosen from a video moment (new or legacy layout). */
    public static function isChosenPoster(?string $key): bool
    {
        return $key !== null && str_starts_with($key, 'posters/');
    }

    /**
     * Whether a key has an all-digit path segment, the shape of the legacy
     * `<prefix>/<user-id>/...` layout. Such a key must never reach a browser.
     */
    public static function exposesUserId(string $key): bool
    {
        foreach (explode('/', $key) as $segment) {
            if ($segment !== '' && ctype_digit($segment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The opaque key for a legacy key: the same key with its all-digit
     * directory segments removed. `uploads/12/<ulid>.jpg` becomes
     * `uploads/<ulid>.jpg`, `uploads/thumbnails/12/<ulid>.jpg` becomes
     * `uploads/thumbnails/<ulid>.jpg`, and `posters/12/<ulid>-<x>.jpg`
     * becomes `posters/<ulid>-<x>.jpg`, which is what new uploads use.
     *
     * Returns null unless the file name starts with the row's ULID, so two
     * users' legacy keys can never collapse onto one key.
     */
    public static function opaqueEquivalent(string $key, string $ulid): ?string
    {
        $segments = explode('/', $key);
        $name = array_pop($segments);
        if ($ulid === '' || ! str_starts_with(strtolower($name), strtolower($ulid))) {
            return null;
        }
        $directories = array_filter($segments, static fn (string $segment): bool => ! ctype_digit($segment));
        $opaque = implode('/', [...$directories, $name]);

        return self::exposesUserId($opaque) ? null : $opaque;
    }
}
