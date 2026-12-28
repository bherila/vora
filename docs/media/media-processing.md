# Media processing

**Admin → Media processing** (`/admin/media/processing`) shows which uploaded
videos and photos can't be watched or viewed yet, why, and what an administrator
can do about it. It has a tab for each, because the two work differently:

- **Videos** are encoded on the server by the transcoder, one after another, so
  there is a line to show.
- **Photos** are converted by the browser that uploads them, so there is no line.
  The page lists the photos that arrived without a copy they should have.

`/admin/media/thumbnails`, the page the Photos tab replaced, redirects there.

## Where a video's state comes from

The app and the transcoder share no database or queue
([s3-hls-integration.md](s3-hls-integration.md)). `VideoQueue` works out a
video's state from its row and from what the workers leave in their output
buckets:

| Object | Says |
| --- | --- |
| `status/transcoder.json` | whether the transcoder runs, what it is encoding, how long it waits between passes |
| `errors/<source-key>.json` | that a source failed: how often, when, with which message |
| `cloud-jobs/<id>/` | that a video is being encoded in the cloud |
| `status/imagehasher.json` | whether the duplicate check for photos runs |

The clip of a Live Photo is encoded like a video and is listed as one. Rejected
media and unfinished uploads are left out.

| Section | Holds |
| --- | --- |
| Needs you | videos that failed as often as the transcoder tries, and videos older than the alert of `media:resolve-derived` allows |
| Encoding now | the video in the transcoder's status file, and running cloud jobs |
| Waiting | everything else that is not encoded, longest wait first |
| Ready in the last 24 hours | videos whose result was found in the last day |

A cloud machine that went silent is *interrupted*, not failed: another may take
the job over, and the server encodes the video if none does.

The transcoder counts as stopped when its status file is older than it should be:
five minutes during a pass, or the wait it announced plus five minutes between
passes. Under cron it announces no wait, so `MEDIA_TRANSCODER_SILENT_AFTER_MINUTES`
(60) applies. Without a status file (a transcoder from before it wrote one) the
page says that it can't tell.

## How it stays current

- The page asks `GET /api/admin/media/processing` about every 8 seconds, only
  while it is visible ([polling](../frontend/polling-and-freshness.md)). The answer
  comes from the database and the cache alone, never from storage.
- `VideoWorkerRecords` reads the buckets: after the response while somebody has the page open,
  at most every 15 seconds for all administrators together, and every five minutes from the
  schedule (`media:read-video-worker-records`) for the count in the admin menu.
  Each read is bounded in time and in objects. When one fails, the page keeps what
  it had and says so.

The menu and the work queue count what needs an administrator: the *Needs you*
videos, a stopped transcoder, and photos that nobody can view (a HEIC photo
without its JPEG copy).

## Try again

`POST /api/admin/media/{media}/transcode-retry` deletes the video's failure
record, which is what makes the transcoder skip it, and wakes the transcoder. It
also resets the app's own count of lookups, and is written to the admin audit
log. A video that needs a longer limit fails again until the limit is raised on the
transcoder, so the page names the setting.

The app's token for the HLS bucket needs to list the bucket and to delete below
`errors/` for this.

## Photos

`PhotoCopies` lists the photos whose copy is not recorded in the database. **Check
all photos** also looks in storage for copies that are recorded but lost, empty
or too large, with the scan described in
[Rebuilding thumbnails](thumbnail-rebuild.md). **Convert all** makes the missing
copies in the administrator's own browser, so the page has to stay open.

The duplicate check is the one step that runs on the server for a photo. Photos can be
viewed while they wait for it.

## Privacy

Media from a private chat is listed without its name, picture or link, like
everywhere else in the admin pages: administrators see that only when somebody
reports it. The transcoder's messages are shown to administrators only. Nothing
below `status/`, `errors/` or `cloud-jobs/` is ever served to a player.
