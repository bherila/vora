# Wedding readiness

**Before handing out the QR code**, name an administrator to handle guest
access, a reviewer to watch the queue and an operator to check service health.
Rehearse with disposable accounts and synthetic media on an isolated Event
instance. Record the build, counts and times. Keep identities, links, photos
and logs out of public reports.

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

## Run a guest rehearsal

| Check | What to verify | If it fails |
| --- | --- | --- |
| Join | A signed-out member follows the actual QR flow through sign-in to the intended wedding. A second approved account outside the guest list cannot see the restricted Event. | Check email verification, approval and selected membership in **Manage attendees**. A joining link alone grants no restricted membership. Pause distribution if an outsider gets access. |
| Burst | Start ten photos per guest together, then add a short video. Record first transfer, last upload, Submit, review and playable video times separately. Count retries, 429s, failures, missing files and duplicate contributions. | Respect Retry-After. If the venue is saturated, invite smaller groups to upload later and keep originals. If the queue grows after arrivals stop, have the operator check workers before inviting more guests. |
| Return | Interrupt Wi-Fi, switch networks, lock and reopen. Verify the original account sees confirmed progress. Test loss of a Submit response around the [100-file boundary](../resources/js/media/uploadGridApi.ts) with a 101-file batch. | Return to the same account and batch, check the remaining files and retry only those requested. Reconfirm destination and audience before Submit. Never clear local copies as a first response. |
| Audience | Compare uploader, attendee and outsider views before Submit, while awaiting review and after approval. Confirm a private chat attachment creates no Event contribution. Check original-download permissions separately. | Hold approval if the audience or preview differs. For an unintended publication, remove it from view using moderation and check again as a regular attendee. Revoking membership alone can leave private Saves accessible. |
| Review | Check **Events → Awaiting review**. Verify exemptions for trusted uploaders in advance. Compare originals and previews, approve only checked photos, and review videos and Live Photos individually. | Leave incomplete previews pending. Refresh after conflicting decisions. If video processing stalls, check scheduler heartbeat, queue age and failures, reviewed-copy storage and transcoder progress separately. |

The [scheduler](../routes/console.php) runs a video preparation fallback
every minute and starts a bounded database queue worker prioritizing chat
notifications. Healthy scheduler checks alone do not establish playback or
review throughput. Verify an approved sample actually plays on another
guest's phone. Agree how long a guest should expect to wait before the
rehearsal and compare the observed delay with that target.

## Evidence and remaining work

On 19 December 2026 at `2e6d908`, an isolated SQLite rehearsal used 20
synthetic guests in one restricted Event, each with a 6 MB quota. Two rounds
of 3 MB reservations per guest created 40 unsubmitted rows. A third round
refused all 20 requests. Each guest retained exactly two reservations. The
requests were interleaved sequentially with simulated storage signing.
Concurrent throughput, database contention and venue capacity remain unmeasured.

Focused tests also covered membership, pending review, independent quotas,
lost responses, account switches and retry delays. Run the
[physical phone checks and unguided pilot](event-ux-validation.md) before
invitation. Keep an alternative way for guests to contribute later if the
network or processing capacity falls short. See the [organizer guide](event-instances.md#organizer-attendee-management)
for membership and review controls.
