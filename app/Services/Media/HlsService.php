<?php

namespace App\Services\Media;

use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Services\FileStorageService;
use App\Support\VideoQuality;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemException;

/**
 * Bridges the app to the out-of-band s3-hls transcoder's output bucket (the
 * `hls` disk). For every playable video object the transcoder writes a mapping
 * at `mappings/<object-key>.json` whose `contentId` points at the
 * content-addressed output tree `by-id/<contentId>/…` (master + per-rung
 * playlists + fMP4 segments). Approved media resolve from the immutable
 * reviewed copy, not the client-overwritable upload key.
 *
 * Playback is served through an authenticated proxy (see MediaController@streamHls):
 * small `.m3u8` manifests are fetched and their child URIs rewritten back through
 * the proxy (so access stays gated and relative URLs resolve), while heavy segment
 * requests are 302-redirected to short-lived presigned URLs so R2 — not the app —
 * carries the bandwidth.
 */
class HlsService
{
    /** The transcoder writes at most this many perceptual matches per output. */
    private const MAX_PERCEPTUAL_MATCHES = 20;

    public const THUMBNAILS = 'trickplay/thumbnails.vtt';

    public const TRICKPLAY_RECHECK_DAYS = 7;

    /** A scheme-prefixed content id, e.g. `sha256:<hex>`. */
    private const CONTENT_ID_PATTERN = '/^[a-z][a-z0-9]{0,15}:[A-Za-z0-9._-]{1,128}$/';

    /** Re-check interval for a not-yet-ready video's mapping. */
    public const RECHECK_AFTER_MINUTES = 2;

    public const UNKNOWN_SIMILARITY_RECHECK_HOURS = 24;

    /**
     * Re-read metadata.json this often while it lacks a frame rate: the
     * transcoder's scene backfill can add one to older outputs.
     */
    public const METADATA_RECHECK_HOURS = 24;

    public function __construct(
        private readonly FileStorageService $storage,
        private readonly MediaDuplicateService $duplicates,
        private readonly HlsKeys $keys,
    ) {}

    private function disk(): string
    {
        return (string) config('media.hls_disk', 'hls');
    }

    /**
     * Resolve whether HLS exists for this video, caching the content id on the
     * row. Cheap and idempotent: returns immediately once known-ready, otherwise
     * looks up the mapping at most once per RECHECK_AFTER_MINUTES.
     */
    public function ensureResolved(Media $video): bool
    {
        if (! $video->type->isVideo()) {
            return false;
        }

        // Rejection removed this video's processing references; resolving its
        // output again would restore them (and its playback).
        if ($video->isRejected()) {
            return false;
        }

        if ($video->isHlsReady()) {
            return true;
        }

        // The transcoder reads only review copies: a video awaiting review has
        // no output to look for until its copy exists.
        if ($video->isPendingReview() && $video->reviewed_object_key === null) {
            return false;
        }

        if (! $this->isRecheckDue($video)) {
            return false;
        }

        $contentId = $this->lookupContentId($video->playbackObjectKey());

        $attributes = ['hls_checked_at' => now()];
        if ($contentId !== null) {
            $attributes['hls_content_id'] = $contentId;
        }

        // The lookup is a network call made without a lock, so the row may have
        // been rejected, deleted for good, or given a new review copy meanwhile.
        // Apply the result only to the row it was looked up for.
        if (! $this->applyIfUnchanged($video, $attributes)) {
            return false;
        }

        if ($contentId !== null) {
            // v1 content ids hash the source bytes: this flags a byte-identical
            // source. Only database reads here: this runs while a page (the
            // admin review queue included) is being built, so the transcoder's
            // perceptual matches are read by the scheduled backfill instead
            // (backfillPerceptualMatches), never one more storage call per row.
            // The reverse direction still applies now: a later video whose
            // stored matches name this content is flagged against it.
            $this->duplicates->flagContentDuplicate($video);
            $this->duplicates->flagSimilarVideo($video);
        }

        return $contentId !== null;
    }

