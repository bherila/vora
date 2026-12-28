# Rebuilding thumbnails

Two derivatives are made in the uploader's browser
(`resources/js/media/imageProcessing.ts`), and both can be rebuilt here:

- the **thumbnail**, a JPEG at most 480 pixels on its longest edge, quality
  0.78, for grids and listings;
- the **display copy** of a photo, a JPEG at most 2048 pixels, quality 0.82,
  which viewers load instead of the original (see
  [Display copies](storage-and-buckets.md#display-copies)). A HEIC/HEIF
  photo's display copy is its JPEG preview (`resources/js/media/heifPhoto.ts`,
  see [HEIC/HEIF photos](storage-and-buckets.md#heicheif-photos)), and its
  thumbnail is made from that preview.

Both were best-effort at upload, so some media has none, and some has a key
whose object is gone, empty or too large. Photos uploaded before display copies
existed have none, and HEIC photos uploaded then have a display copy (their old
preview) but no thumbnail. The admin page and command below find those and
rebuild them in an administrator's browser with the same code.

## Finding them: `media:thumbnails:check`

```bash
php artisan media:thumbnails:check                 # first 5000 media, by reason
php artisan media:thumbnails:check --type=photo --limit=20000
php artisan media:thumbnails:check --after=123456  # resume where it stopped
php artisan media:thumbnails:check --json
php artisan media:thumbnails:check --kind=display  # display copies instead
```

Read-only: it writes nothing to the database or storage. It examines at most
`--limit` rows (capped at 100,000) in id order and prints `--after=<id>` to
resume when it stops early. Each stored key costs one HEAD, two when the object
is absent (to tell a missing object from a storage error). Rows storage did not
answer for are counted as unchecked, never as missing. Run it before and after a
rebuild pass. `--kind` is `thumbnail` (the default) or `display`; the JSON
output names it.

| Reason | Meaning |
| --- | --- |
| `missing` | No thumbnail recorded, or no display copy for a photo that should have one |
| `preview_missing` | `--kind=display`: a HEIC/HEIF photo with no display preview, or whose preview object is gone |
| `object_missing` | A key is recorded (working or reviewed) but its object is not in storage |
| `empty` | The object is empty |
| `oversized` | The object is larger than `media.thumbnail.max_bytes` or `media.display.max_bytes` (5 MiB each) |
| `reviewed_copy_missing` | Approved media with no immutable reviewed copy of the derivative: it is served from the uploader-writable key (rows approved before reviewed copies existed) |

A photo should have a display copy when it is HEIC/HEIF, or when it is not a GIF
and is at least 1 MiB or known to be larger than 2048 pixels on its longest
edge. The scan does not read originals, so it can list a large animated
WebP or AVIF as missing one; the browser refuses to rebuild it, because a
still JPEG would replace the animation. A photo without one that should not
is listed only when a stale key needs attention, and reads as *not needed*;
videos never have one (*not applicable*).

Rejected media and unfinished uploads are never counted. Legacy keys with the
uploader's id in them (`uploads/thumbnails/<user-id>/...`) are not a reason:
they work, and [`media:rekey-opaque`](storage-and-buckets.md#re-keying-legacy-images)
moves them. Undersized thumbnails are not detected: that would mean downloading
every thumbnail.

## Rebuilding them: the Photos tab of Media processing

Admin-only, like every other admin page (the `admin-only` ability):
`/admin/media/processing?tab=photos` ([Media processing](media-processing.md)).
It lists the photos that lack a copy by the database alone, 50 at a time
(`GET /api/admin/media/processing/photos`). A copy that is recorded but not in
storage can only be found by looking there:

- **Check all photos** scans thumbnails and then display copies, 100 photos a
  request (`GET /api/admin/media/thumbnails/scan`, a cursor and at most 200 rows
  a call), and adds what it finds to the list. It stops once it has found 200, so
  that the list stays bounded: convert those and check again. A check starts from
  the beginning each time.
- **Convert all** makes every missing copy of every listed photo, two photos at a
  time, and goes on with the next page until the end. Converted photos leave the
  list; one that failed stays, with the reason. It keeps at most 200 rows on the
  page, and its progress counts every photo.
- **Stop** ends either at once: no request is made after it, and what was not
  converted stays on the list.

Videos with a missing poster are not listed there, because a browser can't
rebuild those (below); `media:thumbnails:check` counts them.

Scan requests start at least 2.5 seconds apart, so a long run stays under the
scan limiter (30 a minute). Every request (scan,
start, source, upload signing, storage PUT, complete) is retried up to three
times on 429, 502, 503 or 504, or when no answer arrived, waiting as long as
`Retry-After` says (seconds or a date) or backing off exponentially with jitter,
never more than 30 seconds at a time; the storage PUT is also retried on 500.
`409` and `422` refusals are never retried: their message is the item's error.
Retrying **complete** is safe because a completed rebuild answers success again
and two at once are serialised under the rebuild's lock; if an attempt got no
answer and the retry finds the rebuild closed, the item says the outcome is
unknown and to scan again.

Each rebuild, all admin-only and each with its own named limiter
(`App\Support\RateLimits::ADMIN_DERIVATIVE_PER_MINUTE`):

1. **Start** (`POST /api/admin/media/{id}/derivative-rebuilds`, `kind=thumbnail`
   or `kind=display`)
   checks the item may be rebuilt and records a `media_derivative_rebuilds` row:
   a new key, the source key, and the derivative keys and review state it was
   started against.
2. **Source** (`GET /api/admin/media/derivative-rebuilds/{rebuild}/source`)
   streams the original through the app, `private, no-store`, as an attachment.
   Same-origin, so it works whatever the bucket's CORS rules and never taints a
   canvas. Approved media is read from its **reviewed original**, the bytes that
   were approved, not the original upload key a stale upload URL could have
   overwritten. It answers `409` once the item moved on.
3. The browser builds the JPEG with the method the server named:
   `photo_thumbnail` (`generatePhotoThumbnail()`), `photo_display`
   (`generatePhotoDisplay()`), `heif_preview` (the HEIC preview code) or
   `heif_thumbnail` (a thumbnail of that preview). It never computes a
   perceptual hash: `pdq_hash` and `perceptual_hash` describe the original and
   are never changed.
4. **Upload** (`POST .../upload` with the JPEG's exact `size`) signs a PUT bound
   to that length and `image/jpeg`, for the rebuild's own key.
5. **Complete** (`POST .../complete`) reads the object back (at most the limit
   plus one byte) and refuses it unless it is a JPEG of the signed size, within
   the kind's size limit, and at most 480 pixels on its longest edge for a
   thumbnail or 2048 for a display copy. A display rebuild also records the
   copy's dimensions. Then, under the media row's lock, it swaps the keys only
   if the media still has the derivative keys, source and review state the
   rebuild started from. It writes a `media_derivative_rebuilt` entry to the
   admin audit log (`/admin/audit-log`) in the same transaction, and deletes the
   replaced objects after the commit.

### Keys

Every rebuild writes a **new** key:
`<MEDIA_KEY_PREFIX>/thumbnails/<ulid>-<rebuild>.jpg`, and for approved media
`<MEDIA_KEY_PREFIX>/reviewed-thumbnails/<ulid>-<rebuild>.jpg`; display copies use
`displays/` and `reviewed-displays/` the same way. Reusing the old
key would keep showing the bad image: the asset route signs the same URL for the
same key within a time bucket, and browsers keep a redirect for
`MEDIA_DIRECT_ASSET_REDIRECT_MAX_AGE` and the image for the URL's lifetime. A new
key changes the presigned URL and the streamed ETag. The keys carry only the
media ULID, so they may be redirected to, and `MediaObjectKeys::opaqueEquivalent`
still recognises them.

### Review state

- **Approved:** the working derivative is replaced, and the server copies the
  verified object to a new reviewed key (server-side, like approval does), reads
  the copy back and checks it is the same bytes. No signed URL can write the
  reviewed copy, and it is what visitors see.
- **Pending review:** only the working derivative is replaced; no reviewed copy is
  made. Approval copies it later, as for any upload. The item's review version
  changes, so an approval sent from a review page loaded before the rebuild is
  refused as stale: reload it.
- **Rejected:** never rebuilt, never listed.
- A pending item that already has a reviewed copy (made for review) is not
  rebuilt: approval publishes that copy as it is.

A rebuild never publishes anything: it does not change review state, and an
item reviewed, deleted, re-uploaded or rebuilt by someone else between start and
completion is refused with `409` and its upload deleted.

### Videos

Video posters are found by the scan but not rebuilt (`needs_transcoder`). Videos have no
display copy. Building a poster
in the browser means decoding and seeking the video, and that is not reliable
here: originals are often HEVC or ProRes `.mov` files a browser cannot decode,
the app's streamed originals do not answer `Range` requests (a `.mov` with its
index at the end cannot be seeked without them), streaming whole originals
through PHP is too heavy, and HLS segments are on presigned storage URLs, which
taint a canvas unless the bucket's CORS allows the app. Posters should come from
the transcoder's frames instead. A **poster the owner chose from a moment**
(`posters/...`) is never replaced or deleted, whatever its state
(`chosen_poster`).

### Cleanup

A refused completion deletes the object it uploaded and any reviewed copy it
made. A rebuild never completed (the tab closed, **Stop** after the upload) is
closed by the hourly `media:prune-orphans` once it is older than its `--hours`
(24 by default), and its object deleted. Replaced objects are deleted right after
the swap, unless another media row refers to them. The image-hashing worker's
`image-mappings/` entry for a replaced thumbnail is left behind, as for other
deleted thumbnails.

### What is trusted

The server checks that the rebuilt file is a JPEG of the right size and
dimensions; it cannot check that it shows the original. That rests on the
administrator's browser running this code, as uploads rest on the uploader's
(see [SECURITY.md](../../SECURITY.md)). The upload duplicate policy does not
apply: a rebuild adds no media and replaces a derivative of an existing row, so
it is listed as exempt in `UploadSurfaceCensusTest` ([invariants](invariants.md)).

## Adding a derivative kind

`App\Enums\MediaDerivativeKind` holds everything the scan, rebuild and checks
need for a kind: its disk, size limit, media columns, keys, longest edge and how
the browser builds it. A new kind is a new case with its own columns, a
`browserMethod`, and a matching builder in
`resources/js/admin/thumbnails/rebuildOne.ts`. `Display` is the second case:
it added its columns and a migration, `expects()` (which media should have
one), and the `photo_display` builder; the routes, scanner, check command and
admin page take `kind` as given.
