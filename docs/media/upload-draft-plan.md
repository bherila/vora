# Plan: unified upload endpoint and upload-now, share-on-Submit

This historical proposal predates the [upload organizer](upload-agent.md).
See the [upload review](upload-draft-review.md) for the implemented workflow.

## Why

The upload page is becoming one page with a destination picker: your profile,
an event, or a library collection. The redesign (design canvas "Upload: one media
grid") changes when work happens:

- Files start uploading as soon as they are dropped. Duplicates and non-media
  files are skipped at once and shown at 50% opacity with the reason.
- Nothing is shared until the user presses **Submit**. Submit adds the files to
  the destination and applies the privacy settings.
- Submit stays disabled while bytes are still uploading. Video transcoding and
  other background processing may continue after Submit.
- Start over, Stop or leaving the page warns that unsubmitted uploads are
  discarded.

Today each destination has its own reserve endpoint, and privacy is fixed when
the file is reserved:

| Destination | Reserve | Request | Duplicate scope |
|---|---|---|---|
| Profile / gallery | `POST /api/media` (`MediaController::store`) | `StoreMediaRequest` | owner (`findExactDuplicate`) |
| Event | `POST /api/events/{event:ulid}/uploads` (`EventMediaController::upload`) | `EventUploadRequest` extends `StoreMediaRequest` | owner in event (`findExactDuplicateInEvent`) |
| Library collection | `POST /api/library/uploads` (`LibraryController::upload`) | `LibraryUploadRequest` | owner's library (`findExactDuplicateInLibrary`) |

All three call `MediaUploadService::createPendingUpload`. They then share
`POST /api/media/{media}/complete` and the multipart routes. The bytes pipeline
is identical; only the ACL model differs:

- **Gallery** has an owner-chosen audience (followers, mutuals, specific people,
  only me, or inherited from a persona). It also has `discoverable` (Explore),
  `announce` (feed post on approval), interests, `upload_batch`,
  `syncAudienceMembers`, and an `auditor->recordCreation` privacy snapshot. It
  goes through gallery review.
- **Event** forces audience Everyone, discoverable, announce and interests off,
  and no character. The ACL is `EventAccess::canView` on the event, which
  `createPendingUpload` checks under a row lock. Events add `photo_metadata` and
  `captured_at`. Review is skipped when `event_uploads_auto_approved` is set.
- **Library** is `Audience::SpecificPeople` with nobody, plus a `LibraryItem` in
  a collection. Visibility comes from collection sharing.

## Proposal

### A. Draft media: upload now, commit on Submit

> **Decision (user, 2026-12-17).** Unsubmitted uploads do not need a hidden
> draft state. They land in the uploader's own uploads list ("Your media") as
> private: visible only to the owner, with no Explore, feed, event or collection
> exposure. Submit then applies the destination and privacy. Anything never
> submitted simply stays there, private, and the owner can delete it, so there
> is **no auto-delete of unsubmitted uploads**. Items 5 and 6 below are replaced
> by this. Open points for review:
>
> - "Private" means only the owner. **Decision:** represent it as
>   `Audience::SpecificPeople` with no members, which is what library uploads
>   already do, and label it "Only me" everywhere it is shown. Review must
>   confirm that no path treats an empty specific-people list as unrestricted,
>   and the PR adds a test that pins this.
> - Review: should private, unsubmitted media enter the review queue at all?
> - How a private upload bound for an event becomes `purpose = Event` at Submit,
>   or whether it is created as Event media that only the owner can see until
>   Submit.
> - The owner's list should show "Not submitted" so leftovers are obvious.

1. Add a draft marker to `media`, for example `committed_at` (null means draft)
   or `upload_status = 'draft'`. A draft is a row whose bytes may be fully
   uploaded and verified (`complete` succeeded) but whose destination and
   privacy are not applied yet.
2. Reserving a draft needs only what the bytes pipeline needs: type, filename,
   content type, size, hashes, thumbnail, display, live clip and photo metadata.
   It also takes the **intended destination**, which sets the duplicate scope and
   upload limits, and the event lock and access check for events. Drafts are
   created with the most restrictive settings: audience OnlyMe (or
   SpecificPeople with nobody), `discoverable` false, `announce` false, no
   character, no interests, no event/library linkage visible to anyone but the
   owner.
3. `complete` and the multipart routes work on drafts unchanged. Photo
   derivatives are client-made. **Video transcoding is queued on complete, before
   Submit**, so processing overlaps with the user choosing settings.
4. **Submit** is `POST /api/uploads/commit`. It takes `{destination, media_ulids[]
   (max N), privacy fields valid for that destination, upload_batch}` and, in
   one transaction:
   - Re-authorizes the destination: event access, and collection ownership or
     edit rights.
   - Checks that every row is the caller's own draft, that its bytes are
     complete, and that its intended destination matches (or re-runs the
     duplicate check if the destination changed).
   - Applies the destination fields: `purpose`, `event_id`, `LibraryItem` and
     collection, character, audience, `syncAudienceMembers`, discoverable,
     interests, announce, `captured_at` and photo grouping.
   - Writes the privacy audit snapshot.
   - Enters review (gallery review, or event review unless auto-approved).
   - Sets the one feed post per batch through the existing announcement path.
   - Marks the rows committed.
5. Drafts never appear anywhere but the owner's upload page: not in the feed,
   Explore, profile grids, event galleries, library listings, review queues,
   search, bulk download, sitemaps or public share links. They also never appear
   in Separate-persona surfaces.
6. **Abandoned drafts** are pruned by `media:prune-orphans`: rows still draft
   after X hours have their objects, derivatives and transcodes deleted. Drafts
   count toward the storage quota while they exist, so they cannot be used to
   park bytes past the quota. Transcoding of drafts that never commit costs
   money; a cap on unsubmitted draft bytes or count per user bounds that.
7. **Start over, Stop and leave** call `DELETE /api/uploads/drafts` (or a
   per-media delete) to discard drafts at once rather than waiting for the
   prune.

### B. One reserve endpoint

`POST /api/uploads` takes `destination: {kind: profile|event|collection, ulid?}`
plus the bytes fields, and returns the same presign payload as today. A
destination strategy (`ProfileDestination`, `EventDestination`,
`CollectionDestination`) owns four things:

- authorization (event access, library module and collection ownership,
  profiles feature);
- allowed and prohibited fields (as `EventUploadRequest` prohibits
  `character_id`, `interest_ids` and so on today);
- duplicate scope;
- the commit step.

Throttles: one named limiter per destination kind, so event uploads do not share
a bucket with gallery uploads. Duplicate check:
`POST /api/uploads/duplicates` with the same destination. The three old reserve
and duplicate routes are removed once the client uses the new ones. Censuses
`UploadSurfaceCensusTest`, `RouteThrottleCensusTest`,
`ValidationBoundsCensusTest` and `SeparatePersonaSurfaceGuardTest` are updated.

### C. Keep where files came from (for later AI/MCP organizing)

The goal was to drop in several folders and use an agent to sort photos into
events and collections. At the time of this proposal, `media.original_filename` keeps the file's base name, but the
folder path is dropped: the client reads `webkitRelativePath`
(`folderSelection.ts`) but sends only `file.name`. `captured_at` is stored only
for event photos.

Proposal:

- Send and store `source_path`: the relative path within the chosen folder,
  bounded (≤ 1024 chars, ≤ 32 segments), normalised, with no leading `/` or `..`.
- Store `captured_at` (and optionally camera make and model) for every purpose,
  not just events.
- All three are **owner-only** fields. They are never shown to anyone but the
  owner, never sent on Separate-persona or public surfaces, and never put in bulk
  downloads for others.

### D. Resume, and reuse what is already uploaded

- **Resume.** Opening `/upload` with unsubmitted drafts for the same destination
  offers "You have N uploaded files you haven't submitted", with Continue or
  Discard. Drafts are never shown anywhere else.
- **A skipped file still counts toward Submit.** When a selected file's hash
  matches media the user already owns, its bytes are not uploaded again, but the
  existing media can be included in Submit:
  - an existing draft (for example, from an earlier session);
  - committed media in the same destination, where Submit re-applies the chosen
    privacy;
  - committed media elsewhere, where Submit adds a reference (for example, a
    library collection item).

  The grid shows these tiles as "Already uploaded: will be added", not dimmed.
  Tiles that will not be included stay dimmed with the reason, for example
  "Not a photo or video", or a match that cannot be reused here.
- **Changing privacy on media that is already committed** (narrowing or widening
  its audience, or turning Explore or the feed on) must be shown before Submit,
  per file: for example, "3 files already on your profile will change from
  Mutuals to Followers". It goes through the same audit and review as an edit on
  `/m/{ulid}/edit`. It must never silently widen the audience of media posted
  under a different persona, or of event media, whose ACL is the event's.
- **Cross-purpose reuse** needs rules. Library media can be referenced from many
  collections. Gallery and event media have different ACL models, so moving or
  sharing one into the other may need a new media row that shares stored
  objects, or may be refused.

## Questions for review

1. Is a draft state on `media` the right model? The alternative is a separate
   `upload_drafts` table that becomes `media` on commit. Which visibility paths
   (`Media::scopeViewableBy`, `scopeAudienceViewableBy`, event listings,
   `LibraryListing`, `FavoriteService`, `BulkTransferSelection`,
   `MediaAssetResponder`, review queues, admin tools, share links) would a draft
   leak through, and how do we make "not committed" fail closed?
2. Event ACL timing. `createPendingUpload` binds the event ACL under a lock at
   reserve time "before an object key or URL can be issued". Is re-checking at
   commit enough, or must a draft be bound to its event at reserve time too? Can
   a draft change destination before Submit, and what must be re-checked if so?
3. Quota and cost. What caps are needed on unsubmitted drafts: bytes, count, age,
   and transcodes? Should transcoding wait until commit for users near quota?
4. Review and announcement. Moving review entry and the feed post to commit: what
   in `AnnouncementPostService`, review queues or `MediaService` assumes they
   happen at reserve or complete?
5. Atomicity and limits for commit: batch size, partial failure, idempotency on
   retry, and concurrent commits of the same draft.
6. Is one `POST /api/uploads` with destination strategies safer or riskier than
   keeping three endpoints with a shared service? Consider throttle buckets,
   validation bounds, and the per-destination duplicate policy in
   `docs/media/invariants.md`.
7. Any privacy risk in storing `source_path` and capture metadata? Consider
   Separate personas, exports and admin views.
8. Rollout order and data migration, and anything in `SECURITY.md` that must
   change.
