# Event photo viewer (redesign)

**Status: in progress.** The table below says which parts are built. Each
pull request that builds a part marks it here and updates the user-facing
docs: [Event photo versions](event-photo-versions.md), [Event
instances](event-instances.md) and [Event attendee UX
validation](event-ux-validation.md). The screens are drawn in the design
mock, which is private to the project owner:
https://claude.ai/artifact/SEWy2gwr8pRgH8s6LSX42U. Where the mock and this
document disagree, this document wins.

| Part | Status |
| --- | --- |
| Layout: sidebar and phone details (remembered per browser), navigation, actions without a ⋯ menu, tooltips, the heart, comments, Report… and Delete… | Built |
| The photo scaled down to fit | Built |
| Save as a toggle with unsave | Built |
| Version strip in the top bar, version picker, Ungroup | Built; see [Event photo versions](event-photo-versions.md) |
| Full size (click to zoom) | Built |
| Sharing section and sheet, Send privately, Copy link | Built |

The viewer is `EventMediaDialog` in `resources/js/events/EventDialogs.tsx`: the
full-screen view that opens from an Event gallery and returns to the same
scroll position. The redesign gives the photo the room, removes the ⋯ menu and
keeps every existing control. Explore and `/m/{ulid}` are out of scope.

## Layout

### Wide screens (`lg` and up)

Two columns: the photo, and a sidebar 360 px wide that can be hidden.

- **Top bar:** Back, the title (Event and capture time, for example
  "Shower · Fri, Jul 31, 5:17 PM") with the uploader and file name below it,
  the version strip, and the sidebar toggle. No "Version 1 of 2" text: the
  ring on a thumbnail marks the version on screen.
- **Sidebar, top to bottom:**
  1. Position ("2 of 982") with previous and next.
  2. Favorite, Save and Download, as labelled buttons.
  3. Capture time, the file line (format, pixel size, file size) with an
     (i) that explains what the original's metadata shares, and, for a group,
     the version line with **Ungroup…**.
  4. Sharing (see below).
  5. Comments.
  6. At the bottom, quiet links: **Hide**, **Report…** and **Delete…**.
- **Hidden sidebar:** the top bar gains the position with previous and next,
  and Favorite, Save and Download as icon buttons with tooltips. Ungroup,
  Sharing, Hide, Report and Delete need the sidebar.
- The sidebar toggle is one button (`aria-pressed`, shortcut **I**), with no
  separate close button. Whether the sidebar is shown is remembered per
  browser in `localStorage`, shown by default. It is a convenience: a storage
  failure falls back to the default.
- The organizer review panel (`ReviewPanel`) and the "Hidden by admin" notice
  stay at the top of the sidebar when they apply.

### Phones and narrow screens (below `lg`)

- One row under the photo, which never wraps or scrolls sideways: the version
  strip on the left; Favorite and the details toggle on the right.
- The details toggle (`aria-expanded`) shows or hides the details region:
  Save and Download as labelled buttons, capture time and file, the version
  line with Ungroup…, **Sharing…**, Comments, then Hide, Report… and
  Delete…. It starts hidden and is remembered per browser, separately from the
  wide-screen sidebar.
- Sharing… opens a bottom sheet with the same content as the wide-screen
  Sharing section. Send privately runs inside the sheet.
- Phones in landscape keep today's behaviour: the header hides and a tap on the
  photo shows or hides it.

### The ellipsis rule

A label ends in "…" when it opens a dialog, sheet, menu or mode: Ungroup…,
Hide… (a photo with versions), Report…,
Delete…, Sharing… (phone), Send privately…. Plain actions have no ellipsis.

## The photo

- **Switching photos.** Choosing a version, using the arrows or swiping
  keeps the same full-screen dialog open. While the next details load, an
  ordinary still stays visible with its controls inactive. You can close
  the viewer during the wait. Between ordinary stills, the current photo
  stays in place until the incoming image loads or fails, including a retry
  through the protected route. The first photo can show its thumbnail while
  loading. Zoom, drafts and actions belong to each item.
