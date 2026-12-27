# Media backup

Guests' photos and videos cannot be recreated. `php artisan media:backup` copies them to a
second bucket. It uses the app's own scheduler, so the host needs no extra tool. Nothing is
backed up until you configure it.

**This does not back up the database.** Accounts, Events, albums, comments and
approvals exist only there. Keep the host's own database backups, and test them too.

Each site needs its own backup bucket. Keep real bucket names, hosts and keys in the
private infrastructure notes, not here.

## What it does

| In the backup bucket | Content |
| --- | --- |
| `media/<disk>/<key>/<copy id>.<ext>` | Each stored file of a finished upload: originals, reviewed copies, thumbnails, display copies and Live Photo clips |
| `receipts/<disk>/<key>/<copy id>.json` | Written after the file is verified: size, SHA-256, content type |
| `lists/media-<time>-<rows>-<fingerprint>.ndjson.gz` | What each file is: name, uploader, Event, capture time, review state and storage keys |

- Files come from the site's own tables, so unfinished uploads are left out. Deleted items an
  administrator can still recover, and files kept in someone's Library, are included. Video
  streams are not, because the transcoder can make them again.
- Backup runs only add. An original replaced under the same key gets a second copy, because
  the copy id comes from the content (ETag and size).
- Every request to the backup carries an MD5 that the bucket checks, and the stored size is
  checked afterwards. When the original's ETag is an MD5 (single uploads, not multipart
  ones), the download is checked against it too.
- Files are streamed in 8 MB parts, whatever the size of the video.
- It runs hourly, smallest files first, and starts no new file after 20 minutes. The next
  run skips verified copies and carries on. Files that failed before are tried last. A photo is normally copied within an hour or so
  of its upload, so a loss can still take the newest ones.
- The list is written when it changes, and at least daily. An empty one is never written.

## Personal data

- The lists hold names, email addresses and file names. The photos and videos show people,
  and originals can contain the place they were taken.
- The bucket must be private and encrypted at rest. Few people should have access.
- Lists expire after 90 days by a rule on the bucket. The app alerts if it finds one that is
  a week past that.
- **When someone permanently deletes an upload, its backup copy stays until you purge it.**
  The site cannot do that itself, so that a stolen server key cannot erase the backup:

  ```bash
  php artisan media:backup-purge          # counts them; deletes nothing
  php artisan media:backup-purge --apply  # asks for a key that may delete
  ```

  Run it monthly, and after any request to erase someone's data. It covers files the site
  recorded as permanently deleted at least 30 days ago (`--older-than`, minimum 7). A file
  that is merely missing is never touched. The key is used for that run and not stored.

  It refuses to delete while a finished upload's file is in neither storage nor the backup.
  The site sometimes moves a photo to a new key and deletes the old one, so a copy under the
  old key may be the last one. `php artisan media:backup-restore missing` names the lost
  files. Look for an earlier copy of each upload in the older lists, by its `ulid`, and
  restore it with `--key=<old key> --as=<lost key>`. If there is none, permanently delete the
  upload on the site.

  With versioning on, the old version goes when the bucket's rule for old versions expires it.

## Set up

1. Create a private bucket for this site, with a different provider from the uploads. Its
   name must differ from the site's other media buckets; the app refuses the same name.
2. Add bucket rules:
   - expire `lists/` after 90 days (old versions too, if versioning is on);
   - if versioning is on, expire old versions under `media/` and `receipts/` after 30 days;
   - abort incomplete multipart uploads after 7 days;
   - no expiry on current files in `media/` or `receipts/`.
3. Turn on versioning if the provider has it. A key that can write can also overwrite, so
   this protects against a stolen key.
