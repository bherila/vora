# Media: storage and buckets

Media is stored in Cloudflare R2 (S3-compatible). The app uses three logical
buckets, each mapped to a filesystem disk in `config/filesystems.php`. **Bucket
names and credentials are configured only via environment variables** — never
hard-code them.

## Bucket roles

| Role | Disk | Written by | Read by | Env prefix |
| --- | --- | --- | --- | --- |
| Video source | `s3` | the app (uploads) | the transcoder (read-only) | `AWS_*` |
| Photo store | `photos` | the app (uploads) | the app (signed views); the image-hashing worker (read-only) | `PHOTOS_*` |
| HLS output | `hls` | the transcoder; the image-hashing worker (`image-mappings/`) | the app (read; deletes only PDQ image mappings) | `HLS_*` |

Photos live in their own bucket so the video transcoder never wastes work
scanning images it would ignore.

### Photo hashes need their own worker

Photo PDQ hashes, and with them every photo near-duplicate flag, come from the
s3-hls-transcoder project's `imagehasher`, a separate process from the video
transcoder. Each deployment needs one bucket pair for its own photos:

- source: this site's `PHOTOS_BUCKET`, with `SOURCE_PREFIX` set to
  `MEDIA_KEY_PREFIX` plus a trailing `/` (for example `uploads/`);
- destination: the bucket `MEDIA_PDQ_DISK` reads, which is the HLS output bucket
  (`HLS_BUCKET`) unless overridden.

A hasher serving another site's photo bucket does nothing for this one. Without
a pair, no photo is ever hashed: `media:resolve-derived` keeps checking, and
after 24 hours it reports each photo as a stuck `photo hash` lookup. The
thumbnails, kept in the same bucket by default, get hashed as well, which costs a little
work and has no other effect.

### Solid photo borders

Screenshots of letterboxed video and scans on a mat carry a flat-colour border.
The same `imagehasher` measures the picture inside such a border and records it
as `border` in the photo's `image-mappings/` file. This is on by default in the
worker (`IMAGE_BORDER_DETECTION=false` turns it off) and needs ImageMagick,
which its Docker image includes; without it, the worker turns detection off and
logs a warning. It also measures photos it hashed earlier, as its sweep reaches
them, downloading each once more. The image itself is never changed, and the
app ignores the measurement unless `MEDIA_PHOTO_BORDERS` says otherwise.

`MEDIA_PHOTO_BORDERS` controls what the app does with it:

- `off` (default): borders are not read, and stored ones are not shown.
- `detect`: borders are read into `media.photo_border` (fractions of the
  upright image) when the hash is resolved, or by `media:resolve-derived` at
  most hourly for photos hashed earlier. Admin review shows a preview of the
  photo without its border; nobody else sees a change.
