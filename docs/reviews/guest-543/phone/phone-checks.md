# Vora phone validation

No physical runs have been recorded. Use disposable staging accounts and neutral test media. Record counts and timings only. Keep names, URLs, credentials, files and message contents out of the results.

## First session

Use a real iPhone with Safari and a real Android phone with Chrome. Record the staging commit, date, phone model, available storage, OS, browser version, network, power mode and whether the app is installed. Start with a browser tab. Repeat the upload measurements in each installed app.

1. Open a join link, sign in and verify the intended Event. Select ten local photos and one short recorded video. Check audience, previews, retry, cancel and progress. Try adding a small cloud-backed selection. Time the picker separately.
2. Interrupt an upload with airplane mode and retry. Switch apps and lock the phone. Record whether bytes advanced while hidden separately from whether transfers resumed on return. Check for duplicates, lost work, incorrect accounts and unnecessary reselection. Only explicit Submit should share a draft.
3. Check approval, video playback, swipe, Back and scroll restoration. Favorite, Save, download and locate the photo. Remove membership from the disposable attendee and verify private saves remain while Event access ends.
4. On installed apps, check photo sharing, message requests, blocking and lock-screen privacy. Compare shared chat saves with private Library copies. Test expiry, logout and account switching. Use the [full checklist](https://github.com/bherila/vora/issues/238) for platform-specific cases.
5. Run the unguided pilot separately. Ask guests to join, upload ten photos, find another gallery and featured favorites, Save and download. Record hesitation, errors and unfinished steps before helping.

## Measuring recovery

Use the [benchmark procedure](https://github.com/bherila/vora/blob/main/docs/media/upload-benchmark.md) for generated photos, metrics and teardown. The accompanying CSV contains the uninterrupted baseline matrix. Filter by phone and install mode. Keep the three repetitions and alternate budgets. Duplicate rows for cloud sources and interruptions.

- Open `/upload?upload-debug=off`, then use the budget in each row in place of `off`. Check the displayed mode after reopening.
- For 600 photos, interrupt at 10%, 50% and 90%. Include before reserve, mid-transfer, after a lost completion response and between Submit chunks. Test multipart interruption separately with a large video.
- Cover sleep, lock, process loss, network changes, storage pressure, logout, account switching and both notification choices. Sum attempted writes across page loads. Record the peak staged bytes separately.
- Check retained bytes 30 seconds after Submit. Clear local copies, visit `/upload?upload-debug=clear` and remove temporary test data. Leave the 100 MiB ceiling unchanged pending results.

Report medians and ranges by phone, mode, budget and workload in [#510](https://github.com/bherila/vora/issues/510). Record journey and pilot results in [#238](https://github.com/bherila/vora/issues/238). Mark each case passed, failed, unsupported or untested and link reproducible blockers.