4. Create an access key for this bucket only, without delete. In S3 terms:
   - `s3:ListBucket` on the bucket;
   - `s3:GetObject`, `s3:PutObject` and `s3:AbortMultipartUpload` on its objects.

   If the provider only offers read-and-write keys that can also delete, step 3 is needed
   rather than optional. For purges, make a second key that may delete (`s3:DeleteObject`,
   used with the site's list access) and keep it off the server.
5. Set these in the site's `.env`:

   ```dotenv
   MEDIA_BACKUP_ENABLED=true
   MEDIA_BACKUP_BUCKET=example-second-copy
   MEDIA_BACKUP_REGION=example-region
   MEDIA_BACKUP_ENDPOINT=https://s3.example-region.example.com
   MEDIA_BACKUP_ACCESS_KEY_ID=
   MEDIA_BACKUP_SECRET_ACCESS_KEY=
   MEDIA_BACKUP_ALERT_CHANNEL=slack
   LOG_SLACK_WEBHOOK_URL=
   ```

   Leave the endpoint blank for Amazon S3. If you change the retention rule, set
   `MEDIA_BACKUP_LIST_RETENTION_DAYS` to match. Then run `php artisan config:cache`.

## Alerts

Alerts are critical log messages. They go to the default log, which nobody is told about,
and to `MEDIA_BACKUP_ALERT_CHANNEL`. The app already has a `slack` channel; any other channel
in `config/logging.php` works too. The same unresolved problem is repeated daily.

| Alert | Meaning |
| --- | --- |
| Backup failed | A run hit an error. It names the step and the first five files. |
| No backup has completed for 26 hours | Runs are failing, being killed, or never catching up. |
| Files of finished uploads are not in storage | Uploads are gone. Restore them. |
| Lists older than 90 days | The bucket's expiry rule is missing or not working. |

If the scheduler itself stops, the app cannot send anything. `php artisan ops:queue-health`
reports that. `/up` deliberately does not report an overdue backup: deployments check it.

## First run

On the server, in the site's folder, with its PHP:

1. `php artisan media:backup-check --test-alert`, and confirm that the alert arrives.
2. `php artisan media:backup --minutes=600`, in a session that survives a disconnect.
   Repeat until it reports `0 still to copy`.
3. `php artisan media:backup-check` should give the time of the last complete backup. Look
   the next day that it has moved on.
4. In the bucket's console, check that it is private and has the rules above.
5. Do the restore test below.

## Restore

A restore is a dry run until you add `--apply`. It never replaces a file that exists, and
there is no option to: storage is told to refuse if the key is taken by the time the file is
ready. (With a provider that has no such condition, the command looks again just before
writing instead.) Files are checked against their SHA-256 before the restored object is
created. No database row changes.

```bash
# Every file that finished uploads need and storage has lost. Safe to repeat.
php artisan media:backup-restore missing --apply

# One file. Its disk and key are in the backup's newest list.
php artisan media:backup-restore file --disk=photos --key=uploads/example.jpg --apply
```

- If the database was lost too, set `MEDIA_BACKUP_ENABLED=false` and run
  `php artisan config:cache`. Restore the database from the host's backup, then run `missing`. **An older database has forgotten every deletion
  since it was made**, so `missing` would bring those files back. Before `--apply`, compare the
  site's uploads with the newest list in the bucket. An upload that is on the site but not in
  that list was probably deleted later: delete it again first. Then turn the backup on again.
- If a file has several copies, the command lists them. Choose with `--copy`.
- To replace a bad original, restore the good copy beside it with
  `--as=restore-test/example.jpg`, look at it, remove the bad original by hand, then
  restore to the original key.
- A file the site permanently deleted is only restored beside its old key, with `--as`.
- With no database backup at all, the files and the newest list in the bucket still say who
  uploaded each photo and to which Event.

### Restore test

Do this once after the first run, then once a year.

1. Download the newest file under `lists/` and open it (`gunzip -c`). Pick one photo and one
   video, and note the `disk` and `key` of each one's `original`. Delete the download
   afterwards: it holds names and emails.
2. Restore both beside the originals:

   ```bash
   php artisan media:backup-restore file --disk=photos --key=uploads/example.jpg --as=restore-test/example.jpg --apply
   php artisan media:backup-restore file --disk=s3 --key=uploads/1/example.mp4 --as=restore-test/example.mp4 --apply
   ```

3. Download both from the upload buckets' consoles and open them. Then delete the
   `restore-test/` folder in each.
4. `php artisan media:backup-restore missing` should say it would restore 0 files.
5. Write the date and result in the private infrastructure notes.