- **Preloading.** Once a photo loads, prepare the previous and next items
  and the other versions in the visible strip. Use the authorized detail
  response and decode its display image. In the gallery grid and expanded
  version picker, a brief hover or keyboard pause prepares just that photo.
  Save-Data and 2G skip preloading. Never request download links or video
  playlists in advance. Fetching an Event playlist records a play.
- Swipe left over a fitted photo for the next gallery item, or right for
  the previous one. This follows the arrows in the current sort and filter.
  Use the thumbnail strip to change versions. At full size, drag to pan.
  Swipes starting within 24 CSS pixels of either screen edge are left to
  the browser or operating system.
- **Scale down to fit.** The photo always fits the space left by the bars, the
  sidebar and, on phones, the details region, keeping its shape. It is never
  enlarged past the display copy's own size. The page itself never scrolls:
  on phones, opening details shrinks the photo, and the details scroll inside
  their own region.
- **Full size.** A click or tap on the photo switches between fit and full
  size, which is the display copy at one image pixel per CSS pixel, centred on
  the point clicked. Drag or scroll to look around. A chip reads "Full size"
  with a **Fit** button. A second click, **Z**, or Esc returns to fit, and so
  does changing photo or version. If the photo already fits at full size, the
  photo is not clickable. On phones, swipes pan instead of changing photo
  while zoomed, and pinch-zoom still works. Phones in landscape keep the tap
  for the header (above) and use pinch to zoom. At full size the photo itself
  takes keyboard focus, and with focus there the arrow keys scroll it; elsewhere
  ← and → still change photo. The **Fit** button stays in place (shown only on
  keyboard focus at fit, as "View at full size"), so focus is not lost.
- Full size uses the image already loaded. It never fetches the original,
  which keeps memory bounded on iOS.
- Videos keep their player. They have no versions and no zoom.

## Favorite, Save and Download

| Control | Kind | Meaning, as its tooltip says |
| --- | --- | --- |
| Favorite (heart) | Toggle | Public: attendees who can see this photo see that you favorited it. |
| Save (bookmark) | Toggle | Private: adds it to your Library. Only you see it, and you keep it if you leave the Event. |
| Download | Action | The original file (size and format) to this device. Shown only when the viewer may download the original. |

- Every control has a shadcn tooltip, which also shows on keyboard focus. The
  tooltips replace the paragraph that explains Favorites and Library today.
- Labels appear wherever the buttons have them (wide-screen sidebar, phone
  details); icon-only buttons (top bar, phone row) rely on the tooltip and an
  `aria-label`. Within one place, all three follow the same rule.
- **Toggles** use `aria-pressed`, a filled icon when on (the heart in rose, a
  solid bookmark) and the labels Favorited and Saved.
- **Optimistic updates.** The state flips at once. Each button has at most one
  request in flight and ignores clicks until it settles. On an error it returns
  to the last confirmed state and shows an error toast, for example "Couldn't
  add the favorite. Try again." `FavoriteButton` already works this way.
- **Save** posts `/api/library/save` and shows "Saved privately to your
  Library. Organize…", where Organize… opens the collection dialog.
