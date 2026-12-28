# Media: s3-hls video integration

Uploaded videos are transcoded to HLS by the external **s3-hls** service, which
runs independently of this app and coordinates purely through R2 object
conventions — there is no shared database or API between them.

> This document covers the **application** side of the contract (how the app
> uploads, resolves playback, and deletes). For the **infrastructure** overview
> — bucket inventory, token scopes, and the transcoder host — see
> [`../s3-hls-integration.md`](../s3-hls-integration.md).

## Flow

1. The app uploads a source video to the **video-source** bucket under
   `<prefix>/<user-id>/<ulid>.<ext>`.
2. As soon as the upload completes, the app copies it to the review copy key
   (`<MEDIA_REVIEWED_KEY_PREFIX>/<user-id>/<ulid>.<ext>`, or
   `<prefix>/reviewed/…` without one): a queued `PrepareVideoForReview` job,
   with the scheduled `media:prepare-videos-for-review` run every minute as the
   fallback. The video is reviewed from that copy, which is taken once, and
   approval publishes it without copying again.
   As soon as a copy of a video or a Live clip exists, the app wakes the
   transcoder with `POST MEDIA_TRANSCODER_WAKE_URL` (`VideoWorkerWaker`), once
   per request, job or command and after its response. The wake is only a hint:
   without a URL, or when the call fails (a logged warning), the video waits for
   the transcoder's next scheduled scan.
3. The transcoder scans that bucket on a schedule and when woken, transcodes new
   videos, and writes output to the **HLS-output** bucket.
4. For each source it writes a mapping object:

   ```
   mappings/<source-object-key>.json
   ```

   containing (among other fields) an `hlsRoot` pointing at the master playlist,
   e.g. `by-id/<content-hash>/master.m3u8`.
