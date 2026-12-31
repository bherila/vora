# Event instances

One codebase supports independent community and Event deployments. Each instance
has its own database, application key, sessions/cache namespace, mail/passkey
settings, photo bucket, video input bucket, and HLS output bucket. Accounts and
Saves belong to that instance. There is no shared tenant database or cross-instance
account lookup.

Set `APP_PROFILE=event` in the instance's server `.env` and give it its own
`APP_NAME` and `APP_URL`. The default `vora` profile retains community behavior.
Event enables Events, Library, and Favorites, and disables Personas, Stories,
Chat, the activity feed, Explore, personal galleries, following, and Interests.
Optional `MODULE_<NAME>_ENABLED=true|false` overrides control individual
modules; `MODULE_COMMUNITY_ENABLED` still seeds `FEED` and `EXPLORE`, and
`MODULE_PROFILES_ENABLED` seeds `GALLERIES` and `FOLLOWING`. Disabled modules
return 404 from their pages and APIs; existing records remain stored.
These are the installation's *deployment defaults*; see
[Site features](#site-features) for what is in effect once choices are saved.

`APP_PROFILE` has one lasting job: it names the deployment target.
`php artisan ops:instance-profile --expect=event` fails when the server's
configured profile is not the one the release expects, so a release meant for
one site cannot land on another. It reads only that setting: it does not read,
compare or change the saved features, and a site whose admin has changed its
features still passes it. Use `php artisan ops:site-features` to see what is in
effect.

## Site features

`App\Support\SiteFeatures` is the one place that decides which features are on
(`App\Enums\SiteFeature`, listed below) and six site preferences
(`App\Enums\SitePreference`): the guest home (Home page or Event welcome), the
signed-in home (Events, Feed or Settings), Library access (accounts an admin
enables, or everyone), the Library's name ("Library" or "My collection", used in
the account menu, the Event page and every Library page), the default order
of Event galleries (Time taken or Recently uploaded) and the site color. Under
**Admin → Appearance**, choose Ocean, Cobalt, Forest, Jade, Olive, Amber, Rust,
Plum, Orchid, Rose or Mono. Rust remains the default.
Pages, APIs, route gates, Blade, the browser's initial data (`instance.ts`), jobs
and notifications all read it. The deployment profile does not drive any of
them.

| Key | Admin label | Needs | What turning it off closes |
| --- | --- | --- | --- |
| `events` | Events | | Events, attendee pages, Event uploads |
| `galleries` | Personal galleries | | `/me`, member profiles and their content, People, city locations, share links, profile uploads |
| `personas` | Personas | | Personas, their pages and the identity switcher; everyone writes as their account |
| `stories` | Stories | | Stories, co-author invites, story review |
| `chat` | Messaging | Following or Events | Messages |
| `discussions` | Comments | | Comments and replies |
| `feed` | Activity feed | | Feed, posts, reactions, announcements, side rail, Your activity, post review |
| `explore` | Explore | | Explore and its discovery APIs |
| `following` | Following | | Follow requests, follower lists, persona follows |
| `interests` | Interests | Personal galleries | Interests and their admin pages |
| `library` | Library and collections | | Library, collections, Library uploads |
| `favorites` | Favorites | | Favorites and Event featured curators |

