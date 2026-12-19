# GitHub Actions Deployment

This directory contains the GitHub Actions workflow for deploying the application.

## Setup

This workflow uses a GitHub Environment named `prod`. You will need to create this environment in your repository settings (`Settings > Environments > New environment`).

The primary instance runs on a plain Linux account: `deploy.yml` passes
`host_profile: linux`, and the `deploy-linux` job deploys it with the pinned
shared deployment action (see
[Linux host profile](../../docs/event-instances.md#linux-host-profile)). Besides
the secrets below, `prod` needs `DEPLOY_PATH`, `DEPLOY_HEALTH_URL` and
`DEPLOY_CRON_GATE_FILE`, plus the variables `DEPLOY_ENABLED=true` and, when the
instance mounts its own identity provider, `DEPLOY_SIGN_IN=embedded`.
`DEPLOY_PROFILE` defaults to `vora` for the primary. To send the primary back to
a cPanel host, set the repository variable `PRIMARY_HOST_PROFILE=cpanel` and point
the `prod` secrets (including `DEPLOY_WEB_ROOTS`) at that host.

Once the `prod` environment is created, you need to configure the following secrets as **Environment secrets** within that environment:

1.  `SSH_HOST`: The hostname or IP address of the deployment server.
    -   Example: `your.server.com`

2.  `SSH_USERNAME`: The username for SSH login.
    -   Example: `your_user`

3.  `SSH_PRIVATE_KEY`: The private half of a dedicated Ed25519 deploy key.
    -   Generate: `ssh-keygen -t ed25519 -C "deploy@your-repo" -f deploy_key`
    -   Add the public key (`deploy_key.pub`) to `~/.ssh/authorized_keys` on the server.
    -   Paste the private key (`deploy_key`) as this secret.

4.  `SSH_KNOWN_HOSTS`: The pinned host key entry for the deployment host, in `~/.ssh/known_hosts` format. This enables `StrictHostKeyChecking=yes` so the deploy fails closed instead of trusting whatever host answers (MITM protection).
    -   Generate from a trusted machine: `ssh-keyscan -H your.server.com`
    -   The hostname in this output must exactly match `SSH_HOST`.

## Additional instances

`deploy.yml` also releases each push to `main` to the Event instance through the
`event-prod` environment, after the primary release succeeds. That instance runs
on a plain Linux account, so `deploy.yml` passes `host_profile: linux` and the
`deploy-linux` job deploys it with the pinned shared deployment action instead
of the cPanel steps below. Its environment needs the `SSH_*` secrets for that
account, `DEPLOY_PATH`, `DEPLOY_HEALTH_URL` and `DEPLOY_CRON_GATE_FILE`, plus the
variables `DEPLOY_PROFILE=event` and `DEPLOY_ENABLED=true`; see
[Linux host profile](../../docs/event-instances.md#linux-host-profile). Set
`DEPLOY_ENABLED=false` to stop following `main`.

The automatic release builds and tests one archive. After the primary succeeds,
the Event job checks the commit against main, downloads the primary archive
from that run, verifies its commit and SHA-256 and stores a separate Event
artifact. Deployment credentials, preflight, health checks and concurrency
remain separate. Manual and external releases always build and test.

Instance repositories can still call `release-instance.yml` with a pinned
`source_ref` for reviewed releases; the workflow rejects any `source_ref` (or
selected workflow commit) that is not on `main` ancestry. The `deploy` job
repeats that check on the commit the `test` job packaged before any step sees a
deployment secret, and passes each secret only to the steps that use it;
`tests/Unit/Security/WorkflowCredentialCensusTest.php` keeps it that way.

Every environment, `prod` included, is self-contained: its SSH and target
secrets plus `DEPLOY_ENABLED`, `DEPLOY_PROFILE` (`vora` or `event`) and
`DEPLOY_SIGN_IN` live on the environment, which only `main` may deploy. Keep no
deployment secrets or variables at repository level; an environment missing a
value would inherit them. `PRIMARY_HOST_PROFILE` is the exception: `deploy.yml`
reads it to choose the primary's job, and no environment reads that name. The
release stages code privately and validates sign-in configuration and
instance profile before publishing with `rsync --delete`.

An instance repository's pinned release and this repository's automatic one
can both target the Event instance, and their concurrency groups do not span
repositories. While `event-prod` follows `main`, release the Event instance
only from here; to pin it again, set `DEPLOY_ENABLED=false` first.

## Deployment Target


This section describes the cPanel host profile (`PRIMARY_HOST_PROFILE=cpanel`);
the Linux profile's layout, checks and recovery are in
[Linux host profile](../../docs/event-instances.md#linux-host-profile).
The workflow deploys the application to the `~/laravel/` directory on the remote
server and exposes `~/laravel/public/` through the cPanel document-root symlinks.
The application directory must remain group-traversable (`710`) so LiteSpeed can
reach public files without making the application contents group-readable.

After deployment, the workflow verifies `/up`, `/`, and `/login` through the
public Cloudflare path, following up to three redirects and requiring a final
HTTP 200. Each GET has a 15-second timeout. A curl failure retries the original
path up to four times, three seconds apart. Logs include the path, attempt,
status, redirect count and curl exit code without exposing sign-in URLs or
response bodies. On a failure, `edge_challenge=detected` means the final
response carried the [Cloudflare challenge marker](https://developers.cloudflare.com/cloudflare-challenges/challenge-types/challenge-pages/detect-response/).
`unconfirmed` leaves the cause open. An edge block can lack this marker.
Neither result changes the pass criteria or retries.

For a recurring 403, the release operator should record the UTC attempt times
and redirect counts. Ask the identity zone operator to compare security events
for the final GET with the application and identity origin status counts,
including a successful control window. Check browser traffic separately.
Keep request details and event exports private. A missing origin entry alone
cannot identify the denying rule. Change policy only after identifying it.

The normal web pages are checked because `/up` can succeed while user-facing
pages return a LiteSpeed 503.

Before publication, `scripts/preflight-instance.php` reads the target's `.env`
with the incoming release's dotenv parser and configuration. It does not boot
Laravel, connect to a database, rebuild the active cache, or copy secrets into
the staged directory. Missing/unsupported `AUTH_SIGN_IN`, malformed environment
input and a mismatched profile stop the release before live files change.
`scripts/publish-instance-remote.sh` preserves `.env` and `storage`; only a
run-owned candidate may be published or cleaned up. The deployment filesystem
tests run in CI and the release job, including a regression that missing auth
configuration preserves the old code, cached configuration and stored files.
Migrations and final health checks still run after publication; this preflight
does not replace account-cutover verification or provide a database rollback.

`public/.htaccess` sets the LiteSpeed web worker's PHP `memory_limit` to `1024M`,
matching the SVC web-handler configuration. Artisan's CLI PHP limits are separate.
When diagnosing a 503, inspect the host PHP/LiteSpeed error log as well as
`storage/logs/laravel.log`; a successful CLI command or `/up` response alone does
not establish that normal web requests work. The setting does not override
hosting-account resource limits.

Immediately after migrations, deployment also runs `schema:assert-persona`.
This fails the deployment immediately when any database column required by the
persona models is missing. The assertion complements `/up`: the health endpoint
can stay green when reads degrade but persona writes cannot succeed.

When the cached `auth.sign_in` mode is `embedded`, the remote script also runs
`auth-manager:migrate --force --no-interaction` after the host migrations and
before the final schema/view checks. External mode does not run provider
migrations. A missing or unsupported mode stops the deploy before any migration. Provider migration errors fail deployment. The tested release includes
the pinned Composer package's compiled assets; there is no server-side provider
frontend build. Initial provider keys and client registration are operator setup,
described in [authentication modes](../../docs/auth-modes.md#embedded), and persist
under `storage/` across releases.

The deployment workflow runs `ops:queue-health --json` after each release. A
failing check requires inspection of the cPanel cron and
`storage/logs/scheduler.log`; failed jobs must be investigated before they are
retried or removed. The command can also be run manually without starting a
recurring GitHub Actions workflow.

## Real media staging acceptance

`real-media-staging.yml` builds the reusable Docker stack and tests sign-in
through the embedded identity provider (password, then a code emailed to
Mailpit) with seeded provider identities, real photo/video uploads, FFmpeg HLS playback, quota limits,
bulk organization, durable saves after uploader deletion, and final-reference
cleanup. It uses generated media, disposable accounts, isolated SQLite and
private MinIO buckets, with no production credentials. Images build once in parallel with layer caching. The gallery, moderation
and Event jobs use separate stacks. Services stop after the run and reports
are retained for seven days. See [the runner instructions](../../tests/staging/README.md).

## Migration amendments (CI guard)

`ci.yml` fails a pull request that **modifies** an existing file under
`database/migrations/`. Only adding new migrations is allowed by default.

Laravel records applied migrations by filename. Editing one in place is
therefore silently skipped on any database that already ran the original — the
change reaches fresh installs only. This is not hypothetical: `characters.ulid`
and `characters.is_linked` were added by amending
`create_characters_table` in place, so production (which auto-deploys from
`main` and had run that migration months earlier) never received the columns,
while the deployed code required them. Reads degraded to `null` and every
persona write failed; `/up` stayed green throughout, because the app was up.

**To change a shipped schema, add a new migration.**

If a migration has genuinely never been deployed anywhere — a brand-new table
added earlier in the same unreleased branch, for example — label the PR
`migration-amend-ok` to bypass the check. Prefer adding a migration; the label
exists for the rare case where amending is genuinely correct.
