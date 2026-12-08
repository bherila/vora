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
- the identifiers that are present all agree: the one the client claimed, the clip's, and the still's.

A refused clip is deleted, and the item completes as a plain photo. A kept
clip's original gets a transcode exclusion marker when
`MEDIA_TRANSCODE_EXCLUDE_PREFIX` is set, so the transcoder skips it.

## Review and playback

- **Before review:** while the item awaits review, the clip gets its own
  reviewed copy (`live_reviewed_object_key`), from `PrepareVideoForReview` and
  `media:prepare-videos-for-review`. The transcoder encodes that copy like any
  reviewed video. The still is copied on approval, as photos are.
- **Approval** publishes the clip copy the reviewer played. **Rejection**
  deletes it and clears `live_hls_content_id`.
- **Playback:** `HlsService::ensureLiveResolved` looks up the mapping of the
  clip's reviewed key, with the same stale-write guard as
  `ensureResolved`. `GET /api/media/{media}/live/{path}` proxies the rendition
  exactly like `media.hls`.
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

Public share links serve only the still.
