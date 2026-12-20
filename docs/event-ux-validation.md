# Event attendee UX validation

The UX work is tracked in issues [#236–#242](https://github.com/bherila/vora/issues).
GitHub CI covers the frontend/backend gates, desktop and Android-sized Chromium,
and the Event browsing journey in iPhone-sized WebKit. Real-media CI separately
uses disposable Docker storage, SMTP, photo uploads, multipart videos and decoded
HLS playback. These tests do not represent physical iPhone/Android validation.

## Physical-device check before inviting attendees

Use a dedicated Event instance or disposable staging accounts. Keep production
media and credentials out of local staging. Record commit, phone model, OS,
browser version, date and results against issue #238.

On an actual iPhone using Safari and an actual Android phone using Chrome:

1. Open a joining link from a message or scan a QR code encoding the same
   `/events/join/{event-ulid}` URL. Sign in through the identity provider and
   complete any required approval step. Check that continuing returns to the
   intended Event. If email opens another browser/device, reopen the original
   joining link in the browser where sign-in is complete.
2. Choose ten camera-roll photos and a freshly recorded short video. Confirm
   previews, destination Event and audience are clear; titles are optional.
   For iCloud-backed photos, start with 1–2 photos, which upload right away,
   then use Add more to select another small group while they upload. Each
   selection adds tiles without replacing earlier files, and the destination
   stays fixed until Start over. Submit stays disabled with "Waiting for
   uploads…" until every file finishes. Leave the page part-way and reopen
   /upload: it offers to continue the files you haven't submitted. Record
   whether the physical phone continues network work while its picker is open;
   automated selection cannot establish this.
   In Safari and the installed Home Screen app, try a selection that needs
   iCloud downloads with Optimize iPhone Storage on. Time the wait from
   confirming the selection to seeing the first tile separately from transfer
   time. Record iOS version, Auto-Lock interval, whether it is managed, Low
   Power Mode, any sleep and what resumes after unlock. Cancel an initial
   selection, then cancel Add more during an upload. Verify the first batch
   survives and the screen can sleep normally once work ends.
   Vora retains the original bytes supplied by the device, with previews kept
   separately; a picker export does not establish byte-identical iCloud originals.
   Confirm the file picker accepts the device's actual formats. Unsupported
   formats should produce a useful error, without losing other successful files.
3. On normal Wi-Fi, upload the batch. Read the count and per-file states. Interrupt
   the connection, restore it and retry failed files. Already successful files
   must not be uploaded again. Check that cancellation is understandable and
   does not leave the account quota reserved indefinitely.
4. Background the browser briefly and return. Do not assume the OS permits
   background uploads: the UI must explain keeping the page open and any need
   to reselect files for multipart recovery. Never promise background uploading.
5. Confirm preparing-video and awaiting-review states make sense. Approve from
   a separate admin session, let transcoding complete and check automatic
   refresh/playback. Restricted media must remain hidden from an outsider.
6. Browse photos, use previous/next and swipe on a photo. Video controls should
   remain usable. Tap a camera photo to see it at full size: swipes pan it
   instead of changing photo, pinch still zooms, and a second tap or **Fit**
   returns to fit. Held sideways, a tap shows or hides the header instead.
   Close the viewer and check gallery scroll position. Use Back and Forward,
   and open a direct media link from another tab.
7. Favorite a photo (the heart under the photo), open **Photo details**, Save
   it in one tap, optionally organize it, then download it. On one of your own
   uploads, open **Sharing…**, change who can download the original, send it
   privately to a mutual and unsend it before they open it. Confirm the phone's actual download/share/camera-roll workflow; this
   depends on browser and OS. Check that the three actions are distinguishable.
   Open a photo with several versions: the strip at the left of the row under
   the photo must not wrap or scroll, **+N** opens the version sheet, and as
   the uploader **Ungroup…** in **Photo details** takes marked versions out.
8. Remove the attendee's restricted Event membership. New gallery/download
   access must disappear, while previously Saved items remain privately
   available. Do not use real accounts for deletion/retention testing.

Stop any reusable local services after the check. Preserve volumes and accounts.

For large selections (600 photos, about 1 GB), local recovery copies and
interruptions, use the [upload storage benchmark](media/upload-benchmark.md)
on the same devices and record those results in #510. Its generated fixtures
and the `?upload-debug=` readout also suit steps 2 and 3 above.

## Unguided attendee pilot

Ask a few people using their own phones to complete these tasks without coaching:

- Join the intended Event.
- Upload ten photos.
- Find another attendee's gallery and the featured people's favorites.
- Save a photo for later and explain who can see their Favorite versus their Save.
- Download a photo and find it on their device.

Record where they hesitate, mistakes, unfinished tasks and their own wording.
Observe first; explain afterward. Track remaining changes in the matching issue.
A successful automated browser run does not mark this pilot or the physical-device
checks complete. Keep issue #238 open until device results are recorded.
