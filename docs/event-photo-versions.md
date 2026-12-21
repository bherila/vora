# Event photo versions

Event galleries collect likely versions of the same still photo into one card.
A chosen cover takes priority. Automatic ranking prefers larger pixel area, then the richer
metadata summary: location, capture time, and camera information. Format and file
size do not establish quality. This is a useful preference, not a proof of image
fidelity. Every version remains available for inspection, Save, and download.

Open a grouped photo to see its visible versions as a strip of thumbnails: in
the top bar on wide screens (even with the sidebar hidden), and at the left of
the row under the photo on phones. Tap a thumbnail to switch. A ring marks the
version on screen; there is no "Version 1 of 2" text. The strip never grows,
wraps or scrolls sideways: wide screens show up to four versions, phones up to
five, and past that one less and **+N**. A version on screen that is not among
the first slots, for example one opened from a link, takes the last slot so its
ring stays visible. Photos with one visible version have no strip.

**+N** opens the version picker, a dialog on wide screens and a bottom sheet on
phones. It shows every visible version large enough to compare, labelled
"Preferred" or "Version 2" and, when the group has more than one uploader, the
uploader. **More versions** loads the next page of a large group. Choosing one
shows it and closes the picker; ← and → move between versions. Favorite, Save
and Download act on the version on screen. The details beside the photo say
how many versions there are and which one is on screen, for example "6
versions · Version 2".

A viewer can hide one version, or the photo with every version, from their own
view. Hidden versions are left out before the group is ranked and counted, so
the next best version takes the card. See [Hidden items](media/hidden-items.md).

