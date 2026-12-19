# Proposal for reversible photo display choices (#470)

**On hold for review.** An administrator could prefer one higher-resolution
photo for the thumbnails and display images of selected gallery uploads.
Every uploader would keep their own original. This proposal changes no
running behavior and authorizes no deletion, migration or backfill.

## What the choice would change

Today the [admin duplicates tool](https://github.com/bherila/vora/blob/8fb31e571ced34468210258371eb7e7defeb4c7b/resources/js/admin/media-duplicates.tsx)
groups cross-account matches and can send a photo to abuse review.
[GlobalMediaDuplicateService](https://github.com/bherila/vora/blob/8fb31e571ced34468210258371eb7e7defeb4c7b/app/Services/Media/GlobalMediaDuplicateService.php)
scans a bounded set of ready, non-chat photos. Its connected groups can include
private uploads and indirect matches. A group is only a place to start review.

[Automatic display upgrades](https://github.com/bherila/vora/blob/8fb31e571ced34468210258371eb7e7defeb4c7b/docs/event-photo-versions.md#display-upgrades)
already try the widest eligible versions visible to each viewer. The proposed
control lets an admin prefer a visually better rendering over a wider one
with compression artifacts. It would change the order of candidates for a
particular upload. It would leave card ranking, version groups, counts,
attribution, Saved items and the inspector alone. There is no storage saving.

## Review and confirm

1. Keep **Send to abuse review** independent. Add **Compare display copies**
   behind the same authenticated, approved `admin-only` gate on the page and
   every API action. Preserve the scan truncation warning. Moderators without
   that ability, uploaders and upload agents cannot set or inspect preferences.
2. Pick one source. Show upright, metadata-free previews from each item's
   **own** reviewed pixels, bypassing upgrades. Show measured dimensions,
   direct distance and eligibility per target. Disable failed rows with a
   reason. Changing the source clears selections and repeats comparison.
3. Require an explicit selection of up to eight targets, initially none.
   Preview only that bounded set in detail before confirming. Name the source,
   targets and affected variants. Explain that viewers may see different
   results and original downloads and charges stay the same. Cancel writes
   nothing. Require a reason from a short list such as “fewer artifacts”.
4. Recheck each pair on the server. If any row is stale or fails, apply none
   and return the changed rows for fresh review. Show active choices with
   **Undo preference** per target and per confirmation, even when they leave
   the latest scan. Never silently overwrite a prior choice.

### Direct eligibility

For A≈B and B≈C with A≉C, choosing A permits only B to proceed. Choosing B
can admit both A and C if each independently passes every check below.
Neither the cluster ID nor a previous preference proves a pair.

- Require different uploaders and a direct match using
  `PerceptualHash::closestHammingDistanceHex` on the two rows' `pdqHashes()`
  under the current global threshold. Missing evidence fails. PDQ alone
  cannot authorize substitution.
- Limit both sides to ready, approved, non-deleted, Everyone and discoverable
  gallery stills from active approved accounts with live identities. Exclude
  inherited variants, Live Photos, private or unlisted copies, Event, Library,
  chat and profile media. Require the same verified version group, matching
  upright aspect ratio and a strictly wider source.
- Share the direct comparison in
  [PhotoDisplayUpgrade](https://github.com/bherila/vora/blob/8fb31e571ced34468210258371eb7e7defeb4c7b/app/Services/Media/PhotoDisplayUpgrade.php).
  Verify reviewed bytes against each server SHA-256, require blockhash
  distance ≤2 and compare upright RGB samples at a 64-pixel long edge
  (root mean square error ≤2/255, maximum channel delta ≤16/255).
  Reject unsupported decodes, changed bytes, crops and recolours that fail
  comparison. These tests are approximate, so keep human review.
- Compare the source's own reviewed image to each target's own reviewed
  image. Never follow another preference. Do bounded storage reads outside
  database locks, then recheck the exact reviewed identities, eligibility,
  comparison policy and choice revisions under lock before writing.

## Serving and privacy

Keep the target's existing asset URL and listing hints. In
[MediaAssetResponder](https://github.com/bherila/vora/blob/8fb31e571ced34468210258371eb7e7defeb4c7b/app/Services/Media/MediaAssetResponder.php),
only a signed-in viewer's thumbnail or display request can use the choice.
Authorize the target normally first. Apply the current discovery and viewing
rules to both rows, including blocks, mutes, restrictions, persona removal
and the viewer's own-media setting. An admin's access grants the viewer
nothing. Never apply a preference through a bearer link, original, download,
ZIP, export or upload API.

Within the existing eight-candidate budget, try the preferred source first
if it passes those checks and still matches directly. Fill remaining slots in
the usual width order without repeats. Check both reviews, the active choice
and authorization again after storage reads. A revoked target gets the normal
access denial. A missing, hidden, stale or failed preference falls back to
ordinary automatic selection among eligible versions, then the target's own
image. Never reuse a failed read as evidence. No cached permission or source
choice. A block affects only that viewer. Withdrawal, rejection, deletion,
anonymisation or replacement of either review retires the preference so
restoring the item requires fresh confirmation.

Render a fresh upright JPEG from the compared pixels using the existing
480/2048 px limits. Send it inline with `private, no-store`, no validators,
redirect or signed donor URL. Revocation takes effect on the next request.
Bytes already sent or in flight cannot be recalled.

Keep [uploader-only facts](https://github.com/bherila/vora/blob/8fb31e571ced34468210258371eb7e7defeb4c7b/SECURITY.md) on their own rows. Do not
extract or copy EXIF, GPS, camera make/model, filenames, paths or capture
times into the choice, previews, logs or response. Camera fingerprints can
link Separate personas (#463). Preserve existing persona bylines. Expose no
source identity, relationship, match status, hash or preference ID through
non-admin surfaces. If an explanation is needed, show the same help on all
gallery uploads, regardless of matches. “Previews can use a higher-resolution
version you can see. Your original download stays unchanged.”

## State, audit and recovery

- Store a separate preference per target with source and target media IDs,
  both immutable review identities, a revision, confirmation ID and state.
  Enforce one current choice per target and index by source for withdrawal.
  Keep ownership, object keys, review snapshots, metadata, `file_hash`,
  `size_bytes`, moderation and destination duplicate checks untouched.
  Each owner is charged their full row size. No reference additions, moves
  or releases. The [verified originals worker](https://github.com/bherila/vora/blob/8fb31e571ced34468210258371eb7e7defeb4c7b/docs/media/invariants.md#verified-originals)
  alone handles byte-identical sharing and its existing retention rules.
- Use bounded Form Requests, CSRF protection and distinct named rate limits
  for compare, apply and undo. Bind a short-lived preview to actor, exact
  selection and revisions. Lock rows in stable ID order. Make retries
  idempotent and reject concurrent stale confirmations or undo with a conflict.
- In the same transaction record apply, undo and automatic retirement in
  the admin audit log. Follow the
  [derivative rebuild](https://github.com/bherila/vora/blob/8fb31e571ced34468210258371eb7e7defeb4c7b/app/Services/Media/MediaDerivativeRebuildService.php)
  pattern for `AuthAuditLog`. Include actor or system, time, action, reason
  code, confirmation ID, affected media IDs and previous/new revision and
  state. Omit owner identities, storage details and image fingerprints from
  event metadata. An audit failure rolls back the change.
- Undo retires only the identified active revision. A batch undo must never
  clear a newer choice. No file restoration or worker run is needed. A
  default-off feature switch bypasses preference reads and prevents apply.
  Keep undo and retirement available while disabled. Review outstanding
  choices before re-enabling.

## Decision and implementation gates

1. **Confirm the need.** If width-based selection already suffices, close
   #470 with the current behavior. Otherwise approve the gallery-only scope,
   admin authority and generic owner explanation above. Decide whether undo
   means return to automatic selection (recommended, which may select the
   same copy again) or requires a separate exclusion rule. Deletion after
   any grace period and substituted downloads require separate proposals.
2. **Compare first.** Extract the shared pair check and add read-only admin
   comparison. Extend `GlobalMediaDuplicateTest` and `PhotoDisplayUpgradeTest`
   for transitive groups, missing PDQ, forged hints, changed reviews, invalid
   pixels and bounds. Verify existing automatic selection remains intact.
3. **Add state behind the switch.** Test role denial, stale preview, double
   submit, concurrent edits, audit failure, undo after scan eviction, removal
   and restoration. Assert original bytes, exact re-upload refusal, quota,
   object references and independent moderation before and after apply/undo.
4. **Enable only after review.** Exercise the same URL with two viewers before
   and after revocation, including during I/O. Test Separate personas, hidden
   copies, EXIF sentinels, public links, exports, response headers and the
   candidate limit. Cover selection reset, partial ineligibility and undo in
   the admin UI. Verify rollback with the switch off. Require CI on the
   implementation commit before rollout.