    /**
     * Write attributes derived from a lookup only while the row is still the
     * one the lookup used: not rejected, the same playback copy, and (when
     * given) the same content id. Syncs the model when applied.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function applyIfUnchanged(Media $video, array $attributes, bool $sameContent = false): bool
    {
        $query = Media::withTrashed()
            ->whereKey($video->id)
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            ->where('object_key', $video->object_key);
        $video->reviewed_object_key === null
            ? $query->whereNull('reviewed_object_key')
            : $query->where('reviewed_object_key', $video->reviewed_object_key);
        if ($sameContent) {
            $query->where('hls_content_id', $video->hls_content_id);
        }

        // Fill through the model so casts (dates, JSON) give the stored form.
        $video->forceFill($attributes);
        $updates = array_intersect_key($video->getAttributes(), $attributes);

        if ($query->toBase()->update($updates) !== 1) {
            // Stale: drop what was filled and take the row as it is now.
            $video->syncOriginalAttributes(array_keys($attributes));
            $fresh = Media::withTrashed()->find($video->id);
            if ($fresh instanceof Media) {
                $video->setRawAttributes($fresh->getAttributes(), true);
            }

            return false;
        }
        $video->syncOriginalAttributes(array_keys($attributes));

        return true;
    }

    /**
     * Copy duration, frame rate and the original's display size from the
     * transcoder's metadata.json onto the row, once per ready video (and again
     * daily while the frame rate or size is unknown: rows read before the size
     * was copied, or older outputs a scene backfill later completes). Missing
     * or malformed metadata leaves the columns null.
     */
    public function ensureVideoMetadata(Media $video): void
    {
        if (! $this->ensureResolved($video)) {
            return;
        }
        $checkedAt = $video->video_metadata_checked_at;
        // Revisit complete older outputs occasionally for the optional sprite backfill.
        $complete = $video->video_frame_rate !== null && $video->video_width !== null
            && ($video->video_has_trickplay === true || ($video->video_has_trickplay === false
                && $checkedAt?->gt(now()->subDays(self::TRICKPLAY_RECHECK_DAYS))));
        if ($checkedAt !== null && ($complete || $checkedAt->gt(now()->subHours(self::METADATA_RECHECK_HOURS)))) {
            return;
        }

        $decoded = json_decode((string) $this->storage->get($this->disk(), $this->objectKey($video, 'metadata.json')), true);
        $source = is_array($decoded) && is_array($decoded['source'] ?? null) ? $decoded['source'] : [];

        $duration = $source['durationSeconds'] ?? null;
        if ((is_int($duration) || is_float($duration)) && $duration > 0 && $duration < 4_000_000) {
            $video->video_duration_ms = (int) round($duration * 1000);
        }
        $frameRate = $source['frameRate'] ?? null;
        if (is_string($frameRate) && preg_match('/^[1-9]\d{0,6}\/[1-9]\d{0,6}$/', $frameRate) === 1) {
            $video->video_frame_rate = $frameRate;
            $video->video_fps = VideoQuality::fps($frameRate);
        }
        $width = $source['width'] ?? null;
        $height = $source['height'] ?? null;
        if (is_int($width) && is_int($height) && $width > 0 && $height > 0 && $width <= 100_000 && $height <= 100_000) {
            $video->video_width = $width;
            $video->video_height = $height;
        }
        $video->video_has_trickplay = ($decoded['trickplay']['vtt'] ?? null) === self::THUMBNAILS;
        $video->video_metadata_checked_at = now();
        $video->saveQuietly();
    }

    /**
     * Status payload for serialization: processing until the mapping exists, then
     * ready with the proxy master-playlist URL.
     *
     * Pass $resolve = false on list endpoints to avoid a per-item R2 mapping read:
     * the status is then derived solely from the already-cached content id, so a
     * not-yet-resolved video reads as "processing" until it is opened (the single
     * show/stream endpoints resolve it). This keeps listings at O(1) network I/O.
     *
     * @return array{status: string, master_url: ?string, thumbnails_url: ?string}
     */
    public function status(Media $video, bool $resolve = true): array
    {
        if (! $video->type->isVideo()) {
            return ['status' => 'not_applicable', 'master_url' => null, 'thumbnails_url' => null];
        }

        $ready = $resolve ? $this->ensureResolved($video) : $video->isHlsReady();

        if (! $ready) {
            return ['status' => 'processing', 'master_url' => null, 'thumbnails_url' => null];
        }

        if ($resolve) {
            try {
                $this->ensureVideoMetadata($video);
            } catch (FilesystemException $e) {
                // A failed optional metadata read must not prevent playback.
                report($e);
            }
        }

        return [
            'status' => 'ready',
            'thumbnails_url' => $video->video_has_trickplay ? route('media.hls', ['media' => $video->id, 'path' => self::THUMBNAILS], false) : null,
            // Keep this app-relative so playback follows the browser's actual
            // origin instead of a potentially stale deploy-time APP_URL.
            'master_url' => route('media.hls', ['media' => $video->id, 'path' => 'master.m3u8'], false),
        ];
    }

