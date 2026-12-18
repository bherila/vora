# Upload storage benchmark (opt-in)

This procedure measures what keeping photo originals on the device
([Keeping files on this device](upload-draft-review.md#keeping-files-on-this-device))
costs and what it saves. Issue #510 uses the results to choose the queue's
defaults in `UPLOAD_QUEUE_LIMITS` (`resources/js/media/uploadQueueStore.ts`),
as part of #504. Issue #238 keeps the physical attendee journey and pilot
([Event attendee UX validation](../event-ux-validation.md)). Share devices,
fixtures and recordings between the two.

CI does not run this procedure or its scripts; it runs only their Jest tests.
Every physical check below needs a person with a real phone. Headless
browsers, emulation and the container numbers below do not complete them.

## Safety rules

- Use a development or staging instance, never production. Use disposable,
  approved, non-admin accounts made for the run. Use an admin session only for
  approvals.
- Upload only generated fixtures, or photos and videos taken for the run of a
  neutral subject such as a test chart or a blank wall. Never use a personal
  camera roll, and never put private media in screenshots, recordings, logs or
  issue comments.
- Record counters, sizes and timings only. File names in the fixtures carry
  only an index (`fixture-0001.jpg`); still keep names out of notes.
- Tear down after every run (below). Delete the fixture directory and the
  disposable accounts' drafts when the run is recorded.

## Tools

### The measurement flag and readout

The upload page has a local, opt-in readout. It is off for everyone unless set
on that browser, and only appears on the signed-in owner's own upload page.
Open the upload page with one of these query values:

| Query | Effect |
| --- | --- |
| `?upload-debug=1` | Readout on; the default budgets. |
| `?upload-debug=off` | Readout on; no local copies at all. This is the baseline: the page behaves as it did before #505, with only the count checkpoint. |
| `?upload-debug=25`, `=50`, `=100` | Readout on; both byte budgets (`originBytes` and `batchAttemptBytes`) set to that many MiB. Other limits are unchanged. |
| `?upload-debug=clear` | Removes the flag. |

Any other value is ignored. The flag is kept in this browser's localStorage
(`vora:upload-debug`) so that a reopened page, after an interruption, measures
the same configuration. Clear it when the run is over. Nothing in the readout
is sent anywhere, logged or stored; it reads in-memory counters and
`navigator.storage.estimate()` once a second while the page is open. "Copy"
puts the lines on the clipboard so they can be pasted into the results.

How to read it:

- **Mode** is the configuration this page opened the queue with. Check it
  before every run.
- **Files**: selected, uploading (including preparing), uploaded and failed
  tiles.
- **Kept now**: files and bytes of this batch kept on the device at this
  moment. It falls as each upload is confirmed.
- **Attempted writes**: bytes this page reserved before copying. **stored**:
  bytes it finished writing. **peak staged**: the largest origin-wide total
  (every tab and pending reservations) seen at a write. These are per page:
  they start at zero on every load. The batch's cumulative budget is stored
  on the device and does not reset, so after a reopen "attempted" shows only
  what this page added.
- **Quota errors** and **refusals** count why a file was not kept: `batch`
  (the batch spent its budget), `origin` (the device total is full until an
  upload finishes), `quota` (more than 10% of free space), `too-large`,
  `gone` (finished or removed first), `backoff` (a quota refusal in the last
  10 minutes), `unavailable` (no storage estimate) and `closed`.
- **Storage estimate**: the origin's usage and quota as the browser reports
  them, and the peak since the page loaded. Browsers round and delay this
  figure; Safari may report coarse or no values.
- **Frame stalls over 50 ms**: gaps between animation frames while the page
  is visible, and the longest. Scroll the grid during the run to measure
  scrolling.
- **Times** start when the page first renders the selection. They do not
  include time inside the picker (for example iCloud downloads before the
  picker closes); time that with a stopwatch or screen recording.

### Generated fixtures

```bash
node scripts/upload-benchmark/fixtures.mjs --count 600 --bytes 1666667
node scripts/upload-benchmark/fixtures.mjs --count 10 --bytes 3000000 --seed 2 --out /tmp/vora-fixtures-small
```

This writes decodable 640×480 grayscale JPEGs of exactly `--bytes` bytes into
a new temporary directory (or an empty `--out` outside the repository) and
prints its path. Every file has different pixels and bytes, so neither the
exact nor the near-duplicate check merges them, and a seed reproduces the same
set. They contain no camera, place or person data. Copy them to the phone
(AirDrop, USB, a cable to Files or Google Photos) into an album made for the
run. HEIC, Live Photos and videos cannot be generated: take them on the test
phone of a neutral subject, and keep them only in the test album.

### Container measurement

```bash
node scripts/upload-benchmark/measure.mjs --runs 3 --rate 20
node scripts/upload-benchmark/measure.mjs --runs 1 --files 60 --budgets 100 --points 0.5 --json /tmp/vora-measure.json
```

This bundles the real queue code (`UploadQueue`, `QueueWriter`,
`LocalCopies`) with Vite into a temporary page and drives it in the Playwright
Chromium already installed with the repository's dependencies. It never
installs a browser. Files are generated fixtures chosen through a real file
input, so they are disk-backed like a picker's. Uploads are simulated: each
file is hashed as the grid hashes it, then held as long as the transfer would
take on a `--rate` MB/s link shared by two files, front of the selection
first. Each configuration runs once to the end and once per `--points`
interruption, where the browser is closed and opened again on the same profile
before the reopened page counts what it can continue. Everything is written to
a temporary directory that is deleted afterwards; `--json` (outside the
repository) keeps counters and timings only. The simulation and its counting
are in `tests-ts/upload-benchmark/` and covered by Jest with the in-memory
backend.

## What to record for every run

| Field | Example |
| --- | --- |
| Build SHA | the deployed commit |
| Date and tester | 2027-01-12, initials |
| Device and OS | iPhone 13, iOS 19.2 |
| Browser and version | Safari 19.2 |
| Install mode | browser tab, or installed Home Screen app / installed PWA |
| Available storage before | Settings → General → iPhone Storage |
| Network | Wi-Fi or cellular, carrier, measured uplink |
| Power mode | Low Power Mode or Battery Saver on/off, battery %, charging |
| Configuration | `off`, `25`, `50`, `100` (the readout's Mode line) |
| Batch | small (10 photos), medium (100), large (600 fixtures, about 1 GB), mixed, video |
| Picker source | on the device, or iCloud/Google Photos backed |
| Repetition | 1 of 3 |

Repeat each cell at least three times and report the median and the range.
Run configurations in alternating order (off, 100, off, 100…) rather than in
blocks, so warming, thermal throttling and battery drain do not all land on
one configuration.

## Matrix

For each device and install mode:

| Workload | off | 25 MiB | 50 MiB | 100 MiB |
| --- | --- | --- | --- | --- |
| Small: 10 generated photos | | | | |
| Medium: 100 generated photos | | | | |
| Large: 600 generated photos (1,666,667 bytes each) | | | | |
| Mixed: HEIC, JPEG and Live Photos taken on the phone | | | | |
| One recorded video (about 30 s) | | | | |
| One large multipart video (over 1 GB) | | | | |

Time the picker separately for files stored on the device and for iCloud- or
Google Photos-backed files, and keep the two apart in the results. Videos are
never kept locally today; record them to measure the rest of the batch and
the multipart path. Use OPFS only if IndexedDB proves a bottleneck on phones.

## Procedure

1. Sign in with a disposable account on a fresh tab. Open
   `/upload?upload-debug=<configuration>` and check the Mode line. Note
   available storage and the readout's usage.
2. Start a stopwatch or screen recording, open the picker and choose the
   workload. Note when the picker closes and when tiles appear.
3. While it uploads, scroll the grid up and down for ten seconds and note the
   frame stall lines. Note the time until the first file is kept, and the kept
   files and bytes when "Kept now" stops rising.
4. For an interruption run, interrupt at the planned point (below). Reopen
   `/upload` and continue. Count how many files continue without the picker
   and how many are named to choose again, and their bytes.
5. Submit. Note total upload and Submit time. After Submit, wait 30 seconds
   and note the storage estimate and "Kept now", which should be 0.
6. Copy the readout into the results.

### Interruption points

Interrupt at 10%, 50% and 90% of the batch uploaded, and at each of these
moments. Use airplane mode for network loss and the app switcher (swipe away)
for process loss.

- **Before reserve**: right after the picker closes, before the first tile
  shows progress.
- **Mid-PUT**: while a photo is part way through its transfer.
- **During multipart**: while the large video is part way through, after at
  least one part is confirmed.
- **After completion, lost response**: turn on airplane mode just as a file
  reaches 100%, so the completion response is lost. On return the file must
  count as uploaded once, not twice.
- **Between Submit chunks**: with more than 100 files, kill the app after the
  first 100 submit. On return only the rest are shown and Submit is not
  repeated on its own.

Also exercise automatic sleep, manual lock, app switching, reopening, Wi-Fi to
cellular handoff, offline recovery, quota denial and near-full storage, logout
and another account on the same browser. Record separately whether uploads
made progress while hidden and whether the page recovered on return. Test with
notification permission granted and declined. After each, check the account's
drafts: no duplicate uploads or shares, nothing lost silently, nothing in the
other account, and no reselect prompt for a file the readout counted as kept.

### Teardown

1. Submit or discard the batch, and confirm "Kept now" is 0.
2. Use "Clear local copies" or sign out. Sign-out deletes every account's
   local copies, even with `off` set.
3. Open `/upload?upload-debug=clear`.
4. Delete the test album, the disposable accounts' drafts and the fixture
   directory. Note available storage again.

## Metrics

| Metric | Source |
| --- | --- |
| Picker time | stopwatch or recording, device-local vs cloud-backed apart |
| Picker return to first upload | readout "selection to first upload" |
| Time until recoverable | readout "first kept"; also when "Kept now" stops rising |
| Total upload time; Submit time | readout "all uploaded"; stopwatch for Submit |
| Frame stalls while scrolling | readout frame line |
| Storage peak and cleanup | readout storage estimate and peak; Settings storage before and after |
| Attempted vs retained bytes | readout attempted and stored vs "Kept now" |
| Reselected files and bytes | the reopened page's "not saved on this device" list |
| Failures | readout failed files, quota errors and refusals; any error shown |
| Memory, power, temperature | observations where the OS shows them |

### Results template

| Date | SHA | Device / OS / browser | Mode | Storage free | Network | Power | Config | Workload | Picker (s) | To first upload (s) | First kept (s) | Kept (files / MB) | Attempted (MB) | Peak usage (MB) | Stalls / longest (ms) | Upload (s) | Submit (s) | Interrupted at | Continued / reselected | Usage after cleanup (MB) | Failures | Notes |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | ---: | ---: | ---: | --- | ---: | ---: | --- | ---: | ---: | --- | --- | ---: | --- | --- |
| | | | | | | | | | | | | | | | | | | | | | | |

## Container results

Measured 2026-12-18 on the build that added this page (stacked on #516),
with `scripts/upload-benchmark/measure.mjs`. **Headless Chromium 160 on Linux
(4 cores, disk-backed profile), synthetic bytes, simulated uploads, no
network. These are not phone results** and set no thresholds. They show what
the queue code does with a 600 × 1,666,667-byte selection (1 GB); timings on a
phone will differ. Median (min–max) of 3 runs; one value means all runs
agreed.

Whole batch, 20 MB/s link shared by two files (`--runs 3 --rate 20 --points none`):

| Budget | Attempted writes (MB) | Peak kept (MB) | Peak storage rise (MB) | Left after Submit (MB) | First upload starts (ms) | First file kept (ms) | Last file kept (ms) | Frames over 50 ms | Longest frame (ms) | All uploaded (s) |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| off | 0 | 0 | 0 | 0 | 95 (68–108) | — | — | 1 (0–1) | 67 (50–83) | 51.7 (51.7–51.9) |
| 25 MiB | 25.0 | 25.0 | 27.5 | 0.6 | 80 (66–86) | 160 (142–177) | 207 (184–224) | 1 (0–1) | 67 (50–67) | 51.8 (51.8–51.9) |
| 50 MiB | 51.7 | 51.7 | 54.3 | 0.8 | 69 (66–77) | 154 (138–156) | 250 (219–281) | 0 | 50 | 51.6 (51.6–52.1) |
| 100 MiB | 103.3 | 103.3 | 106.1 | 1.2 | 75 (64–95) | 150 (134–208) | 355 (309–536) | 1 (0–1) | 67 (50–67) | 51.7 (51.7–51.8) |

Interrupted, then the browser closed and reopened on the same profile
(`--runs 3 --rate 20`; every run agreed on the counts):

| Budget | Interrupted at | Unconfirmed files | Continue without picker | Reselect (files / MB) | Reopen check (ms) |
| --- | ---: | ---: | ---: | ---: | ---: |
| off | 10% / 50% / 90% | 540 / 300 / 60 | 0 / 0 / 0 | 540 / 900 · 300 / 500 · 60 / 100 | 1 |
| 25 MiB | 10% / 50% / 90% | 540 / 300 / 60 | 15 / 15 / 15 | 525 / 875 · 285 / 475 · 45 / 75 | 359 / 145 / 50 |
| 50 MiB | 10% / 50% / 90% | 540 / 300 / 60 | 31 / 31 / 31 | 509 / 848 · 269 / 448 · 29 / 48 | 273 / 183 / 47 |
| 100 MiB | 10% / 50% / 90% | 540 / 300 / 60 | 62 / 62 / 60 | 478 / 797 · 238 / 397 · 0 / 0 | 257 / 190 / 54 |

Link speed checks: at 2.5 MB/s, interrupted at 10% (`--rate 2.5 --budgets
25,100 --points 0.1 --skip-full`), 25 and 100 MiB still kept 15 and 62 files.
At 200 MB/s (`--rate 200 --budgets off,100 --points 0.1,0.5`), where hashing
rather than the link limits the batch to about 7 s, 100 MiB kept 47–62 files
by the 10% point (0.7 s) and 61 by 50%; the last copy was written after 849 ms
(507–904), and the whole batch took 7.0 s with or without copies.

What this shows, within its limits:

- Attempted writes equal the budget, never more, and are not refilled as
  uploads free space: 2.5%, 5% and 10% of the 1 GB selection. Peak storage use
  rose by the budget plus 2–3 MB. After Submit no blobs remained; usage stayed
  0.6–1.2 MB above where it started, which looks like database space not yet
  compacted rather than kept records.
- Keeping copies did not delay the first upload or the batch, or add frame
  stalls, in this browser: the "off" baseline varies as much as any budget.
  Copies are written within 0.2–0.9 s, long before an interruption is likely.
- Recovery is set by the budget, not by link speed: 15, 31 or 62 files. Because
  the writer keeps the files furthest back, 100 MiB continues every remaining
  file once 90% is uploaded; 50 MiB about half of them and 25 MiB a quarter.
  Early interruptions leave most of a 1 GB selection to reselect whatever the
  budget (478 of 540 at 10% with 100 MiB).
- Checking kept files on reopen took 0.05–0.4 s.

Not measured here: phone storage speed, Safari or Android IndexedDB, real
network, sleep and app switching, iCloud picker time, memory, battery and
heat. The JSON from these runs was kept outside the repository.

### Initial recommendation

Keep the #505 defaults (100 MiB for the queue and 100 MiB of writes per batch)
for the physical runs: in this browser it is the only tested budget that
covers the end of a 600-photo batch, and no cost showed up at any budget. Do
not raise it on this evidence, since raising it buys coverage only for early
interruptions at a proportional cost in writes. If phones show stalls, slower
first uploads, heat or storage pressure that 25 or 50 MiB avoid, choose the
smallest budget without them, accepting the lower coverage above. The physical
runs decide; this table only says what to compare.

## Physical checks

None of these is done. Record results in #510 (storage and speed) or #238
(attendee journey), with the fields above.

- [ ] iPhone, Safari tab: matrix above, all four configurations.
- [ ] iPhone, installed Home Screen app: matrix above.
- [ ] Android, Chrome tab: matrix above.
- [ ] Android, installed app: matrix above.
- [ ] Device-local vs iCloud- or Google Photos-backed picker time, recorded separately.
- [ ] Interruption points (before reserve, mid-PUT, during multipart, lost completion response, between Submit chunks) at 10%, 50% and 90%.
- [ ] Sleep, lock, app switch, process loss, reopen, Wi-Fi/cellular handoff, offline, quota denial, near-full storage, logout and account switch.
- [ ] Notification permission granted and declined.
- [ ] No duplicate uploads or shares, no silent loss, nothing in another account, no reselect prompt for kept files.
- [ ] Memory, power and temperature observations.
- [ ] Defaults chosen from the results: photo size, byte and count limits, disk headroom, expiry and video caching; fallback when storage is short; blockers filed.