- `on`: as `detect`, and photos are shown without their border in media
  grids (profiles, Explore, an owner's own media, Events) and on photo pages,
  in post previews, the Library and share links (`display_crop` in their
  payloads), in favorites lists and a profile's Latest strip (`display_crop`
  on each card), in the Event photo-version chooser (its versions are full
  media payloads), and in avatars of users and personas wherever they appear
  (`avatar_crop` beside `avatar_url`, from `UserPresenter::avatar()` /
  `picture()`; `avatarCrop` in the navbar's identities and account menu). The
  image file is never changed: the page clips it
  (`resources/js/media/CroppedImage.tsx`), 0.5% inside each bordered edge so
  no border line shows; avatars fill their circle (`fit="cover"`). Admin
  pages keep showing the whole image, with the cropped preview beside it in
  review: admin payloads carry no crop.

A photo the worker has not measured yet stays as it is, and a border that never
appears is not reported as stuck. Roll out with `detect`, check the previews in
admin review, then switch to `on`.

A wrong crop can be overruled per photo: **Show the whole image** in admin
review (`PUT /api/admin/media/{id}/photo-border` with `show_whole`) records who
chose it and when (`photo_border_ignored_at`, `photo_border_ignored_by_user_id`)
and shows that photo whole everywhere; **Crop the border** undoes it. The
measured border is kept, so review still shows what was detected.

The **borders** filter in admin review lists every photo with a solid border
that is not rejected, the boldest crop first, since those are the likeliest to
be wrong. It is sorted by `media.photo_border_kept`, the share of the image the
crop keeps, which is stored with the border. It lists nothing while
`MEDIA_PHOTO_BORDERS` is `off`. **Show selected whole** and **Crop selected
borders** apply the per-photo choice to every selected photo at once, through
the same endpoint.

`php artisan media:border-report` (read-only; `--json`, `--samples=N`) shows
where the rollout stands: photos hashed, borders measured and not yet measured,
with and without a border, those the worker could not measure, those shown
whole by an admin, and the most-cropped photos with links, which are the ones
to check first. Rejected photos are left out, since their borders are never read.

The worker also PDQ-hashes the picture inside a border (`border.pdqHash`), and
the app keeps it in `media.border_pdq_hash`. Duplicate checks, both the owner's
near-duplicate flag and the admin cross-account matches, compare every pair of
a photo's own hash and its picture hash (`Media::pdqHashes()`). As a result, a
screenshot of a photo matches the photo itself, and the same picture on two
different mats matches too.

A border read before the worker hashed its picture is marked
`border_pdq_pending`. The hourly `media:resolve-derived` run reads it again
until the hash arrives. The worker's sweep adds the hash to such images once.
A picture the worker could not hash (`border.pdqError`) is not read again.
When a picture hash arrives after the photo's own hash, the owner's duplicate
check runs again. The border report counts both states. Like the border
itself, the picture hash is read only while `MEDIA_PHOTO_BORDERS` is not `off`.

## Existing-installation schema compatibility

Upload records need nullable `media.multipart_expected_size_bytes` and
`media.multipart_max_part_number` columns. They were originally added by editing
a migration that existing installations could already have run. The additive
`2026_12_03_224023_repair_media_multipart_size_columns` migration repairs missing
columns without changing existing rows or metadata; it also accepts fresh or
partially repaired schemas. Its rollback keeps the columns because the original
migration can already own them.

Storage multipart identifiers are opaque and can exceed 255 characters. The
`2026_12_04_033624_widen_media_multipart_upload_identifier` migration widens their
column to nullable text, preserving existing sessions. The parts, completion and
abort APIs retain their 1,024-character input bound. Verify multipart initialization,
part signing and completion against the actual storage provider as well as direct
uploads: a small direct-upload smoke test does not exercise this path.

A clean `migrate:status` alone cannot prove a deployed schema matches code. After
upgrading an older installation, verify these two columns exist and a synthetic
upload can create its pending record and signed upload URL. Run the repair
through the installation's normal reviewed deployment pipeline.

## Environment variables

Each disk takes the standard S3 settings. The `PHOTOS_*` and `HLS_*` values fall
back to the `AWS_*` account/endpoint when omitted, so a single R2 account can
host all three buckets while still letting you scope separate tokens.

```
AWS_ACCESS_KEY_ID=          AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=auto     AWS_BUCKET=
AWS_ENDPOINT=               AWS_USE_PATH_STYLE_ENDPOINT=true

PHOTOS_ACCESS_KEY_ID=       PHOTOS_SECRET_ACCESS_KEY=
PHOTOS_REGION=              PHOTOS_BUCKET=
PHOTOS_ENDPOINT=            PHOTOS_USE_PATH_STYLE_ENDPOINT=

HLS_ACCESS_KEY_ID=          HLS_SECRET_ACCESS_KEY=
HLS_REGION=                 HLS_BUCKET=
HLS_ENDPOINT=               HLS_USE_PATH_STYLE_ENDPOINT=
```

See `.env.example` for the full annotated list. Credentials should be scoped to
the minimum needed: the app's token needs write to the video-source and photo
buckets and read on the HLS bucket; the transcoder's token needs read on the
video source and read/write on the HLS bucket.

## Object keys

Keys are built by `App\Services\Media\MediaObjectKeys`. The prefix defaults to
`uploads` (`MEDIA_KEY_PREFIX`); `<ulid>` is the media row's public identifier
(also used in share links), so keys are unguessable and don't leak sequential
ids.

| Object | Key |
| --- | --- |
| Photo original | `<MEDIA_KEY_PREFIX>/<ulid>.<ext>` |
| Video original | `<MEDIA_KEY_PREFIX>/<user-id>/<ulid>.<ext>` |
| Thumbnail or poster (any type) | `<MEDIA_KEY_PREFIX>/thumbnails/<ulid>.jpg` |
| Photo display copy | `<MEDIA_KEY_PREFIX>/displays/<ulid>.jpg` |
| Approved photo copy | `<MEDIA_KEY_PREFIX>/reviewed/<ulid>.<ext>` |
| Approved video copy | `<MEDIA_KEY_PREFIX>/reviewed/<user-id>/<ulid>.<ext>`, or `<MEDIA_REVIEWED_KEY_PREFIX>/<user-id>/<ulid>.<ext>` |
| Approved thumbnail copy | `<MEDIA_KEY_PREFIX>/reviewed-thumbnails/<ulid>.jpg` |
| Approved display copy | `<MEDIA_KEY_PREFIX>/reviewed-displays/<ulid>.jpg` |
| Poster chosen from a video moment | `posters/<video-ulid>-<unique>.jpg` (and `-reviewed.jpg`) |
| Thumbnail rebuilt by an admin | `<MEDIA_KEY_PREFIX>/thumbnails/<ulid>-<rebuild>.jpg`, reviewed copy `<MEDIA_KEY_PREFIX>/reviewed-thumbnails/<ulid>-<rebuild>.jpg` |
| Display copy rebuilt by an admin | `<MEDIA_KEY_PREFIX>/displays/<ulid>-<rebuild>.jpg`, reviewed copy `<MEDIA_KEY_PREFIX>/reviewed-displays/<ulid>-<rebuild>.jpg` |

**Image and thumbnail keys are opaque.** Personas are pseudonymous, so nothing
that can reach a browser may link an image to an account's numeric id. Photo,
thumbnail, display-copy and poster keys carry only the media ULID, which lets the asset
routes send a viewer to a presigned storage URL for them (see
[Caching of protected images](#caching-of-protected-images)).
`MediaObjectKeys::exposesUserId()` treats any all-digit path segment as a user
id; such keys are only ever streamed through the app.

**Video source keys keep `<user-id>/`.** The transcoder scans the video source
bucket and keys its `mappings/<object-key>.json` (and with them the content id,
frame requests and rejected-video markers) by the source key, so renaming a
video would orphan its stream. A video original is owner/admin-only and always
streamed, never redirected to.

Keys made before this rule (`<prefix>/<user-id>/<ulid>.<ext>`,
`<prefix>/thumbnails/<user-id>/<ulid>.jpg`, `posters/<user-id>/...`) keep
working, because every reader uses the key stored on the row, and are only
ever streamed through the app. `media:rekey-opaque` moves them; see
[Re-keying legacy images](#re-keying-legacy-images).

`<ext>` comes from the validated MIME type (`jpg`, `png`, `webp`, `gif`, `avif`,
`heic`, `heif`, `mp4`, `mov`, `webm`, `mkv`), never from the uploaded file's
name, which is kept in `original_filename` for downloads. The transcoder and the
image-hashing worker only scan keys with an extension they recognise, so a key
named after a file such as `photo.jfif` or `pic.jpg_large` would never get a
stream or a PDQ hash, and nothing would report an error. Uploads made before
this rule may still carry the filename's extension. Opaque photo keys stay
under `<MEDIA_KEY_PREFIX>/`, so the image-hashing worker's `SOURCE_PREFIX`
still covers them.

When an admin approves media, the app copies the reviewed source object, its
thumbnail and its display copy to the "approved copy" keys above.
`MEDIA_REVIEWED_KEY_PREFIX` optionally overrides the directory for **approved
videos only**. For an existing bucket whose transcoder scans `videos/`, set
`MEDIA_KEY_PREFIX=uploads` and `MEDIA_REVIEWED_KEY_PREFIX=videos/reviewed`. This
keeps unfinished uploads and photos outside the scan prefix while allowing the
existing source/HLS bucket pair to handle approved new videos. Without an
override, reviewed video paths retain the default shown above. Existing media
keys are stored on their rows and are not moved by changing these settings.

Approved playback and public/discovery URLs use these reviewed copies. The
original upload keys remain client-overwritable until their presigned URLs
expire, so they are never the trust anchor after review.

### Photo storage after approval

Individual and bulk approvals initially retain both originals. The uploader's
PUT link can still write to the first key. After it expires, the optional
hourly sweep can make the immutable reviewed file serve both roles. A later
rejection clears the review reference and keeps the full-resolution file for
the owner. Quota and download permissions stay the same.

1. Leave `MEDIA_CONSOLIDATE_APPROVED=false` during the pilot. Keep
   `MEDIA_DEDUPLICATE_ORIGINALS` off. Cross-account deduplication is a
   separate storage strategy and skips consolidated originals.
2. Run `php artisan media:consolidate-approved --dry-run --limit=100`.
   This streams both files, so allow for storage reads and transfer. Use
   `--after-id=N` with the reported `last_id` until `scanned=0`. The default
   is a dry run of 30 candidates. Each call checks at most 100.
3. Investigate failures before proceeding. Run
   `php artisan media:consolidate-approved --apply --limit=1` to pilot one
   photo. Verify the owner's download, approved playback, both references and
   retirement of the old upload. Applying permanently releases redundant files.
4. Set `MEDIA_CONSOLIDATE_APPROVED=true` and refresh cached configuration to
   process up to 30 photos hourly, including older approvals. Set it back to
   false and refresh configuration to stop future batches. Already queued
   deletions continue.

The sweep checks ready approved stills with distinct objects. It excludes
videos, Live Photos and derivatives. It verifies exact sizes and SHA-256 from
storage, then rechecks the approval, both references and upload expiry under
lock. A missing or mismatched file stays in place. Other references, retained
Saves on separate rows, open rebuilds and legacy rekey holds prevent release.
Unresolved items from an apply pass wait 24 hours before another attempt.
The byte total estimates eligible storage, including releases still waiting
for storage confirmation. The scheduler runs `media:retry-object-deletes`
every minute. See [Stored objects and deletion](invariants.md#stored-objects-and-deletion).

### Re-keying legacy images

`php artisan media:rekey-opaque` moves the objects of existing rows to the
opaque keys above. It is a dry run unless `--apply` is given, and it prints
counts and media ULIDs only, never storage keys.

1. **Rekey pass.** For every ready row it takes the photo original and reviewed
   copy and display copies, and the thumbnail and reviewed thumbnail of photos
   *and* videos,
   whose key has an all-digit segment, and copies each object server-side
   (`CopyObject`, same bucket) to the same key with the user-id directory
   removed. It checks the copy's size and storage ETag against the source
   (size only for a multipart source), then switches the row's columns in one
   transaction that re-reads them under a lock, and records each move in
   `media_key_moves`. A copy that already exists with the same bytes is reused,
   so an interrupted run can simply be repeated; one with different bytes, a
   missing source or a failed check leaves the row untouched and makes the
   command exit non-zero. Rows created in the last
   `MEDIA_UPLOAD_URL_TTL` + 5 minutes, unfinished uploads, and keys whose file
   name is not the row's ULID are skipped. `--limit=N` switches at most `N`
   rows. Old objects are never deleted by this pass.
2. **Delete pass** (`--delete-old`, again a dry run unless `--apply`). For each
   recorded move it deletes the legacy object only when no media row references
   it any more, the opaque copy its row uses exists, and the move is older than
   `--min-age` hours (default 24: owner pages rendered before the switch hold
   signed URLs for the old key for up to `MEDIA_VIEW_URL_TTL`). It also deletes
   the image-hashing worker's `image-mappings/<old key>.json`, which would
   otherwise be orphaned.

```bash
php artisan media:rekey-opaque                 # report what would move
php artisan media:rekey-opaque --apply         # copy, verify, switch rows
php artisan media:rekey-opaque --delete-old    # a day later: report what would be deleted
php artisan media:rekey-opaque --delete-old --apply
```

What re-keying touches beyond the asset routes:

- **Video sources and the transcoder** are untouched: their keys, mappings,
  content ids, frame requests and exclusion markers stay as they are.
- **PDQ hashes** already cached on a row are kept. A photo still waiting for
  its hash is looked up at its new key, which is under the hasher's
  `SOURCE_PREFIX`, so the worker hashes it there.
- **Admin review**: `Media::reviewVersion()` hashes the keys, so an approval
  sent from a review page loaded before a switch is refused as stale; reload
  the page.
- **ZIP downloads** prepared before a switch abort at that entry when streamed,
  like any other change to a selected item; prepare the archive again.

## Display copies

Viewers never load a photo's original. Each photo has up to three images:

| Image | Size | Column (reviewed copy) | Used by |
| --- | --- | --- | --- |
| Thumbnail | at most 480 px on the longest edge | `thumbnail_key` (`reviewed_thumbnail_key`) | grid tiles and listings |
| Display copy | at most 2048 px on the longest edge, at most 5 MiB (`media.display.max_bytes`) | `display_key` (`reviewed_display_key`) | the photo viewer, its neighbour prefetch, share-link images |
| Original | as uploaded | `object_key` (`reviewed_object_key`) | downloads only |

The browser makes the display copy at upload, from the same decode as the
thumbnail, as a JPEG at quality 0.82; transparent areas become white. A photo
no larger than 2048 px on its longest edge and under 1 MiB gets none: it is
already the right size, and viewers show the original. GIFs and animated WebP
or AVIF photos never get one, to keep their animation. Videos are out of
scope; their viewer streams HLS.
`display_width` and `display_height` record the copy's dimensions once it has
landed.

The display copy is best-effort, as thumbnails are, except for HEIC/HEIF
photos, where it is the required JPEG preview (see
[HEIC/HEIF photos](#heicheif-photos)). The upload request declares it with
`has_display` and `display_size`, and the reservation answers with
`display_upload_url` and `display_upload_headers`, a PUT bound to
`image/jpeg` and that exact length. At completion the server reads at most
`media.display.max_bytes` of the landed object and keeps it only if it is a
JPEG within 2048 px; otherwise it deletes it and the photo is shown from its
original. Event, Library and gallery uploads all send one; profile and persona
pictures, which are already small, do not. `php artisan events:import-photos`
makes one with GD for the same photos.

The `display` variant of the asset routes serves it
(`/api/media/by-ulid/{ulid}/asset/display`,
`/api/library/items/{ulid}/assets/display`). Presenters put it in `url`
whenever a photo has one; without one, `url` is the original, or for a HEIC
photo or a viewer who may not download the original, the thumbnail.
`MediaAssetResponder::displayVariant()` makes that choice for every surface.
Approved media serves the reviewed copy (`Media::playbackDisplayKey()`), and
`Media::reviewVersion()` includes the display key, so an approval sent from a
review page that predates a new display copy is refused as stale. Admin review
shows the display copy beside the original: it is what viewers see, so a copy
that does not match its original must be rejected there. Cleanup, pruning,
re-keying and final-reference deletion treat both display columns like the
thumbnail columns.

Photos uploaded before display copies existed have none and keep showing their
original until an administrator builds one (below). The migration that added
the columns moved each HEIC photo's existing 2048 px preview from the
thumbnail slot to the display slot, so those photos need a 480 px thumbnail
built.

## Missing or bad thumbnails

`php artisan media:thumbnails:check` (read-only) counts media whose thumbnail
is missing, gone, empty, oversized or has no reviewed copy;
`--kind=display` checks display copies instead (only photos that should have
one: HEIC, or larger than 2048 px or 1 MiB, and not a GIF). The **Photos** tab of
**Media processing** (`/admin/media/processing?tab=photos`) rebuilds either kind
in the administrator's browser, with a new key each time. See
[Rebuilding thumbnails](thumbnail-rebuild.md).

## Selected saves and downloads

Event galleries and Library shared items support saving a current-page selection
privately. Up to 100 selected references are checked and saved in one transaction;
quota or access failure rolls back the entire operation. Saved files are not
copied and retain the existing independent-reference retention rules.

ZIP downloads accept up to 50 selected files and 2 GiB of actual object bytes.
Larger videos remain available through individual Download actions, including
retained Library files. Preparing an archive checks every selected item's normal
access and original-object read permission, then returns a session/account-bound,
single-use ticket lasting five minutes. Downloading rechecks the entire selection
before response output and each entry before reading it. A later revocation or
storage failure aborts the ZIP instead of skipping files or appending an error
page. Files already delivered while authorized cannot be recalled.

The browser's download manager receives the archive directly; JavaScript never
buffers it as a Blob. Server reads and output chunks are capped at 64 KiB, with
S3 `stream_reads=true` ensuring the SDK does not buffer whole originals first.
ZipStream uses STORE, single-pass headers and ZIP64; PHP still reserves its fixed
16 MiB internal read buffer. A 50 MiB synthetic-file regression checks less than
24 MiB of additional peak memory and bounded reads/output. Archive metadata is
bounded by the 50-entry limit, and only one source stream is held open at a time.

ZIP preparation is throttled to five requests per minute. A per-account cache
lock rejects parallel ZIP streams, with a one-hour lease; streaming checks a
30-minute deadline between entries/output chunks and sets a 30-second network
read timeout where supported. Blocking HTTP backpressure remains subject to the
web server's own timeouts. The lock is released on completion/interruption and
at request termination. Source filenames stay private: other users' files use
opaque media ULIDs with accurate MIME extensions, while an uploader's own ZIP
entries retain sanitized camera filenames in distinct per-media directories.

## Signed URLs

Owner/admin image views use stable signed storage URLs where allowed. Approved
visitor images and private Library images with opaque keys use the same direct
storage URL as their authorized asset route would issue, avoiding a PHP request
per image. Their payload also supplies an app-route fallback. Other images keep
the authorized application route and are streamed, so legacy uploader
identifiers stay private (see
[Caching of protected images](#caching-of-protected-images)). `FileStorageService` issues:

- **Presigned PUT URLs** for direct browser uploads (`getSignedUploadUrl`).
- **Presigned multipart part URLs** for large resumable video uploads.
- **Signed inline view URLs** for displaying photos, uploader/admin source
  video access, and HLS segments (`getSignedViewUrl`).
- **Signed download URLs** for admin original photo/video review/download
  (`getSignedDownloadUrl`). Video playback uses the HLS proxy; explicit Event
  and Library downloads separately enforce their original-file access rules.

Their lifetimes are `MEDIA_UPLOAD_URL_TTL` and `MEDIA_VIEW_URL_TTL` minutes.
Owner/admin photo originals and JPEG previews are signed at the start of a
600-second bucket, shortened to at most half `MEDIA_VIEW_URL_TTL`. Their URLs
are identical within a bucket, still have at least half their lifetime left at
its end, and request `Cache-Control: private, max-age=<URL lifetime>` from
storage. Download URLs and original video URLs keep per-request signing.

### Caching of protected images

The app's image routes (`/api/media/by-ulid/{ulid}/asset/{variant}` and the
Library's `/api/library/items/{ulid}/assets/{variant}`) share
`MediaAssetResponder`. Every request, including a revalidation, runs the
route's authorization first (MediaPolicy and the MediaView restriction, or
Library access).

| Response | When | `Cache-Control` | Validator |
| --- | --- | --- | --- |
| `302` to a presigned GET | Image (thumbnail, display copy, or a photo's original) of **approved** media whose key is opaque, on a disk that can presign | `private, max-age=MEDIA_DIRECT_ASSET_REDIRECT_MAX_AGE` (default 300 s) | none |
| `200`, streamed | Any other image of approved media (a legacy key, or a disk that cannot presign) | `private, max-age=MEDIA_ASSET_CACHE_MAX_AGE` (default 300 s) | strong `ETag` |
| `200`, streamed | Pending or rejected media, video originals | `private, no-store` | none |

**Direct serving.** A redirect takes PHP out of the byte path: the browser
fetches the image from storage. The rule is that only an opaque key (see
[Object keys](#object-keys)) may be redirected to, because the URL shows the
key; `MediaObjectKeys::exposesUserId()` decides. The URL is signed as of the
start of a `MEDIA_DIRECT_ASSET_URL_BUCKET`-second bucket (default 600) with the
SigV4 presigner's `start_time` option, so every request in that bucket gets the
identical URL and the browser reuses the image it already cached for it. It is
valid for `MEDIA_DIRECT_ASSET_URL_TTL` seconds (default 1200) from the bucket
start, and storage is asked to answer with the media's Content-Type,
`Content-Disposition: inline` and `Cache-Control: private, max-age=<URL lifetime>`.
The bucket is clamped to at most half the lifetime and the redirect's max-age to
the lifetime minus the bucket, so a URL is always handed out with at least half
its life left and a cached redirect never points at an expired URL.

Authorized media listings (Explore, account/persona galleries, Events and saved
Library items) put that presigned URL directly in `url`/`thumbnail_url`. Only
ready, approved images with opaque keys on a presigning disk qualify, and
`MEDIA_DIRECT_ASSETS=false` keeps application routes. Image URLs are computed
locally; they are never persisted and listing construction reads no object
bytes. Video originals remain absent from visitor listings.

Event originals stay on the application route. A thumbnail or display copy can
go direct only when the listing knows the Event is open to all attendees. For
selected attendees the application rechecks access on each preview request and
sends `private, no-store`.

`url_fallback` and `thumbnail_url_fallback` are the corresponding authorized
application routes when a direct URL is emitted, otherwise null. Library
fallbacks use the Library item and its access checks, preserving retained-media
access independently of the uploader. `ProtectedImage` uses storage first; if
a long-open tab's URL expires, it requests the supplied same-origin fallback
once. The route rechecks access and either issues a fresh redirect or refuses
the image. Failure of that retry never loops. Cropped images use this same
component. A newly issued primary URL starts a new one-shot attempt.
`MEDIA_DIRECT_ASSETS=false` streams everything again. The images load from the
storage origin, which the CSP already allows in `img-src` (see [CSP](#csp)).

The `ETag` is an HMAC (keyed with the app key) of the disk, storage key, size,
last-modified time and storage ETag, read with one HEAD. Because it is keyed, it
cannot be used to confirm a guess about a legacy key's user-id segment. A
matching `If-None-Match` gets a `304` without reading the object, but only after
authorization passed; a viewer who lost access gets the same `404`/`403` as
before.

**Revocation and cache windows.** A fresh listing or fallback request always
checks current authorization and refuses removed, rejected, unshared or
restricted content as before. A direct URL already issued by a listing is a
bearer capability: storage can still serve it until `MEDIA_DIRECT_ASSET_URL_TTL`
seconds after its bucket's signing time (20 minutes at the defaults; a newly
emitted URL has 10–20 minutes left). This is the direct-listing revocation bound,
not the redirect's five-minute cache. Turning direct serving off stops issuing
new URLs; it does not invalidate an outstanding signature.

Storage also sends `private, max-age=<URL lifetime>`. A browser may reuse bytes
for that long after its last valid storage response, including after the URL
expires: a fetch just before expiry can therefore remain fresh until nearly
twice the URL lifetime after signing. Owner/admin image caches follow their
separate `MEDIA_VIEW_URL_TTL` lifetime. Already displayed, downloaded or copied
bytes cannot be recalled by changing app authorization. These are private
browser caches, never shared/CDN cache grants.

Streamed images keep `MEDIA_ASSET_CACHE_MAX_AGE`; redirect responses themselves
keep `MEDIA_DIRECT_ASSET_REDIRECT_MAX_AGE`. For application authorization on
every image request, disable `MEDIA_DIRECT_ASSETS` and set
`MEDIA_ASSET_CACHE_MAX_AGE=0`. Existing URLs and previously obtained bytes retain
the limits above.

**No `Vary: Cookie`.** Laravel re-encrypts its session and XSRF cookies with a
fresh IV on every response, so the browser's Cookie header changes after every
request and a response varied on it would never be reused. The responses are
`private`, so no shared cache stores them; the cost is that, in one browser
profile, signing out or switching accounts can still show an image the previous
session was allowed to see, for at most the same max-age.

Normal uploads use a single presigned PUT. Videos at or above
`MEDIA_MULTIPART_THRESHOLD_BYTES` use S3/R2 multipart upload when
`MEDIA_MULTIPART_UPLOADS_ENABLED=true`: the app creates the multipart session,
presigns each part, stores completed part ETags in the browser for retry/resume,
then completes or aborts the session through the backend.

Bucket CORS for multipart source uploads must allow `PUT` and expose the `ETag`
response header to the browser; without `ETag`, the browser cannot complete the
multipart upload.

### Duplicate uploads and signed checksums

The browser hashes every file (SHA-256) before it asks for an upload URL and
sends it as `file_hash`. A byte-identical file the owner already finished
uploading to the same destination is refused with `409` before any URL is
signed, so its bytes are never sent: the owner's media for the gallery, that
event for an Event upload, and their own uploads in their Library for a Library
upload. Matching is always scoped to the owner. Profile pictures are exempt (an
avatar replaces the previous one).

`file_hash` is the browser's claim. With `MEDIA_UPLOAD_CHECKSUMS=true` it is
also signed into a single PUT as `x-amz-checksum-sha256`, so storage refuses a
body that does not hash to it (S3 `BadDigest`) and a stored single-part object
is exactly the file its hash names. Multipart uploads are not covered: S3/R2 only
offer a per-part composite SHA-256 for them, which is a different value. Before
turning it on, add `x-amz-checksum-sha256` to the upload bucket's CORS
`AllowedHeaders` (or allow `*`); without it the browser's preflight fails and
photo uploads stop working. The staging browser journey exercises real CORS and
is the place to confirm it.

### Near-duplicates

Similar (not identical) items are flagged for admin review through
`duplicate_of_media_id` and never block an upload. Each flag compares an item
only with the owner's media in the same destination
(`MediaDuplicateService::similarityScope()`): gallery items with the owner's
gallery, Library uploads with the owner's own uploads that are in their
Library. Event photos are grouped as versions of one another
(`EventPhotoVersions`) instead, and profile pictures are never flagged. The
newer item of a pair always points at the older one.

| Signal | Source | When it is compared |
|---|---|---|
| Photo blockhash (`perceptual_hash`) | The browser, sent with the upload | When the upload is reserved |
| Photo PDQ hash (`pdq_hash`) | The image-hashing worker (`image-mappings/`) | When resolved |
| Video content ID (`hls_content_id`) | The transcoder's SHA-256 of the source bytes | When resolved |
| Video perceptual matches (`hls_similar_content_ids`) | The transcoder's `metadata.json` | By the scheduled run, once the content ID is known; flags in both directions |

"When resolved" is the first play, an admin page's background refresh, or the scheduled
`media:resolve-derived` run (every five minutes, `MEDIA_RESOLVE_BATCH_SIZE`
rows of each kind per run, least recently attempted first, so a row whose lookup
keeps failing rotates behind the others instead of filling every batch),
whichever comes first.
Perceptual matches are read only by that command, never while a page is
built: a resolved video with no `hls_similarity_checked_at` (just resolved,
resolved before the transcoder recorded matches, or whose read hit a storage
error) has its `metadata.json` read, never-read rows first, and its flags
raised. A read that found no record (missing or malformed metadata, or no
`perceptualMatches` field) is unknown and is read again at most once a day; a
known result, even an empty one, is not read again. A storage error leaves the column null so the
next run retries; playback never waits on any of this.

The rules every upload surface follows, and the census that enforces them, are
in [invariants.md](invariants.md).

## Orphan cleanup

The upload flow creates a `pending` row before the object lands, so abandoned
uploads can leave orphans. The scheduled `media:prune-orphans` command (hourly)
deletes `pending` rows older than `--hours` (default 24), aborts their recorded
multipart sessions, and removes any object they left behind.

R2 should also have an `AbortIncompleteMultipartUpload` lifecycle rule set to
`MEDIA_MULTIPART_INCOMPLETE_RETENTION_DAYS` (default 7 days). That storage-side
rule is the backstop for sessions whose database row was already removed or
whose abort request never reached the app.

## CSP

`app/Csp/CloudflareCspPreset.php` adds the configured R2 endpoint origins to
`connect-src` (uploads, playlist fetches), `img-src`, and `media-src`. The
origins are derived from the disk endpoint config, so no hosts are hard-coded.

## HEIC/HEIF photos

Still HEVC photos (`image/heic` and `image/heif`) retain their exact original
bytes, filename, content hash and logical quota size. The browser prepares a
JPEG display preview, at most 2048 pixels on its longest edge and 5 MiB, before
requesting an upload reservation. That preview is the photo's display copy,
and a 480 px thumbnail is made from it for grids. If the browser exports JPEG from a camera
file, its JPEG MIME takes precedence over a historical `.HEIC` filename. Empty
or octet-stream MIME metadata can be normalized from `.heic`/`.heif` filenames.
Image sequences and other HEIF codecs are rejected with a per-file explanation.

The JPEG uses the display-copy slot (`display_key`); the thumbnail made from it
is optional, as other thumbnails are. No extra media row or physical copy of
the original is created by Save. Completion checks the source's bounded
still-image container header and the landed JPEG's bytes/dimensions before
allowing review. These checks do not decode the HEIC on the application server
or prove the uploaded preview corresponds to its original. Admin review labels
the uploader preview and requires **Check original**: the admin browser fetches
the authorized stored original and decodes it independently before enabling
Approve. A failed/unavailable original stays unapprovable in this interface.
HEIC previews are required rather than best-effort: a missing, invalid or failed
preview cannot silently become a ready upload. Other photo/video thumbnails and
display copies keep their optional behavior. The same preview/reviewed-display keys follow
existing moderation snapshots, access revocation, durable Saves and final-reference
cleanup. Display URLs use the JPEG; explicit downloads use the preserved original
or its immutable reviewed snapshot, never the JPEG display derivative.

Conversion tries native browser decoding first. A lazy, bundled `heic-to/csp`
fallback runs in a disposable worker; cancellation/timeouts terminate the worker
and conversions are serialized to avoid several full-size pixel buffers. No
private photo is sent to an external conversion service, and no Imagick/libheif
installation is needed on PHP hosts. The CSP permits same-origin/blob workers
without adding JavaScript eval or WebAssembly eval permissions. The unmodified
heic-to dependency's LGPL license is distributed at
`public/licenses/heic-to-LICENSE.txt`; its version/source are pinned in the pnpm
lockfile and [upstream source](https://github.com/hoppergee/heic-to).

## Optional HLS encryption at rest

With encryption enabled at the transcoder, the HLS destination disk holds
AES-128-CBC encrypted init sections and media segments. The wrapped data key
is under the same output prefix and is reclaimed by the transcoder with that
tree. Manifests, IVs, metadata, scenes, frames, thumbnails, mappings and
fingerprints remain readable. This feature leaves video sources, review
copies and the photo bucket unchanged. See [playback and rollout](s3-hls-integration.md#encrypted-outputs).

For bounded, key-free storage verification and browser-confirmed cleanup, see [Admin Event photos](upload-agent.md#admin-event-photos).
