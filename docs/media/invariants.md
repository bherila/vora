# Media storage invariants

Rules every media upload path follows. `tests/Feature/Media/UploadSurfaceCensusTest.php`
enforces the first three in CI: a new upload endpoint, presigner call or media
purpose fails the census until it is classified there, and an entry that no
longer matches code fails too. The others are covered by the tests named with
them.

1. **Every upload surface is in the census.** Any method that presigns a
   browser upload (`FileStorageService::getSignedUploadUrl`,
   `getSignedMultipartUploadPartUrl`, `createMultipartUpload`) is listed in
   `PRESIGN_SITES` with how its upload is reserved. Any method that reserves an
   upload (`MediaUploadService::createPendingUpload`) is a routed controller
   action listed in `UPLOAD_SURFACES`, or a host-only console command listed in
   `OPERATOR_SURFACES` (today only `events:import-photos`), which needs no route
   or throttle because only someone with a shell on the host can run it.
   An administrator's rebuilt thumbnail or display copy
   (`MediaDerivativeRebuildService::presign`, [thumbnail-rebuild.md](thumbnail-rebuild.md))
   is a presign site that reserves no row: it replaces a derivative of an
   existing media row, so it is exempt from duplicate checks.
2. **Exact duplicates are refused before a URL is signed.** Each listed upload
   action calls its destination's `MediaDuplicateService` exact check before
   `createPendingUpload()`, so a byte-identical file is refused with `409` and its
   bytes are never sent: `findExactDuplicate` (gallery),
   `findExactDuplicateInEvent` (that event), `findExactDuplicateInLibrary` (the
   owner's own uploads in their Library). An exemption needs a written reason;
   today only the account and character avatars are exempt. Multipart part URLs
   belong to a row that was already checked when it was reserved.
   A private upload (`POST /api/uploads`, [upload-draft-review.md](upload-draft-review.md))
   names its intended destination and uses
   `findExactDuplicateForPrivateUpload`: that destination's scope, plus the
   owner's other uploads still waiting for Submit, wherever they were meant to
   go. Bytes already on the owner's profile can therefore still be sent to an
   event. The `409` body names the owner's item by ulid with `where` and
   `reusable`, never by numeric id. The scope belongs to the destination's
   strategy (`app/Services/Uploads/Destinations`), which the textual census
   cannot follow, so `UploadDestinationDuplicateTest` proves it by behaviour
   for every destination kind: an in-scope duplicate gets `409` with nothing
   presigned, and the same bytes outside the scope are presigned. The census
   fails when a kind is missing from that test.
3. **Near-duplicate flags stay in their destination.** Every `MediaPurpose`
   declares what its flags compare against, and
   `MediaDuplicateService::similarityScope()` must agree: gallery with the
   owner's gallery, Library with the owner's own uploads in their Library,
   Event never (`EventPhotoVersions` groups versions instead), profile pictures
   never. A flagged pair always points the newer item at the older one, only
   when the older item is in the newer item's own scope, and an existing flag is
   never replaced (`MediaSimilarityScopeTest`).
4. **Upload checks are owner-scoped.** Exact checks and similarity flags only
   consider the uploader's own media. The transcoder's perceptual matches cover
   the whole bucket, so a match naming another account's video is dropped
   (`MediaSimilarityScopeTest`, `DestinationDedupTest`, `MediaDedupTest`). A
   duplicate response names only the uploader's own item. Physical storage
   sharing runs separately in the scheduler after upload. For display, photo
   versions from different uploaders
   ([docs/event-photo-versions.md](../event-photo-versions.md)) compare only
   photos already shared with the same audience (approved in one Event, or
   approved Everyone + discoverable gallery photos) and are counted per viewer
   among the versions that viewer can see (`PhotoVersionGroupsTest`).
5. **Flags never block.** Near-duplicates are advisory: they set
   `duplicate_of_media_id` for admin review and the upload proceeds.
6. **A stored object matches its hash when checksums are on.** With
   `MEDIA_UPLOAD_CHECKSUMS=true`, single-PUT uploads are signed with
   `x-amz-checksum-sha256` from `file_hash`, so storage rejects a body that does
   not match. The upload bucket's CORS must allow that header first, or browser
   uploads fail at preflight. Multipart uploads are not covered (see
   [storage-and-buckets.md](storage-and-buckets.md#duplicate-uploads-and-signed-checksums)).
7. **Worker output is read back without a viewer.** The scheduled
   `media:resolve-derived` command (every five minutes, `MEDIA_RESOLVE_BATCH_SIZE`
   rows of each kind) resolves PDQ hashes and HLS content IDs, with their
   perceptual matches, for finished uploads, least recently attempted first
   (`derived_lookup_attempted_at`, so failing rows rotate instead of starving the
   rest), and raises their flags. A row still unresolved after 12 picks
   (`derived_lookup_attempts`, reset when a step resolves) and a day since upload
   is raised to ops once (`derived_lookup_alerted_at`): an error log plus
   `report()`, one per run for all such rows. Photos are skipped while no PDQ
   bucket is configured, and a video awaiting review is not counted while the
   transcoder reads only reviewed copies (`MEDIA_REVIEWED_KEY_PREFIX`) and it has
   none yet: its output cannot appear before approval. Videos resolved before their perceptual matches were read
   (`hls_similarity_checked_at` null) are backfilled by the same run
   (`ResolveDerivedMediaTest`).
   With `MEDIA_PHOTO_BORDERS` on or `detect`, hashed photos without a border
   have their mapping read again at most hourly; that step never counts toward
   the alert, since older workers never measure borders (`PhotoBorderTest`).
8. **Pages never wait on worker output.** Admin lists and moderation responses
   show cached processing state and queue a bounded, coalesced background
   refresh; perceptual matches are only read by the schedule
   (`AdminReviewLatencyTest`). A delayed result is applied only to the row,
   state and copy it was read for.
9. **A purpose change re-checks its new destination.** Submit can turn an
   owner's unsubmitted gallery upload into Event media
   (`EventDestination::adopt`). Before it does, the same Submit runs
   `findExactDuplicateInDestination` for the event and refuses the file if the
   owner already shared those bytes there. The census lists every code path
   that assigns `purpose` outside `MediaUploadService` in `PURPOSE_TRANSITIONS`
   with the method that makes that check. Library and profile Submits re-check
   their own scopes too. The near-duplicate flag is cleared on the way into an
   event (events group versions instead), and a profile Submit raises it
   against the owner's gallery once the file is there.
10. **The owner always sees their own uploads.** With the profiles module off
   (an event-only instance), gallery media stays hidden from everyone but its
   owner and administrators; the owner can still list (`GET /api/media`), open,
   delete and discard their own uploads, including private uploads that never
   reached an event (`InstanceProfileTest`, `PrivateUploadTest`).
11. **Rejection revokes processing.** A rejected video is never resolved back,
   its preview returns 404 to everyone, and its original is marked for the
   transcoder to skip and reclaim, without deleting the original or output
   another live video shares (`RejectedVideoLifecycleTest`).

## Stored objects and deletion

Each working or reviewed original, display copy, thumbnail and Live clip has a
foreign key into `media_objects`. Identity is the exact disk and key. The
locator hashes those two strings for indexing. The nullable `sha256` is a
separate digest of verified bytes. Browser hashes never populate it. Size is
nullable when the old row did not record it. There is no stored reference count.

Use Media model saves (including quiet saves) to change keys. Bulk SQL bypasses
the lock and FK synchronization. The legacy rekey command holds its old keys in
the move ledger until its explicit delete pass. Library retention and soft
deletion keep the media row and its FKs. Link grants reference that row and
are revoked with it at permanent purge. Open rebuilds hold their own references
until they close, even if the source disappears. Provisional moment captures
hold a separate FK until the capture is discarded. Source-specific PDQ mappings
and exclusion markers stay with that source until its final successful delete.

The last detach commits a delete job on the object row. An after-commit attempt
and the scheduled `media:retry-object-deletes` worker use the same lock and
recheck references. Signed PUTs delay deletion through expiry plus a minute.
A failed storage request leaves a logged retry with bounded exponential backoff.
Retired keys prevent a late attach. HLS output, including keys under each
content ID, stays under transcoder cleanup.

The optional [media backup](backup.md) keeps a copy of a permanently deleted file until an
operator purges it. A completed deletion (`retired_at`) is the only grounds for that purge.

### Rollout

1. Quiesce old writers and workers during migration and restart them on the new
   code. The migration backfills live and trashed rows, pending key moves,
   open rebuilds and provisional captures without reading the bucket. Existing
   key columns remain the read path. Storage sharing is off by default.
2. Keep the scheduler running. Run `php artisan media:reconcile-objects` with
   read/list access to the media disks. It scans managed prefixes, checks ready
   objects, and reports missing or inconsistent references, unreferenced rows
   and unregistered keys. It returns nonzero on drift and never changes data.
   Run off peak and repeat on a quiet store to rule out concurrent changes.
3. To opt in, set `MEDIA_DEDUPLICATE_ORIGINALS=true` and run
   `php artisan media:deduplicate-originals --enable` off peak. It runs the
   read-only reconciliation and records a clean result in the shared cache.
   Clearing the cache or changing the configured media disks, key prefixes or
   video flag requires repeating this step. A failed check leaves the sweep
   disabled. Setting the flag to false stops new merges. Existing references
   and takedown handling remain active.
4. For videos, deploy HLS key playback (#397) first, configure its key ring,
   and ensure the transcoder scans the reviewed source prefix
   (`MEDIA_REVIEWED_KEY_PREFIX`). After verifying encrypted playback, set
   `MEDIA_DEDUPLICATE_VIDEOS=true` and repeat the enable step. The command
   refuses this mode without the ring and prefix. HLS mappings remain keyed
   by each reviewed copy. HLS data keys belong to the output, so existing
   transcoder cleanup still owns them.

### Per-photo consolidation

[Approved photo consolidation](storage-and-buckets.md#photo-storage-after-approval)
can point both original slots on one row at the same reviewed object. This
does not make it shareable between accounts or writable by the uploader.
Rejecting the photo releases only the review slot. The remaining original
reference keeps the object alive.

### Verified originals

Every five minutes the scheduler runs `media:deduplicate-originals --limit=20`
when enabled. The command accepts a limit of 1–100. Ready items with a reviewed
snapshot wait until all original PUTs expire. The worker streams the working
original and snapshot and requires matching lengths and SHA-256 digests. This
also covers multipart uploads. Missing snapshots defer verification. A changed
working copy stays independent and is reported for investigation. Failures
rotate behind unprocessed files for an hour.

One random write-once key under `verified-media/` holds each distinct original
per disk and media type. The worker verifies the destination by reading it
back, then checks both references and the PUT expiry under lock. A staged
copy is scheduled for cleanup until that same transaction attaches its first
reference. Replaced keys retire through the normal final-reference path.
Reviewed copies, derivatives, Live clips and metadata remain per media row.
Quota still charges each account for its row's full size.

Rejecting an item also rejects every other row referencing its verified
original, including soft-deleted and retained rows. The worker removes that
object from future matches. Moderator notes stay on the selected item.

## Adding an upload path

- Reserve the upload through `MediaUploadService::createPendingUpload()` from a
  routed, throttled controller action.
- Before that call, refuse an exact duplicate scoped to the owner and the
  destination. If the destination is new, add a `findExactDuplicateIn…` method
  to `MediaDuplicateService`.
- A new kind of private-upload destination is a new `UploadDestinationKind`
  with its strategy in `app/Services/Uploads/Destinations`, and a case in
  `UploadDestinationDuplicateTest::destinations()` with media in and out of its
  duplicate scope.
- For a new `MediaPurpose`, add a `similarityScope()` arm, or decide it is never
  flagged.
- Classify the method in the census with the reason.
- If a path changes an existing row's `purpose`, list it in the census's
  `PURPOSE_TRANSITIONS` with the method that checks the new destination for an
  exact duplicate.