Grouping applies to JPEG, PNG, HEIC and HEIF photos in the same Event: an
uploader's own versions (below), and copies from different attendees, such as
one AirDropped photo that several of them upload (see "Versions from different
uploaders"). Videos, GIF, WebP and AVIF images remain separate. An exact normalized visual hash can
match any of that uploader’s photos in the Event. Near matches compare at most the latest
512 eligible originals and allow a distance of four bits in a 256-bit perceptual
hash. Near matching is best effort and can miss older variants or group similar
images; originals are never merged or deleted. These same-owner rules run at upload time.

Recoloured copies, such as a photographer's black-and-white conversion or a
different colour grade, usually hash too far from their original. A conversion
mixes the colour channels differently in skin, sky and fabric, so block
brightness moves unevenly. On one delivery, a black-and-white copy was a median
8 bits from its own original, and some were much further, while other frames
were as close as 8 bits. When no hash matches, grouping therefore also
considers this uploader’s photos in the Event that have the same capture second and the same
dimensions:
- The server reads both thumbnails before the upload's completion takes its
  locks, and samples them at 64 px. Under the locks it only checks that the
  chosen photo is still eligible.
- It fits one photo's luminance as a quadratic mix of the other's red, green
  and blue channels, in both directions, since either photo may be the copy.
- An R² of 0.985 or more groups the two (`App\Support\RecolourMatch`). On that
  delivery every true pair scored at least 0.996 and every other candidate at
  most 0.94, including burst frames from the same second.
- Without a capture time no candidate is found, so this never pairs photos
  that merely look alike. A storage failure leaves the photo ungrouped.
- At most eight same-second candidates are compared, and only when the hash
  finds nothing. For drafts, bulk Submit groups by hash immediately. The
  reviewed-photo worker checks older, ungrouped candidates of the same uploader
  and Event outside the Submit transaction. It also estimates colour from the
  mean spread between the brightest and darkest RGB channels in each sampled
  pixel. A spread of at least 3 out of 255 breaks a quality tie in favour of
  colour before upload order. Further saturation has no effect.

For a delivery whose copies have lost their capture time, the
`events:import-photos --version-suffix` option groups them by file name instead.

## Organizing existing photos

In one Event, choose **Select**, select at least two cards, and choose
**Merge into group**. A card can be a single photo or a group. Pick the cover,
preview the change and confirm. Each selected card brings every version you
can see, so merging a group with one more photo, or several groups together,
leaves one card and never strands a group's other versions. The preview counts
the cards and versions that will merge. Selecting versions that are already one
group is refused. Versions you cannot see, such as one an admin has hidden,
stay where they are.

Merging applies to JPEG, PNG, HEIC and HEIF photos. The dialog asks you to
deselect videos and other formats first. Uploaders can merge their own photos.
A group that already holds another uploader's version needs an Event
administrator, who can merge photos from different uploaders in that Event.
To split a group, open it and choose **Ungroup…**, beside the version line in
the sidebar (wide screens) or in **Photo details** (phones), or in the version
picker. It appears only when you may take at least one version out: uploaders
their own versions, Event administrators any version. Ungroup runs where it
starts: the sidebar becomes the Ungroup panel, opening if it was hidden and
returning to how it was afterwards; on phones the details region becomes the
panel and the row under the photo steps aside. The panel shows every version
with what will happen to it: **Stays**, **Taking out**, **Admins only** (🔒,
another uploader's version, for anyone but an administrator) or **Has to
stay**. The preferred version always stays, so the group keeps a cover. Tap a
version to mark or unmark it; the photo shows the version tapped last.
**Ungroup N versions** takes the marked versions out in one change, up to 50 at
a time: each becomes its own card, and no original is deleted. Until you commit
or cancel, Back, the strip, previous and next, the sidebar toggle and the arrow
keys are hidden or inert, and Esc cancels instead of closing the viewer. If the
photo you opened was taken out, the viewer closes; otherwise it stays open and
the strip reloads.

The panel is the review step: it shows each version's fate and the button names
the count. It then sends the marked files to `POST /api/events/media/organize`
with `action: separate` twice, as every organize action does: the first call
checks each file's permission and returns a preview with a confirmation token
bound to that exact selection, and the second applies it. The panel sends the
confirmation only if the preview counts the same files, and the server refuses
it if anything changed in between. The server separates all the files in one
transaction, so a failure leaves no group half split, and refuses the whole
request if any file is not the actor's to change.

A manual group and its cover are display choices. They do not change ownership,
permissions, review, original bytes or verified file matches. If the chosen cover
is hidden or filtered out, the gallery ranks the remaining visible versions.
A separated photo stays separate until grouped again.

### Moving photos

Select photos and choose **Move to Event**. Uploaders can move their own photos
and admins can move other people's photos. You must have access to both Events.
For an entire folder, select one of your own photos in the source Event and
choose **Move my entire upload folder instead**. Enter the original folder path,
such as `Reception`. This matches your approved still photos in that directory
and its subdirectories, including unloaded pages and other versions. A move
handles up to 1,000 photos. A selection moves only the selected uploads.

Review the file count, both audiences and original-download defaults. People
in the old Event may lose access and people in the new Event may gain it.
Existing Library copies survive. Photos with discussions cannot be moved
because the new audience would see the old comments. A duplicate in the target
also stops the move. If the membership, settings or matching files change,
preview again. Confirmation expires after ten minutes.

Keep pairs together in one move. Moving clears cross-uploader assignments and
queues grouping in the new Event. Reported capture times without offsets are
interpreted in the new Event's timezone. Tags and ownership stay with the file.

### Repairing a photographer's delivery

After moving any misfiled uploads, work on one Event and uploader at a time.
Use the Event ULID and numeric uploader ID. First run a dry run.

```sh
php artisan events:repair-photo-versions EVENT_ULID --owner=USER_ID --version-suffix=copy
```

Check the reported pairs and skipped files, then repeat with `--apply`.
The command matches exact filenames using the importer's suffix convention.
For example, `0497.jpg` becomes the cover of the pair with `0497copy.jpg`,
even if the copy uploaded first. Leave out the suffix to backfill colour scores
only. The command reads at most 10,000 ready, approved photos per scope and
reports missing thumbnails. Missing or ambiguous names and conflicting manual
choices are skipped and cause a nonzero exit. Other safe pairs are still applied
when requested. Rerunning preserves already repaired pairs.

The original uploader can page through MCP `list_uploads` to check the result.
Group by Event and non-null `photo_group_ulid`, check the group counts and
inspect each preferred filename. Count nulls separately as unpaired uploads.
The audit is limited to the connected uploader's own visible files.

## Versions from different uploaders

Event galleries and Explore also put copies of one photo from different
uploaders on one card (`App\Services\Media\PhotoVersionGroups`). The card
shows the best copy the viewer can see, ranked as above, with the number of
versions on the tile. In an Event the version inspector lists every visible
version and its uploader. In Explore, when an administrator has turned bylines
on, the card also names who shared the best ten versions, each named as the
byline names an item: a persona's copy names the persona, never its account.

Vora reads the reviewed original and computes its SHA-256. For JPEG and PNG
within the importer’s decoder limits, it also computes an upright size and
256-bit blockhash. Exact file matches qualify. Visual matches must be within
four bits and have the same aspect ratio. The newest 512 candidates are
compared for a near match. Indexed exact lookups cover the full pool.
Quality ties prefer colour, then the earlier upload.
HEIC, HEIF and unsupported sizes qualify only for byte-identical matches.

- **Only shared photos are compared.** A photo joins a group once, when it is
  first shared with everyone who can see its place: an approved photo in an
  Event, compared with that Event's other approved photos, or an approved
  Everyone + discoverable gallery photo, compared with other such photos.
  Private, unlisted, unreviewed and Library copies are never compared with
  anyone else's, and nothing is compared across Events. A photo listed later
  is compared then. The group is stored on the row (`version_group_ulid`) and
  never returned by the API. Moving a photo into an Event clears it.
- **Visibility first.** Every listing collapses its rows only after applying
  what the viewer may see: audience, Event access, blocks, mutes, restrictions,
  "Show my media" and the listing's own filters. The card's image, its count and
  the uploaders it names come only from those rows, so a version the viewer
  cannot see never changes the card. A copy made private later still names the
  group it joined, but drops out of every card it is hidden from.
- A verified Event variant can follow its uploader’s verified original. It
  cannot seed a cross-account match or outrank a directly matched version.
  Before verification, Event groups stay scoped to their uploader.
- When approval or Submit makes a reviewed photo eligible, an asynchronous
  worker starts verification after commit. Each uploader has at most one
  pending job, even across Submit batches. A pass handles up to 20 photos
  and queues another pass if more remain. The worker rechecks eligibility
  before reading storage and checks the current scope when assigning groups.
- The scheduler still runs `php artisan media:group-photo-versions --limit=20`
  each minute for missed jobs and installations with a synchronous queue.
  Manual runs handle up to 1,000 photos. Failed reads wait an hour before
  retrying. Verification runs outside web requests. Changing the reviewed
  key invalidates the fingerprint and group.

The gallery chooses its card after applying attendee and Favorites filters.
Version counts and preferences use only photos the current viewer can access
that have passed review. An uploader's private, unreviewed photos remain separate
cards until approved. Event grants, blocks and media restrictions also apply to
the version inspector. A Saved item always identifies the concrete original;
grouping or changing the preferred version never retargets a Save.

Original bytes, dimensions and embedded metadata remain intact. The browser
reports original image dimensions and reads a bounded metadata summary: at most
512 KiB in slices of at most 64 KiB. Failed or unsupported metadata extraction
does not block an otherwise valid upload. The database stores only dimensions
and flags for location, capture time and camera metadata; it does not add raw
coordinates, timestamps, camera names or a complete EXIF record. Authorized
original downloads naturally retain whatever metadata the original contained.
Client-supplied summaries and visual hashes are hints rather than independent
server verification of image quality. Across uploaders they decide which copy a
card shows; see [SECURITY.md](../SECURITY.md).

## Display upgrades

For verified gallery copies, Vora chooses a higher-resolution version at image
request time. The listing can point to the recipient's own asset route when
a wider candidate exists. The route always checks the viewer again. Only
approved, ready, Everyone and discoverable photos from active accounts are
eligible sources. Blocks, mutes, access restrictions, removed personas and
the viewer's own-media preference apply. Private Event copies, Library-only
uploads, inherited variants and public bearer links cannot provide upgrades.

The eight widest candidates in the same group and aspect ratio are considered
in order. A donor must have a server blockhash at most two bits away and pass
a direct comparison against the recipient. Both reviewed files are checked
against their verified SHA-256. Upright RGB images scaled to a 64-pixel long
edge must have root mean square channel error at most 2 out of 255 and no
channel difference greater than 16. A five-minute server cache holds only the
recipient's comparison sample, keyed by its immutable digest. A mismatch,
unsupported format or missing file falls back to that item's own image.

The server renders a fresh JPEG thumbnail (480 px maximum) or display image
(2048 px maximum) from the exact pixels it compared. No source metadata is
copied. Originals and downloads always remain the requested uploader's.
The upgraded response is private and no-store, without a redirect, signed
URL or validator. The maximum reuse window for an upgraded response is
**zero seconds** (zero redirect lifetime plus zero storage URL lifetime).
The next request after a revocation uses another qualifying version or the
recipient's own copy. This cannot recall bytes already received or in flight.
