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
2. When the video is approved, the app copies that exact reviewed object to
   `<prefix>/reviewed/<user-id>/<ulid>.<ext>`. With **Process videos before
   review** turned on in **Admin → Media review**, the scheduled
   `media:prepare-videos-for-review` command makes that copy while the video
   still awaits review (within about five minutes of the upload finishing), and
   approval publishes the same copy instead of copying again.
3. The transcoder polls that bucket on a schedule, transcodes new videos, and
   writes output to the **HLS-output** bucket.
4. For each source it writes a mapping object:

   ```
   mappings/<source-object-key>.json
   ```

   containing (among other fields) an `hlsRoot` pointing at the master playlist,
   e.g. `by-id/<content-hash>/master.m3u8`.
5. To play a video, the app resolves the mapping (`HlsService::ensureResolved()`),
   caching the `contentId` on the media row:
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
  URLs, so R2 — not the app — carries the segment bandwidth.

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
row records its content ID only once it resolves (on first play, an admin view,
or the scheduled `media:resolve-derived` run), so a not-yet-resolved duplicate is
invisible to the database, and the transcoder never rebuilds output
for a source it has already mapped. Rejection likewise deletes the reviewed copy
and lets the same pass remove its output. The app no longer deletes HLS output;
it still deletes a photo's row-private PDQ mapping, which defaults to the same
bucket.

> **Operational requirement:** that cleanup must be enabled on the transcoder
> (`CLEANUP_DELETED_SOURCES=true` in its environment). If it is off, transcoded
> output is retained indefinitely after sources are deleted.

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
  `media.hls_similarity_checked_at` records when the metadata was read; a video
  resolved before this existed, or whose read failed, is read once by the
  scheduled `media:resolve-derived` backfill (`HlsService::backfillPerceptualMatches()`).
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
transcode expose unreviewed bytes. A video prepared before review also plays from
its reviewed copy, so administrators review the bytes that approval publishes;
until approval only the uploader and administrators can play it. Rejection
deletes the copy, and the transcoder's source cleanup removes its output.

`resources/js/media/HlsVideoPlayer.tsx` plays the adaptive HLS stream via hls.js
(native HLS on Safari/iOS) against the proxy `master_url`. Playback failures do
not fall back to the original source file. The HLS bucket needs a CORS policy
allowing `GET`/`HEAD` so the browser can fetch the 302-redirected segments.

Use [Private Library rollout checks](library-rollout.md) for an isolated real
upload, transcoding, retained-access, and final-reference cleanup procedure.
