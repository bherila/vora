# Messaging rollout review

19 December 2026 · [#542](https://github.com/bherila/vora/issues/542) · [PR #569](https://github.com/bherila/vora/pull/569) · candidate `8fb31e571ced34468210258371eb7e7defeb4c7b`

**Awaiting operator decisions.** This review did not send a member notice, change any feature or storage setting, schedule a purge, remove production data or access live conversations. The earlier read-only inventory found one enabled installation and one disabled. Both had all three migrations for requests, expiry and attachments. Keep disabled installations off.

## Draft notice for members of the enabled site

> Messages now disappear from both people's chats 12 hours after the recipient first views them. For earlier messages without a timer, the recipient's next view starts it. Reopening a message won't extend the time.
>
> Either of you can choose **Save in chat for both**. Either of you can also unsave it. Unsaving a message that has already been viewed gives you both a fresh 12 hours. You can withdraw an unopened message with **Unsend**.
>
> Where available, **Keep a private copy** saves a separate copy for you. That copy, downloads and screenshots can outlast the chat. Sending an existing upload leaves its gallery audience unchanged.
>
> If you report a message, moderators can review the message, its attachment and nearby text. Expiry hides a message from the chat. Report evidence and backups may remain.

Use the site's established notice process after the operator approves the wording, audience, sender and timing. Use the configured collection name. Leave out the private-copy action on sites without Library.

## Isolated rehearsal

The checks ran on synthetic accounts in a disposable, network-disabled Docker container with the local staging PHP image, BCMath, a read-only checkout, in-memory SQLite and temporary test storage. PHP tests invoked the application commands in process. They exercised actual message and storage services with simulated clocks and test disks. No deployment bucket, provider or real device participated.

| Check | Result |
| --- | --- |
| Dry count with either account held | 0 eligible, 0 purged, all 4 rows retained in both directions |
| Dry count after releasing the holds | 2 eligible, all 4 rows still present |
| Apply on synthetic fixtures only | Expired and withdrawn removed, saved and open report retained, repeat removed 0 |
| Account removal | Holding either peer blocked removal of the other. Generic refusal, no disable, no loss of uploads and no sign-in refusal recorded. |
| After release | One synthetic account removed. Its peer's chat-only attachment was released. The surviving account's Library save and unrelated upload remained available. |
| Unattached uploads | Two stale ready uploads counted and removed after the 24-hour completion window in the fixture. Repeat removed 0. Holds, late sends and Library references protected their rows. |
| Reference sharing | A pending PUT prevented both replacements. Two identical originals converged after expiry and a clean test gate. Each account remained charged for its own four bytes. No unauthorized source links were returned. Chat cleanup left the gallery bytes intact. Reconciliation passed. |

The rehearsal uses the focused test cases in ChatSafetyTest, ChatApiTest, PrivateUploadTest and [VerifiedOriginalsTest](https://github.com/bherila/vora/blob/8fb31e571ced34468210258371eb7e7defeb4c7b/tests/Feature/Media/VerifiedOriginalsTest.php), including the combined convergence fixture. The Docker staging recipe now installs BCMath because without it the push notification library raised a notice during the report scenario and the test returned HTTP 500.

## Decisions to record before operational changes

| Decision | Proposed starting point for the owner | Still needed |
| --- | --- | --- |
| Manual cleanup | Review dry counts monthly and immediately before an approved run. A second operator checks scope, holds and drift. Stop on anomalies. No scheduled deletion. | Approver, executor, cadence and audit location |
| Report snapshots | Keep open cases under review. Decide separately what evidence may remain after resolution or an account erasure request. | Reason, minimum scope, deadline, review role and handling of open attachment evidence |
| Backups | Restore into isolation with access and delivery disabled. Compare expiry and hold state against the authoritative timeline before any traffic returns. | Restore owner, backup lifetime, recovery point, evidence of a rehearsal and handling of data that expired after backup |
| Uploads | Distinguish unfinished reservations from completed but unattached uploads. The 24-hour threshold applies to the latter. | Decision on abandoned reservations, retries and any approved cleanup |
| Notifications | Do not promise removal of notifications already delivered to a device. Test generic lock-screen text with permission granted and denied. | Device evidence, queue review and retention of delivery records |
| Object sharing | For each site, verify effective feature state and the matching clean reconciliation gate. Review the [rollout procedure](https://github.com/bherila/vora/blob/main/docs/media/invariants.md#rollout) during an agreed quiet window. | Read-only reconciliation status, active gate, last successful sweep and remaining reference check on authorized fixtures |

Account purge can preserve a report's text snapshot while removing its underlying live attachment. Do not assume an open report protects that attachment during account erasure. Escalate that decision before using account removal where preservation matters. A restored backup can predate a read, unsave or withdrawal. Stop if the restored state cannot establish whether a message should be visible.

For the restricted operational log record date, release, installation alias, named operator and approver, decision reference, before and after counts, exceptions and next review. Keep names, storage locators, account identifiers, raw output and content out of public issues. No production cleanup is authorized by this review.