    /**
     * Resolve a Live Photo clip's rendition, which the transcoder makes from
     * the clip's review copy. Same rules as ensureResolved: nothing after a
     * rejection, at most one lookup per RECHECK_AFTER_MINUTES, and the result
     * is written only if the row still has the copy it was looked up for.
     */
    public function ensureLiveResolved(Media $photo): bool
    {
        if (! $photo->hasLiveClip() || $photo->isRejected()) {
            return false;
        }
        if ($photo->isLiveHlsReady()) {
            return true;
        }
        $reviewedKey = $photo->live_reviewed_object_key;
        if ($reviewedKey === null
            || ($photo->live_hls_checked_at !== null && $photo->live_hls_checked_at->gt(now()->subMinutes(self::RECHECK_AFTER_MINUTES)))) {
            return false;
        }

        $contentId = $this->lookupContentId($reviewedKey);
        $photo->forceFill(['live_hls_checked_at' => now()] + ($contentId !== null ? ['live_hls_content_id' => $contentId] : []));
        $updates = array_intersect_key($photo->getAttributes(), array_flip(['live_hls_checked_at', 'live_hls_content_id']));
        $applied = Media::withTrashed()->whereKey($photo->id)
            ->where('moderation_status', '!=', ModerationStatus::Rejected->value)
            ->where('live_reviewed_object_key', $reviewedKey)
            ->toBase()->update($updates) === 1;
        if (! $applied) {
            $fresh = Media::withTrashed()->find($photo->id);
            if ($fresh instanceof Media) {
                $photo->setRawAttributes($fresh->getAttributes(), true);
            }

            return false;
        }
        $photo->syncOriginalAttributes(array_keys($updates));

        return $contentId !== null;
    }

    /**
     * A Live Photo's clip for the player: null for other items.
     *
     * @return array{status: string, master_url: ?string, duration_ms: ?int}|null
     */
    public function liveStatus(Media $photo, bool $resolve = true): ?array
    {
        if (! $photo->hasLiveClip()) {
            return null;
        }
        $ready = $resolve ? $this->ensureLiveResolved($photo) : $photo->isLiveHlsReady();

        return [
            'status' => $ready ? 'ready' : 'processing',
            'master_url' => $ready ? route('media.live', ['media' => $photo->id, 'path' => 'master.m3u8'], false) : null,
            'duration_ms' => $photo->live_duration_ms,
        ];
    }

    /**
     * Build a proxied manifest body for a ready video, with every child URI
     * rewritten to an absolute proxy URL via the given resolver.
     *
     * @param  callable(string):string  $urlFor  Maps a content-relative path to a proxy URL.
     * @return array{body: string, contentType: string}|null
     */
    public function manifest(Media $video, string $relativePath, callable $urlFor): ?array
    {
        return $this->manifestFor($video->isHlsReady() ? $video->hls_content_id : null, $relativePath, $urlFor);
    }

    /**
     * The manifest of a Live Photo's clip rendition.
     *
     * @param  callable(string):string  $urlFor
     * @return array{body: string, contentType: string}|null
     */
    public function liveManifest(Media $photo, string $relativePath, callable $urlFor): ?array
    {
        return $this->manifestFor($photo->isLiveHlsReady() ? $photo->live_hls_content_id : null, $relativePath, $urlFor);
    }

