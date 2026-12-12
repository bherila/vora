# Live Photos

An Apple Live Photo is a still (HEIC or JPEG) plus a short QuickTime clip.
Both carry the same content identifier: the still in Apple's MakerNote (tag
`0x0011`), the clip in its `com.apple.quicktime.content.identifier` metadata.
Vora stores the pair as **one item**: the still is the `media` row (type
`photo`) and the clip is a companion object on that row (`live_*` columns).

## Upload

The browser pairs files before reserving them (`resources/js/media/livePhoto.ts`):

- **Identifier match:** a still and a `.mov` that carry the same identifier.
- **Name match (fallback):** the same base name, when the clip is 5 s or shorter and neither half carries a conflicting identifier.

It reserves the still with a `live_clip` object (`filename`, `content_type`
`video/quicktime`, `size`, optional `content_id`). The reservation:

- holds both sizes against the quota;
- returns a second presigned PUT, `live_upload_url`, for the clip.

The clip is stored on the **video disk** in the video key layout,
`<prefix>/<user-id>/<ulid>-live.mov`, so its reviewed copy falls inside the
transcoder's source prefix.

At completion, `MediaUploadService::settleLiveClip` reads the clip's `moov` box
and the start of the still (`App\Support\LivePhoto`). It keeps the clip only
when:

- it is a movie of at most 5 s (plus 0.5 s for rounding);
- the identifiers that are present all agree: the one the client claimed, the clip's, and the still's;
- a claimed identifier is carried by at least one half. A name-matched pair often has it on the still only.

A refused clip is deleted, and the item completes as a plain photo. A kept
clip's original gets a transcode exclusion marker when
`MEDIA_TRANSCODE_EXCLUDE_PREFIX` is set, so the transcoder skips it.

## Review and playback

- **Before review:** while the item awaits review, the clip gets its own
  reviewed copy (`live_reviewed_object_key`), from `PrepareVideoForReview` and
  `media:prepare-videos-for-review`. The transcoder encodes that copy like any
  reviewed video. The still is copied on approval, as photos are.
- **The review queue** holds a Live Photo back until its clip has a review
  copy, as it does a video, and counts it as being prepared. Manual approval
  refuses it until then (`review_copy_pending`). Automatic approval, which
  calls `MediaModerationService::approve`, still copies the clip itself.
- **Approval** publishes the clip copy the reviewer played. **Rejection**
  deletes it and clears `live_hls_content_id`.
- **Playback:** `HlsService::ensureLiveResolved` looks up the mapping of the
  clip's reviewed key, with the same stale-write guard as
  `ensureResolved`. `GET /api/media/{media}/live/{path}` proxies the rendition
  exactly like `media.hls`.
- **Scheduled resolution:** `media:resolve-derived` also resolves clips that
  have a review copy and no rendition, so the review queue, which reads only
  stored state, can play a clip nobody has opened.
- **Payload:** media payloads carry
  `live: {status, master_url, duration_ms}`; it is null for every other item.

## One item everywhere

| Concern | Behaviour |
|---|---|
| Quota | `size_bytes + live_size_bytes`, for owned and saved items. |
| Duplicates | Keyed on the still's `file_hash`, so a re-uploaded pair is an exact duplicate. |
| Review version | Includes the clip's playback key. |
| Delete and prune | Remove the clip, its reviewed copy and its exclusion marker. HLS output is left to the transcoder's cleanup. |
| Download original | For a Live item, a two-file ZIP with the still and clip named alike (`media-<ulid>.jpg` + `media-<ulid>.MOV`, or the owner's own file name), so Photos imports them as a Live Photo again. It goes through the same checks as the bulk ZIP, including the Event download policy. |
| Bulk ZIP | Includes both files of each Live item. |

Public links show only the still by default, including all existing links.
Only the uploader can enable clip playback when creating a new gallery
link. The reviewed clip can include audio, even though playback starts muted.
The link checks access on each playlist and segment request. It never offers
the original movie for download.

## In the browser

- **Upload dialog:** when a selection holds both a still and a movie, the
  dialog pairs them (`pairLivePhotos`, which reads only file headers) before
  queueing. A pair shows as one row with a LIVE mark. Upload is disabled while
  pairing runs. The still uploads first, then the clip goes to
  `live_upload_url` as `video/quicktime`, and one completion settles both.
  The help text recommends Photos on a Mac → File → Export → Export
  Unmodified Original, which writes each pair with the same base name.
- **Event tiles:** a LIVE badge, beside the versions badge.
- **Viewer** (`LivePhotoView`):
  - the still shows with a LIVE button, and the clip plays muted over it,
    without controls, then returns to the still;
  - a mouse hover plays the clip, unless the viewer prefers reduced motion;
  - a touch press-and-hold plays it, with the iOS long-press callout off;
  - the button plays it once from any input;
  - while the clip is being prepared, or after it fails to play, the button
    is disabled and the still stays.
- **Review queue:** a HEIC Live Photo keeps its independent original check,
  wrapped in the same Live playback. A press on that surface's own controls
  never counts as press-and-hold.
- **Refresh:** the Event viewer keeps refreshing a shared Live Photo until its
  clip can play.
- **Download label:** "Download original (photo and Live video)".
- **Library:** the item page plays the clip through the saved item's own
  Library route. Each request checks Library access, including after the
  original leaves the gallery. Downloads include both files when allowed.
