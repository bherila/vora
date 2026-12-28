# Media: moderation and privacy

Two orthogonal concepts govern who can see a media item: **moderation** (an
internal admin review) and **visibility** (an owner-chosen privacy level). Both
are built as reusable enums + traits so future user-owned content (e.g. Stories)
can adopt them without duplication.

A viewer hiding an item from their own view is neither: it changes nothing for
anyone else. See [Hidden items](hidden-items.md).

## Moderation (silent admin review)

Every upload starts at `moderation_status = pending`. An admin reviews it for
legality and TOS/AUP compliance and approves or rejects it. An
[Event's hosts](../event-instances.md#event-hosts) review that Event's uploads
too, through `POST /api/events/media/{ulid}/review`. Both go through
`App\Services\Media\MediaReview`, with the same version and review-copy checks.

An administrator can exempt an account from review on the Users page. With
`users.uploads_auto_approved`, the account's profile pictures, profile uploads
and Library uploads are approved as soon as they finish. With
`users.event_uploads_auto_approved`, the same happens for its Event uploads,
for events it can view. Either exemption needs a verified email. An automatic
approval goes through the same immutable reviewed-copy path as an admin's,
including for videos. It records no reviewer and leaves a note naming the
exemption. A storage failure leaves the upload pending instead. Only uploads
that finish after the exemption is granted are affected, and removing it does
not withdraw earlier approvals.

- Enum: `App\Enums\ModerationStatus` (`pending`, `approved`, `rejected`).
- Trait: `App\Traits\Moderatable` — `approve()` / `reject()` (record reviewer +
  timestamp + notes), plus `pendingReview` / `moderationStatus` scopes.
- Admin API: `GET /api/admin/media` (all items, any owner/visibility/status),
  `POST /api/admin/media/{id}/moderate` and
  `GET /api/admin/media/processing-state?ids[]=…`.

With Events on, `/admin/media?events=hide` (and `events=hide` on the list API)
leaves out exactly the uploads that **Events → Awaiting review** lists. The
[admin work queue](../conventions/moderation.md#the-admin-work-queue) links
there. Without it, or with Events off, the page lists every upload.

### Review queue performance

Building the queue and answering a moderation action never wait on object
storage beyond what the action itself needs (the source existence check and
the immutable review copy). Rows are shown with their **cached** processing
state; rows that still need a worker result (a pending video's stream, a
photo's PDQ hash that raises duplicate flags) are read in the background:

- The list response's `refreshing` names every shown row still waiting on a
  worker result, so each open page polls it. A background read
  (`RefreshMediaProcessingResults`, at most 50 rows per page, at most 20 s of
  lookups per job, one attempt) is dispatched only for rows not already queued
  in the last minute, however often or by however many administrators the page
  is loaded, and at most 20 such jobs a minute across all administrators
  (`MediaProcessingRefresh::MAX_JOBS_PER_MINUTE`); past that a page shows
  cached state and the scheduled run resolves the rows; reaching that budget
  logs a warning ("Media processing refresh job budget reached") at most once a
  minute. The list and `processing-state` share a per-administrator limiter
  (`throttle:admin-media-review`, 120 requests a minute); a refused request gets
  a JSON 429 with `Retry-After`, and a warning ("Admin media review rate limit
  reached") is logged at most once a minute per administrator. Either warning
  seen often means the number is too low for how the queue is used. The moderation response carries `refreshing: true` for its
  row. The scheduled `media:resolve-derived` run is the fallback, so a missing
  queue worker or failed job delays a result and never hides it.
- The page polls `processing-state` (database only, admin only, at most 50 ids
  per request, so more rows are split into batches) every 8 s, up to six times,
  merges only the stream state, duplicate flag and cross-account summary into
  those rows, and stops polling a row once its `pending` is false (stream
  resolved, or PDQ hash read). The cross-account summary is recomputed for the
  polled rows only, each compared with the bounded scan
  (`GlobalMediaDuplicateService::summariesForRows()`, the same result the list
  gives a row in the scan, without its pairwise pass). A finished lookup can
  flag another row (the newer photo of a pair that was already hashed, or a
  cross-account match), so whenever a poll sees a row finish, the page re-reads
  the flags of the other shown rows once.
- A moderated row is updated in place, or removed when it no longer matches the
  filter, instead of reloading the queue. Filters, loaded rows and other rows'
  HEIC/HEIF original checks are kept; the moderated row's check is cleared.
  "Load more" asks for rows after `offset` = rows still held at their place in
  the server's order − moderations in flight (a row seen twice is dropped, a
  skipped one would never show). A moderated row no longer counts as held even
  when it stays on screen, because under **all** (pending rows first) it moves
  behind the rows not loaded yet. Load more asks again if a moderation starts
  while it is in flight, so moderating cannot make it skip a row. Responses for
  an earlier filter are discarded, and a page emptied by moderation is fetched
  again once, after every moderation in flight has answered; if that fails, the
  page says so and offers **Try again** instead of retrying in a loop.
- Moderation is optimistic: the row leaves the filter (or, under **all**, shows
  its new status) as soon as Approve or Reject is clicked. If the server
  refuses, the row comes back where it was, as it was, with the error, so the
  action can be retried. The server's answer replaces the row when it arrives.
- A video is reviewed from its review copy, made as soon as its upload
  completes (the `PrepareVideoForReview` job, with the scheduled
  `media:prepare-videos-for-review` run every minute as the fallback). It is
  listed only once the copy exists; until then the list's `preparing_videos`
  counts it and the page says how many are being prepared (every 8 s, for
  about two minutes, it re-reads the order from the top until it has seen
  every row it holds, and adds the new rows up to the last of them in place,
  so the held rows stay the start of the order and "Load more" skips none),
  and approving it is
  refused with 409 `review_copy_pending` (the Event viewer shows it with
  Approve off). A listed video's review version therefore does not change
  while the page shows it.
- An approval carries the row's `review_version`. If the stored bytes changed
  after the page loaded anyway (a re-upload, a new cover, or a page loaded from
  an Event viewer before the copy existed), the server refuses with 409
  `review_version_changed` and returns the row as it is now. The page shows
  that row (new review version, and no stream left over from the copy it
  replaced, which would otherwise request a playlist that now answers 404) with
  a note to check it again, then approve.
- Bulk actions: each card has a checkbox, and **Select all on page** selects
  (or clears) every loaded row. **Approve selected** and **Reject selected**
  update every selected row at once and send them through the same per-row
  endpoint, at most `BULK_CONCURRENCY` (4) at a time, so each row keeps its own
  lock, review-version check and error. One summary says how many succeeded;
  failed rows come back. Rejecting more than one asks for confirmation first,
  and a HEIC/HEIF photo whose stored original has not been checked is left
  selected rather than approved. A filter change or reload clears the
  selection; the write backstop (`throttle:web-writes`) bounds the requests.
- A background result is applied only to the row it was read for: not after
  the row was rejected, and not after its review copy changed
  (`HlsService::ensureResolved()`).

A pending video's stream is looked up only from its review copy; an output
mapped for the original by an older transcoder configuration is not used.

### Rejected videos

Rejection deletes the review copy, clears the stream reference
(`hls_content_id`) and similarity record, and the video is never resolved again:
not by the queue, its refresh, playback or the schedule. Where the transcoder
also scans original uploads, the original would otherwise stay eligible, so
`media:exclude-rejected` marks it for the transcoder to skip; see
[s3-hls-integration.md](s3-hls-integration.md#rejected-videos).

**The review is silent.** The uploader must never learn the moderation status.
This is enforced by serialization: `MediaPresenter::ownerView()` omits all
moderation fields and the uploader; only `MediaPresenter::adminView()` (used
exclusively by admin routes) includes them. A unit test asserts the owner view
never contains those keys.

## Visibility (owner privacy)

The owner chooses who may see an item once it has been approved.

- Enum: `App\Enums\Audience`: Everyone, Followers, Mutuals, or Specific people.
  An empty Specific people allowlist is owner-only.
- Trait: `App\Traits\HasPrivacyPolicy`: audience checks apply to both listings
  and direct links. Discoverability is separate; a link never bypasses access.
- Persona-authored media inherits that persona's audience. A Library
  collection's related-persona link is organizational only and grants no access.

Library sharing uses explicit item/collection recipients. Current and future
uploads and original notes in a shared collection are included. Items saved from
someone else remain private to their saver, including in a shared collection;
they cannot be reshared to bypass the source audience or block graph. Original
notes stay private unless explicitly shared or placed in a shared collection.
Viewing permits durable Save for accounts
with Library storage enabled. Revocation prevents further access through the
share, but does not remove existing independent saves. Saved media is still
subject to moderation, and has no access to the source discussion or metadata.

### Public share links

An administrator can allow an account to create public share links (Admin →
Users → Public share links). A link shows one approved, ready gallery photo or
video to anyone who has it, without signing in: no comments, no other media, and
never a video's original file. The account may link anything it uploaded, and
someone else's item only while that item is shared with Everyone and the account
can see it. Every link expires after 1, 7 (default) or 30 days.

The uploader can opt in to a preview for each new link. Existing links and
new links default to off. Messaging apps may retain the title and image even
after revocation or expiry. Preview tags omit the byline. Without a thumbnail
or video poster, only the title is offered. Signed-in pages and unavailable
links publish no media preview tags.

The preview URL rechecks the link and uploader on every fetch. It uses GD
to re-encode a bounded thumbnail or poster as a JPEG, applying the current
reader crop and admin override. It never reads the original or writes a new
storage object. The image shares the existing image rate limit. Recognized
link preview requests and HEAD requests do not increment the view count.
User-agent matching is approximate and has no effect on permissions.

Each request to the page, image or HLS proxy re-checks the link
(`ShareLinkService::isUsable`). A link stops working when it expires or is
revoked, when the item is rejected, deleted or narrowed from Everyone (for a link
to someone else's item), when its persona is deleted, when the owner is
deactivated, disabled or hidden by a ban, or when the creator loses the
permission or access. Persona media names only the persona.

A signed-in visitor who can see the item anyway is sent to `/m/{ulid}`, whatever
state the link is in: the link only adds access, and that is decided when it is
opened. A guest who reaches an unavailable link can sign in and return to it.

The creator, the item's owner and administrators can see and revoke links; only
the creator can copy one again. Tokens are stored hashed for lookup and
encrypted for the creator's copy. Responses are `no-store`, `noindex`, and send
no referrer.

### Privacy check

`/me/privacy` lets an owner review who can see their profile and persona media.
It reuses the Library's Profile media view (`ProfileMediaView`, variant
`privacy`) and the owner listing (`GET /api/media`), so filters, bulk privacy
edit and pagination are shared. Its groups, widest first:

- **Public link**: items with an unrevoked, unexpired public share link,
  whatever their audience and whoever created the link. A link can still be
  refused on a visit for the reasons above; the check lists it so the owner can
  revoke it.
- **Everyone, in Explore** and **Everyone, not in Explore**: the Everyone
  audience split by `discoverable`.
- **Followers**, **Mutuals**, **Chosen people** and **Only me**.

`audience=explore|unlisted|public_link` filters the listing. `sharing_counts=1`
adds `meta.sharing_counts` (`explore`, `unlisted`, `public_link`, `in_review`),
computed under the same filters as `meta.audience_counts`. Each owner-listed
item carries `active_share_link_count`. Items awaiting review are called out,
because nobody else can see them yet.

The feed and post pages show the author, and only the author, who can see each
of their own posts (`owner_privacy` in the post payload), as an inline label in
the byline. The owner's story list uses the same label.

## Views and downloads

Event media records views, video plays and downloads of the original
(`App\Services\Media\MediaAccessLog`). Who sees what was decided as follows:

| Who | Sees |
| --- | --- |
| Anyone who can see the item | Its totals: views and downloads, in the viewer ("12 views · 3 downloads") |
| The uploader | The same totals. Never who viewed or downloaded it |
| Admins | Everything: who viewed, played and downloaded what, when, and how many bytes |

Admins find this in three places. **Admin → Operations → Views & downloads**
(`/admin/media-stats`) shows totals and bandwidth for a date range (at most a
year), by Event, and each Event's top 50 items by views, downloads or
bandwidth, linking to the viewer. In the Event viewer, the admin-only
**Activity** section lists who viewed, played and downloaded the item on
screen, newest first, within the retention period. From an account in
**Admin → Users**, **Views and downloads** (`/admin/media-stats?user_id=N`)
narrows the totals to that person's uploads and lists what that person viewed,
played and downloaded, within the same retention period. The JSON behind all
three is under `/api/admin/media-stats` and `/api/admin/media/{ulid}/access`,
behind `can:admin-only`.

- **What counts.** A view is the viewer showing the item for 1.5 seconds,
  so paging past it does not count. A play is fetching a video's manifest. A
  download is starting the original (Event download, saved Library item, or
  each item in a ZIP), with the bytes actually sent and whether it finished.
  Views and plays count once per person, item and day (UTC). Downloads count
  every time. The uploader's own use never counts.
- **Where it is kept.** `media_access_events` holds the per-person records for
  admins, with no IP address, and `media_daily_stats` holds the per-item
  daily counts (no personal data). `media:prune-access-logs` runs daily and
  deletes access events older than `MEDIA_ACCESS_LOG_RETENTION_DAYS` (90) and
  the playback security trail (`media_playback_audit_logs`, which has IP
  addresses) older than `MEDIA_PLAYBACK_AUDIT_RETENTION_DAYS` (90). A blank
  or `0` setting, or a legal hold on the person, keeps the records. Daily
  counts are kept.
- **Bandwidth.** Originals and ZIPs stream through the app, so their bytes
  are exact. Display copies, thumbnails and video segments are handed to the
  object store by redirect, so their bytes are not counted here; the object
  store's own metrics cover those.
- **Messages.** In a 1:1 chat the sender sees that the recipient opened a
  photo, and can unsend only until then (see `ChatService`). That is the
  chat's own rule, separate from the counts above.

## How they combine

`MediaPolicy` ties them together:

- The **owner** (and admins, via `before()`) can always view their own media,
  regardless of review state — so users can see their own uploads immediately.
- **Other users** can only view an item once it is **approved** *and* its
  visibility permits it. A pending or rejected item is never exposed to anyone
  but the owner and admins.

## Reusing for new content types

To make another model moderated and/or privacy-aware:

1. Add the matching columns (`moderation_status`, `moderated_by_user_id`,
   `moderated_at`, `moderation_notes`, and/or `audience`, `discoverable`, `user_id`).
2. `use` the `Moderatable` and/or `HasPrivacyPolicy` traits and cast the enums.
3. Serialize through a presenter that hides moderation from owners, mirroring
   `MediaPresenter`.