- **Unsave** deletes the Library reference with
  `DELETE /api/library/items/{ulid}`. If that item is in any collection, ask
  first, naming how many, and only then remove it; that case is not optimistic.
  It reads the item's collections when you unsave (`GET
  /api/library/items/{ulid}` returns `collection_ulids` to its owner), so the
  viewer payload is unchanged.

## Versions

- **Strip.** The top bar (wide screens) or the phone row shows the versions as
  thumbnails. It never grows, wraps or scrolls. On wide screens up to four
  versions show in full; past that, three and **+N**. On phones up to five
  show; past that, four and +N.
- **Version picker.** +N opens a picker: a dialog on wide screens and a
  bottom sheet on phones. It shows every visible version large enough to
  compare, labelled "Preferred" or "Version 2" and, when the group has
  several uploaders, the uploader. Choosing one shows it and closes the picker.
  A version chosen there takes the strip's last slot, so the ring stays
  visible. ← and → step through versions. The picker also offers Ungroup….
- The strip stays in the top bar even when the sidebar is hidden (decided; the
  mock's "strip in the sidebar" option is dropped).

## Ungroup

**Ungroup…** replaces today's **Remove…** beside the version strip, and runs
where it starts.

- On wide screens it turns the sidebar into the Ungroup panel, opening the
  sidebar if it was hidden; Cancel puts it back as it was. On phones the
  details region becomes the panel and the action row steps aside.
- The panel shows every version at a size you can compare, each marked
  **Stays**, **Taking out**, **Admins only** (🔒, another uploader's version,
  for a non-admin) or **Has to stay**. Tap to mark. One version always
  stays. The photo shows the version last tapped.
- **Ungroup N versions** commits: each marked version becomes its own photo,
  and nothing is deleted. Permissions are today's: uploaders take out their
  own versions, Event administrators any version.
- Until you commit or cancel, everything else is hidden or inert: Back, the
  strip, previous and next, the sidebar toggle, the arrow keys and zoom. Esc
  cancels.
- Ungrouping several versions at once is new. Today the `separate` action of
  `POST /api/events/media/organize` takes exactly one file. It should take the
  marked set (bounded) in one transaction, so a partial failure cannot leave
  the group half split.

## Sharing

Sharing settings are **per version**: each version is its own photo with its
own owner and download setting. Nothing is copied across a group. When the
group has more than one version the section reads "Sharing · this version",
and Send privately sends the version on screen.

### The uploader

The Sharing section (a collapsible section on wide screens, a sheet on phones)
lists every way this photo reaches people:

- **Who can see it:** "Everyone with access to {Event}". This is read-only:
  the Event decides.
- **Who can download the original:** three radio cards with the existing
  modes of `PUT /api/events/media/{ulid}/original-download`: Follow the Event
  (showing the Event's current default), Everyone who can see it, and Only me
  and the organizers. A choice saves at once and reverts with an error if the
  request fails. The help line stays: others can still view and stream it,
  and nobody can download without signing in.
- **What the original includes:** shown when the original carries location,
  capture time or camera details (the stored metadata flags): anyone who
  downloads the original gets these too.
- **Sent in Messages:** each chat where this version is still in the
  conversation, newest first. Chat's own rules apply: you can unsend until the
  recipient opens it, and an unsaved message disappears for both of you 12
  hours after they first view it (see `ChatPrivacy`). So a row shows
  **Unsend** while it is unopened, then "Opened" and, unless either of you
  saved it in chat, when it expires. Unsend asks first ("Unsend removes it
  from your chat with {name}. If they saved it to their Library, they keep
  that copy.") and then calls the existing
  `DELETE /api/chat/conversations/{c}/messages/{m}`.
- **Send privately…** opens the chat picker.
- The closed section summarises it, for example "Follows the Event: everyone
  can download · sent to 1 person".

### Send privately

Uploaders may send an Event photo to anyone they can message, including people
outside the Event (decided).

- The picker (`SendPrivatelyDialog` in `resources/js/events/SharingSection.tsx`)
  lists the conversations you may send in (`may_send`), with a search box once
  there are more than five. It marks "Already sent" from the Sent in Messages
  list, and **Not in {Event}** for a person who cannot see this Event. The
  list comes from `GET /api/chat/conversations?media={ulid}`: for one of the
  caller's own Event uploads, each conversation gets `in_event`, from
  `EventAccess::canView` for the other person. It only answers for people the
  sender already chats with and for an Event the sender is in, which the
  attendee directory ([Who attendees can
  find](event-instances.md#who-attendees-can-find)) already tells them;
  someone else's upload or a non-Event upload adds nothing. The hidden-by-admin
  notice's own "Share privately" is left out of the viewer, which has this one.
- Choosing a person opens a confirm step before anything is sent:
  - when it applies: "{Name} isn't in {Event}. This shares the photo outside
    the Event, with {Name} only."
  - "It shows in your chat's photos. It's the same photo, not a copy: if you
    delete it, or it's removed in review, it leaves the chat too."
  - the download consequence: with downloads blocked, they see the display
    copy and the original stays with you and the organizers; otherwise they
    can download the original;
  - "You can unsend it until {Name} opens it. After they view it, it
    disappears from the chat in 12 hours unless one of you saves it there."
  - "{Name} can save it to their Library. A saved copy stays with them, even
    after it leaves the chat."
  - for a group: "It sends the version on screen."
- Sending shows "Sent to {name} in Messages." and adds the chat to the list.
- **It is the same photo.** A chat attachment stores this photo's `media_id`
  (`ChatService`) and shows in the chat's photos. `ChatPhotoController` serves
  the original only when `EventAccess::canDownloadOriginal` allows it, so the
  download setting keeps applying. Deleting the photo or removal in review
  takes it out of the chat. Only the recipient's Library save survives.
- Eligibility is unchanged (`ChatPhotos::owned`): your own photo or video, not
  a persona's, upload ready and reviewed (approved and submitted, or hidden by
  an admin). The server refuses anything else, and the confirm step then says
  the upload can be sent once it passes review.
- **Endpoint.** `GET /api/chat/media/{ulid}/sends` lists the sender's own
  unexpired messages that carry this media, newest first, 50 at a time with a
  `next_cursor` for older ones ("Show older sends"), in threads the sender can
  still read. Each row has the message and conversation ulids that Unsend
  takes, the other person as the conversation list shows them, `can_unsend`,
  `saved` (kept in chat by either person), `expires_at` (when an opened,
  unsaved send leaves the chat) and the time. A row that can no longer be
  unsent reads "Opened · saved in chat" or "Opened · leaves the chat {time}".
  It reads only the caller's own messages, so unknown media, someone else's
  media and media never sent all answer an empty list. It has its own named
  throttle.
- "Already sent" in the picker comes from `media_sent` on each conversation
  (`GET /api/chat/conversations?media={ulid}`), so a chat is marked even when
  its send is older than the loaded page.

### Attendees who did not upload it

No download setting and no Send privately. The section is one row: "Link works
for people in {Event}" with **Copy link** (the viewer URL for this item), and
"Only {uploader} can send this outside the Event." (when Messages is on). Copy
link is kept (decided).

## Comments

- No "No comments yet" line.
- The box reads "Be the first to comment…" until there is a comment, then
  "Add a comment…". `CommentThread` is shared with posts, so make the change
  there, or behind a prop if posts should keep their wording.

## Hide, Report… and Delete…

The mock's "Open full size" link is dropped: Download fetches the original
and full size (above) shows the photo at its own size.

- **Hide** takes the photo out of the viewer's own galleries at once, with
  Undo in a toast. For a photo with versions it reads **Hide…** and asks: this
  version, or all of them. Shown for photos the viewer did not upload; see
  [Hidden items](media/hidden-items.md).
- **Report…** opens the existing report dialog (`ReportButton`, type
  `media`). It is shown for photos the viewer did not upload.
- **Delete…** opens a confirmation dialog for the uploader. Its text keeps
  today's: anyone who already saved it keeps their private copy.

## Keyboard

| Key | Action |
| --- | --- |
| ← / → | Previous or next photo; in the version picker, the previous or next version. |
| I | Show or hide the sidebar (wide screens). |
| Z | Fit or full size. |
| Esc | Closes, in order: an open dialog or sheet, Ungroup (cancel), full size (fit), the viewer. |

Shortcuts are ignored while typing, as the arrow keys are today.

## Build order

| PR | Scope | After |
| --- | --- | --- |
| 1 | This spec | — |
| 2 | Layout shell, wide screens and phones: two columns and the remembered sidebar, the top bar, position and navigation moving with the sidebar, scale to fit, no ⋯ menu, ellipsis labels, tooltips, the heart, comment placeholders, the phone row and details region | 1 |
| 3 | Save as a toggle with unsave | 2 |
| 4 | Version picker; Ungroup in the sidebar and details region, with `separate` taking several files | 2 |
| 5 | Click to zoom: fit and full size, panning, swipe rules while zoomed | 2 |
| 6a | Server: the sender-only Sent in Messages endpoint (`GET /api/chat/media/{ulid}/sends`) | — |
| 6b | Sharing section and sheet: download radios, Sent in Messages with Unsend, Send privately, Copy link | 2, 6a |

PRs 3, 4 and 5 can run in parallel once 2 lands, and 6a can start at once.
Each PR updates the Event UX browser journey it affects
([Event attendee UX validation](event-ux-validation.md)) and moves its part of
this spec into [Event photo versions](event-photo-versions.md) or [Event
instances](event-instances.md).
