# Upload recovery and screen wake on 19 December 2026

**Synthetic results for [#238](https://github.com/bherila/vora/issues/238) and [#510](https://github.com/bherila/vora/issues/510).** No physical phone, USB connection, iOS bridge or Android bridge was available. Both physical checklists and the unguided pilot remain open. No staging or production accounts, messages or media were used.

## What changed for the phone picker

On `1142d5b61db1acae21556ebcacab0f643f405ed7` the phone layout requested a wake lock before opening the picker but gave no wake feedback until the first tile appeared. This particularly affects a long wait while the device prepares cloud originals. The native picker may cover the page. The app can show the result only when the page is visible.

The fix in [#569](https://github.com/bherila/vora/pull/569) uses the existing status beside the waiting message until the first tile appears. It makes a refusal visible and leaves acquisition, release and storage policies unchanged. The fix gives the tester something to record. Whether iOS will sleep or keep transferring remains unknown.

| Browser probe at 390 × 844 | Base | With fix |
| --- | --- | --- |
| Chromium screen wake granted by test permission | No status | Keeping screen awake |
| Chromium default permission refused with NotAllowedError | No status | Keep-open warning |
| Wake API hidden by the probe | No status | Keep-open warning |

The probe renders the actual UploadGrid component alone and intercepts HTTP locally. Playwright tapped the chooser and observed the browser’s filechooser event. In both supported modes the request preceded the file input click. A synthetic cancel removed the message and released the grant. Both new Jest checks failed on the old code. All 48 focused tests passed with the fix, including the handoff to active upload, late grants and cancellation during an existing transfer. Oxlint passed on both touched files. Evidence is in [picker-before.txt](picker-before.txt) and [picker-after.txt](picker-after.txt).

## What survives a restart

The queue on `1142d5b` was measured with Node 24.24.0, Playwright 1.66.0 and headless Chromium 159.0.8154.6 on Amazon Linux 2023 x86_64 with 8 logical CPUs. The benchmark used temporary profiles on memory-backed /tmp. Host storage had about 106 GiB free and /tmp had about 12 GiB free during the tests. Local checks shared the host, so use the timings to reproduce these runs only. Power, thermals, mobile hardware storage and actual network speed were unmeasured.

The harness hashes generated JPEGs of 1,666,667 bytes each and simulates two transfers sharing the stated rate. It closes Chromium and reopens the same profile. Recovered files are readable unconfirmed copies. A reopen check does not actually send them. The harness opens its recovery reader at 100 MiB for every enabled budget. The separate two-tab check below uses the same budget before and after reopening.

Three repetitions per configuration at 200 MB/s covered 600 photos totalling 1,000,000,200 bytes. The table gives readable originals after closing and reopening Chromium. Figures show the median and range. A single value means all three repetitions agreed.

| Budget | 10% complete, 540 pending | 50% complete, 300 pending | 90% complete, 60 pending |
| --- | ---: | ---: | ---: |
| Off | 0 | 0 | 0 |
| 25 MiB | 15 (13–15) | 14 | 14 |
| 50 MiB | 13 (10–13) | 30 | 30 |
| 100 MiB | 1 (0–13) | 61 | 60 |

See [the full tables](benchmark-1142d5b.md) for retained and reselected bytes, first write, first upload, frame gaps, finish and cleanup timings. These measure the queue in an otherwise empty page with no grid scrolling or real Submit. The storage estimate may still include database overhead after the last blob disappears.

At 100 MiB, all three 90% interruptions recovered every remaining file. Halfway through, 239 files still needed reselection. At 10%, only 0, 1 or 13 originals were readable. In two of those fast runs the first write had been reserved but no copy was reported stored at the interruption, roughly 1.2–1.4 seconds after the start. A smaller budget did better in this sample at the early point. The shared host and changing write latency preclude ranking the budgets by that result.

Across [all 75 cases](verified.jsonl), all 39 interruption counts balanced. No reopen showed fewer readable files than the kept count at the interruption. In four early interruptions, one extra file was readable, consistent with an in-flight write completing before the browser closed. Every enabled run found its batch. All 36 uninterrupted runs left zero blobs after cleanup. No recorded quota error or byte limit overrun occurred. A clean browser close is gentler than an OS terminating an app.

For 600 photos, median first-upload time increased from 139 ms with copies off to 153 ms at 100 MiB. Median total simulated time was 9.4 s off and 9.0 s at 100 MiB, with overlapping ranges. At least one frame gap reached 150 ms in an enabled run. Device scrolling and thermal behavior still need measurement.

At a slower simulated 20 MB/s, the 100 MiB configuration recovered 62 of 540 pending at 10% in all three repeats. The other 478 files totalled 796.7 MB. The reopen check took 933 ms at the median and ranged from 897 to 1,368 ms. [Slower link data](benchmark-slow-1142d5b.md)

Three uninterrupted repetitions at each budget also covered [10 photos](benchmark-10-1142d5b.md) and [100 photos](benchmark-100-1142d5b.md). Median simulated finish times were 0.2 s for ten and 1.7–1.8 s for a hundred. In the 100-photo group, 100 MiB attempted 20.0–45.0 MB and 50 MiB attempted 18.3–50.0 MB. The writer can run out of pending files before using the ceiling. A larger ceiling does not guarantee more copies on a fast link.

## Independent two-tab and worker check

[Recorded counters](budgets.jsonl) come from a separate correctness probe using UploadQueue directly with actual IndexedDB. Two tabs raced on distinct items in one batch, with synthetic blobs of the same size distinguished by byte patterns. These fixtures test byte preservation only. One run per budget.

| Budget | Attempted and peak retained bytes | Files verified byte for byte after browser restart | Batch bytes still available after releasing all copies |
| --- | ---: | ---: | ---: |
| 25 MiB | 25,000,005 | 15 | 1,214,395 |
| 50 MiB | 51,666,677 | 31 | 762,123 |
| 100 MiB | 103,333,354 | 62 | 1,524,246 |

A second batch could not reserve another file while the origin was full. The other owner had zero files. After releasing all copies, two fresh dedicated workers each tried to reserve one additional original for the same batch. Both saw the same residual allowance and wrote zero bytes. A second batch could use the freed space. Simulating only 10 MB free through the queue's estimate callback prevented a 1,666,667-byte copy. Clearing the queue left zero blobs. This exercise covered the shared store. Service worker delivery, actual disk exhaustion, real phone logout and account switching remain untested here.

## Decisions and next checks

- The owner approved keeping the 100 MiB ceiling for both staged originals and cumulative writes. At this fixture size only 100 MiB can fit the last 60 files. Repeat on physical phones before choosing a smaller production limit or changing storage backends.
- Keep the existing 10% free-space allowance, 2,000 entries per batch and seven-day expiry pending device evidence. The current data gives no reason to increase them. Preserve the exact device-supplied file where it fits. Leave cached video disabled pending mixed media, large video, battery and storage tests.
- When space is short, let direct uploads continue. Show the actual saved count and identify unconfirmed originals that require reselection. Testers should keep the page visible and select small cloud-backed groups. Check original preservation separately from picker export behavior.
- Start the hardware retest with [phone-sleep.csv](phone-sleep.csv) on the same iPhone in Safari and installed mode. Repeat in both Android modes. Record the status whenever visible, mark it obscured if necessary and keep the page visible longer than Auto-Lock. Compare counts before sleep and immediately on unlock. Record hidden progress separately from recovery.
- The [full matrix](phone-runs.csv) and [pilot procedure](phone-checks.md) remain blank for physical results. Confirm real picker delays, manual lock, offline and cellular changes, multipart recovery, lost responses, between-chunk Submit, duplicate prevention, notifications, restricted sharing, Save, downloads and the unguided pilot before inviting attendees.

## Reproduction

See the [benchmark procedure](https://github.com/bherila/vora/blob/1142d5b61db1acae21556ebcacab0f643f405ed7/docs/media/upload-benchmark.md) for the synthetic inputs and the phone protocol. See [600-file measurements](benchmark-1142d5b.json) and [slow-link measurements](benchmark-slow-1142d5b.json) for individual runs. These measurements use a simulated link. No attendee media or device results are included.
