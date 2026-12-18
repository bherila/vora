# Real local staging acceptance

This opt-in Playwright runner uses the normal Docker application, real SMTP
messages captured by Mailpit, private MinIO uploads, moderation copies, and real
FFmpeg HLS playback. It does not start the PHPUnit browser bridge or register
fixture endpoints. It is separate from the default `tests/browser` suite.

Start and explicitly initialize the disposable stack using
[the Docker instructions](../../docker/local/README.md). Leave its four seeded
accounts intact. Install the frozen pnpm dependencies and Chromium, and ensure
`ffmpeg` with libx264/AAC support is available on the host. Run from the repo root:

```bash
LOCAL_STAGING_ACCEPTANCE=1 ALLOW_DISPOSABLE_ACCOUNT_PURGE=1 \
  pnpm exec playwright test --config tests/staging/playwright.config.mjs
```

Run one acceptance process at a time; concurrent runs share recipient quota settings.
The **Real media staging acceptance** GitHub Actions workflow also runs this
command for relevant pull requests and manual dispatch. It builds the app and
transcoder images sequentially with cached layers, restores the MinIO image
that `main` prebuilt (building it only on a cache miss), explicitly initializes only the
isolated staging SQLite volume, and uploads reports/service diagnostics even
on failure. Its cleanup stops containers without deleting volumes; GitHub then
disposes of the ephemeral runner. No deployment secrets are required.

The runner refuses non-loopback service URLs. Defaults are
`https://127.0.0.1:18080` for the app and `http://127.0.0.1:18025` for Mailpit;
`STAGING_APP_URL` and `STAGING_MAIL_URL` may select other loopback ports. The app's
certificate comes from the stack's local CA (see the Docker instructions): point
`NODE_EXTRA_CA_CERTS` at it for Node, and trust it in Chromium's store, as CI does
with `certutil` in `~/.pki/nssdb`.
Credentials match the disposable Docker seed, never a deployed account.

CI also runs `node tests/staging/check-startup.mjs` before acceptance. It requires
vora's own page mount, the embedded provider's password form at `/auth/login`
(reached from `/login`), and both sets of reachable built JavaScript assets,
because a PHP router error can produce an HTTP 200 response without rendering the app.

Sign-in goes through the identity provider embedded under `/auth`, as it does for a
person: `/login` sends the browser to the provider, which takes the password and then
a code it mails (read from Mailpit), and returns to vora over OAuth. The test signs in
the seeded admin, recipient, and outsider this way. The seeded admin also administers
the provider's directory: it adds a unique `library-run-<timestamp>@staging.invalid`
person there with access to vora, through the provider's administration API. That
person's first sign-in creates their vora account, approved, and asks for a birth
date; the emailed code also confirms their address.
Only that exact newly created non-admin account is permanently deleted from vora;
its provider identity stays in the disposable directory. All
seeded identities, previous test data, volumes, generated fixtures, and local
artifacts remain reusable. The recipient's original storage limit is restored
in cleanup, including when an assertion fails. Unique run titles prevent an
existing item from becoming part of this run's removal batch. Failed runs may
leave their own disposable account/media for investigation; reruns use new IDs.

Coverage includes photo/video browser PUT uploads with real CORS, review gates,
reviewed photo display, video decoding and advancing playback time, explicit
sharing/revocation, durable Save after uploader purge, idempotent Save at the
quota limit, rejection of additional upload reservations, and bulk collection
add/move/removal. The run removes only its two saved references at the end and verifies a
previously playable signed HLS segment then returns 404 once the local transcoder's
reference-counted cleanup has run (the app deletes only the source objects). Video metadata includes
a unique run marker so a previous run cannot retain the same content hash.
Original fixture files are generated under `.fixtures/`; screenshots, traces,
HTML report, and run identifiers stay under ignored `artifacts/`. Local artifacts
remain on this machine. The CI workflow uploads its disposable reports and service
logs for seven days; these may contain test session cookies and signed loopback URLs.

