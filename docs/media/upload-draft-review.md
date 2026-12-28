# Upload redesign: decisions and review requirements

This is the companion to `upload-draft-plan.md`. It records the product decisions
made on 2026-12-17 and the requirements that came out of an independent design
review of that plan. Where the two documents disagree, this one wins.

## Product decisions

1. **Upload now, share on Submit.** Files upload as soon as they are dropped.
   Nothing is shared until the user presses Submit.
2. **No hidden draft state.** An upload that has not been submitted is an
   ordinary, complete media row:
   - `purpose = Gallery`;
   - private: `Audience::SpecificPeople` with no members, shown everywhere as
     **"Only me"**;
   - `discoverable = false`;
   - `announce_on_approval = false`;
   - no `character_id`;
   - no interests;
   - a nullable `submitted_at` set to null.

   It appears in the owner's own media list with a **"Not submitted"** badge.
   `submitted_at` is informational only: badge, filter, counts. It is **never** a
   visibility gate. The owner can always see their own uploads.
3. **No auto-delete** of unsubmitted uploads. The owner deletes leftovers, so the
   page needs a "Delete all not submitted" action.
4. **Private uploads are reviewed when the upload completes,** exactly as library
   uploads are today. Review copies and transcodes start then, so an approved
   item publishes the moment Submit widens it.
5. **Submit is an edit.** It applies the destination and privacy in one
   transaction, by destination kind:
   - **profile:** an audience and persona edit through the existing update
     rules;
   - **collection:** adds a `LibraryItem` reference;
   - **event:** a purpose transition to Event media (below).
6. **"Your media" exists on every instance that can upload, including
   event-only instances** (`profiles` module off). Today gallery media is
   invisible even to its owner when profiles is off: see `Media.php:367-369`,
   `MediaPolicy.php:31` and `Media.php:379-381`. The owner must always be able to
   see, filter and delete their own uploads.
7. **A skipped file still counts at Submit.** A file that matches the owner's
   existing media is not uploaded again; the existing row can be included in
   Submit. The reuse rules are below.
8. **No cross-account storage deduplication in this track.** Deduplication,
   quality upgrades, admin merge and Explore grouping are a separate, later
   track.

## Requirements from the review

### Reserve (private mode)

- **Force private settings on the server:** only-me audience, `discoverable`
  false, `announce` false, no character, no interests, and `submitted_at` null.
  The client must not be able to change them.
  - Today `announce` defaults to true (`StoreMediaRequest.php:80`), and
    `isPublishable` ignores the audience (`AnnouncementPostService.php:403-415`).
    An approved private upload would therefore get a feed post and a follower
    notification.
  - `discoverable` defaults to true (`MediaUploadService.php:91`).
- **Interests:** reserve must not overwrite `last_media_interest_ids`
  (`MediaUploadService.php:188-192`). Move that write, and the interest sync, to
  Submit.
- **Client metadata:** the client sends `photo_metadata` and the raw
  `captured_at` for every upload, not only for events, so Submit can turn the
  row into event media. A file picked or dropped with its folder also sends
  `source_path`, its NFC path inside that folder (at most 1024 characters and
  32 segments; no control characters, backslashes, empty, `.` or `..`
  segments; refused, not rewritten, when it is not NFC). Both are kept as sent
  and shown only to the uploader, in `uploader_only` (see SECURITY.md).
- **Audit:** `recordCreation` stores the private snapshot at reserve.

### Submit: `POST /api/uploads/commit`

- **Input:** destination `{kind: profile|event|collection, ulid?}`,
  `media_ulids` (max 100), privacy fields valid for that kind, and
  `upload_batch`.
- **Atomicity:** one transaction, all-or-nothing on validation. Each row must be
  the caller's own, `ready`, `purpose` Gallery, and not yet submitted, or be an
  allowed reuse. Lock order is user → event → media rows, as in
  `createPendingUpload` and `lockUpload` (`MediaUploadService.php:106-111`,
  `702-717`).
- **Idempotency:** a row already submitted in the same `upload_batch` counts as
  success. Concurrent commits must be safe.
- **Locking reads must find a row.** Under MariaDB, `lockForUpdate()` on a row
  that does not exist locks the gap where it would go, and two people holding the
  same gap deadlock when either inserts. Reserve and Submit look up an earlier
  attempt with a plain read after taking the account and destination locks.
