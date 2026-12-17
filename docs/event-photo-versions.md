# Event photo versions

Event galleries collect likely versions of the same still photo into one card.
The preferred version has the largest recorded pixel area, then the richer
metadata summary: location, capture time, and camera information. Format and file
size do not establish quality. This is a useful preference, not a proof of image
fidelity. Every version remains available for inspection, Save, and download.

Grouping applies to JPEG, PNG, HEIC and HEIF photos in the same Event: an
uploader's own versions (below), and copies from different attendees, such as
one AirDropped photo that several of them upload (see "Versions from different
uploaders"). Videos, GIF and AVIF images remain separate. An exact normalized visual hash can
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
  finds nothing, so ordinary uploads read no thumbnails.

For a delivery whose copies have lost their capture time, the
`events:import-photos --version-suffix` option groups them by file name instead.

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
The card prefers the largest measured area, breaking ties by upload order.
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
