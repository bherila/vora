# Wedding readiness

**Before handing out the QR code**, name an administrator to handle guest
access, a reviewer to watch the queue and an operator to check service health.
Rehearse with disposable accounts and synthetic media on an isolated Event
instance. The couple or a planner can be the Event's
[host](event-instances.md#event-hosts), and look after guests and the queue
themselves. Record the build, counts and times. Keep identities, links, photos
and logs out of public reports.

**Turn on the [media backup](media/backup.md) and test a restore first.** Without it,
guests' uploads exist only in the upload buckets.

## Size the rehearsal

- Measure **upload** speed on the guest network where people will sit. For
  example, 20 guests each sending ten 3 MB photos contribute 600 MB. A shared
  10 Mbit/s uplink needs at least 480 seconds (8 minutes) for the originals
  alone. Add videos, preview transfers, retries and competing traffic. Replace
  the example with the venue's measured numbers.
- The [foreground grid](../resources/js/media/useUploadGrid.ts) runs two
  file transfers per tab. With 20 tabs, plan for up to 40 active transfers.
  The [reservation limit](../app/Support/RateLimits.php) is 120 per minute
  per signed-in account and destination kind. A shared Wi-Fi address does
  not combine those accounts in this limiter. One guest sending 600 fresh
  photos to an Event needs at least five reservation windows. The synthetic
  [queue benchmark](media/upload-benchmark.md) bypasses this server limit.
- Budget account allowance for existing usage, pending reservations, new
  originals and independent Saves. Check default and per-account overrides
  in **Admin → Users**. Budget physical storage separately for working and
  reviewed copies, display images, thumbnails and video outputs. Assume no
  savings from deduplication. The 100 MiB phone recovery ceiling limits local
  copies and cumulative writes. It does not cap the selection or server usage.
- Sign-in limits count by network address, so everyone on the venue's Wi-Fi
  shares them: 120 sign-in callbacks a minute here, and at the provider 20
  password sign-ins, 10 emailed-code requests and 5 new sign-ups a minute, with
  20 sign-ups an hour by default (`AUTH_MANAGER_SIGN_UP_PER_IP_PER_HOUR`). Ask
  guests to sign up and sign in before the day; mobile data is the fallback.
- A [guest link](event-instances.md#guest-links) follows the provider's limits for
  invite links instead of sign-ups. For a room of guests to use one at once, the
  provider needs a release that counts live links by their number of places. Print the QR
  code only once the number of guests and the last day are right: replacing the
  link ends the printed copies.

## Run a guest rehearsal

| Check | What to verify | If it fails |
| --- | --- | --- |
| Join | A signed-out member follows the actual QR flow through sign-in to the intended wedding. A second approved account outside the guest list cannot see the restricted Event. | Check email verification, approval and selected membership in **Manage attendees**. A joining link alone grants no restricted membership; a guest link does, for as many guests as it allows. Pause distribution if an outsider gets access. |
| Burst | Start ten photos per guest together, then add a short video. Record first transfer, last upload, Submit, review and playable video times separately. Count retries, 429s, failures, missing files and duplicate contributions. | Respect Retry-After. If the venue is saturated, invite smaller groups to upload later and keep originals. If the queue grows after arrivals stop, have the operator check workers before inviting more guests. |
| Return | Interrupt Wi-Fi, switch networks, lock and reopen. Verify the original account sees confirmed progress. Test loss of a Submit response around the [100-file boundary](../resources/js/media/uploadGridApi.ts) with a 101-file batch. | Return to the same account and batch, check the remaining files and retry only those requested. Reconfirm destination and audience before Submit. Never clear local copies as a first response. |
| Audience | Compare uploader, attendee and outsider views before Submit, while awaiting review and after approval. Confirm a private chat attachment creates no Event contribution. Check original-download permissions separately. | Hold approval if the audience or preview differs. For an unintended publication, remove it from view using moderation and check again as a regular attendee. Revoking membership alone can leave private Saves accessible. |
| Review | Check **Events → Awaiting review**. Verify exemptions for trusted uploaders in advance. Compare originals and previews, approve only checked photos, and review videos and Live Photos individually. | Leave incomplete previews pending. Refresh after conflicting decisions. If video processing stalls, check scheduler heartbeat, queue age and failures, reviewed-copy storage and transcoder progress separately. |

If you plan to show the [live slideshow](event-instances.md#live-slideshow), run
it on the actual screen during the rehearsal: approve a photo from a guest and
time how long it takes to appear, then leave it running for an hour to check
that the computer does not go to sleep.

The [scheduler](../routes/console.php) runs a video preparation fallback
every minute and starts a bounded database queue worker prioritizing chat
notifications. Healthy scheduler checks alone do not establish playback or
review throughput. Verify an approved sample actually plays on another
guest's phone. Agree how long a guest should expect to wait before the
rehearsal and compare the observed delay with that target.

## Measure many guests at once

`scripts/load-rehearsal/rehearse.mjs` plays synthetic guests who upload to one
restricted Event in parallel over HTTP, through the real reserve, transfer,
complete, Submit and status endpoints. It retries as the upload page does and
waits for Retry-After. The guests send ten photos each, then a short generated
video with two photos while one guest sends 101 files, then photos whose
replies are thrown away or cut off mid-request, then the same photo from two
tabs, and finally three reservations at once with room for one.

It exits 1 if a file is lost, changed or contributed twice, if storage used is
not exact, if an outsider sees anything, or if another guest sees a file before
approval. It exits 2 if the run could not be completed. Counts, latency, 429s,
5xx, retries and queue age are reported per stage. Speed is compared with
`--max-p95` and `--max-drain` when you pass them, but never fails the run.

```bash
node scripts/load-rehearsal/rehearse.mjs --target local
node scripts/load-rehearsal/rehearse.mjs --target local --web-workers 16 --storage-delay-ms 40
```

The local target needs PHP, Composer dependencies, Node 24 and `ffmpeg`, and
takes two to four minutes. It runs this checkout in a new temporary directory
on loopback and removes it afterwards (`--keep` leaves it). It ignores `.env`.
Its database starts as the test suite's in-memory SQLite schema, copied to one
new file that every PHP process then writes to.

### Against a staging instance

Only this shows MariaDB, the real web server, storage and transcoding under
load. The [local container stack](../docker/local/README.md) adds real object
storage and transcoding on one computer, still with SQLite.

1. Use an isolated Event instance with no real accounts. The tool stops before
   uploading if any account there has an address outside the reserved test
   names, so it refuses a production instance.
2. On the provider's host, create one login each for `organizer`, `outsider`
   and `guest-001` onward with `php artisan auth-manager:test-logins create`,
   granting this application's client. Name each `--output` file after its
   person (`guest-001.json`) in a private directory outside the repository.
3. Sign in once as the organizer and make that account an administrator. On an
   empty instance the first account to sign in already is one.
4. Run it from one computer:

   ```bash
   VORA_LOAD_REHEARSAL=1 node scripts/load-rehearsal/rehearse.mjs \
     --target https://staging.example.test --confirm-host staging.example.test \
     --logins /private/rehearsal-logins --max-p95 2000 --max-drain 120
   ```

5. Read `php artisan ops:queue-health --json` on the host during the run. From
   outside, the tool sees only how many videos await a review copy.
6. The tool deletes its uploads, restores the guests' allowances and empties the
   Event. The empty Event stays, because the application cannot delete one.
   Retire the logins with `auth-manager:test-logins retire`.

## Evidence and remaining work

On 28 December 2026 the local rehearsal ran 20 guests, two transfers each, on a
shared 4-core machine that also ran the synthetic guests, with 16 PHP workers
and 40 ms added to every storage request. "Before" is `f4acb96`; "after" reads
storage before completion takes its locks. Both runs stored every file exactly
once with exact quotas, all visibility checks held, and there were no 5xx
responses or failed jobs.

| SQLite, 200-photo burst | Before | After |
| --- | --- | --- |
| First reserve to last Submit | 49.0 s | 10.7 s |
| Reserve, median / p95 / slowest | 3.2 / 11.5 / 16.2 s | 0.4 / 3.9 / 6.4 s |
| Complete, median / p95 / slowest | 2.3 / 9.9 / 21.9 s | 0.4 / 1.8 / 3.4 s |
| Submit, median / p95 | 0.1 / 2.2 s | 0.1 / 0.6 s |

The same day a temporary benchmark measured lock contention on the MariaDB 10.6
service of CI's `sql` job. It ran the real reserve, complete and Submit requests
for 20 guests in one Event from 20 or 40 PHP processes, with 40 ms per storage
check. Two runs of each are shown or gave similar results.

| MariaDB 10.6 | Before | After |
| --- | --- | --- |
| 20 guests press Submit together, five times: failed with a deadlock | 77 and 79 of 100 | 0 and 0 of 100 |
| 200 photos through the upload page: slowest 5% of completes took at least | 0.37 s | 0.23 s |
| 200 photos through the older direct Event endpoint | 42 s | 6 s |

- **The upload page never locked the Event to finish a file.** It uploads
  private drafts, so completing one held up only that guest's other transfers.
  The older `POST /api/events/{event}/uploads` route did lock the Event during
  the storage checks, and no longer does.
- **Submit was the MariaDB problem.** Looking up an earlier attempt locked the
  gap where its record would go, and guests holding the same gap deadlocked. The
  upload page does not retry a Submit by itself, so those guests saw an error
  and had to press it again. MariaDB undoes a refused
  Submit completely. Reserving for
  different destinations at once deadlocked the same way, but the page retries
  that.
- A reserve and a Submit still lock the Event's row briefly, so guests in one
  Event take turns for those. Neither reads storage while it holds the row.
- **Do not host a large Event on SQLite.** It still allows one writer at a time.
- Up to a minute of queue age is expected: the scheduler starts the worker once
  a minute.

Neither shows a real web server, storage throughput or video transcoding, the
MariaDB service kept its files in memory, and sign-in used a stand-in provider.
Still unproven: those on staging, physical phones, venue Wi-Fi and playback on
another guest's phone.

An earlier rehearsal, on 19 December 2026 at `2e6d908`, interleaved 20 guests'
requests one at a time with simulated signing. Each guest had a 6 MB quota and
kept exactly two of three 3 MB reservations.

Focused tests also covered membership, pending review, independent quotas,
lost responses, account switches and retry delays. Run the
[physical phone checks and unguided pilot](event-ux-validation.md) before
invitation. Keep an alternative way for guests to contribute later if the
network or processing capacity falls short. See the [organizer guide](event-instances.md#organizer-attendee-management)
for membership and review controls.