- **Throttle:** a tight named limiter of its own, because Submit notifies
  followers.
- **Audit:** use `auditor->record` with the before and after snapshots.
- **Feed:** set `upload_batch` and `announce` only on rows being submitted for
  the first time. Do this after syncing audience members and before any status
  change, because `ContentAnnouncementObserver` fires on save. Never set
  `announce` or `upload_batch` on media that was already published.
- **Object copies:** any storage copy, such as the review copy made on
  auto-approval, runs after the transaction commits.
- **Profile destination:** goes through the same rules as
  `MediaController::update`. Character media inherits the character's audience.
  Never move media that is already published between identities.
- **Collection destination:** add the `LibraryItem` reference
  (`LibraryService.php:74-99`); the row stays Gallery and only-me. A shared
  collection widens visibility, because `LibraryAccess::canViewItem` ignores the
  gallery audience (`LibraryAccess.php:44-62`), so the client must say so.
  Refuse media linked to a Separate persona.
- **Event destination: transition the purpose.**
  - Check `EventAccess::canView` under the event lock.
  - Run `findExactDuplicateInEvent`, excluding the row itself.
  - Set `purpose = Event`, `event_id`, audience Everyone, `discoverable` false,
    `announce` false, no character and no interests.
  - Clear `duplicate_of_media_id`.
  - Normalise the perceptual hash and fill `photo_metadata`.
  - Parse `captured_at` in the event's timezone and recompute `gallery_sort_at`.
  - Run `groupCompletedPhoto`.
  - Reset review to Pending when the item was auto-approved
    (`moderated_by_user_id` null) and the user does not have the event
    auto-approval exemption.
  - Refuse the transition if the row has a discussion or announcement post, or
    is referenced by someone else's library.
  - Refuse a file whose reported capture time is outside the Event's capture
    window, unless the owner is an administrator
    (`EventCaptureWindow`; docs/event-instances.md, "Only photos taken during
    the Event"). A private reserve for the Event refuses it before signing.
    The draft check (`POST /api/uploads/duplicates` with `draft_ulids`) lists
    such drafts as `outside_window`, so the page skips them before Submit.
  - Event media never transitions back to gallery.

### Destination strategies

`POST /api/uploads`, `POST /api/uploads/duplicates` and Submit take
`destination: {kind, ulid?}` and hand everything kind-specific to one strategy
per kind (`app/Services/Uploads/Destinations`: `ProfileDestination`,
`EventDestination`, `CollectionDestination`, chosen by `UploadDestinations`):

- **Authorization and module gates:** `resolve()` answers 404 for a destination
  the caller cannot use: `profiles` off, an event `EventAccess` does not show
  them (it carries the `events` gate), or no Library access (`library`).
- **Fields:** whether `destination.ulid` is required, prohibited or optional,
  and which destination-specific fields (`character_id`, audience, interests,
  `announce`, `privacy_edits`) the kind takes; the others are refused.
- **Duplicate scope:** the exact check for reserve, the selection check and
  Submit's re-check.
- **Submit:** the locks, the reuse rules for committed media, and what
  adopting or updating a file does.

Reserve and the selection check are throttled per account and destination
kind (`throttle:upload-reserve`, `throttle:upload-duplicates`), never per
destination ulid; a value that is not a kind shares one fixed bucket.

The superseded per-destination upload routes (`POST /api/media`,
`POST /api/events/{event}/uploads`, `POST /api/library/uploads`) stay for one
release for cached clients and the service worker, each with its own named
limiter, and are then removed.

### Reuse of skipped files

- **Allowed:**
  - The owner's unsubmitted row: adopt it.
  - The owner's own media into their own unshared collection.
  - Library media into another collection.
- **Allowed only with an explicit per-file opt-in** (default "leave unchanged"):
  committed gallery media on the same identity getting a privacy edit. Use a
  compare-and-set: the client sends the privacy it showed, and the server
  returns 409 if that has changed.
- **Refused in v1:**
  - Cross-persona reuse.
  - Anything into or out of an event, except a same-event no-op.
  - Rejected or trashed rows, which must never be reusable.
- **Duplicate lookups:** the batch duplicate endpoint returns, for the owner
  only, `{hash: [{ulid, where, reusable}]}` under the existing caps (100 hashes,
  60 per minute). Never return the numeric `id`. Never match across accounts or
  against trashed rows.

### Owner surfaces

- **Badges and filter:** the "Not submitted" badge and a filter appear in the
  owner's media grid, profile grid and Previous/Next
  (`ProfileContentQueries.php:38-43`, `MediaController.php:138-140`).
- **In-review counts:** `SideRailService.php:83` and `sharingCounts` will count
  unsubmitted items as in review. Label them separately.
- **Share links:** an owner can already make a public share link for an only-me
  item. Show the link's state beside the "Only me" label.
- **Bulk delete:** "Delete all not submitted" is one batch call. It must not
  issue a DELETE per file, which would hit `web-writes`.

### Tests that must exist

- **Empty audience list:** an empty specific-people list means only the owner,
  across every surface. Include the three paths that ignore the media audience
  by design: library sharing, event media and character media.
- **Feed:** no feed post or notification before Submit; one feed post per
  submitted batch.
- **Interests:** `last_media_interest_ids` is untouched by reserve.
- **Event transition:** ACL, in-event duplicate, grouping, review reset, and lock
  order.
- **Submit:** idempotent and safe under concurrency; event access revoked
  between upload and Submit is refused.
- **Event-only instances:** the owner can list, view and delete their own
  unsubmitted uploads with `profiles` off. Others still cannot see gallery
  media.
- **Censuses:** route throttle, validation bounds, upload surface, and
  Separate-persona.

## Organizing uploaded files

The [upload organizer](upload-agent.md) exposes owner metadata and a preview of Submit over MCP. The signed-in owner confirms the exact list in Vora.

### Upload before choosing a destination

A null or omitted destination on the private reserve and duplicate check
means the uploader has not chosen yet. The server checks the owner's
unsubmitted files only, charges the normal quota, and creates an Only me
draft. A batch with a null destination kind resumes as unassigned. This
also works when profiles are disabled. It never silently targets a profile,
an Event or an unfiled Library collection.

Once the owner picks a destination, the grid saves it for resume with
`PATCH /api/uploads/batches/{batch}/destination` under the account lock
and the destination's normal access checks. A late private reserve cannot
erase the choice. This operation publishes nothing. Submit still requires
a real destination, rechecks permissions and exact duplicates there, and
applies the final audience. A destination conflict leaves the draft private.

Before Submit, the owner can choose another accessible event without
starting over. Choosing changes the batch's resume hint only. A reservation
already on the wire may still refer to the previous event. It cannot undo
the change. The picker locks during Submit and on an uncertain partial
response so a retry keeps the original destination.

For a new event, the grid rechecks skipped files and sends up to 100
`draft_ulids` at a time to the existing `POST /api/uploads/duplicates`
route. It compares the owner's ready private drafts with that owner's
ready uploads in the chosen event. The response lists only matching draft
ULIDs. These drafts stay private and are excluded from Add. Changing back
can include them again. Submit remains the authoritative duplicate check.

### Returning to the page

A phone can suspend timers and requests while still reporting that it is
online. When the upload page becomes visible again, is restored from the
back/forward cache, reconnects, or notices a gap in its own timers, it runs
one recovery pass for the batch (`useUploadGrid.ts`). Events that arrive
during the pass join it.

- **Live transfers are left alone.** A transfer gets three seconds to report
  progress. A request that stays silent, and has been silent for 15 seconds,
  trips its own stall watchdog early (`uploadWatch.ts`). That is the usual
  408 retry with its existing budget and backoff. A direct PUT renews an
  expired signed URL by replaying the same private reservation, and
  multipart re-signs only the unconfirmed part.
- **The server is asked first.** One bounded read of
  `GET /api/uploads/batches/{batch}` (100 rows a page) runs before anything
  restarts. A failed file whose reservation is already ready becomes
  uploaded without another transfer. A failed check is retried a few times;
  nothing resumes in between.
- **Bounded resumes.** Only transient failures (dropped connection, 408, 429
  or 5xx) resume without a click, at most three times per file. Returning
  again never resets that count. A stopped, removed, discarded or permanently
  refused file never restarts. Submit, destination and privacy never change.
- **Sign-in and account.** A 401 or 419 pauses transfers without releasing
  reservations or confirmed parts, and asks the owner to sign in in a new
  tab. On return the page reads itself again and adopts the new form token
  only for the same owner. A batch that this session's account can't see,
  or a different owner, stops the page for good.
- **Interrupted Submit.** After a Submit fails part way, the page reads the
  batch and leaves out files the server already committed. The owner submits
  the rest explicitly.
- **Tabs.** Where the browser supports Web Locks, each file's transfer holds
  a lock named after its hash. A second tab waits and then finds the file as a
  duplicate instead of sending it again. A file kept on this device also holds
  a renewable claim in the device queue (below), which #508's worker can see.

Physical lock and unlock behavior is recorded separately with #238.

### Reminders when a transfer stops

A suspended page cannot run a timer, so the server sends at most one push
when a transfer stops moving (#509). It is off until the owner turns it on.

- **Opt-in per device.** While files upload, the page offers "Remind me on
  this device if uploading stops" (`UploadReminderOptIn.tsx`). Checking it
  may ask for notification permission, and nothing else does: not loading
  the page, not dropping files. Refusing leaves the upload untouched. The
  choice is `push_subscriptions.upload_reminders_at` for that device's
  subscription (`PUT /api/uploads/reminders`). Unchecking it turns off only
  upload reminders. Removing the subscription removes the choice. Browsers
  without Web Push, including ordinary Safari on iPhone, keep the bell and
  the recovery above.
- **The page's report.** Only while the device is opted in, the page sends
  `POST /api/uploads/batches/{batch}/reminder` with a state (`active`,
  `paused`, `stopped`, `finished`), the number of files left and the sum of
  per-file percentages (`uploadReminders.ts`). It reports a state change at
  once and progress at most once a minute. It sends no per-file requests.
  Stop, discard, Start over, moving to another batch and closing the page
  report `stopped`. Sign-in, account and destination notices pause reminders
  while work remains. Nothing left to send, including drafts kept private
  for later, reports `finished`.
  The server keeps one `upload_reminders` row per account and batch with
  counts, timestamps and a keyed hash of the session. It never stores names,
  paths, destinations or URLs. Reports carry a sequence number, so a late
  `active` cannot undo a stop. The limiters are `upload-reminder-signal` and
  `upload-reminder-opt-in`. Each account tracks at most 20 batches, and rows
  expire.
- **Progress.** Progress means the reported percentage grew or the count
  fell. A reserve or multipart part signature also counts. The first successful
  completion of each file reduces the outstanding count under the upload
  lock, so a worker can finish the batch while the page sleeps (#508). Server
  processing of finished files, such as thumbnails and transcoding, does not
  count. Repeating the same numbers does not count.
- **Sending.** `uploads:send-reminders` runs every minute. A batch is due when
  it is `active`, has files left, and has shown no progress for
  `media.upload_reminders.delay_minutes` (10 to start, `UPLOAD_REMINDER_DELAY_MINUTES`).
  Each row is claimed with one conditional update. Overlapping runs, retries
  and a completion that lands first therefore send nothing twice. Before
  sending, the dispatcher checks the device, its opt-in, the account and the
  state again. With database sessions, it also checks that the reporting
  session is still the account's. Sign-out forgets that session's rows. When
  another account registers the browser, the old account loses the
  subscription. A batch is reminded once. All due batches on a device become
  one push, and a device gets at most one per hour.
- **The push.** It goes only to the opted-in subscription, never to the
  account's other devices, and never to the bell. Unread counts do not change.
  The title is the app name and the text is "Open Vora to continue your
  upload." It names no file, place, person or count. It carries only `/upload`.
  `public/sw.js` focuses an open upload page or opens `/upload`. The page then
  checks the signed-in account and batch with the server, as above. The push
  never submits, discards or starts an upload. If the device is now signed in
  to another account, that account sees only its own uploads. Failures log
  the error class only.

Android and installed-iPhone delivery still need checks on physical devices
(#238, #510).

### Keeping files on this device

While a batch uploads, the page copies a bounded set of photo originals into
IndexedDB (`vora-upload-queue`), so a reopened page can continue them without
the picker. Uploading starts at once and never waits for these copies. The
server's batch stays authoritative: the copies are never a source of what to
submit, who may see it or where it goes.

- **What is kept.** For every selected photo or video: its name (or folder
  path), type, size, modification time, selection order, and, once reserved,
  the server's media id and the file's SHA-256. Bytes are kept only for photos
  (a Live Photo's still and clip together, or neither), stored as the
  browser's own Blob, never base64. Videos stay on the resumable multipart
  path. A file's identity is a random item id, never its name, size or dates.
  No signed URL, cookie, bearer or CSRF token is stored.
- **Which files.** One writer copies one file at a time, in short
  transactions, asking the page for the next file only when it is free. It
  prefers the files furthest back in the queue (the ones still unsent when an
  interruption comes), and skips files about to start or already sending,
  confirmed duplicates and repeats, and any file too large for what is left.
  No progress event writes storage.
- **Budgets** (`UPLOAD_QUEUE_LIMITS` in `uploadQueueStore.ts`, first defaults
  for #510 to tune):
  - at most **100 MiB (104,857,600 bytes)** staged across the origin: every
    tab and the worker;
  - at most **100 MiB of attempted writes per batch**, cumulative across
    reloads. Space freed by finished uploads is not refilled, so a 1 GB
    selection uploads in full while attempting at most 100 MiB of local writes;
  - at most **10% of the free space** `navigator.storage.estimate()` reports,
    counting what the queue already wrote and its pending reservations.
  A file's size (both halves of a Live Photo) is reserved in one transaction
  before any bytes are copied, so two tabs and a worker can't take the same
  last space. Failed and abandoned writes stay charged to their batch.
  Startup recounts the origin total from what is actually kept, so a restart
  never charges the same bytes twice. When the browser refuses a write for
  quota, staging stops on every tab for 10 minutes; nothing retries in a loop.
  Without IndexedDB or a usable estimate, uploads work as before with the
  count-only checkpoint in `uploadRecovery.ts`. These caps never limit what
  can be selected, sent or stored on the server.
- **When copies go.** A copy is deleted when its file is confirmed on the
  server, found to be a duplicate, removed, or its batch is submitted,
  discarded or started over. A tombstone keeps a late write from bringing a
  removed file back, and a discarded batch is never staged again. Sign-out
  clears every account's copies; a different account signing in clears the
  previous one's; anything older than **7 days** is deleted at the next
  startup, along with damaged records and abandoned writes. "Clear local
  copies" deletes this account's copies (drafts already uploaded stay) and
  leaves their batch budgets spent. The page tells the owner how many files
  are saved for recovery and how much space they use, and asks them to keep
  Vora open for the rest. It never promises a whole selection survives.
- **Reopening.** The queue is keyed by the signed-in account, so another
  account, even with the same batch id, never sees its names, previews or
  bytes. After the page checks the account and its batches, a batch the server
  says has ended (submitted or discarded elsewhere) is deleted locally, never
  revived. Continue rebuilds ready tiles from the server, resumes a kept file
  with an unfinished row on that row (a finished one counts as uploaded), and
  checks a kept file that was never reserved like a new selection. A batch
  that closed before its first reservation is offered from the device alone,
  even across repeated interruptions. Removing the final draft leaves any
  unreserved files available through Continue. A whole-batch discard marks
  the batch under the account lock, as does deleting all drafts in the
  batches it touches. A late reservation cannot reopen a discarded batch,
  even if a stop arrived first. An empty batch predating that marker has unknown
  history and keeps the earlier behavior of ending recovery.
  Only the files not kept are named for selecting again; their names are then
  handed to the page and no longer stored. Each kept file is checked first: a
  size mismatch or an unreadable first byte means it is named instead. Nothing
  is submitted automatically.
- **Claims.** Each kept file's transfer holds a claim in its queue entry
  (60 s, renewed while it runs). A claim never renewed is abandoned and can be
  taken over; facts recorded under a claim that was taken over are refused.
  The store and writer (`uploadQueueStore.ts`, `uploadQueueWriter.ts`) use no
  window, DOM or localStorage, so the service worker can share them.

### Continuing in the background

Where the browser supports Background Sync (Chromium on Android and desktop),
the service worker may finish a few kept photos after the upload page is
hidden or closed (#508). It is best effort: the browser decides when the
event runs and may stop it at any moment, and a locked phone may make no
progress. The page says so next to the local copies note ("may finish a few
small uploads in the background, and may use mobile data. A locked phone may
pause them."). Elsewhere, and whenever anything below is missing, the page
uploads exactly as before.

- **How it is served.** `public/sw.js` (push, notification clicks, the share
  target) loads `/build/sw-upload-sync.js` with `importScripts`, inside a
  `try`, in its own section at the end. That classic script is built from
  `resources/js/sw/upload-sync.ts` by the second pass of `pnpm run build`
  (`vite build --mode sw`, see `vite.config.ts`). Where it is missing (the dev
  server) or fails to load, only background uploads are off. Every page
  registers the worker through `serviceWorkerRegistration.ts` with
  `updateViaCache: 'none'`, so a new bundle is picked up on the next update
  check. The upload page asks the active worker to acknowledge the handler
  before preparing photos. An old worker or a missing script times out
  after two seconds without delaying foreground transfers.
- **When.** When the page is hidden (or unloaded) with prepared files, it
  registers one sync tag, `vora-private-uploads`; registering it again while
  pending is coalesced by the browser. Nothing is registered with data saver
  on, after Stop, while a sign-in or account notice shows, after Submit, or
  where the browser refuses the registration (then the page stops trying until
  it reloads). There is no polling, no silent push and no timer outliving an
  event. Overlapping events share one run.
- **What it sends.** Only photos already kept on this device by the queue
  above and **prepared** there: while it waits, the page prepares up to 8 kept
  files furthest back (never the files it starts next, one at a time, never
  while it prepares its own) with the same `preparePhoto` it uses itself
  (hash, thumbnail, display copy, perceptual hash, metadata facts), and keeps
  the derivatives with the original, charged to the same budgets. A file the
  page later sends itself reuses them. The worker prepares nothing, copies
  nothing, never refills a budget and never touches videos; a HEIC photo
  without its display copy, a Live Photo missing a half, or a file whose copy
  is gone is left to the page. Only batches with a destination recorded by the
  page are sent, with that destination, privately (only you), with the same
  reserve body as the page (`privateTransfer.ts`) and the file's persisted
  `upload_request_id`. Both senders replay the destination used at the first
  attempt so the server can identify the reservation even after a change
  to the current destination.
- **Limits** (`BACKGROUND_UPLOAD_LIMITS` in `backgroundUpload.ts`, first
  defaults for #510): 8 files and 32 MiB per event, including failed
  attempts and repeated PUTs. Larger files stay on the page. No
  new file after 75 s and the transfer in flight paused at 120 s (its
  reservation is kept); 3 tries per request with at most 10 s between them.
  A longer `Retry-After` (429 or 503), going offline or running out of time
  ends the event, and the browser retries it later with its own backoff
  (never on its last chance). A refusal (403, a duplicate, a changed
  destination) is never retried here: the file goes back to the page.
- **Who.** Before sending, the worker reads `/upload` with the browser's own
  cookies and `redirect: 'manual'`: a redirect (sign-in, approval, a ban
  notice) or a page without the account id means nothing is sent. Only that
  account's files are sent, with that page's CSRF token, held in memory for
  the event. A sync event after sign-out finds the queue already cleared.
- **One sender.** The worker takes a file only when its Web Lock
  (`vora:upload:<sha256>`) is free and it can claim the file's queue entry;
  a visible page waits for the same lock, then finds the file finished, or
  takes it over with the worker's reservation. Each confirmed step (original,
  clip, display, thumbnail) is recorded under the claim, so a restarted worker
  or the page never sends confirmed bytes again; a claim taken over cannot
  record anything. An earlier attempt's reservation is checked against the
  batch first, and a lost completion response is confirmed from the batch,
  never repeated. URLs that expire are renewed under the same request.
- **The owner wins.** Stop, leaving the batch, removing a file, discarding,
  Submit and sign-out are checked before every step, and the page tells the
  worker at once over a `BroadcastChannel`. A removed or discarded file's own
  pending reservation is released; a file the worker finished before a removal
  reached it is deleted as an unsubmitted draft. The worker ends at private
  completion: it never submits, shares, moderates or deletes drafts.
- **Coming back.** The worker posts progress (`sending`, `uploaded`,
  `deferred`, `ended`; ids only) to open pages, and leaves a finished marker in
  the queue. The page shows those files as uploaded and counts them ("N files
  finished in the background"), and its return check (#507) applies markers
  it missed while frozen. Nothing is submitted automatically.

Measurements and physical-device checks for these defaults are tracked in
#510 and #238. The opt-in procedure, the `?upload-debug=` readout, generated
fixtures and the container measurement are in
[Upload storage benchmark](upload-benchmark.md).