    /**
     * @param  callable(string):string  $urlFor
     * @return array{body: string, contentType: string}|null
     */
    private function manifestFor(?string $contentId, string $relativePath, callable $urlFor): ?array
    {
        if ($contentId === null) {
            return null;
        }

        $body = $this->storage->get($this->disk(), $this->contentObjectKey($contentId, $relativePath));
        if ($body === null) {
            return null;
        }

        if ($relativePath === self::THUMBNAILS) {
            // Only the fixed sprite names are valid. Never forward an arbitrary
            // cue URL, even if an upstream metadata file is malformed.
            if (strlen($body) > 256 * 1024) {
                return null;
            }
            $lines = [];
            foreach (preg_split('/\R/', $body) ?: [] as $line) {
                if (preg_match('/^(sprite-[0-9]{1,4}\.jpg)(#xywh=\d{1,4},\d{1,4},\d{1,4},\d{1,4})$/D', $line, $matches)) {
                    $lines[] = $urlFor('trickplay/'.$matches[1]).$matches[2];
                } elseif (preg_match('/^(?:WEBVTT|\d+|\d{2,4}:\d\d:\d\d\.\d{3} --> \d{2,4}:\d\d:\d\d\.\d{3})?$/D', $line)) {
                    $lines[] = $line;
                }
            }

            return ['body' => implode("\n", $lines), 'contentType' => 'text/vtt'];
        }

        return [
            'body' => $this->rewriteManifest($body, $relativePath, $urlFor),
            'contentType' => 'application/vnd.apple.mpegurl',
        ];
    }

    /**
     * Short-lived presigned URL for a segment/init object so the browser fetches
     * it straight from R2.
     */
    public function segmentUrl(Media $video, string $relativePath): ?string
    {
        return $this->segmentRedirect($video, $relativePath)['url'] ?? null;
    }

    /**
     * Presigned URL for a segment/init object plus the Cache-Control for the
     * proxy's 302 to it (`private, max-age=media.hls_segments.redirect_max_age`). The URL is signed as of the start of the
     * current time bucket (`media.hls_segments.url_bucket`), so every request
     * for that segment in the bucket gets the identical URL, and storage is
     * asked to answer with `Cache-Control: private, max-age=<URL lifetime>,
     * immutable` (segments under `by-id/<content id>/` never change). A seek
     * or replay inside the window is then served from the browser's cache:
     * no PHP request, no storage request, no audit row.
     *
     * @return array{url: string, cache_control: string}|null
     */
    public function segmentRedirect(Media $video, string $relativePath): ?array
    {
        return $this->segmentRedirectFor($video->isHlsReady() ? $video->hls_content_id : null, $relativePath);
    }

    /** @return array{url: string, cache_control: string}|null */
    public function liveSegmentRedirect(Media $photo, string $relativePath): ?array
    {
        return $this->segmentRedirectFor($photo->isLiveHlsReady() ? $photo->live_hls_content_id : null, $relativePath);
    }

    /** @return array{url: string, cache_control: string}|null */
    private function segmentRedirectFor(?string $contentId, string $relativePath): ?array
    {
        if ($contentId === null || ! $this->isSafeRelativePath($relativePath)
            || $relativePath === self::THUMBNAILS || ! $this->isPlayerAssetPath($relativePath) || $this->keyId($relativePath) !== null) {
            return null;
        }
        $timing = self::segmentUrlTiming(now()->getTimestamp());

        try {
            $url = $this->storage->getStableViewUrl(
                $this->disk(),
                $this->contentObjectKey($contentId, $relativePath),
                $timing['signed_at'],
                $timing['expires_at'],
                self::segmentContentType($relativePath),
                'private, max-age='.$timing['url_max_age'].', immutable',
            );
        } catch (\Throwable) {
            return null;
        }

        return [
            'url' => $url,
            'cache_control' => $timing['redirect_max_age'] > 0 ? 'private, max-age='.$timing['redirect_max_age'] : 'private, no-store',
        ];
    }