Always available whatever is off: account settings, the basic profile and
picture, Your media (unsubmitted uploads included), privacy, blocking,
reporting, moderation of reports, export and deletion. Turning a feature off
hides its surfaces; it never changes an audience, membership or follow, and
turning it back on applies the permissions in effect then. Notifications of a
disabled feature are not sent (a queued one is checked again when it is
delivered), and stored ones are left out of the list and the unread count until
the feature returns. The privacy rules every combination keeps are in
[privacy conventions](conventions/privacy-and-visibility.md#site-features-never-change-an-audience).

`SiteFeature::requires()` lists what each feature needs. A save is validated as
a whole configuration: a feature on without one it needs is refused with a
message naming both ways to resolve it (turn the requirement on, or the feature
off). Nothing is ever turned on by itself. A state saved before a requirement
existed keeps working as saved; `SiteFeatures::unmetRequirements()` lists what
the next save must resolve.

**Upload destinations.** When a destination's feature is off, reserving into it,
checking duplicates for it, choosing it for an upload session and submitting to
it are refused with `403` and `"code": "destination_unavailable"` (and the
feature), so a transfer already under way stops. Files already uploaded stay
private drafts in Your media; nothing is moved or shared anywhere else. The
upload page and the background uploader pause that session and explain the
choices: keep the files, choose another destination, or remove them.

**Precedence, per key:** a saved choice wins; otherwise a
`MODULE_<NAME>_ENABLED` override; otherwise the `APP_PROFILE` default in
`config/instance.php`. Until it is saved, the signed-in home follows the enabled
features: Events, else the Feed, else Settings. A saved home whose feature is
off falls back the same way, and a saved Event welcome shows the Home page while
Events is off. The saved choice is kept and applies again when its feature is
back on.

**Upgrades keep the current site.** The migration
`2026_12_18_000000_preserve_site_features` saves an existing installation's
effective features and preferences, overrides included, as one `settings` row
(`site_features`). It runs once, as every migration does, and never replaces a
saved row. After that, editing `APP_PROFILE` or `MODULE_*` in `.env` changes
nothing for that installation, and no later deployment overwrites saved choices.
No content, membership or audience setting is changed.

**Fresh installations** (no accounts when migrated) save nothing and follow their
deployment defaults until someone saves a choice. To pin them earlier, run
`php artisan ops:site-features --initialize`; it saves the current state only if
none is saved, so repeating it is harmless.

**Changing features.** Admins use **Admin → Features** (`/admin/features`;
see the [admin guide](admin/features.md) for common setups). It
lists each feature with a plain name, a description and what it needs, shows
the site preferences for features that are on, and summarizes what a save will
do before it is made. A feature that would be on without one it needs is never
switched on for the admin: the page offers both ways out, and the server refuses
the save with the same explanation. All changes are saved together against the
revision the page loaded; if another admin saved meanwhile, nothing is written
and the page asks to reload. Operators can still change them on the host:

```bash
php artisan ops:site-features                       # what is in effect, and its source
php artisan ops:site-features --set=chat=off --set=library_access=everyone
```

Every `--set` is validated against the allowlist and saved together as the next
revision; a change saved meanwhile by someone else is refused, not overwritten.
Keys not named keep their current value, which the first save also pins.

**Audit.** Every save, from the page or the command, writes one
`site_feature_changes` row in the same transaction: the account (none for the
command line; cleared if the account is erased), the revision it produced and
each changed value before and after. Admin → Features lists the 20 most recent.
The table is kept when its migration is rolled back.

**Caching.** A request or queued job reads the saved row once; the queue worker
forgets it before the next job. Writes clear the cached row after they commit,
and the cache keeps it for at most a minute, so web and queue processes follow a
change on their next request or job, and at worst within a minute. No cache
clear, configuration rebuild or restart is needed.

**Schema upgrades.** The row records its schema. Schema 2 split `community`
into `feed` and `explore`, and `profiles` into `galleries` and `following`: a
schema 1 row's value is copied to each key split from it, so the site behaves
as before. Every save also writes `community` and `profiles` (on only when every
key split from them is on) so a rollback to the schema 1 release keeps every
surface an admin turned off, off.

**Rollback.** A release from before site features existed ignores the row and
follows `.env` again, so if such a rollback will last, first copy the values
`ops:site-features` prints into `MODULE_*`; returning to a current release
restores the saved choices. A schema 1 release reads `community` and `profiles`
as described above. A release from before the site color ignores it, and the first
save made there drops it: choose it again after returning. Rolling back the migration keeps the row (its `down()` does
nothing), and running it again changes nothing. A row written by a newer
release is read key by key: keys this release does not know are ignored and
missing ones use the deployment default.

**Checking a deployment.** Every release runs
`ops:instance-profile --expect=<profile>` (see [Deployment target](#deployment-target)
and [Linux host profile](#linux-host-profile)); it checks only the deployment
target. To see what a site offers after a release, run the
read-only report:

```bash
php artisan ops:site-features
# {"source":"saved","revision":3,"features":{"events":true,...},"preferences":{...},"home_path":"/events"}
```

`source` is `saved` on every installation that had accounts when it was
upgraded, or where someone has saved a choice, and `deployment defaults` on a
fresh one. A deployment never changes `revision`; only a save does, and each
save is listed in Admin → Features with its author. `InstanceProfileTest`
checks both deployment profiles, with and without `MODULE_*` overrides, through
upgrade, repeat deployment, migration rollback and a rollback of the code.

## Attendee experience

Approved attendees see Events and Attendees. They choose an Event before uploading
photos or videos, then browse that Event or an attendee's uploads. Each upload has
one owning Event. An Event is visible either to all approved, active attendees or
to explicitly selected attendees. Administrators create and edit Events, their
names, dates, IANA timezones, descriptions, and membership lists, on their own
pages at `/events/new` and `/events/{ulid}/edit`. Those pages answer as the
`/api/admin/events` endpoints they save through: 403 for anyone but an
administrator, and the same 404 for an Event the viewer cannot see as for one
that does not exist. Administrators
also select featured curators; their favorites appear together in the featured
view. Any attendee can browse the favorites of an attendee they can find, within
their own Event access. Restricted Event titles and media are omitted from unauthorized views.

### Event hosts

A host looks after one Event, such as the couple or their planner, without
being a site administrator. An administrator names hosts under **Hosts
(optional)** on the Event's create or edit page. A host can:

- open the Event's **Guest list** (`/events/{ulid}/guests`), add a guest by email
  and remove one;
- make, replace and turn off the Event's [guest link](#guest-links), which also
  lets up to 500 new people per link sign up to the site;
- approve and reject the Event's uploads in **Awaiting review** or in place;
- pin, unpin and arrange its media;
- download its originals, and upload without the
  [capture-time rule](#only-photos-taken-during-the-event), as an organizer.

A host cannot edit the Event, name or remove hosts, tag media, move or merge
other people's photos, remove comments, act on reports, or see who viewed an
item. In every other Event a host is an ordinary guest, and nothing in the
admin pages opens for them.

- Hosts are always on the Event's guest list, so guests can find them. An
  Event open to everyone keeps no guest list, only its hosts.
- The guest list shows names and pictures, never an email address. It leaves out
  anyone the host blocked or was blocked by.
- Adding needs the exact email of an approved account that can join an Event.
  Every other address, taken or not, gets the same answer. Adding is limited per
  host to 20 a minute and 200 an hour, and sends no message.
- Removing a guest takes effect at once. Their uploads stay in the Event, and
  what they saved stays with them, as when an administrator removes them.
- Naming and removing hosts, and every guest a host adds or removes, are
  listed in Admin → Sign-in & admin activity.
- An administrator ends the role on the Event's edit page, or by removing the
  person's access in **Manage attendees**.

`App\Services\Events\EventAccess::canManage()` decides who looks after an Event.
Event payloads say it as `can_manage`; `can_edit` is for administrators only.

### Pinned photos and videos

Administrators and the Event's hosts can pin up to six photos or videos to the top of an Event, for
example the full ceremony video. They show in a **Pinned** section above the
days, in the order chosen, and keep their usual place in the
gallery with a pin on the tile.

- Pin or unpin from the viewer (**Pin to top** / **Pinned**) or from a
  selection in the gallery. **Arrange**, beside the Pinned heading, changes the
  order and unpins.
- Only administrators and the Event's hosts see these controls, and the API
  refuses anyone else.
- Pinning never widens access. Each attendee sees only the pinned items they
  could already open, and nothing says that others exist.
- An item someone hid from their own view leaves their Pinned section too, and
  stays pinned for everyone else ([Hidden items](media/hidden-items.md)). An
  administrator or host who hid a pinned item can still unpin it: open it from Hidden
  items and choose **Show once**.
- The section shows on one Event's gallery. It steps aside while a filter or
  search is on, in the review queue and under **All events**.

### Live slideshow

**Show slideshow**, beside an Event's name, opens `/events/{ulid}/slideshow`: a
page without the site's header, for a TV or projector. It shows the Event's
approved photos one at a time and picks up new ones as they are approved.

- Anyone who can see the Event can open it. It lists only what the signed-in
  account could open itself, and only approved photos: never that account's own
  pending uploads or, for an administrator, the review queue. Videos are left
  out, a Live Photo shows as a still, and a photo with versions shows once.
- A newly approved photo is the next one shown. Otherwise every photo is shown
  once, in a random order, before any repeats. It holds the 500 most recently
  approved photos.
- The page checks for changes every ten seconds. A photo that is hidden,
  deleted or rejected leaves the screen with the next check. To keep one off
  this screen only, use **Hide** in the gallery with the same account.
- If the account signs out or loses access, the screen clears and says so. If
  the connection drops, it keeps showing what it has and reconnects.
- The controls (time per photo, uploader names, full screen) hide after four
  seconds without input. Space pauses, ← and → step, F switches full screen.
  The time and the names setting are remembered per browser.
- Showing a photo here is not counted as a view.

To run it, open the page on a computer connected to the screen, choose **Full
screen**, and turn off sleep on the computer if the page says it cannot keep the
screen on.

### Who attendees can find

One installation can host several Events with different guest lists. A
guest invited to two weddings can find guests of both. Guests invited to only
one wedding cannot find guests who are only on the other wedding’s list.

- An Event visible to everyone is shared by every approved, active attendee. With
  one, everyone can find everyone, as before.
- An Event's [hosts](#event-hosts) are on its guest list, so its guests find
  them. Site administrators can view every Event, but guests only find
  them when they share an Event. **Manage attendees** and the Event form
  still list every account.
- Blocking hides people from each other, even when they share an Event.
- The rule covers the Attendees list and its search, attendee pages, the
  **Uploaded by** and **Favorites by** filters, featured curator names, and
  Library's **Specific attendees** picker. An attendee you cannot find answers
  exactly like one that does not exist.
- Library sharing keeps people you already share with, even if you can no longer
  find them. You can only add new recipients you can find.
- This rule decides who you can find. It does not decide who can see media,
  which follows Event access. An uploader's name still shows on media you can see.
- Personal galleries and the People directory keep their own rules. When
  personal galleries are on, Library recipients come from the People directory.

Favorites are public annotations within the viewer's existing access. Save adds
a private Library reference, without copying the object. A saved item remains
available privately after an Event grant is removed or its uploader is deleted.
It cannot grant someone else access through a shared collection. Moderation
removal still takes precedence. Download explicitly transfers the original file;
video playback continues to use HLS. A browser/OS decides whether a download can
be moved directly into the device's camera roll. In the viewer, tooltips on
Favorite, Save and Download say this. Favorite and Save are toggles that
change at once and go back, with an error, if the server refuses. Pressing
**Saved** again removes your Library reference; if it is in one of your collections, you are
asked first, since it leaves the collection too. Wide screens show the three in a
sidebar that the toggle beside the title (or **I**) hides; phones show
Favorite under the photo and Save and Download under **Photo details**. Each
browser remembers whether the sidebar or details are shown. A click or tap on
a photo larger than the screen shows it at full size (the display copy at one
image pixel per CSS pixel, never the original), with the clicked point under
the pointer; drag, scroll or swipe to look around, and click again, press
**Z** or Esc, or choose **Fit** to return. Phones held sideways keep the tap
for the header and use pinch to zoom.

The uploader's **Sharing** section (a sheet on phones) lists every way a photo
reaches people: who can see it (the Event decides), who can download the
original, and the chats it was sent in, each with **Unsend** until the
recipient opens it. **Send privately…** sends it in one of your chats, even to
someone outside the Event, after a confirmation that says so and explains that
the chat shows the same photo, under the same download setting. Settings are
per version. Other attendees get **Copy link**, which works for people who can
see the Event. See [Event photo
viewer](event-photo-viewer.md) for the rest of the redesign. The viewer also
shows how many times an item was viewed and downloaded; only admins see by
whom (see [Views and downloads](media/moderation-and-privacy.md#views-and-downloads)).

Provider sign-in and the existing verified-email, account approval, eligibility,
quota, and media review policies apply. New uploads await media
review before other attendees can see them unless an administrator enables
**Skip Event upload review** for that uploader in **Admin → Users** or
**Manage attendees**. The
exemption defaults off and applies only to new Event upload completions, using
the same immutable reviewed copies as manual approval. Gallery, profile and
private Library uploads still need review. Removing an exemption keeps already
approved items approved; existing pending or rejected media are not reapproved.
If reviewed-copy storage fails, the completed upload remains awaiting review.
Videos are copied for review and transcoded as soon as their upload completes,
so they are ready to play when approved; until then they stay hidden from other
attendees.

In **Events → Awaiting review** (**Admin → Event upload review**), administrators can use the check mark on a
photo tile or **Approve** in Details to compare the original with its thumbnail
and display copy. Confirm to publish it. The same controls appear on pending
uploads the administrator can already see in other Event grids. The cross opens
a rejection confirmation with an optional reason. Rejection can affect other
uploads sharing the same verified original.

[Hosts](#event-hosts) review their own Event the same way, and their queue
lists only that Event. A host's rejection covers the one upload, not other
uploads of the same original elsewhere. Afterwards only an administrator can
approve it. A host who approves a file that an administrator already rejected is
refused. That catches the same file sent again, not one altered on purpose, so
name hosts you trust; an administrator can still reject what a host approved.

Use **Select** in Gallery or the checkboxes in Details, then **Approve selected**
or **Reject selected**. The counts include only eligible pending uploads.
**Review photos in bulk** starts with the current review page. Tap photos to
leave them pending, confirm you checked the selection and approve the displayed
count. HEIC originals decode automatically, one at a time, when review opens.
Failed previews stay pending. Videos and Live Photos need individual playback
review for approval. They can be rejected with the selection.

If another organizer acted or a copy changed, check the refreshed queue before
trying again. Review does not change download rights or future upload review settings.
Both approval methods support optional scheduled cleanup of duplicate originals. See
[Photo storage after approval](media/storage-and-buckets.md#photo-storage-after-approval).

Event membership does not bypass
moderation or account restrictions. Set the instance’s default storage quota in
Admin → Users; unset account quotas inherit it, and explicit account overrides
still apply. Uploads and durable Saves both count toward account usage. An
uploader retains private management access
to their own files if their Event membership changes. Deleting Events is not
exposed: changing visibility or membership preserves their media's access boundary.

Administrators set the minimum account age and optional manual age confirmation
in **Invites & signups**. Defaults remain 18 years and no manual verification.
Choose **No minimum age** to disable it. The identity provider supplies no birth
date, so while a minimum age or manual verification is set, each non-administrator
account enters its birth date once after signing in. This software policy does not
determine legal eligibility.
When manual verification is enabled, an administrator confirms the attendee's age
using the existing verification control in **Users**; the site does not collect
identity-document uploads. Changing a recorded birth date clears prior verification.
Policy changes apply to existing sessions immediately: attendees who no longer
qualify see an explanation and can still manage, export or remove their account.
Administrators retain access to change the policy. The built-in Terms reflect the
current settings; review custom Terms when changing admission policy.

## Organizer attendee management

Administrators open **Manage attendees** (`/events/organizer`, also in the Admin
menu) to search accounts,
filter pending approvals, approve verified eligible attendees, change selected
Event access, and control per-attendee upload review. Email addresses and these
controls are visible only to administrators. Membership changes affect the
selected attendee without replacing anyone else's grants. Everyone Events remain
accessible to all approved eligible attendees; administrators can access every
Event regardless of explicit selections. Previously Saved items retain their
private access when membership is removed.

**Manage attendees**, **Admin → Users** and the Event form apply the same
rules (`App\Services\Admin\AttendeeAccess`). An account can be approved when
it is enabled, not banned or deactivated, has a verified email and meets the
age policy. Approving never re-enables a disabled account. Only approved
accounts that meet those rules can be added to a restricted Event; anyone can
be removed, and current members stay on the list when the Event is saved.
**Pending** means an account that could still be approved: disabled, banned
and deactivated accounts are not counted. Both screens search name, display
name and email the same way, with `%` and `_` matched literally.

Account signup invitations and Event membership are separate. A joining link or
an email invitation does not grant selected-attendee access. Organizers manage
those grants inside the app after account admission. An Event's
[guest link](#guest-links) does both, and its [hosts](#event-hosts) manage its
guest list without seeing this page.

## Only photos taken during the Event

An administrator can tick **Only accept photos and videos taken during the
Event** on the Event's create or edit page. It is off by default and needs both
a start and an end. The organizer picks a margin, **Allow N hours before and
after** (3 by default, 0 to 48), which widens the window at both ends for camera
clocks that drift and for people arriving early or leaving late. The setting is
`events.capture_window_hours`: null when off.

- An upload to that Event whose capture time (EXIF, or a video's creation time,
  as the browser reads it) falls outside the start–end window plus the margin is
  refused. A direct Event upload, or a private upload meant for the Event, is
  refused at reservation, before any upload URL is signed, with a message such as
  "Taken Dec 12, 2026, outside this Event (Dec 18–19, 2026, with 3 hours either
  side)." Times are shown in the Event's time zone, and a capture time without an
  offset is read in it. Submit refuses such a file again under the Event lock,
  including a private upload made for another destination, and the browser and
  the upload agent's `preview_uploads` name each refused file and why.
- Moving photos or a folder into another Event checks the destination's rule
  at both preview and confirmation. If any photo falls outside the window,
  the whole selection stays in the original Event. Admins can still move photos.
- Files with no capture time are always accepted. The time is reported by the
  browser, so stripping EXIF bypasses the rule: it catches honest mistakes, not
  someone determined to add other photos.
- Administrators and the Event's hosts are exempt, as is the operator's
  `events:import-photos` command: a photographer's camera clock is often off.
- Only adding media to an Event is checked. Chat attachments, profile and
  Library uploads, and anything outside Events are unaffected.
- It is not retroactive. Media already in the Event stay when the rule is turned
  on or the Event's dates or margin change.

The rule lives in `App\Services\Events\EventCaptureWindow`. Event payloads
give administrators `capture_window_hours`, and give each viewer whose uploads
are checked `capture_window` (`from`, `to`, `hours`, `description`; null when
nothing is checked), which the upload page shows for the chosen Event.

## Phone photos and original files

Still HEIC and HEIF photos preserve the original upload bytes. The browser
generates a JPEG display preview, at most 2048 pixels on its longest edge and
5 MiB. Browsers without native HEIC support load the bundled decoder when needed.
Conversion is sequential and cancellable; the app server does not decode images.
A failed conversion affects only that file in a batch. HEIC sequences are not
accepted as still photos; upload a still photo and video separately for paired
media.

Preview and original follow the same private access, immutable review snapshots,
and durable-Save lifecycle. Downloads return the original HEIC/HEIF bytes.
Administrators check the stored original through an independent browser decode
before approving HEIC media; an uploader-supplied preview alone does not establish
what the original contains.

### Home Screen app and sharing

The site can be added to a phone's Home Screen under the installation's
`APP_NAME` (or a shorter Home Screen name) and the icon set in **Admin → App
icon & name**. On Android, the installed
app also appears in the share sheet: photos and videos shared from the Photos
app open the gallery's upload dialog with the files queued. The service worker
receives the share and holds the files in the browser until the gallery takes
them; nothing is uploaded until the attendee chooses an Event and confirms.
iOS does not let web apps receive shares, so iPhone users upload from the
gallery's **Add photos & videos** button.

The Event gallery groups likely cross-format photo versions while preserving
every original and its metadata. See [Event photo versions](event-photo-versions.md)
for matching limits, preferred-version ranking and private Save behavior.

### Who can download originals

By default anyone who can see an Event item can download its original. Organizers
can change an Event's **Who can download original files?** setting to *Only the
uploader and organizers*. Uploaders can override the setting for each of their own
items under **Downloads of the original**:

- **Follow the event**, the default;
- **Allow everyone who can see it**, which works even where the Event restricts downloads;
- **Only me and the organizers**, which blocks downloads even where the Event allows them.

The uploader and admins can always download. When a viewer may not download an item:

- they can still view it and stream it;
- the item shows no **Download** link;
- it is left out of ZIP and Save selections;
- a copy they saved earlier stays viewable but can no longer be downloaded.

The rule is `EventAccess::canDownloadOriginal`. Single download, ZIP, Save and
Library download all apply it, and `EventOriginalDownloadTest` checks each one.
Originals are never available without signing in: every route that transfers
one requires a session, and public share links cover gallery items only, never
Event media.

### 4K and high-frame-rate videos

Video tiles and the viewer show separate **4K** and **60 fps** badges for the
original file (see `docs/media/s3-hls-integration.md`). The download link says
what the file is, for example "Download original (4K · 60 fps · 1.20 GB)". Under
**Filter media**, the **Videos** chips narrow the gallery to 4K videos or to
high-frame-rate videos.

## Bulk Save and download

Select accessible Event media to Save privately or download originals as a ZIP.
Library selections support the same actions where applicable. Bulk Save uses
ordinary quota and retained-reference rules, applies atomically, and does not
copy stored media. ZIP requests support at most **50 files and 2 GiB** total.
Larger videos can be downloaded individually, including retained Library items.
Shared downloads use opaque filenames to protect uploader filename metadata.

Archives stream to the browser's download manager without a server archive file
or a JavaScript Blob containing the archive. S3 reads use streaming mode;
underlying reads are capped at 64 KiB, files use ZIP STORE, and directory memory
is bounded by file count. The ZIP library also uses a fixed internal buffer; a
large synthetic-source regression checks working memory, rather than claiming
memory use is exactly one chunk. Selections are checked before streaming and
between files. Revocation, storage failure or disconnect stops the archive.
Downloads use short-lived session-bound tickets and a per-user concurrency lock.

## Importing a photographer's delivery

A professional delivery is hundreds of full-size files, often in one folder per
part of the day, so an operator imports it on the host instead of through a
phone. Copy the folders to the host, then upload each folder to its Event as an
attendee:

```bash
php artisan events:import-photos "Getting ready" /path/to/delivery/Getting_Ready \
  --as=organizer@example.test --exclude='*copy.jpg' --create --timezone=America/Denver --approve
php artisan events:import-photos "Church service" /path/to/delivery/Ceremony-part1 /path/to/delivery/Ceremony-part2 \
  --as=organizer@example.test --exclude='*copy.jpg' --approve
```

- The command takes the Event's ULID or exact name, and files or folders (read
  recursively, in path order). `--dry-run` reports what would be uploaded or
  skipped and changes nothing. `--create` makes a missing Event visible to
  everyone in `--timezone`.
- Each photo goes through the app's own upload path. The command refuses an
  exact duplicate already in that Event before it signs a URL. It then reserves
  the upload, PUTs the original and a thumbnail to the signed URLs, and completes
  the upload. Re-running the command on the same delivery therefore uploads
  nothing new. A later re-edit of a photo joins its earlier versions (see
  [event photo versions](event-photo-versions.md)) rather than appearing twice.
- The browser client computes a SHA-256, a 480 px thumbnail, the perceptual hash,
  upright dimensions, EXIF flags and capture time; the command computes the same
  on the host with GD and exif. The perceptual hash is a port of the browser's
  blockhash and matches it exactly on the same pixels.
  The two sides resize with different libraries, so a photo uploaded both ways
  hashes a few bits apart, which versions already tolerate.
- A delivery's alternative edits, such as black-and-white `0001copy.jpg` next
  to `0001.jpg`, usually hash too far from the original to group on their own.
  Import them after the originals with `--version-suffix=copy` (and without the
  `--exclude`). Each one then joins the photo with the name minus the suffix,
  which the same account already has in that Event, rather than grouping by
  hash. A file whose original is missing, or whose name more than one photo
  group shares, fails without uploading. `--dry-run` shows each match. The
  original stays the photo shown unless the edit is larger.
- Only JPEG and PNG are imported. Upload HEIC photos and videos in the app.
- The Event's capture-time rule (see "Only photos taken during the Event") does
  not apply: the operator imports what the delivery contains.
- `--approve` (administrator accounts only) approves each photo through the
  ordinary reviewed-copy path, as the review queue would, retrying a database
  deadlock when several imports run at once. A re-run with `--approve` also
  approves photos an earlier run left awaiting review. Without it, imports wait
  for review unless the account's Event uploads are exempt from review.
- A photo whose upload fails is reported, the command exits non-zero, and its
  pending row is left for `media:prune-orphans`. Re-run the command to retry it.

## Joining links and admission

Use an Event's **Copy joining link** action to copy `/events/join/{ULID}` on
the current instance. The complete URL can be encoded in a QR code without a
special token or QR service. A joining link remembers a destination; it does
not create membership or bypass account approval, eligibility, or media rules.
An Event joining URL is not a personal signup invitation. Restricted and missing
Events reveal no Event name, location, or membership before admission and return
the same not-found response to unauthorized users.

There are no public sign-ups here. Except through a [guest link](#guest-links), an attendee needs an account at
the identity provider with access to this application (see the README). Organizers
grant that by inviting the attendee's email address from **Invites**, which the
provider emails, or at the provider directly. A joining link still remembers its
Event through the provider's sign-in and the one-time birth date step.

The same browser session retains the Event while signing in through the
provider, verifying email, and waiting for account approval. Verification and
pending-approval screens explain the next step and provide continuation buttons.
After approval, Event access is checked again; the organizer must separately add
attendees to a restricted Event.

Email verification links remain signed and account-bound. If email opens in a
different browser or on another device, that browser does not inherit the
original joining session. Reopen the original joining link or scan its QR code
in the browser where you sign in; it will restore the Event destination without
transferring a login or granting access. Keep the joining link until admission
is complete. See [Event UX validation](event-ux-validation.md) for phone/pilot
checks.

### Guest links

One link, also as a QR code to print, signs guests up and puts them on an Event's
guest list. An administrator or one of the [Event's hosts](#event-hosts) makes it on
`/events/{ULID}/guest-link` (**Guest link and QR code** on the Event's guest list page),
choosing how many guests can join (up to 500) and the last day it works, by default
30 days from today in the Event’s time zone. Each Event has at most one. Replacing it or turning it
off ends the old link and its printed copies at once; guests who already joined stay.

`/join/event/{code}` is the page it opens. Anyone with a working link sees the
Event's name and date there, and nothing else about it. Opening it joins nothing, so
link previews use up no place. Someone new goes on to the identity provider to sign
up; someone signed in joins with one press. The page is not cached or indexed and
sends no referrer.

The link is an invite code at the identity provider (`App\Services\Events\GuestLinks`),
which admits new people with it and enforces its limit and last day. vora keeps the
code encrypted in `event_guest_links`, and deletes it from there once the link is
over. Who used it is learned at each person's sign-in, whichever browser they signed
up in, and from the provider's record of uses every minute (`events:sync-guest-links`)
in case a sign-in could not read it.

A guest is added once their account can join an Event, such as after giving a birth
date. `event_guest_joins` records that, so each person is added only once: someone an
organizer removes from the guest list cannot come back with that link or a later one,
though an administrator or a host can add them again. Saving the Event form keeps
guests who joined while it was open. Restricting an Event that was open to everyone
asks the organizer to reload instead, so nobody who joined unseen stays on the list.

Using the link is the invitation. Someone who used it but is not on the guest list
yet, such as before giving a birth date, is still added when their account is ready,
even if the link was turned off or the Event restricted in between. The guest link
page lists them as waiting once vora knows them; an organizer can remove them after
they are added.

It needs the provider set up as for [invitations](provider-invites.md), an active
access list for this application, and this application in the provider's
`AUTH_MANAGER_APPLICATION_ADMINISTRATION`. It does not need the invite rules, and
spends nobody's invites.

## Deployment target

The primary `prod` deployment continues automatically on `main`. Additional
instances use **Release instance → Run workflow** with a GitHub environment name
and `source_ref` set to a reviewed main commit (or a tag pointing at one). The
workflow resolves the ref to a commit and refuses to build or deploy anything
that is not on `main` ancestry, including branches, pull request refs, and fork
commits. When omitted within the Vora repository, the exact workflow-triggering
commit is built (and must itself be on `main`), preserving the primary
production behavior. Create the environment before
running a release and configure its own secrets:

- `SSH_HOST`, `SSH_USERNAME`, `SSH_PRIVATE_KEY`, `SSH_KNOWN_HOSTS`.

Store deployment targets as environment secrets so public workflow logs mask
their values. Keep concrete deployment details in private operational records;
the examples below are placeholders.

| Secret | Example | Meaning |
| --- | --- | --- |
| `DEPLOY_PATH` | `event-app` | Application path relative to SSH user's home |
| `DEPLOY_WEB_ROOTS` | `event.example.com` | Optional comma-separated web root paths relative to home |
| `DEPLOY_HEALTH_URL` | `https://event.example.com` | Public origin checked after deployment |

Configure environment variables separately:

| Variable | Example | Meaning |
| --- | --- | --- |
| `DEPLOY_ENABLED` | `true` | Enables the deployment job |
| `DEPLOY_PROFILE` | `event` | Must match the server's `APP_PROFILE` |

All environments must provide target paths and health URL explicitly. For the default cPanel host profile the PHP binary is fixed at `/opt/cpanel/ea-php85/root/usr/bin/php` in the workflow; see [Linux host profile](#linux-host-profile) for the other.
Existing web root
directories are never removed: configured web roots must be absent or symlinks.
Alternatively leave `DEPLOY_WEB_ROOTS` empty and configure the web server's document
root directly to the application's `public` directory. Provision the application
directory with its own `.env` first. The workflow preserves `.env` and `storage`,
checks the configured profile, applies migrations, clears compiled views, and
checks public pages plus scheduler/queue health. Configure a scheduler cron for
each application's own path as shown in the README before its first release.

### Linux host profile

The table above describes the default `cpanel` host profile. With
`host_profile: linux` (as `deploy.yml` passes for the primary instance and the
Event instance, or selected when dispatching **Release instance**), the
`deploy-linux` job deploys
the same tested archive to a plain Linux account through the pinned
[shared deployment action](https://github.com/bherila/shared-cpanel-deployment)
with its `host-profile: linux`. The `deploy` job is skipped. That host has a
dedicated account, a web server whose document root is
`~/<DEPLOY_PATH>/public`, the account's own PHP-FPM pool running the system PHP
8.5 at `/usr/bin/php`, and a crontab line the host owns that runs the scheduler
through a wrapper. The wrapper does nothing unless a marker file exists.

Each release is a versioned candidate under `~/.deployments/<DEPLOY_PATH>/`.
`storage` is shared between releases, and the selected release's private
`.env` is copied into the candidate; there is no `env-source`. The action
removes the cron marker and puts the old release in maintenance. The hooks in
`scripts/deploy/linux/` then run in this order:

1. `preflight.sh` (read-only, before anything changes): CLI PHP is 8.5, and the
   incoming code's `scripts/preflight-instance.php` accepts the selected `.env`
   for this `DEPLOY_PROFILE` and `DEPLOY_SIGN_IN`. In embedded mode it also
   requires the provider's Passport key pair at `AUTH_MANAGER_EMBEDDED_KEYS_PATH`
   (an absolute path; by default under the shared `storage`), with the private
   key closed to other accounts. Only file metadata is read, and no path is
   printed.
2. `quiesce.sh`: waits up to 30 minutes for every Artisan process the account
   owns (the scheduler and what it started) to exit.
3. Migrations run on the candidate. In embedded mode the action then runs
   `auth-manager:migrate --force --no-interaction` (`run-auth-manager-migrations`)
   and proves no provider migration is pending, as the cPanel path migrates the
   provider only in that mode.
4. `post-deploy.sh`: `ops:instance-profile` (the deployment target only; saved
   site features are neither read nor changed),
   `bherila-auth:provider-identity-cutover check` and `schema:assert-persona`.
5. The candidate is renamed into place and its caches are rebuilt there.
6. `post-activate.sh`: the application directory becomes `711`, and `.env` and
   the cached configuration become `600`.
7. `artisan up`, then the action puts the marker back.
8. `verify-live.sh`: through the host's own web server (loopback, under the
   site's name), a built asset and `robots.txt` return 200, `/` returns 200,
   and `/login` redirects to the identity provider. In provider mode that is
   another host. In embedded mode it is `<mount>/oauth/authorize` on the same
   site, and the provider's own `<mount>/login` page must then return 200.

The job then checks `/up`, `/` and `/login` through the public URL, and
`ops:queue-health`, as the cPanel job does. For a refusal after redirects,
follow the [public health checks](../.github/workflows/README.md) to
correlate the final response with edge and origin records.

`env-assert` requires the unquoted lines `AUTH_SIGN_IN=<DEPLOY_SIGN_IN>` and
`APP_DEBUG=false` in that `.env`. The hooks make no assumption about the
database engine: a MySQL/MariaDB instance on the host's loopback works the same
as any other, and the action's operational audit reads the migration state
before anything is paused. A failure before migrations restores the old release and its cron.
A failure after the database-risk boundary leaves the release in maintenance
with the marker removed (`failure-policy: maintenance`). Recovery evidence,
including the saved marker, is kept under
`~/.deployments/<DEPLOY_PATH>/recovery/`. The action's README covers recovery.

The environment needs the same `SSH_*` secrets, now for the Linux account and
its pinned host key, plus `DEPLOY_PATH` and `DEPLOY_HEALTH_URL`. It also needs
one new secret:

| Secret | Example | Meaning |
| --- | --- | --- |
| `DEPLOY_CRON_GATE_FILE` | `.config/example/cron-enabled` | Home-relative marker file the host's cron wrapper requires. The job refuses to run without it, because the wrapper's crontab line does not name the application directory and would otherwise keep running during migrations. |

and, for an instance that mounts its own identity provider, one variable:

| Variable | Example | Meaning |
| --- | --- | --- |
| `DEPLOY_SIGN_IN` | `embedded` | The instance's `AUTH_SIGN_IN`: `provider` (the default when unset, as for the Event instance) or `embedded`. Embedded also runs the provider's migrations and checks its keys and sign-in page. Any other value stops the job before it connects. |

The quiescence hook waits for every Artisan process the account owns, so each
instance needs an account of its own. An embedded provider's keys may live
outside the application, for example under the account's private configuration
directory: releases never create, move or replace them.

The primary instance's profile is the repository variable `PRIMARY_HOST_PROFILE`
(`linux` when unset). Setting it to `cpanel` sends the next release through the
cPanel `deploy` job, which also needs the `prod` environment's `SSH_*`,
`DEPLOY_PATH` and `DEPLOY_WEB_ROOTS` secrets to point at the cPanel host again.
Any other value fails the release before it builds. The Event instance's profile
is fixed in `deploy.yml`.

`DEPLOY_WEB_ROOTS` is not used. `DEPLOY_ENABLED` and `DEPLOY_PROFILE` keep their
meaning. The action records the run's own commit as the release's, so this
profile refuses a `source_ref` that resolves to any other commit, including
every cross-repository call: release from Vora's `main` itself. Before the first release, the host needs:

- the deploy key in the account's `authorized_keys`;
- `~/<DEPLOY_PATH>` as a real directory containing a `.deploy-release` file with
  `release=` and `commit=` lines, and `storage` as a symlink to
  `~/.deployments/<DEPLOY_PATH>/shared/storage`. Without these, the first run
  treats the app as an unmanaged in-place deployment and stops for want of
  `initial-live-commit`.
- `flock`, `rsync`, `curl`, `timeout` and `crontab` for the account;
- a vhost that answers for the site's name on `https://127.0.0.1`;
- in embedded mode, the provider's key pair where `AUTH_MANAGER_EMBEDDED_KEYS_PATH`
  says, readable by the account that runs PHP-FPM.

An instance repository can call the public reusable workflow. Pin both the
workflow version and `source_ref` to reviewed Vora commit SHAs; they select the
deployment logic and application source respectively:

```yaml
jobs:
  release:
    uses: bherila/vora/.github/workflows/release-instance.yml@VORA_WORKFLOW_COMMIT_SHA
    with:
      environment: wedding
      source_ref: VORA_APPLICATION_COMMIT_SHA
    secrets: inherit
```

The caller needs `contents: read` permission. Create the selected GitHub
environment, deployment variables, and SSH secrets in the calling repository.
Cross-repository calls must supply `source_ref`: the workflow always checks out
`bherila/vora`, never the caller's source or commit. The build job records the
resolved Vora commit in the workflow summary. `primary` remains false for these
additional instances, so primary production target defaults do not apply.

Use separate database credentials and buckets even on a shared host. Set
`AWS_BUCKET` for video inputs, `PHOTOS_BUCKET` for photos, and `HLS_BUCKET` for HLS
outputs, with independent credentials where needed (`.env.example` documents the
fallbacks). Private buckets stay private. Give
each instance its own [backup bucket](media/backup.md) too. Add each instance's exact origin to
its upload bucket's CORS rules and passkey origins. Never reuse `APP_KEY`,
session cookies, cache prefixes, or Redis namespaces between instances.

A shared transcoder may process several named input/output bucket pairs with a
single global worker/resource budget. Each instance needs a distinct HLS output
bucket: cleanup and content reference ownership are scoped to that destination.
See the [shared transcoder guide](https://github.com/bherila/s3-hls-transcoder/blob/main/docs/MULTI_TENANT.md)
for its pair configuration and fairness/checkpoint behavior. Adding an Event app does not
require copying the transcoder deployment.

## Validation and reusable local staging

GitHub CI runs the complete frontend/backend gates and isolated MariaDB suite.
Event tests cover restricted membership, viewer-filtered favorites, asset and
HLS authorization, upload binding, quota, and private retained Saves. The real
media staging workflow exercises Docker uploads/playback independently of any
production buckets.

For a reusable local instance, set `LOCAL_STAGING_APP_PROFILE=event` when starting
`docker/local/compose.yaml`. It defaults to `vora`. Profile changes require
recreating the containers (`up -d --no-build --force-recreate`); `start` reuses
their previous environment. A volume whose database already had accounts when
it was migrated has saved site features, which the profile no longer changes:
use `ops:site-features --set` or a fresh volume. Follow the existing explicit
SQLite initialization instructions in `docker/local/README.md`; changing profiles
does not initialize or reset data. Keep disposable volumes for reuse, and run
`docker compose -f docker/local/compose.yaml stop` when finished.
