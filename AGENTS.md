# AGENTS.md

Validation contract: @TESTING.AGENTS.md

For AI coding agents working in this Laravel + React/TypeScript/Vite starter template.

## Operating principle

Make the smallest coherent change that solves the problem. Include adjacent low-risk fixes only when directly relevant. Inspect related files before editing, parallelize independent reads and checks, and run targeted validation during iteration. Avoid unrelated refactors, dependency changes, broad formatting churn, and production builds unless the task requires them.

Treat user requests as the minimum bar, not a ceiling: finish the adjacent checks
and low-risk cleanup needed for the result to hold up in review.

Use CI for heavy validation: full test suites, PHPStan, full-repository Pint,
production builds, and mutation/coverage runs. Run these locally only when the
user explicitly requests local execution. Keep local checks focused on small
relevant tests, file-scoped formatting/linting, and targeted browser verification.
Push a focused candidate promptly and use required CI results on that exact
candidate commit as the validation gate. Inspect actual mutation artifacts when
a green advisory job can conceal escaped mutations; do not weaken checks or
deadlines to make a candidate pass. This overrides older guidance requiring
heavy local runs; see TESTING.AGENTS.md for the CI gates.

Keep instance-specific domains, host/account names, and deployment paths in
private operational records and GitHub environment secrets. Use reserved example
domains and generic instance names in documentation and tests.

If `scripts/wt/{create,bootstrap,remove}.sh` exist, use them instead of raw
`git worktree add`, `composer install`, or `pnpm install` for fresh worktrees.
Never run `npm`, `npm ci`, or `npx` in this repo.

## Project shape

- **Stack**: Laravel 13 on PHP ^8.5, React 19 + TypeScript, Vite, Tailwind CSS v4.
- **UI primitives**: shadcn-style local components built on Base UI, not Radix UI.
- **Package manager**: pnpm — never use npm or npx directly.
- **Database**: SQLite in development and by default in tests (in-memory);
  CI also gates backend changes against an isolated MariaDB 10.6 service
  container matching production.
- **Dependency management**: Composer (PHP) + pnpm (JS). Do not mix.
- **Sign-in**: always through an auth-manager identity provider. `AUTH_SIGN_IN`
  is `embedded` (mounted under `/auth`) or `provider` (a separate one), with no
  default and no local mode. vora has no registration, password or reset
  pages, and checks no passwords. `/join/{code}` only introduces an invite link the
  provider issued and checks. Break-glass access is a single-use link an
  operator issues on the host (`php artisan bherila-auth:sign-in-link`). See [docs/auth-modes.md](docs/auth-modes.md); tests sign
  in as described in TESTING.AGENTS.md.
- **Docs**: README.md is the human-facing project overview; AGENTS.md is the
  agent contract; TESTING.AGENTS.md owns validation details; SECURITY.md records the
  trust assumptions the code relies on; there is no CLAUDE.md
  (Claude Code reads AGENTS.md directly).

## Commands

```bash
# Setup
composer install && pnpm install
cp .env.example .env && php artisan key:generate
# Do not run migrations unless explicitly requested; see Database Safety.

# Development
composer dev
# Or run services separately:
php artisan serve
pnpm run dev

# Frontend CI checks (use focused checks during local iteration)
pnpm run type-check
pnpm run lint
pnpm run test
pnpm run build

# Backend CI checks (use focused tests and file-scoped Pint locally)
./vendor/bin/pint --test
composer test

# CI runs the suite in parallel: SQLite with `composer test:parallel`, and
# MariaDB in shards with one database per process. Explicitly requested full
# local runs stay sequential.
```

## Database safety

1. Never run `php artisan migrate` or `php artisan schema:dump` unless the user explicitly requests it.
2. When explicitly requested, use SQLite only: `php artisan migrate --database=sqlite --no-interaction`.
3. For schema dumps: `php artisan schema:dump --database=sqlite` — never use `--prune`.
4. Local and developer test runs must use SQLite in-memory.
5. The only MariaDB test target is the isolated service container in the CI
   `sql` job. It must use the dedicated `vora_ci` database -- or, because that
   job runs `--parallel`, one of the `vora_ci_test_<n>` databases Laravel
   derives from it per process -- with the credentials defined in the workflow,
   and must never point at a shared or production database. The accepted names
   are pinned by `tests/Unit/DatabaseSafetyGuardTest.php`; widen them only with
   a matching test.

## Laravel conventions

- Typed return types on all methods.
- Use Form Requests for validation; do not inline `$request->validate()` in controllers.
- Eager-load relationships; avoid N+1 queries.
- Follow PSR-4 autoloading; keep class files in the directory matching their namespace.

## Security invariants

CI enforces these. Each census prints the fix in its failure message, and every allowlist or baseline entry needs a reason.