    /**
     * Signing window for a segment request at $now: signed at the start of
     * the current bucket and valid for url_ttl from then. The bucket is at
     * most half the lifetime, and the 302 is cached for no longer than the
     * shortest life a URL from this bucket can have left, so a cached
     * redirect never points at an expired URL.
     *
     * @return array{signed_at: int, expires_at: int, redirect_max_age: int, url_max_age: int}
     */
    public static function segmentUrlTiming(int $now): array
    {
        $ttl = min(604_800, max(60, (int) config('media.hls_segments.url_ttl', 1800)));
        $bucket = max(1, min((int) config('media.hls_segments.url_bucket', 600), intdiv($ttl, 2)));
        $signedAt = intdiv($now, $bucket) * $bucket;

        return [
            'signed_at' => $signedAt,
            'expires_at' => $signedAt + $ttl,
            'redirect_max_age' => max(0, min((int) config('media.hls_segments.redirect_max_age', 300), $ttl - $bucket)),
            'url_max_age' => $ttl,
        ];
    }

    private static function segmentContentType(string $relativePath): string
    {
        return match (strtolower(pathinfo($relativePath, PATHINFO_EXTENSION))) {
            'ts' => 'video/mp2t',
            'jpg' => 'image/jpeg',
            'm4s', 'mp4' => 'video/mp4',
            default => 'application/octet-stream',
        };
    }

    /** @return array{stream:resource,type:string}|null */
    public function privateSegment(Media $video, string $path): ?array
    {
        if (! $video->isHlsReady() || ! $this->isSafeRelativePath($path) || ! $this->isPlayerAssetPath($path)
            || $this->isManifestPath($path) || $this->keyId($path) !== null || $path === self::THUMBNAILS) {
            return null;
        }
        $stream = $this->storage->readStream($this->disk(), $this->objectKey($video, $path));

        return is_resource($stream) ? ['stream' => $stream, 'type' => self::segmentContentType($path)] : null;
    }

    public function isManifestPath(string $relativePath): bool
    {
        return $relativePath === self::THUMBNAILS || Str::endsWith(strtolower($relativePath), '.m3u8');
    }

    /**
     * Whether a content-relative path is something a player fetches:
     * playlists, CMAF segments, init segments, or legacy TS segments. The
     * content directory also holds metadata.json, scene analyses and
     * requested frames, which have their own access rules and are never
     * served through the playback proxy.
     */
    public function isPlayerAssetPath(string $relativePath): bool
    {
        return $relativePath === self::THUMBNAILS
            || preg_match('/^trickplay\/sprite-[0-9]{1,4}\.jpg$/D', $relativePath) === 1
            || $this->keyId($relativePath) !== null
            || (! in_array('keys', explode('/', $relativePath), true) && preg_match('/\.(m3u8|m4s|mp4|ts)$/iD', $relativePath) === 1);
    }

    public function keyId(string $path): ?string
    {
        return preg_match('#^(?:[a-zA-Z0-9_-][a-zA-Z0-9._-]*/)+keys/([0-9a-f]{16})\.key$#D', $path, $match) ? $match[1] : null;
    }

    public function dataKey(Media $video, string $dkId, bool $live = false, bool $readOnly = false, ?string $expectedKek = null): ?string
    {
        $contentId = $live ? $video->live_hls_content_id : $video->hls_content_id;

        return $contentId === null ? null : $this->keys->unwrap($contentId, $dkId, $readOnly, $expectedKek);
    }

    /**
     * The transcoder's scene analysis for a ready video (scenes.json), or
     * null when it has none yet or it is malformed. Content-addressed, so it
     * is cached per content id; "none yet" is cached briefly because a
     * backfill can add one.
     *
     * @return array{durationMs: ?int, cuts: list<array{ms: int, score: float, thumbnail: ?string}>, blackSegments: list<array{startMs: int, endMs: int, thumbnail: ?string}>}|null
     */
    public function sceneAnalysis(Media $video): ?array
    {
        if (! $this->ensureResolved($video)) {
            return null;
        }
        $cacheKey = 'hls-scene-analysis:'.$video->hls_content_id;
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached['analysis'];
        }

        $analysis = $this->readSceneAnalysis($video);
        Cache::put($cacheKey, ['analysis' => $analysis], $analysis === null ? now()->addMinutes(5) : now()->addHours(6));

