# Wedding guest walkthrough

19 December 2026 · Candidate [8fb31e5](https://github.com/bherila/vora/pull/569) · [Compare the three browser layouts](journey/README.md)

This review covers the implemented guest flow and a separate [private sharing prototype](design/index.html). The screenshots use synthetic CI fixtures. The chat screen used simulated API responses with real React components and styling. No guest took part. The observations identify tasks to check during the first pilot.

## What to look for

| Guest task | Observations | Pilot question |
| --- | --- | --- |
| Join the right wedding | The simplified single-event flow goes directly to its uploader. The multi-event flow allows choosing later. An unauthorized wedding is excluded from the choices. | After sign-in or returning from email, can guests tell which wedding they joined? Try the QR link, browser and installed app independently. |
| Upload ten photos | The initial picker now explains cloud delays and shows the wake status while the page is visible. Upload tiles separate skipped items from progress. The fixed phone controls show the audience, progress and Submit state. In the short WebKit screenshot they cover part of the scrollable reminder. Check whether a guest notices the guidance on a real phone. | Can a guest tell the difference between a slow picker, a skipped duplicate and a transfer failure? Can they find Add more without restarting the batch? |
| Recover after interruption | The app now says switching apps may pause uploads and advises checking for files to retry or reselect. The device may cover the page while picking. Local copies protect a limited portion of a large selection. | Ask what will survive a reload before trying it. Observe any repeated submissions, silent loss, or expectation that the app will finish everything in the background. |
| Find another guest and their favorites | The Favorites view separates Uploaded by from Favorites by. With all filters expanded, the first gallery item may be below the initial phone viewport. | Which filter do guests try first? Can they tell who took the photo and who marked it as a favorite? |
| Compare and download | The strip shows both versions with Details closed. Selecting a version updates the download target. The private Save action, star and download icon have distinct effects. Saving exposes Open and Organize. | Ask the guest to choose another version, save it and find the actual downloaded file. Check whether they mistake a favorite for a private copy. |
| Ask to chat | The invitation carries no message. A recipient can accept or decline. Action names include the requester for screen readers. | Does either participant think they followed someone or shared a profile? Ask them to find a pending request. |
| Share privately | The final action names the recipient. The attachment remains selectable for retry after a failed upload. After upload, Retry reuses the existing message key. | Can the guest check the recipient on return from the picker, cancel, retry and explain the two kinds of save? |
| Understand hidden media | The owner sees the admin restriction and an explanation of how audience settings apply after clearance. | Can they distinguish Only me from an admin restriction, request review and explain what happens to a private recipient? |

## Evidence and limits

- [Browser journeys](https://github.com/bherila/vora/actions/runs/50537354505) exercise synthetic upload selection, audience, browsing, viewer gestures and history, version switching, a private save and a download response. A download response cannot establish where a phone stored the file.
- The [phone](chat-390.png), [narrow layout at 150% text](chat-320.png) and [desktop](chat-1280.png) chat screenshots show the confirmation with a long filename. The measured send targets were 44, 66 and 44 CSS pixels tall. The browser found no horizontal overflow in the checked containers. Cancel made zero POST requests.
- An existing 101-file test emitted a React maximum-update-depth warning in the mocked upload completion loop on both an earlier revision and this candidate. Both runs finished and confirmed the expected 100 and 1 submission sizes. No comparable failure was observed in the real browser checks. Recheck scrolling and long tasks in the actual upload grid on the 600-photo phone run.
- The [test sheet](phone/phone-checks.md), [wake comparison](phone/phone-sleep.csv) and [full matrix](phone/phone-runs.csv) are ready for device evidence. Record the first unaided action and any hesitation or misunderstanding before offering help.

## Recommended next pilot

Start with the same iPhone in Safari and the installed Home Screen app, past the Auto-Lock interval. Record what the screen status said if visible, whether the phone slept, how many files finished while hidden and how many needed reselection. Repeat on Android. Then run an unguided join, ten-photo upload, find, save and download exercise on each phone. Keep the answers and prototype out of sight during the pilot.