- **Every write is throttled, in its own bucket.** No `throttle:N,M` without a prefix, which shares one per-user bucket across routes; use a named limiter (`App\Support\RateLimits`) or `throttle:N,M,<prefix>`. Every non-GET/HEAD/OPTIONS route, and every export route, carries a throttle. The web group's `throttle:web-writes` backstop satisfies the census for web routes, so the census cannot tell you a route needs more: routes that send mail, notify other people, fan out work or export data need a tighter limiter of their own, and reviewers must check this. The census boots the app, including the shared auth package's named route limits. Enforced by `tests/Feature/Security/RouteThrottleCensusTest.php`.
- **Input is bounded.** Every `array`/`list` rule has `max:` (or `size:`/`between:`, or `array:<keys>`), every date has `after`/`before`, and every year or month key has a range. Cap the span of a from/to window in code. Known debt is frozen in `tests/Unit/Security/ValidationBoundsCensusBaseline.json`: fix entries rather than adding them, and remove an entry when its finding is gone (a stale entry fails). Enforced by `tests/Unit/Security/ValidationBoundsCensusTest.php`.
- **Only `main` ancestry reaches deploy credentials.** A job with an `environment:`, deploy-class secrets or write-class token permissions must do one of three things: run only on push to `main`, gate on `github.ref == 'refs/heads/main'`, or fail closed on `git merge-base --is-ancestor` before any other step except `actions/checkout`. Give deploy secrets to the steps that use them, never through job- or workflow-level `env:`. `release-instance.yml`'s `deploy` and `deploy-linux` jobs take the third form. Enforced by `tests/Unit/Security/WorkflowCredentialCensusTest.php` and `tests/scripts/test_deploy_instance.py`. Also restrict each Environment's deployment branches to `main`.
- **Every media upload path has a duplicate policy.** Upload endpoints refuse an exact duplicate, scoped to the owner and destination, before signing a URL, or are listed as exempt with a reason. Near-duplicate flags compare only within the owner's media in the same destination. Enforced by `tests/Feature/Media/UploadSurfaceCensusTest.php`; the rules are in [docs/media/invariants.md](docs/media/invariants.md).
- **Authorize on the relationship, not a role flag.** Policies and visibility scopes check how the viewer is linked to the record (author, co-author, follower, audience member, attendee), never a bare role check, except for admin-only surfaces. There is no census for this yet, so it is a review rule.
- **An MCP server caps JSON-RPC batch size** (svc's `LimitMcpBatchSize`, vetvet's `RefuseMcpBatches`). The upload organizer accepts one object per request. Keep the pre-dispatch guard in `AuthenticateUploadAgent` and the batch tests in `UploadAgentTest`.
- **When you fix a security bug class**, check the sibling repos (2025-website, svc, vetvet) and x-template for the same class, and file or fix it there. Port the census when one exists, and port a new census here when a sibling adds one.
- **Trust assumptions** the code relies on but does not verify (for example "the identity provider's subject is immutable") belong in [SECURITY.md](SECURITY.md).

## React / TypeScript conventions

- Use the shared page-width tokens in `resources/js/components/page-width.ts`.
  Reading and form surfaces use `READING_PAGE_WIDTH` (`max-w-3xl`) to protect
  line length; browsing and grid surfaces use `BROWSING_PAGE_WIDTH`
  (`max-w-7xl`) so cards, galleries, and optional secondary rails can use the
  viewport. `/me`, Explore, media galleries, and People are browsing surfaces;
  settings, story readers, and long prose are reading/form surfaces.

- Use `interface` for component props.
- Named function declarations for components (not arrow-function const exports).
- Strict TypeScript — no `any` unless unavoidable and commented.
- Import aliases via `@/` where configured in `tsconfig.json`.
- Use existing utility and component abstractions before creating new ones.
- Text a person reads goes through `t()`/`tc()` (React) or `__()`/`trans_choice()`
  (PHP, Blade), with a translation in every language: `pnpm run lint:translations`
  names what is missing. See [docs/localization.md](docs/localization.md).
- When a Blade view uses a new `@vite(...)` entrypoint, add that entrypoint to
  `vite.config.ts` so production builds and CI include it.
- Blade-provided frontend bootstrap data should use
  `<script type="application/json" @cspNonce>` with `@json(...)`, then parse
  `textContent` in TypeScript. Do not inline executable data scripts without
  the CSP nonce.
- Keep CSP in mind: avoid inline `style` attributes in React pages unless the
  policy is intentionally updated. `style-src 'self'` blocks style attributes
  but not script-set CSSOM properties, so per-item geometry that no class can
  hold (a photo's crop) is set with `element.style.setProperty` from a ref, as
  `resources/js/media/CroppedImage.tsx` does.

## Context budget

Keep the active context focused on the files relevant to the change. Do not read the full documentation tree or load every config file on every task. Load specific controllers, services, tests, and config for the touched paths only.