        return $analysis;
    }

    /**
     * @return array{durationMs: ?int, cuts: list<array{ms: int, score: float, thumbnail: ?string}>, blackSegments: list<array{startMs: int, endMs: int, thumbnail: ?string}>}|null
     */
    private function readSceneAnalysis(Media $video): ?array
    {
        $metadata = json_decode((string) $this->storage->get($this->disk(), $this->objectKey($video, 'metadata.json')), true);
        $key = is_array($metadata) ? ($metadata['analysis']['scenes']['key'] ?? null) : null;
        if (! is_string($key) || ! $this->isSafeRelativePath($key) || ! str_ends_with($key, '.json')) {
            return null;
        }
        $decoded = json_decode((string) $this->storage->get($this->disk(), $this->objectKey($video, $key)), true);
        if (! is_array($decoded) || ! is_array($decoded['cuts'] ?? null) || ! is_array($decoded['blackSegments'] ?? null)) {
            return null;
        }

        $thumbnail = fn (mixed $value): ?string => is_string($value) && preg_match('#^scenes/\d{1,9}\.jpg$#', $value) === 1 ? $value : null;
        $cuts = [];
        foreach (array_slice($decoded['cuts'], 0, 5000) as $cut) {
            if (is_array($cut) && is_int($cut['ms'] ?? null) && $cut['ms'] >= 0 && is_numeric($cut['score'] ?? null)) {
                $cuts[] = ['ms' => $cut['ms'], 'score' => (float) $cut['score'], 'thumbnail' => $thumbnail($cut['thumbnail'] ?? null)];
            }
        }
        $blacks = [];
        foreach (array_slice($decoded['blackSegments'], 0, 5000) as $black) {
            if (is_array($black) && is_int($black['startMs'] ?? null) && is_int($black['endMs'] ?? null) && $black['endMs'] > $black['startMs']) {
                $blacks[] = ['startMs' => $black['startMs'], 'endMs' => $black['endMs'], 'thumbnail' => $thumbnail($black['thumbnail'] ?? null)];
            }
        }
        $duration = $decoded['durationMs'] ?? null;

        return ['durationMs' => is_int($duration) && $duration > 0 ? $duration : null, 'cuts' => $cuts, 'blackSegments' => $blacks];
    }

    /**
     * Short-lived signed URL for one of the analysis's thumbnails.
     */
    public function sceneThumbnailUrl(Media $video, string $thumbnail): ?string
    {
        if (! $video->isHlsReady() || preg_match('#^scenes/\d{1,9}\.jpg$#', $thumbnail) !== 1) {
            return null;
        }

        return $this->storage->getSignedViewUrl($this->disk(), $this->objectKey($video, $thumbnail), 10, 'image/jpeg');
    }

    /**
     * Reject anything that could escape the content tree or isn't a plausible HLS
     * artifact name.
     */
    public function isSafeRelativePath(string $relativePath): bool
    {
        if ($relativePath === '' || str_starts_with($relativePath, '/') || str_contains($relativePath, '\\')) {
            return false;
        }

        foreach (explode('/', $relativePath) as $segment) {
            if ($segment === '' || $segment === '.' || $segment === '..') {
                return false;
            }
        }

        return preg_match('#^[A-Za-z0-9._/-]+$#', $relativePath) === 1;
    }

    /**
     * Matches are read once. A read that found no record (metadata missing,
     * malformed, or from a transcoder without the field) is unknown rather
     * than "no matches", and is read again at most once a day: a later
     * rewrite of the metadata (a re-encode) can add the field.
     */
    public static function isSimilarityReadDue(Media $video): bool
    {
        return $video->hls_similarity_checked_at === null
            || ($video->hls_similar_content_ids === null
                && $video->hls_similarity_checked_at->lt(now()->subHours(self::UNKNOWN_SIMILARITY_RECHECK_HOURS)));
    }

    private function isRecheckDue(Media $video): bool
    {
        return $video->hls_checked_at === null
            || $video->hls_checked_at->lt(now()->subMinutes(self::RECHECK_AFTER_MINUTES));
    }

    /**
     * Read the transcoder's perceptual matches for a video that was already
     * ready before they were recorded (or whose read hit a storage error), and
     * raise its similar-video flag. Used by the scheduled media:resolve-derived
     * backfill; returns whether the read happened.
     */
    public function backfillPerceptualMatches(Media $video): bool
    {
        if (! $video->type->isVideo() || $video->hls_content_id === null || ! self::isSimilarityReadDue($video)) {
            return false;
        }

        if ($video->isRejected()) {
            return false;
        }

        try {
            $matches = $this->lookupPerceptualMatches($video);
        } catch (\Throwable $e) {
            // A storage error leaves the row unread, for the next run to retry.
            report($e);

            return false;
        }

        $applied = $this->applyIfUnchanged($video, [
            'hls_similar_content_ids' => $matches,
            'hls_similarity_checked_at' => now(),
        ], sameContent: true);
        if (! $applied) {
            return false;
        }

        $this->duplicates->flagSimilarVideo($video);

        return true;
    }

    /**
     * Content ids the transcoder found perceptually similar to this video's
     * content, from metadata.json `perceptualMatches` (closest first). Null
     * when the output predates that field or metadata is missing or malformed,
     * so "not recorded" is never read as "no matches". Entries are other
     * content in the bucket, whoever uploaded it: callers must scope them.
     *
     * @return list<string>|null
     */
    private function lookupPerceptualMatches(Media $video): ?array
    {
        $metadata = json_decode((string) $this->storage->get($this->disk(), $this->objectKey($video, 'metadata.json')), true);
        if (! is_array($metadata) || ! is_array($metadata['perceptualMatches'] ?? null)) {
            return null;
        }

        $ids = [];
        foreach (array_slice($metadata['perceptualMatches'], 0, self::MAX_PERCEPTUAL_MATCHES) as $match) {
            $id = is_array($match) ? ($match['contentId'] ?? null) : null;
            if (is_string($id) && $id !== $video->hls_content_id && preg_match(self::CONTENT_ID_PATTERN, $id) === 1) {
                $ids[] = $id;
            }
        }

        return array_values(array_unique($ids));
    }

    private function lookupContentId(string $sourceKey): ?string
    {
        $raw = $this->storage->get($this->disk(), 'mappings/'.$sourceKey.'.json');
        if ($raw === null) {
            return null;
        }

        $decoded = json_decode($raw, true);
        $contentId = is_array($decoded) ? ($decoded['contentId'] ?? null) : null;

        return is_string($contentId) && $contentId !== '' ? $contentId : null;
    }

    private function objectKey(Media $video, string $relativePath): string
    {
        return $this->contentObjectKey((string) $video->hls_content_id, $relativePath);
    }

    private function contentObjectKey(string $contentId, string $relativePath): string
    {
        return 'by-id/'.$contentId.'/'.$relativePath;
    }

    /**
     * Rewrite a media/master playlist so every child reference points back at the
     * proxy. URI references are resolved relative to the manifest's own directory.
     *
     * @param  callable(string):string  $urlFor
     */
    private function rewriteManifest(string $body, string $manifestRelativePath, callable $urlFor): string
    {
        $baseDir = str_contains($manifestRelativePath, '/')
            ? substr($manifestRelativePath, 0, strrpos($manifestRelativePath, '/'))
            : '';

        $resolve = function (string $childUri) use ($baseDir, $urlFor): string {
            $path = $baseDir === '' ? $childUri : $baseDir.'/'.$childUri;

            return $urlFor($this->normalize($path));
        };

        $lines = preg_split('/\R/', $body) ?: [];
        $out = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                $out[] = $line;

                continue;
            }

            if (str_starts_with($trimmed, '#')) {
                // Rewrite URI="..." attributes (EXT-X-MAP, EXT-X-KEY, EXT-X-MEDIA, …).
                $out[] = preg_replace_callback(
                    '/URI="([^"]+)"/',
                    fn (array $m): string => 'URI="'.$resolve($m[1]).'"',
                    $line,
                );

                continue;
            }

            // Bare URI line: a sub-playlist or a segment.
            $out[] = $resolve($trimmed);
        }

        return implode("\n", $out);
    }

    /**
     * Collapse "." / ".." segments in a content-relative path.
     */
    private function normalize(string $path): string
    {
        $parts = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                array_pop($parts);

                continue;
            }
            $parts[] = $segment;
        }

        return implode('/', $parts);
    }
}
