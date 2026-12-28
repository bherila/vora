# Testing — Agent Requirements

Routine validation checks for AI coding agents in this template.

## Where validation runs

Use CI for heavy validation, including full test suites, PHPStan, full-repository
Pint, production builds, and mutation/coverage runs. Run these locally only when
the user explicitly requests local execution. During local iteration, run small
relevant tests, file-scoped formatting/linting, and targeted browser verification.
Push a focused candidate promptly so CI can run the expensive jobs. Required CI
results must pass on the exact candidate commit before merging. Inspect mutation
artifacts when a green advisory job can conceal escaped mutations; never weaken
checks or deadlines to make a candidate pass.

## Frontend gate

CI runs these for frontend changes (TypeScript, React, CSS, Vite config):

```bash
pnpm run type-check
pnpm run lint
pnpm run test
pnpm run build
```

All four must pass in CI before merging. Fix type errors and lint violations;
do not suppress them without justification.

## Backend gate

CI runs these for PHP changes:

```bash
composer audit --locked --no-interaction
./vendor/bin/pint --test
composer test
```

`pint --test` checks formatting without writing; fix violations by running
`./vendor/bin/pint` with the changed file paths (without `--test`).

During iteration, targeted tests are acceptable:

```bash
php artisan test tests/Feature/SomeFeatureTest.php
php artisan test --filter="some_specific_test"
```

The locked Composer audit also runs before the normal release workflow's tests.
Do not ignore advisories to make an unsafe dependency lock pass.

Before merging, wait for the full backend gate in CI on the candidate commit.

SQLite in-memory is the default for every local and developer test run. CI also
runs the backend gate against a MariaDB 10.6 service container in the `sql` job
defined in `.github/workflows/ci.yml`; that job matches production and is
additional coverage, not a replacement for SQLite.

The SQLite job runs `composer test:parallel` with a separate in-memory database
per process. The MariaDB matrix runs the same suite in two deterministic
round-robin ParaTest shards with a fresh service and an in-memory data
directory per runner. Each worker has a separate
`vora_ci_test_<n>` database per process. Both shards, the SQLite suite and
the separate formatting, deployment and Event checks must pass. Explicitly
requested full local runs still use the sequential `composer test` command.

## Signing in from tests

PHPUnit runs with `AUTH_SIGN_IN=provider`. `actingAs()`/`be()` in
`Tests\TestCase` binds the user to the provider and records that binding in the
session, as a provider sign-in would; `RequireProviderAccount` ends any other
session. Use `actingAsUnbound()` only to test that a session is refused; for a
break-glass session, sign in through a link as `SignInLinkAccessTest` does
(`phpunit.xml` turns sign-in links on).

Browser journeys sign in with `login()` from `tests/browser/helpers.ts`, which
goes through vora's real `/login` and `/oauth/callback` while the PHPUnit worker
plays the provider. Assert that a page sends a signed-out browser to the provider
with `expectSentToProvider()`, because Playwright does not route redirect hops,
and match landing pages with `atPath()`, which ignores the query string.

## Two-account acceptance

The **Two-account acceptance** workflow runs on pull requests (except those
that only change `docs/**` or root-level Markdown files) and can also be run
manually against the branch under review. It checks provider sign-in
and approval gates, authoring identity
switching, account and persona follows, Separate-persona privacy, blocking,
discussion contribution ownership, and chat eligibility/history. Its Jest step
checks navbar identities, profiles, blocking, chat, discussions, and activity.

The workflow's backend step can also be run locally:

```bash
php artisan test \
  tests/Feature/Auth/AuthFlowTest.php \
  tests/Feature/IdentitySessionTest.php \
  tests/Feature/Follow/FollowRequestTest.php \
  tests/Feature/Privacy/PersonaFollowPrivacyTest.php \
  tests/Feature/Privacy/SeparatePersonaSurfaceGuardTest.php \
  tests/Feature/Privacy/BlockingPrivacyTest.php \
  tests/Feature/Acceptance/TwoAccountDiscussionTest.php \
  tests/Feature/Chat/ChatApiTest.php
```

The workflow also runs Playwright journeys in desktop Chromium and mobile
Chromium emulating a Pixel 7. These use two independent browser sessions for
provider sign-in, Linked/Separate persona creation and authoring, persona follow privacy, protected
media rendering and access revocation, and private discussion contribution
ownership after follow access is removed. Additional journeys check Mutuals
access before and after each follow, Specific people selection and outsider
denial, and blocking without restoring mutual access after unblocking. Story
readers render Markdown and adventure choices, endings, and restart; editor
changes and admin rejection revoke reader access until renewed approval.
Media journeys check pending/rejected review privacy, unfinished uploads,
processing video messages, and fatal HLS errors without original-file fallback.
Library journeys cover private collections linked to an existing persona,
explicit sharing and revocation, durable Save, and playback retained after the
uploader and related persona are permanently deleted, on desktop and mobile.
The Event UX journey also runs in iPhone-sized WebKit. It checks upload
discovery, Event selection, photo navigation, one-click private Save, downloads,
and named favorites. On desktop it also switches a photo larger than the
screen to full size and back by click, drag, Esc and Z. An uploader journey
compares a six-version group in the version picker and ungroups two versions at
once. A hiding journey hides one version and then a whole photo for one attendee,
undoes from the toast, and restores both from Hidden items. Another hides several
photos at once from Select mode, with one Undo. An organizer journey creates and edits an Event on its own pages,
including the unsaved-changes prompt and the return to the Event. A slideshow
journey steps through an Event's photos and checks that a deleted one leaves the
screen.
Physical-device and attendee pilot checks are tracked in
[Event attendee UX validation](docs/event-ux-validation.md); emulation does not
complete them.
Communication journeys cover mutual
follows, unread counts, chat send/reply/reload, keyboard focus, browser
Back/Forward, blocking, unblocking, and logout. Profile actions update on block
and unblock without a reload. Blocked threads disappear; unblocking restores
retained history without restoring removed follows or allowing new messages.

