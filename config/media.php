<?php

use App\Services\Media\HlsKeys;
use App\Support\LogRetention;

return [

    /*
    |--------------------------------------------------------------------------
    | Storage disks per media type
    |--------------------------------------------------------------------------
    |
    | Each media type is stored on its own filesystem disk (configured in
    | config/filesystems.php). Videos go to the transcoder's source bucket;
    | photos go to a separate bucket the transcoder never scans. Bucket names
    | and credentials live in the environment, never here.
    |
    */

    'disks' => [
        'photo' => 'photos',
        'video' => 's3',
    ],

    // Sharing is also gated on a clean media:reconcile-objects inventory.
    'consolidate_approved' => env('MEDIA_CONSOLIDATE_APPROVED', false) === true,
    'deduplicate_originals' => env('MEDIA_DEDUPLICATE_ORIGINALS', false) === true,
    'deduplicate_videos' => env('MEDIA_DEDUPLICATE_VIDEOS', false) === true,

    // Transcoder output: playback reads; permanent cleanup deletes unreferenced artifacts.
    'hls_disk' => 'hls',
    'hls_keks' => HlsKeys::parse(env('HLS_KEKS', '')),

    /*
    |--------------------------------------------------------------------------
    | HLS segment redirects (seconds), the same for every media purpose
    |--------------------------------------------------------------------------
    |
    | Each segment or init segment the player fetches goes through the app's
    | HLS route (access check and a playback audit row), which answers with a
    | 302 to a presigned storage URL. The browser may reuse that 302 for
    | redirect_max_age, and storage serves the segment with
    | `private, max-age=<url_ttl>, immutable`, so a seek or replay inside the
    | window needs no PHP request and writes no audit row. A viewer whose
    | access is revoked keeps segments already cached for up to that long.
    | Playlists are unaffected and keep their own Cache-Control.
    |
    | - url_ttl: presigned URL lifetime (at least 60, at most 7 days).
    | - url_bucket: URLs are signed as of the start of the current bucket so
    |   the same segment gets the same URL within it; at most url_ttl / 2.
    | - redirect_max_age: clamped to url_ttl - url_bucket so a cached redirect
    |   never points at an expired URL. 0 sends no-store.
    |
    */

    'hls_segments' => [
        'url_ttl' => (int) env('MEDIA_HLS_SEGMENT_URL_TTL', 1800),
        'url_bucket' => (int) env('MEDIA_HLS_SEGMENT_URL_BUCKET', 600),
        'redirect_max_age' => (int) env('MEDIA_HLS_SEGMENT_REDIRECT_MAX_AGE', 300),
    ],

    // Disk that holds the image-hashing worker's PDQ results (read-only for the
    // app). Defaults to the transcoder output bucket so a worker writing PDQ
    // mappings needs no new app-side filesystem wiring; override only if results
    // land in a separate bucket. The app reads `image-mappings/<key>.json` here.
    'pdq_disk' => env('MEDIA_PDQ_DISK', 'hls'),

    // Solid borders around photos (a letterboxed screen capture, a white mat),
    // measured by the image-hashing worker (on by default there;
    // IMAGE_BORDER_DETECTION=false turns it off). "off": never read.
    // "detect": read and store them, and show admins what would be cropped.
    // "on": also show photos without their border in grids, photo pages,
    // posts, the Library and share links. Any other value counts as "off".
    'photo_borders' => env('MEDIA_PHOTO_BORDERS', 'off'),

    // Cross-account matching is admin-only and uses a tighter threshold than
    // the per-owner 31-bit review flag to reduce noise in global clusters.
    'pdq_global_threshold' => (int) env('MEDIA_PDQ_GLOBAL_THRESHOLD', 15),

    // Bound synchronous global comparisons to the newest eligible photos.
    // The service also hard-caps this at 1,000 and reports truncation to admins.
    'pdq_global_scan_limit' => (int) env('MEDIA_PDQ_GLOBAL_SCAN_LIMIT', 500),

    // Per-owner duplicate checks on upload compare against this many of the
    // owner's most recent photos (the whole library when it is smaller).
    'duplicate_candidate_limit' => (int) env('MEDIA_DUPLICATE_CANDIDATE_LIMIT', 5000),

    // Rows of each kind (photos awaiting a PDQ hash, videos awaiting an HLS
    // content id) the scheduled media:resolve-derived command checks per run.
    'resolve_batch_size' => (int) env('MEDIA_RESOLVE_BATCH_SIZE', 200),

    // Where rejected videos are marked for the transcoder to skip, in the
    // upload (source) bucket: `<prefix>/<object key>.json`. Must equal the
    // transcoder's SOURCE_EXCLUDE_PREFIX (source.excludePrefix). Empty turns
    // marking off. See docs/media/s3-hls-integration.md#rejected-videos.
    'transcode_exclude_prefix' => trim((string) env('MEDIA_TRANSCODE_EXCLUDE_PREFIX', ''), '/'),

    // Disk for client-generated thumbnails/posters. Defaults to the photo disk
    // because the video transcoder never scans it and it already accepts image
    // objects. Video posters live here too, never on the video (source) disk.
    'thumbnail_disk' => env('MEDIA_THUMBNAIL_DISK', 'photos'),

    // Client-generated thumbnails/posters are a separate presigned PUT, so their
    // size is enforced on completion (not bounded by the source's type limit).
    // A thumbnail that exceeds this is discarded rather than retained/served.
    'thumbnail' => [
        'max_bytes' => 5 * 1024 * 1024,
    ],

    // A photo's display copy (at most 2048 px, JPEG) is stored on the
    // thumbnail disk and checked on completion like the thumbnail; this is its
    // hard limit (a typical copy is a few hundred KB). HEIC/HEIF photos must
    // have one: it is how browsers show them.
    'display' => [
        'max_bytes' => 5 * 1024 * 1024,
    ],

    /*
    |--------------------------------------------------------------------------
    | Object key prefix
    |--------------------------------------------------------------------------
    |
    | Photos are stored as "<prefix>/<ulid>.<ext>" and every thumbnail/poster as
    | "<prefix>/thumbnails/<ulid>.jpg", with no user id, so they can be served
    | from storage directly. Video sources keep "<prefix>/<user-id>/<ulid>.<ext>",
    | which the transcoder's mappings are keyed by. See MediaObjectKeys.
    |
    */

    'key_prefix' => env('MEDIA_KEY_PREFIX', 'uploads'),

    // Optional separate scan prefix for immutable approved videos. Leave raw
    // uploads outside the transcoder's scan prefix when sharing a legacy bucket.
    'reviewed_key_prefix' => env('MEDIA_REVIEWED_KEY_PREFIX'),

    /*
    |--------------------------------------------------------------------------
    | Per-type upload constraints
    |--------------------------------------------------------------------------
    |
    | Maximum upload size (bytes) and the MIME types accepted for each media
    | type. Enforced server-side when issuing the presigned URL and again on
    | upload completion.
    |
    */

    'photo' => [
        'max_bytes' => (int) env('MEDIA_PHOTO_MAX_BYTES', 25 * 1024 * 1024),
        'mime_types' => [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif',
            'image/avif',
            'image/heic',
            'image/heif',
        ],
    ],

    'video' => [
        'max_bytes' => (int) env('MEDIA_VIDEO_MAX_BYTES', 5 * 1024 * 1024 * 1024),
        'mime_types' => [
            'video/mp4',
            'video/quicktime',
            'video/webm',
            'video/x-matroska',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Signed URL lifetimes (minutes)
    |--------------------------------------------------------------------------
    */

    'upload_url_ttl' => (int) env('MEDIA_UPLOAD_URL_TTL', 30),
    'view_url_ttl' => (int) env('MEDIA_VIEW_URL_TTL', 60),

    /*
    |--------------------------------------------------------------------------
    | Interrupted-upload reminders (docs/media/upload-draft-review.md)
    |--------------------------------------------------------------------------
    |
    | One push to an opted-in device after a transfer has shown no progress
    | for `delay_minutes`. 10 is a starting point, to be checked on slow
    | connections (#510). A device gets at most one per `device_cooldown_minutes`;
    | tracking rows expire `ttl_hours` after the page last reported.
    |
    */

    'upload_reminders' => [
        'delay_minutes' => max(1, (int) env('UPLOAD_REMINDER_DELAY_MINUTES', 10)),
        'device_cooldown_minutes' => 60,
        'ttl_hours' => 6,
    ],

    /*
    |--------------------------------------------------------------------------
    | Browser caching of protected images (seconds)
    |--------------------------------------------------------------------------
    |
    | The app's image routes (`/api/media/by-ulid/{ulid}/asset/{variant}` and
    | the Library's `/assets/{variant}`) authorize every request. For an
    | approved image they let the viewer's browser keep the bytes privately
    | for this long and revalidate them with an ETag afterwards (a 304 still
    | re-runs authorization). This is the staleness window: an image that is
    | removed, rejected or unshared can stay visible in a browser that already
    | holds it for at most this long. 0 restores `no-store`. Video originals and
    | media that are not approved are never cached.
    |
    */

    'asset_cache_max_age' => max(0, (int) env('MEDIA_ASSET_CACHE_MAX_AGE', 300)),

    /*
    |--------------------------------------------------------------------------
    | Serving approved images straight from storage (seconds)
    |--------------------------------------------------------------------------
    |
    | After authorization, an approved image whose key is opaque (no user-id
    | segment, see MediaObjectKeys) is answered with a 302 to a presigned GET
    | instead of being streamed through PHP. Legacy keys are still streamed.
    |
    | - url_ttl: how long a presigned URL stays valid. Anyone holding one (for
    |   example copied from a browser's developer tools) can fetch the image
    |   until then, even after access is revoked. Capped at 7 days.
    | - url_bucket: URLs are signed as of the start of the current bucket, so
    |   repeated requests within it get the same URL and the browser reuses the
    |   bytes it already cached. Clamped to at most half of url_ttl, so a URL
    |   is always handed out with at least half its lifetime left.
    | - redirect_max_age: how long the browser may reuse the 302 itself
    |   (private). Listings can bypass this redirect, so this is not their
    |   revocation bound. Clamped to url_ttl - url_bucket so a cached
    |   redirect never points at an expired URL. 0 sends no-store.
    |
    */

    'direct_assets' => [
        'enabled' => filter_var(env('MEDIA_DIRECT_ASSETS', true), FILTER_VALIDATE_BOOLEAN),
        'url_ttl' => (int) env('MEDIA_DIRECT_ASSET_URL_TTL', 1200),
        'url_bucket' => (int) env('MEDIA_DIRECT_ASSET_URL_BUCKET', 600),
        'redirect_max_age' => (int) env('MEDIA_DIRECT_ASSET_REDIRECT_MAX_AGE', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Signed upload checksums
    |--------------------------------------------------------------------------
    |
    | When on, a single-part upload whose client declared a SHA-256 is presigned
    | with that digest as a signed `x-amz-checksum-sha256` header, so storage
    | rejects any body whose bytes do not match it and `file_hash` is the
    | stored object's true hash. Multipart uploads are unaffected: S3/R2 only
    | offer a per-part composite SHA-256 for them, which is a different value.
    |
    | The browser sends that header on its PUT, so the upload bucket's CORS
    | AllowedHeaders must include `x-amz-checksum-sha256` (or `*`) before this
    | is turned on; otherwise the preflight fails and photo uploads break.
    |
    */

    'upload_checksums' => filter_var(env('MEDIA_UPLOAD_CHECKSUMS', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Multipart upload policy
    |--------------------------------------------------------------------------
    |
    | Large videos can use presigned S3/R2 multipart uploads for retry/resume.
    | The app aborts sessions when the user cancels and prunes stale pending rows,
    | but storage should also enforce an AbortIncompleteMultipartUpload lifecycle
    | rule after MEDIA_MULTIPART_INCOMPLETE_RETENTION_DAYS as a backstop.
    |
    */

    'multipart' => [
        'enabled' => filter_var(env('MEDIA_MULTIPART_UPLOADS_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'threshold_bytes' => (int) env('MEDIA_MULTIPART_THRESHOLD_BYTES', 100 * 1024 * 1024),
        'part_size_bytes' => (int) env('MEDIA_MULTIPART_PART_SIZE_BYTES', 16 * 1024 * 1024),
        'url_ttl' => (int) env('MEDIA_MULTIPART_URL_TTL', 30),
        'max_parts' => 10_000,
        'incomplete_retention_days' => (int) env('MEDIA_MULTIPART_INCOMPLETE_RETENTION_DAYS', 7),
    ],

    /*
    |--------------------------------------------------------------------------
    | List pagination
    |--------------------------------------------------------------------------
    |
    | Page size for the user library and admin review queue list endpoints.
    |
    */

    'page_size' => (int) env('MEDIA_PAGE_SIZE', 24),

    /*
    |--------------------------------------------------------------------------
    | Transcoder wake
    |--------------------------------------------------------------------------
    |
    | Optional POST /wake endpoint of the video transcoder. When set, vora
    | calls it as soon as a video or Live clip has the review copy the
    | transcoder encodes, instead of leaving it for the next scheduled scan.
    | The token must match the transcoder's WAKE_HTTP_TOKEN. Use a loopback or
    | https address: the token is not sent to any other.
    |
    */

    'transcoder_wake_url' => env('MEDIA_TRANSCODER_WAKE_URL'),
    'transcoder_wake_token' => env('MEDIA_TRANSCODER_WAKE_TOKEN'),

    // Admin → Media processing says a transcoder started by cron has stopped
    // after this many minutes without a sign of life: more than its schedule's
    // interval. A long-running one states its own.
    'transcoder_silent_after_minutes' => (int) env('MEDIA_TRANSCODER_SILENT_AFTER_MINUTES', 60),

    /*
    |--------------------------------------------------------------------------
    | Video moments
    |--------------------------------------------------------------------------
    |
    | Saved frames of videos (docs/media/video-annotations.md). The shared
    | image comes from the transcoder's frame worker (cmd/framegrabber), which
    | reads requests written to the video source disk under the request prefix.
    | The optional wake URL and token let new requests be answered in seconds
    | instead of at the worker's next poll; without them, the worker's own
    | schedule applies.
    |
    */

    'moments' => [
        'provisional_max_bytes' => 1_572_864,
        'provisional_max_dimension' => 4096,
        'max_per_user_per_video' => 100,
        'max_per_video' => 2000,
        'frame_request_prefix' => 'frame-requests/',
        'framegrabber_wake_url' => env('MEDIA_FRAMEGRABBER_WAKE_URL'),
        'framegrabber_wake_token' => env('MEDIA_FRAMEGRABBER_WAKE_TOKEN'),
        // Stop checking for a frame this long after the moment was saved.
        'frame_wait_days' => 7,
    ],

    /*
    |--------------------------------------------------------------------------
    | Views, plays and downloads
    |--------------------------------------------------------------------------
    |
    | media_access_events records who viewed, played or downloaded an item,
    | for admins; media:prune-access-logs deletes events older than
    | `retention_days`. Per-item daily counts (media_daily_stats) are kept and
    | anyone who can see an item can read its totals. The playback security
    | trail (media_playback_audit_logs, with IP addresses) is pruned after
    | `playback_audit_retention_days`. Blank, 0 or anything but a whole
    | number of days keeps every record.
    |
    */

    'access_log' => [
        'retention_days' => LogRetention::days(env('MEDIA_ACCESS_LOG_RETENTION_DAYS', 90)),
        'playback_audit_retention_days' => LogRetention::days(env('MEDIA_PLAYBACK_AUDIT_RETENTION_DAYS', 90)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Backup
    |--------------------------------------------------------------------------
    |
    | A second copy of every stored upload, and a list of what each file is, on
    | the `media_backup` disk (docs/media/backup.md). Off until configured. The
    | app adds to the backup; only media:backup-purge, run by hand with a key of
    | its own, removes anything from it.
    |
    */

    'backup' => [
        'enabled' => env('MEDIA_BACKUP_ENABLED', false) === true,
        'disk' => 'media_backup',
        // A run starts no new file after this long; the next run carries on.
        'max_run_minutes' => (int) env('MEDIA_BACKUP_MAX_RUN_MINUTES', 20),
        // Alert when no run has completed for this long.
        'max_age_hours' => (int) env('MEDIA_BACKUP_MAX_AGE_HOURS', 26),
        // Must match the bucket's rule that expires lists/: the scheduled runs
        // cannot delete there, they only alert if the rule isn't working.
        'list_retention_days' => (int) env('MEDIA_BACKUP_LIST_RETENTION_DAYS', 90),
        // Log channel (config/logging.php) that also gets alerts, e.g. "slack".
        // Alerts always go to the default log.
        'alert_channel' => env('MEDIA_BACKUP_ALERT_CHANNEL'),
    ],

];
