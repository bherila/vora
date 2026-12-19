# Vora guest messaging and photo privacy

Design review for #543 · 19 December 2026 · [source at 1142d5b](https://github.com/bherila/vora/tree/1142d5b61db1acae21556ebcacab0f643f405ed7)

**First recommendation** — put the recipient’s full name on the final in-chat Send button. A guest returning from the phone picker should be able to confirm both the attachment and the person without scrolling back to the conversation header. Keep private sharing separate from contributing to the wedding.

[PR #569](https://github.com/bherila/vora/pull/569) implements named confirmation, pre-send retry, invitation labels, shared save scope, unopened state, conditional copy guidance and the gallery audience reminder. The baseline findings below describe the earlier revision. See the [guest walkthrough](../guest-review.md) for candidate screenshots. The prototype is an independent HTML exploration. No separate Claude Design review was performed.

## Walk through the decisions

Open [index.html](index.html) directly in a browser with JavaScript enabled. Use the scenario selector at the top to start or switch examples. The circular arrow resets the selected example. Simulation controls appear below the phone view or alongside the desktop view. They let a reviewer act as someone else, interrupt a transfer or advance the sample clock. They are outside Vora’s proposed interface.

All weddings, identities, media and interaction states are synthetic. Remy Cole, Jules Park and Dara Moon attend Iris & Robin. Sam Day attends Luca & Val. These restricted weddings have separate guest lists. Following is off. Each scenario starts from a fixture and follows one attachment at a time. There is no file access, upload, notification delivery, persistence or live account connection.

| Start | Try | What matters |
| --- | --- | --- |
| 1–2 · Consent | Request a chat. Switch to Jules. Decline, then see Remy’s view. Reset and accept instead. | The invitation carries a name only. The recipient sees a Messages badge and a separate requests heading. A decline stays indistinguishable from a pending request to the sender. |
| 3–5 · Source | Pick a device photo, select either upload, then try Android sharing. Change recipients and cancel. Try regular upload separately. | Confirm by name before transfer. Only the already accessible Event sample has a gallery link. The hidden upload stays out of galleries. |
| 6–7 · Recovery | Retry an interrupted transfer. Pause at 62% to cancel, interrupt or lose confirmation. | A pre-send failure may reuse an available file. An uncertain send must reuse its original key and recipient. Check Messages before starting over. |
| 8–11 · Lifetime | Withdraw an unopened photo. Reset, show the recipient viewing it, keep a private copy and save in chat. Switch people, unsave and advance past expiry. | Unopened content has no running deadline. The first visible view starts 12 hours for an unsaved message. Each unsave after viewing starts a fresh 12 hours. The independent copy stays with its keeper. |
| 12–16 · Limits | Reconnect after expiry. Compare a missing attachment, disabled Library, disabled Messaging and a link into a different wedding. | No stale thumbnail or identifying details on inaccessible content. Disabled actions have a clear reason at an old entry point. No source discovery across weddings. |
| 17–20 · Moderation | Hide an Only me upload. Share privately, check gallery privacy and request review. Switch to admin to clear, keep hidden or confirm a hard takedown. Retry with owner deletion. | Clearance preserves Only me and leaves old public links revoked. Private delivery does not expand the gallery audience. The admin view omits chat recipients. Hard removal has no usable source controls. |
| 21–22 · Restoration | Open a generic notification. Hide and resume the conversation before bringing the message onscreen. Try logout and an ineligible pair. | A notification tap alone never starts expiry. Avoid any previous account’s data or a reason that reveals a blocked account. |

## Evidence and priorities

The [#238 record](https://github.com/bherila/vora/issues/238) includes an iPhone report of slow selection with 20 or more iCloud photos before the picker closed. Small selections worked. A separate report describes a browser upload during which the phone slept. Transfer recovery, build and device settings were unknown. These reports concern uploading. **No guest messaging pilot results were available.** The risks below come from inspecting the interface and state handling at the source revision above. They are hypotheses for the next pilot.

| Priority | Evidence and suggested change | Components and acceptance check |
| --- | --- | --- |
| First | In-chat confirmation says “Send privately” beside a truncated filename. The thread header may be offscreen. Repeat the recipient’s full name, wrap it and give Cancel equal access. | `chat/Photos.tsx` and `chat/ChatPage.tsx`. Check a long name and filename at large text. Use the named confirmation in `chat/ShareTarget.tsx` as precedent. |
| First | Both the attachment hint and share target promise copies without checking Library availability. “Save in chat” and keeping a private copy have different effects. Give each action a scope and explain storage and expiry. | `chat/Photos.tsx`, `chat/ShareTarget.tsx`, `chat/ChatPage.tsx`. Respect feature settings, configured Library name, per-item `can_save` and returned links. Verify each participant can undo a shared save without affecting the other’s private copy. |
| First | A pre-send upload error clears the in-chat selection. Generic retry advice makes it hard to distinguish reselecting a file from retrying delivery. | `chat/Photos.tsx`, `chat/ChatPage.tsx`, `chat/ShareTarget.tsx`. Preserve an available selection until upload settles. Distinguish preparing, uploading and confirming. Lock retries to the same recipient and key after upload. Only offer cancellation while it can still stop delivery. |
| Next | “Connect with” can imply a follow. Repeated Accept and Decline labels omit the sender. Small inline actions for Save, Unsend, private copy and review may be hard to hit. | `chat/RequestChat.tsx`, `chat/ChatPage.tsx`, `chat/Photos.tsx`, `media/GalleryRestriction.tsx`. Keep the existing incoming-request badge and empty invitation. Give each response a distinct accessible name. Aim for 44 × 44 CSS pixels or larger with visible focus. |
| Next | “Sent” alone leaves withdrawal timing unclear. A return from an offline session can leave guests unsure which clock applies. | `chat/ChatPage.tsx` and `chat/Photos.tsx`. Label unopened items when withdrawal is permitted. Announce state changes once. Format the server deadline in local time. Check thread, shared gallery and expanded attachment after Back, offline return and account switch. |
| Next | The owner sees a gallery restriction and a review action. The copy always mentions sharing, even where Messaging may be disabled. A direct path to an eligible chat and an audience reminder would explain what is still possible. | `media/GalleryRestriction.tsx`, `media/OwnerMediaManager.tsx`, `admin/media.tsx`. Show the owner’s audience independently. Gate sharing on eligibility, preserve server checks and confirm any hard takedown. Never promise retention against a takedown. |

Component paths above are relative to `resources/js/`. The prototype also explores an upload cancel control, neutral stale-screen notices and a direct owner-to-chat chooser. These are design proposals. The review introduces no deployment dependency.

## Run the pilot without leading guests

Use the [#238 procedure](https://github.com/bherila/vora/blob/1142d5b61db1acae21556ebcacab0f643f405ed7/docs/event-ux-validation.md) on the actual test build. Keep the prototype, answers and notes away from participants. Give one goal at a time. Record the first action, hesitation, mistakes, incomplete tasks and the guest’s own explanation before coaching.

| Guest goal | Observe |
| --- | --- |
| Join the intended wedding, upload ten photos and find another attendee’s gallery and featured favorites. | Check wedding and audience selection. Time the native picker independently of Vora upload. Record any Auto-Lock, recovery and reselection. Check whether guests confuse the private shared gallery with the Event. |
| Keep an Event photo for later, mark a favorite, then download and locate it. | Ask who can see each result and where it lives. Confirm the actual downloaded file on the phone. The prototype models only the private sharing branch. |
| Contact another guest and send one selfie privately. | Before acceptance check for any text or photo. Try decline, block, unrelated guests and an admin without membership. Watch recipient verification and whether an unintended Event draft appears. |
| Keep a photo for yourself and later remove a shared save. | Ask each person who still has access after expiry. Verify an unopened withdrawal, visible-view timing, account change, offline return and generic lock-screen content on supported phones. |
| Find an admin-hidden upload and explain its audience. Share it privately, seek review and delete it. | Compare owner, recipient and independent gallery views before and after clearance. Check an admin’s keep-hidden decision separately from a hard takedown. |

Record pass, fail or unsupported for each platform with build, date, device, OS, browser, installed mode and feature settings. Use synthetic accounts and files. Keep account details, private URLs, tokens and message content out of evidence.

## Prototype verification

Playwright ran the standalone file offline in Chromium 159.0.8154.6. All 22 starting screens were checked at 320, 390 and 1024 CSS pixels wide, plus 320 with the root text size doubled. The checks covered horizontal overflow, control dimensions, accessible button names and selected interaction paths. The invitation also worked by keyboard. Manual screenshot review prompted a narrower large-text layout and a wrapping scenario selector.

This is a desktop browser simulation. It cannot establish screen-reader usability, device picker behavior, iCloud delays, native sharing, notification support, physical wake behavior or human comprehension. Keep #238 open for those results.