CI sets `LOCAL_STAGING_MULTIPART_THRESHOLD_BYTES=1024` for the disposable app and
runner. The generated photo is smaller than 1 KiB and uses direct upload; the
short video is larger than 1 KiB and exercises one real S3 multipart part. The
runner checks multipart completion and verifies that the browser submits the
actual part response ETag, covering CORS header exposure. Assertions report
counts and booleans without printing signed object URLs.

The journey also sets a finite site-wide quota before registering its disposable
uploader, confirms that account inherits it, then changes the default to zero.
Existing uploads remain readable while further uploads are refused. The
recipient's explicit unlimited override permits Saves despite the zero default,
and its later custom quota still enforces capacity. The original site default
and recipient override are restored before closing the browser contexts.

Local staging keeps the normal 100 MiB multipart threshold by default. To opt
into the same small-fixture multipart coverage, set
`LOCAL_STAGING_MULTIPART_THRESHOLD_BYTES=1024` when recreating the stack with
`docker compose ... up -d`, and pass that variable to the acceptance command too.
Playwright reads the expectation from configuration metadata; it must match the
running app's threshold. No larger media fixtures are needed.

`annotations.spec.ts` covers chapters and moments on a real gallery video. The
seeded uploader uploads a two-shot fixture (8 s of red, then 8 s of blue) and
the admin approves it once its review copy exists. The journey then checks:

- `#t=` deep links and one-frame stepping with `.`.
- Accepting the scene suggestion at the 8 s cut, saving chapters, and the
  recipient's chapter list and Next chapter.
- The recipient saving a shared moment and seeing their own capture at once,
  while the uploader sees a placeholder until the local worker's frame
  arrives through `media:sync-moment-frames`.
- The uploader using that frame as the cover and reporting the moment, and
  the admin seeing the server frame in the report queue and removing it.

It skips on the event profile, which has no personal galleries, and deletes
its video at the end.

Playback polling allows the application's normal two-minute negative HLS cache
and local FFmpeg processing to complete. The test timeout is six minutes.
Passing validates this local MinIO/transcoder contract, not production R2,
external transcoding infrastructure, email delivery, or hosting.

The **Real media staging acceptance** GitHub Actions workflow runs this same
stack on relevant pull requests and supports manual dispatch. It builds the
images sequentially with layer caching (MinIO comes prebuilt from a cache),
initializes its isolated SQLite volume,
runs the acceptance journey, and stops services afterward. Prefer CI for the full
journey on a busy shared development machine.

After testing, stop idle containers without deleting reusable volumes:

```bash
docker compose -f docker/local/compose.yaml stop
```

## Review queue and scheduled rejection acceptance

`admin-review.spec.ts` seeds bounded synthetic media through a staging-only CLI
fixture, then uses the real admin UI and embedded sign-in. It holds a real
pagination response captured before moderation, approves a photo and rejects a
pending video (whose review copy the fixture makes, as the upload would) while
Load more is in flight, then checks the complete remaining
row set without duplicates. It verifies the rejected row leaves the processing
watch and its playback returns 404. The scheduler writes the exclusion marker;
the test never invokes that command itself. It checks that the stack's
scheduler lists `media:exclude-rejected` every five minutes. Then, instead of
waiting up to five minutes for the next run, it runs that registered event with
`php artisan schedule:test` in the scheduler container. The original must
remain stored. PHPUnit's `test_marking_is_scheduled` also pins the cadence, and
the other journeys rely on the running scheduler's every-minute jobs.

For an additional deployed-worker contract check, dispatch **Real media staging
acceptance** with `transcoder_image` set to an immutable `registry/image@sha256:…`
reference. The runner pauses its local contract worker, runs that image against
only disposable MinIO buckets, verifies an excluded-source sweep, retained
original and working approved control, then restores its local worker. It passes
no deployment credentials. Omitting the input still checks the UI race and the
scheduled marker. The event profile skips this personal-gallery fixture.