CI runs the full browser journeys. For targeted local browser verification,
install the frozen Composer and pnpm dependencies and stop any Vite dev server.
Keep browser checks separate from backend tests, which change shared view/cache
files. The full command below includes a production build and is for CI or an
explicitly requested full local run:

```bash
pnpm exec playwright install chromium webkit
pnpm run test:browser
```

The command builds production assets and starts a test-only loopback HTTP bridge
on `127.0.0.1:4187`. The bridge forwards requests into one long-lived PHPUnit
worker, retaining SQLite `:memory:` across requests. Database sessions, auth,
CSRF protection, Laravel routes, and frontend requests run normally. The worker
creates approved accounts through test fixture endpoints and plays the identity
provider's token and account endpoints: each journey signs in through vora's
real `/login` redirect, state check and `/oauth/callback`, with an authorization
code that names the account. The provider's own pages are not exercised here;
`tests/embedded/` covers the embedded provider. Media fixtures use a tiny image in
fake object storage, served through real protected asset routes and policies.
Video fixtures have missing transcoder mappings or a deliberately invalid HLS
manifest to exercise processing and playback failure; they do not encode video.
The bridge captures streamed image responses as well as normal HTML/JSON.
No test endpoints are registered in the application.
Keep one worker (`workers: 1`) and do not point this harness at another database.

Playwright saves failure traces and screenshots in `test-results/`, also uploaded
by CI. These journeys do not cover real email delivery, object-store uploads,
video transcoding/playback, or a deployed PHP web server. Keep the feature tests
and manual checks below for those integrations and additional audience cases.

For real Library photo/video uploads, external transcoding, retained playback,
and final-reference cleanup, follow [Private Library rollout checks](docs/media/library-rollout.md).
Its opt-in `ops:media-integration-check` command performs read-only checks of four
explicitly selected test resources; it does not replace browser playback checks.

### Browser smoke checks

Use two separate browser profiles with approved, non-admin test accounts on a
development or staging instance. Use an admin session only for approval steps.
Record the tested commit, browser, viewport, and results. Repeat the navigation
and chat checks at a narrow mobile viewport.

1. **Auth and approval:** sign in through the identity provider with a test
   account and confirm Feed opens. Log out and confirm protected pages require
   login again.
2. **Personas:** create Linked and Separate personas. Switch authoring identity
   and publish a post; confirm its byline and the switcher's help text. As the
   second account, confirm the Separate persona's profile, posts, and follow
   lists do not expose its owner. Switching identity must not change what the
   first account can view.
3. **Follows:** follow the first account from the second, accept the request,
   and confirm Followers content appears. Follow a persona separately and
   confirm that edge does not grant access to the owner's account-only content.
4. **Discussions:** add comments and replies from both accounts. Remove the
   second account's follow access; confirm the private discussion disappears,
   while that account can still remove its own contributions from My Activity.
   A deleted parent must not remove the other account's reply.
5. **Chat:** establish mutual account follows and open Messages. Send and reply,
   confirm unread counts clear on opening the thread, and reload its URL to
   check history. Test keyboard focus and browser Back. Remove a required follow;
   confirm composing becomes unavailable while existing history remains.
6. **Blocking:** restore mutual follows, then block the other account. Confirm
   chat cannot send and blocked content disappears. Unblock from Settings;
   confirm removed follows are not silently restored. Repeat with a Separate
   persona and check that the blocked list names the persona without its owner.
7. **Media integrations:** upload a photo and video through the profile. Confirm
   review state, photo rendering, and HLS playback after processing. As the second
   account, check allowed access, then revoke access and retry the direct media
   and asset URLs. Check a Separate persona's media never names its owner.

## Database safety

Never run migrations or schema dumps unless the user explicitly requests it. When explicitly requested:

```bash
php artisan migrate --database=sqlite --no-interaction
php artisan schema:dump --database=sqlite
```

Never use `--prune`. Tests must use SQLite in-memory and must never run against a production or shared database.
The sole exception is the CI-only MariaDB job, which is guarded to accept only
its loopback service container, engine marker, dedicated CI credentials, and
the `vora_ci` database or one of the `vora_ci_test_<n>` databases Laravel
derives from it under `--parallel`. That name allowlist is deliberately narrow
-- digits only, anchored at both ends -- and is pinned by
`tests/Unit/DatabaseSafetyGuardTest.php`. Never reuse that job configuration to
target a shared or production database.