5. To play a video, the app resolves the mapping (`HlsService::ensureResolved()`),
   caching the `contentId` on the media row (admin pages only read the cached
   state and queue a background read; see
   [moderation-and-privacy.md](moderation-and-privacy.md#review-queue-performance)):
   - **missing** → still `processing`;
   - **present** → `ready`, and the app exposes a `master_url` pointing at the
     authenticated playback proxy.

### Authenticated playback proxy

Playback does **not** expose the HLS bucket publicly. `MediaController@streamHls`
(`GET /api/media/{media}/hls/{path?}`, gated by `MediaPolicy@view`) serves it:

- **Manifests** (`.m3u8`) are fetched from the HLS bucket and returned inline
  with every child URI rewritten back through the proxy (so access stays gated
  and relative URIs resolve).
- **Segments / init** objects are **302-redirected** to short-lived presigned R2
  URLs, so R2 — not the app — carries the segment bandwidth. Every segment
  request the browser makes runs the access check and writes a
  `hls_segment_redirect` audit row (`library_hls_segment_redirect` on the
  Library route).

#### Segment caching

The same rules apply to every media purpose (gallery, Event, Library), on both
`/api/media/{media}/hls/...` and `/api/library/items/{ulid}/hls/...`:

| What | Cache-Control | Default |
| --- | --- | --- |
| The proxy's 302 for a segment | `private, max-age=MEDIA_HLS_SEGMENT_REDIRECT_MAX_AGE` | 300 s |
| The segment from storage (asked for with `response-cache-control`) | `private, max-age=MEDIA_HLS_SEGMENT_URL_TTL, immutable` | 1800 s |
| Playlists | unchanged: `private, max-age=10` (gallery), `private, no-store` (Event, Library) | |

The presigned URL is valid for `MEDIA_HLS_SEGMENT_URL_TTL` seconds (default
1800, the previous fixed 30 minutes) and is signed as of the start of a
`MEDIA_HLS_SEGMENT_URL_BUCKET`-second bucket (default 600), so the same segment
gets the identical URL for the whole bucket and the browser reuses its cached
copy even after the cached 302 has expired. Storage is also asked for the right
Content-Type (`video/mp4` for `.m4s`/`.mp4`, `video/mp2t` for `.ts`), so no
transcoder change is needed. The bucket is clamped to at most half the URL
lifetime and the 302's max-age to the lifetime minus the bucket, so a cached
redirect never points at an expired URL; `MEDIA_HLS_SEGMENT_REDIRECT_MAX_AGE=0`
sends `no-store` again. Segments live under `by-id/<content id>/` and never
change, hence `immutable`.

Trade-offs, accepted on purpose so a seek or replay does not cost a PHP request:

- **Audit.** A repeat fetch of the same segment inside the window is served
  from the browser cache and is not audited again. The audit records the first
  fetch of each segment per window, not every play.
- **Revocation.** A viewer whose access is revoked keeps the segments their
  browser already cached, and can follow a cached 302, for up to the 302's
  max-age (5 minutes by default); a segment already downloaded stays playable
  from cache for up to the URL lifetime. New segments, and every request after
  the cached 302 expires, go through the access check again and are refused.
  A presigned URL itself works for anyone holding it until it expires.

The frontend points hls.js (or native HLS on Safari) at the `master_url`.
Original source files are not used as a playback fallback; when HLS is not ready
or fails, the video remains unavailable to viewers until the transcoded stream
works.

## Content-hash deduplication and deletion

The transcoder deduplicates output by **content hash**: byte-identical source
uploads map to a single transcoded output. Therefore
cleanup must preserve outputs shared by another media row, including retained
deleted rows and durable Library saves.

`MediaService::delete()` retains objects while Library references remain. On
final permanent removal it deletes the source and reviewed objects and leaves HLS
mappings and output to the transcoder. Its reference-counted cleanup pass deletes
the mapping of each deleted source and removes an output tree only when no
remaining mapping points at it. The app cannot make that decision itself: a media
row records its content ID only once it resolves (on first play, an admin
page's background refresh, or the scheduled `media:resolve-derived` run), so a not-yet-resolved duplicate is
invisible to the database, and the transcoder never rebuilds output
for a source it has already mapped. Rejection likewise deletes the reviewed copy
and lets the same pass remove its output. The app no longer deletes HLS output;
it still deletes a photo's row-private PDQ mapping, which defaults to the same
bucket.

> **Operational requirement:** that cleanup must be enabled on the transcoder
> (`CLEANUP_DELETED_SOURCES=true` in its environment). If it is off, transcoded
> output is retained indefinitely after sources are deleted.

## What is waiting, and what failed

**Admin → Media processing** shows every video that is not encoded yet, from the
row and from the transcoder's `status/`, `errors/` and `cloud-jobs/` objects, and
can have a failed one tried again. See [media-processing.md](media-processing.md).

## Duplicate and near-duplicate videos

Resolving a video's content ID raises two per-owner review flags
(`duplicate_of_media_id`), neither of which blocks anything:

- **Same source bytes.** The v1 content ID is the SHA-256 of the source bytes,
  so two rows with the same `hls_content_id` hold byte-identical sources.
  Uploads are normally refused before that (see
  [storage-and-buckets.md](storage-and-buckets.md#duplicate-uploads-and-signed-checksums)),
  but a multipart upload or a client that could not hash can still get here.
- **Perceptually similar.** The transcoder compares every new encode's video
  signature with the content already in the bucket and records the matches in
  `by-id/<contentId>/metadata.json` as `perceptualMatches`
  (`[{"contentId": "sha256:…", "similarity": 0.93}]`, closest first, at most 20,
  never the content itself). `HlsService` caches the content IDs in
  `media.hls_similar_content_ids`: null when the output predates the field
  (unknown, not "no matches"), `[]` when the transcoder found none.
  `media.hls_similarity_checked_at` records when the metadata was read. Only
  the scheduled `media:resolve-derived` run reads it
  (`HlsService::backfillPerceptualMatches()`), once per resolved video, so no
  page waits on it; a storage error leaves it unread for the next run.
  `MediaDuplicateService::flagSimilarVideo()` then checks both directions,
  because a list only names content encoded *earlier*: this video's list naming
  another row's content ID, and another row's list naming this one. The newer
  row is always pointed at the older and an existing flag is never replaced.

The transcoder compares across the whole bucket, so a match can name another
account's video. The app only ever relates rows of the same owner in the same
destination (gallery with gallery, Library uploads with the owner's own uploads
in their Library; Event videos are never flagged), exactly like photos. Outputs
encoded before the transcoder wrote `perceptualMatches` keep a null list until
they are re-encoded.

## Scene analysis and frames

The chapter editor's scene suggestions read `by-id/<contentId>/scenes.json`
(through `metadata.json`'s `analysis.scenes` pointer), and moments ask the
transcoder's frame worker for exact frames. See
[video annotations](video-annotations.md) and the transcoder's integration
guide, §7.

> **Operational requirements.**
>
> - Suggestions need `SCENE_ANALYSIS=true` on the transcoder, plus
>   `SCENE_BACKFILL=true` once to analyse videos encoded earlier.
> - Moments need `cmd/framegrabber` running against the same buckets (it ships
>   in the transcoder's image), and the scheduler running
>   `media:sync-moment-frames`. Set `MEDIA_FRAMEGRABBER_WAKE_URL` and
>   `MEDIA_FRAMEGRABBER_WAKE_TOKEN` to wake it on each request.
> - Add R2 lifecycle rules as backstops: `frame-requests/` on the video source
>   bucket (7 days) and `moments/provisional/` on the thumbnail bucket
>   (30 days).
>
> Without the frame worker, moments still save, but other viewers only ever
> see "Frame being prepared".

## Playback notes

Approved videos resolve HLS from the reviewed copy key. This prevents an uploader
from overwriting the original presigned PUT key after approval and having a later
transcode expose unreviewed bytes. A video awaiting review also plays from its
review copy, so administrators review the bytes that approval publishes;
until approval only the uploader and administrators can play it. Rejection
deletes the copy, and the transcoder's source cleanup removes its output.

## Rejected videos

A rejected video must lose its preview and must not be processed again, while
its original upload stays (retention rules, not rejection, decide when it is
deleted) and output another live video shares stays playable.

| Step | What happens |
|---|---|
| Rejection | Deletes the review copy and its thumbnail, clears `hls_content_id`, `hls_checked_at`, `hls_similar_content_ids`, `hls_similarity_checked_at`. Playback and manifests return 404 to everyone, admins included. |
| App reads | `HlsService` refuses rejected rows, and applies a lookup result only if the row was not rejected and kept its review copy while the lookup ran; `media:resolve-derived` and the admin refresh skip rejected rows. |
| `media:exclude-rejected` (every 5 min) | Writes `<MEDIA_TRANSCODE_EXCLUDE_PREFIX>/<original key>.json` into the upload bucket for each rejected video not yet marked (`processing_excluded_at`), at most `--limit` (200) per run, least recently attempted first (`processing_exclusion_attempted_at`), so a write that keeps failing is retried on later runs without holding back the rest of the backlog. Failures are counted per video (`processing_exclusion_failures`); the run in which one reaches 10 raises it to ops once. |
| Transcoder, next pass | Skips the marked original (no transcode, mapping or fingerprint), and its cleanup (`CLEANUP_DELETED_SOURCES=true`) treats it as deleted: the mapping goes, and the output and fingerprint go only when no other live mapping uses the same content. If listing markers fails it skips the pass for that bucket instead of processing without them. |
| Later approval | Publishes a fresh review copy (not marked), which is processed normally. The original stays marked. |
| Final purge | Deletes the original and its marker. |
| `media:exclude-reviewed-originals` (once, by hand) | Before the transcoder is narrowed to review copies: marks the original of every video reviewed from a copy (`processing_excluded_at`, marker reason `reviewed-from-copy`), so the transcoder's cleanup removes the mappings it made from originals. See the rollout steps below. |

Only the original is marked. The review copy is deleted at rejection, so the
transcoder's normal deleted-source cleanup handles it, and its key is reused by
a later approval.

### Configuration and rollout

1. Pick a prefix in the upload bucket that holds no uploads, for example
   `transcode-exclusions`. Set the transcoder's `SOURCE_EXCLUDE_PREFIX` (or
   `source.excludePrefix` per pair) to it, and deploy that transcoder version
   first; markers are ignored by older versions.
2. Inventory before writing anything: `php artisan media:exclude-rejected
   --dry-run` with `MEDIA_TRANSCODE_EXCLUDE_PREFIX` set reports how many rejected
   videos (including ones rejected before this existed) would be marked. Run the
   transcoder with `CLEANUP_DRY_RUN=true` for one pass after the first real run
   to see which mappings and outputs its cleanup would remove; shared output
   is kept by its reference count.
3. Set `MEDIA_TRANSCODE_EXCLUDE_PREFIX` in the app. The scheduled command marks
   the backlog in batches.
4. Verify with a disposable upload: reject it, wait one transcoder pass, and
   check that its mapping is gone (with cleanup on), that an approved video
   sharing nothing with it still plays, and that the original object remains.

Rollback: unset `MEDIA_TRANSCODE_EXCLUDE_PREFIX` (no new markers) and/or the
transcoder's exclude prefix (markers ignored; marked originals become eligible
again on its next pass). Deleting the marker objects has the same effect per
video. Reclaimed output is not restored, but a later approval re-creates it
from the new review copy.

Point the transcoder's `SOURCE_PREFIX` at `MEDIA_REVIEWED_KEY_PREFIX` so it
only ever sees review copies: the app never looks up a stream for an original,
so processing originals only costs a second transcode. Originals are then never
processed and markers are a safety net. End the value with `/`: the transcoder
matches it as a plain string, so `videos/reviewed` would also match
`videos/reviewed-old/…`.

Once the prefix is narrowed, the transcoder never cleans up a mapping outside
it, and such a mapping still counts as a user of its output. A mapping it made
from an original while it scanned the whole bucket would keep that output in the
bucket after the video is rejected or deleted (not served: playback goes through
the app's proxy). So retire those mappings before narrowing, while the
transcoder still scans the whole bucket (see the transcoder's
[integration guide](https://github.com/bherila/s3-hls-transcoder/blob/main/docs/INTEGRATION.md),
§1a).

Switching an installation whose transcoder scans originals:

1. Choose the review prefix first: set `MEDIA_REVIEWED_KEY_PREFIX` (for example
   `videos/reviewed`) before deploying this version, or keep it unset for good
   and use the fallback `<MEDIA_KEY_PREFIX>/reviewed`. Copies are made under the
   prefix in effect when they are made and are not moved later, so a prefix
   changed after the backlog was prepared would leave those copies outside the
   transcoder's scan.
2. Deploy the app (with its migration). Within a few minutes every video
   awaiting review has a review copy (the scheduled run prepares 25 a minute,
   least recently attempted first); `php artisan media:prepare-videos-for-review`
   can be run by hand to hurry a backlog.
3. With `MEDIA_TRANSCODE_EXCLUDE_PREFIX` set (and the transcoder's exclude
   prefix matching it), run `php artisan media:exclude-reviewed-originals
   --dry-run`, then without `--dry-run`. It marks the original of every video
   reviewed from a copy (pending, approved, or deleted but retained), once;
   rejected videos are already marked by `media:exclude-rejected`, and videos
   approved before review copies existed, still streamed from their original,
   are never marked. Playback is unaffected: those videos stream from their
   copy's mapping. An original that already has a mapping while its copy does
   not is held back: the copy (same bytes) will reuse that output, which
   cleanup would otherwise delete first. Marking the rest also stops the
   transcoder spending time on originals, which it lists before
   `<prefix>/reviewed/` copies.
4. Let the transcoder run passes with `CLEANUP_DELETED_SOURCES=true` (a pass
   with `CLEANUP_DRY_RUN=true` first shows what it would remove). Cleanup
   deletes the marked originals' mappings, and their output only where no
   copy's mapping uses the same content. Run the command again after each pass
   until it reports nothing marked and none held back.
5. Set the transcoder's `SOURCE_PREFIX` to the review prefix (with a trailing
   `/`) and deploy it. A video uploaded between the last run and the switch can
   keep its original's mapping; that only costs storage if it is later rejected
   or deleted.
6. Leave `MEDIA_TRANSCODE_EXCLUDE_PREFIX` and the transcoder's exclude prefix
   set. With the narrowed prefix the markers have no effect, but rejected
   originals stay marked, which matters again if the prefix is ever widened.

### Limits

- Segment and manifest URLs already handed out stay valid until they expire
  (`MEDIA_VIEW_URL_TTL`, 60 minutes by default); rejection stops new ones at
  once.
- Reclaiming output waits for the next transcoder pass (its sweep interval)
  and needs `CLEANUP_DELETED_SOURCES=true`; without it, rejected output stays in
  the bucket but is never served or re-created.
- A video uploaded and approved before review copies were made on upload (or
  re-approved after rejection, which deletes the copy) is published from a
  copy of the original made at approval time. With `MEDIA_UPLOAD_CHECKSUMS` on,
  an upload URL can only ever store the declared bytes, so that copy is what
  the reviewer watched.

`resources/js/media/HlsVideoPlayer.tsx` plays the adaptive HLS stream via hls.js
(native HLS on Safari/iOS) against the proxy `master_url`. Playback failures do
not fall back to the original source file. The HLS bucket needs a CORS policy
allowing `GET`/`HEAD` so the browser can fetch the 302-redirected segments.

Use [Private Library rollout checks](library-rollout.md) for an isolated real
upload, transcoding, retained-access, and final-reference cleanup procedure.

## Original size and frame rate (4K and high-frame-rate badges)

`HlsService::ensureVideoMetadata` copies the following from `metadata.json` onto the media row:

| `metadata.json` | Media row |
|---|---|
| `source.durationSeconds` | `video_duration_ms` |
| `source.frameRate` | `video_frame_rate`, and `video_fps` as a number |
| `source.width` / `source.height` (the original's display size) | `video_width` / `video_height` |

It runs when a video is opened. `media:resolve-derived` also runs it for videos nobody has opened, rotating on `video_metadata_checked_at` and retrying daily while the size or rate is missing.

`App\Support\VideoQuality` is the single definition behind three uses:

- the presenters' `video_quality` payload;
- the Event gallery's `video=4k|hfr` filter;
- the "Download original (4K · 60 fps · size)" label.

It sets two thresholds:

- **4K:** both sides at least 2160 px, so portrait phone 4K counts.
- **High frame rate:** at least 48 fps (47.952 counts).

The badges describe the original file. Streams stop at 1080p.


## Encrypted outputs

Deploy Vora first. Keep the transcoder's encryption flag off until all
consumers can decrypt and the web host has the intended KEK. Plain playlists
continue to work with an empty unwrap set. Supply `HLS_KEKS` privately as
comma-separated `id:base64` pairs. Each ID is unique and contains 1–16
lowercase ASCII letters or digits. Each value encodes 32 random bytes.
Malformed configuration prevents boot. Refresh the cached configuration
and restart long-lived processes after changes.

An AES-128 rendition declares its IV and `keys/<dkId>.key` before its init
section. The same authorized HLS endpoints rewrite this virtual URI for
media, Library items, Live Photos and usable public links. They return 16
raw bytes privately with `no-store` and log an `hls_key` playback event.
The share route has a 600 requests/minute budget, which includes the extra
key fetch per rendition. The app reads the wrapped JSON at
`by-id/<contentId>/keys/<dkId>.json` and authenticates it with AES-256-GCM
and the associated data `<contentId>|<dkId>`. Only the envelope is cached
for up to a minute. The decryption path never issues storage redirects.

### Operator checks

The following read-only commands sample the newest resolved video rows,
including retained videos. Use a limit from 1 through 500. No command prints
keys. A sample cannot prove coverage of the entire bucket or older media
tags retained during a rotation.

- Run `php artisan media:hls-keys:check --limit=100` after adding a KEK and
  before removing one. It compares metadata with current envelopes and
  reports missing IDs and unwrap failures. Check the number actually sampled.
- Run `php artisan media:hls-encryption:status --limit=100` to count encrypted
  videos by KEK, plain videos, older outputs of unknown state and unreadable
  metadata.
- Run `php artisan media:hls-encryption:verify --limit=5` or pass one media
  ULID after the command. It verifies decryption of the first init and media
  segment of each rendition and checks MP4 box types. A sample with no
  encrypted renditions fails.

Enable encryption on a test pair, verify a new output and play it signed in
and through a share link. Include native iOS Safari and confirm its key
requests carry cookies. Then follow the [transcoder runbooks](https://github.com/bherila/s3-hls-transcoder/tree/main/docs)
for backfill, full-bucket checks, KEK rotation and rollback.

### Cross-repository fixture

With both repos checked out, use the Go worker's disposable fixture to check
both Artisan commands on a real FFmpeg output. Run from the Vora checkout,
with the transcoder checkout beside it. This uses the test worker's synthetic
KEK and in-memory SQLite.

~~~sh
export HLS_FIXTURE_DIR="$(mktemp -d)/output"
(cd ../s3-hls-transcoder && go test ./core -run '^TestEncryptedFixture$' -count=1)
vendor/bin/phpunit tests/Interop/GoHlsOutputTest.php
~~~

### Optional seek previews

The companion transcoder's `TRICKPLAY` feature writes a relative
`trickplay/thumbnails.vtt` pointer in `metadata.json`. Deploy the nullable
`media.video_has_trickplay` migration with Vora. The normal metadata reader
records whether the pointer is present. Listing a gallery needs no additional
object reads. The scheduled `media:resolve-derived` checks legacy rows after
24 hours and revisits complete outputs without previews weekly to discover
backfills. A checked positive needs no further polling for previews.

Vora rewrites the VTT's sprite names through the same media, Library or guest
link route that authorized the playlist. Only numbered JPEG sheets and the
fixed VTT path are playable. Sheets follow segment redirect and audit rules,
including the same private cache and revocation window. The track remains
optional. Missing tracks, load failures, Live Photos and browsers reporting
Save-Data or 2G keep the existing player. Sprites load on first interaction
with the timeline. Arrow keys move five seconds, Page Up and Page Down move
ten percent, and Home and End jump to the beginning and end.
