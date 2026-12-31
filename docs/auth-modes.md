# Authentication modes

vora always signs people in through an auth-manager identity provider, which owns
passwords, passkeys, email codes, recovery and email addresses. There are two ways
to run that provider. Pick one per installation.

| Mode | Who owns credentials | `AUTH_SIGN_IN` |
| --- | --- | --- |
| [external](#external) | A standalone auth-manager at `id.<domain>` | `provider` |
| [embedded](#embedded) | An auth-manager mounted in vora under `/auth` | `embedded` |

`AUTH_SIGN_IN` is required. There is no default: with no value, or any other value,
the application refuses to serve pages (`App\Services\Auth\SignIn` throws a
configuration error) and the deploy script stops before migrating. `.env.example`
sets `embedded`, the self-contained choice for a new installation.

vora checks no passwords. When the provider is unreachable, an operator with shell
access signs an administrator in with a [break-glass link](#break-glass-sign-in).

## Break-glass sign-in

With `BHERILA_AUTH_SIGN_IN_LINKS_ENABLED=true` (set it on every deployed instance),
an operator on the application host runs:

```bash
php artisan bherila-auth:sign-in-link <account id or exact email> --reason="Provider outage"
```

It prints a single-use link to `/api/auth/sign-in-link/<secret>` that lives ten
minutes (`--ttl` up to thirty). Opening it shows a confirmation page, which spends
nothing; the button on it signs in. Only an approved, verified, enabled administrator
who is not banned or deactivated can spend a link (`VoraAuthUserPolicy`); a refused
link is spent anyway. The session:

- gets through `RequireProviderAccount` without asking the provider, bound or not;
- ends after 60 minutes (`BHERILA_AUTH_SIGN_IN_LINK_SESSION_LIFETIME_MINUTES`), or at
  the next request once the feature is turned off;
- signs out locally, without contacting the provider.

Issuing, using and refusing a link are written to the auth audit log, and a used
link is logged at warning level. `--revoke` cancels an account's unused links.
Embedded mode turns the package's own routes off, so `routes/sign-in-links.php`
registers the link routes there. The `auth_sign_in_links` table ships with the
release's migrations.

## Purged accounts are refused sign-in

When an administrator purges an account (Admin → Users → Purge), vora records
its provider name and subject in `refused_sign_ins` in the same transaction
that deletes the account, after checking legal holds. While cleanup runs,
the existing disabled account retains the provider binding. A blocked or
rolled-back account deletion leaves no new refusal.
A later sign-in with that identity is refused with a message to ask an
administrator; no new account is created, so the person cannot sign straight
back in to a fresh, approved account. Only the provider and subject are kept,
plus the former account id and the administrator who purged it; no email or
name.

Admin → Users lists refused sign-ins under **Refused sign-ins**. **Allow again**
removes the refusal (`DELETE /api/admin/refused-sign-ins/{id}`, rate limited);
the next sign-in creates a new, empty account.

The refusal is vora's own, keyed on provider and subject, so it applies the
same way in embedded and external installs. Only an admin purge records one.
Deleting your own account, and a deletion at the provider, soft-delete the
account instead: its row keeps the subject, so sign-in meets the
deleted-account answer until an administrator restores or purges it. Purging
an account that was already deleted that way also refuses its identity.

Merging accounts at the provider does not get around a refusal. A sign-in is refused when
the identity, or one merged into it, is refused and no account here is bound to it. An
account bound to a merged identity is not moved onto a refused one, at sign-in or by
`bherila-auth:consume-identity-merges`, which reports that merge as waiting until an
administrator allows the identity again.
Break-glass links cannot get around it: they sign in to an existing account,
and a purged account no longer exists.

## Local sign-in was removed

Earlier releases had a third mode, `local`, in which vora registered people and
checked their passwords, email codes and passkeys itself, with its own invite links
(`/i/{uuid}`), waitlist and recovery pages. It was the default when `AUTH_SIGN_IN`
was unset. It has been removed with no compatibility switch, together with the
local-to-provider account migration (`ops:local-identities`).

An installation that ran local sign-in must move its people to a provider before
upgrading: set up an [embedded](#embedded) or [external](#external) provider,
recreate or import the accounts there, and bind each existing vora account with
`php artisan oauth:bind-subject <account-id> <subject>` (or let a person's first
provider sign-in create a new account). Unbound accounts can no longer sign in,
except through a [break-glass link](#break-glass-sign-in).

Set `AUTH_SIGN_IN` to `embedded` or `provider` in the instance's `.env` **before**
deploying this release. Deployment stages the tested release privately and reads
the target's environment through the incoming release's configuration before
replacing live files. A missing/unsupported mode or mismatched instance profile
stops publication, preserving the existing application, cache, environment and
stored files. This preflight does not set up a provider or migrate accounts:
complete the identity migration and configuration first.

After upgrading, run once:

```sh
php artisan vora:revoke-local-invite-links           # preview
php artisan vora:revoke-local-invite-links --apply
```

It revokes the local invite links that could still have been redeemed and returns
each one's invite to the balance it was drawn from, where it can be spent on an
[invitation through the provider](provider-invites.md). Links from a grant that has
since expired are revoked without a refund; links that already expired, were used
or were revoked are left alone. Running it again changes nothing.

The code that served only local sign-in is gone too: email changes in vora (the
provider owns addresses, and `PATCH /api/account` refuses a different one with 403),
the administrator's email lock, the public sign-up switch,
default invites for new accounts and the list of recent invite links. Its data is
kept until a later schema clean-up: the `invites` and `waitlist_requests` tables,
`users.referred_by_invite_id`, `users.pending_email`/`pending_email_requested_at`,
`users.email_locked`, `users.force_change_pw`, the local passkeys table and the
`public_signups_enabled`, `default_new_user_invites` and
`default_new_user_invite_expiry_days` settings rows. `users.password` stays (the column
is not nullable; accounts made at sign-in get a random value) but nothing checks it.

## External

A standalone auth-manager at `id.<domain>` owns passwords, passkeys, recovery
and email addresses. vora signs people in over OAuth (authorization code with
PKCE, S256) through auth-laravel's `RelyingPartyLoginController`
(`App\Http\Controllers\Auth\ProviderLoginController`). `/login` redirects to the
provider; vora has no registration, password or passkey pages. The provider
admits people by granting them this application, or through an invitation sent
from vora's **Invites** page.

**Choose it** when several apps share one identity, or you want a single place
for passwords, passkeys and account recovery.

**Config**

| Key | Meaning |
| --- | --- |
| `AUTH_SIGN_IN=provider` | Turns the mode on |
| `OAUTH_PROVIDER` | Provider name; accounts bind to (name, subject) |
| `OAUTH_PROVIDER_URL` | `https://id.<domain>` |
| `OAUTH_CLIENT_ID`, `OAUTH_CLIENT_SECRET` | Client registered at the provider |
| `OAUTH_REDIRECT_URI` | `https://<site>/oauth/callback` (the default from `APP_URL`) |
| `OAUTH_SCOPE` | Default `identity:read` |
| `OAUTH_PROVIDER_ISSUER`, `OAUTH_AUTHORIZATION_RESPONSE_ISS` | Optional RFC 9207 `iss` checking |
| `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED` | Set `true` once the provider's identity-status endpoint answers, so disabled or deleted people lose their session within one minute |
| `BHERILA_AUTH_INVITATION_KEY_ID`, `BHERILA_AUTH_INVITATION_PRIVATE_KEY_PATH` | Optional, for email invitations |
| `VORA_PROVIDER_INVITE_RULES` | Optional: the provider decides who may invite and how many ([provider invite rules](provider-invites.md)) |
| `VORA_PROVIDER_INVITE_LINEAGE` | Optional independent switch for sign-in and scheduled referral sync. Defaults to `VORA_PROVIDER_INVITE_RULES` when unset. |

See `.env.example` and the README section "Sign-in through an identity provider".

**Redirect URIs.** Register exactly these at the provider for the client:
- Redirect URI: `https://<site>/oauth/callback`.
- Post-logout URI: this site's home page (`https://<site>/`). A provider that
  matches it against the origin of the redirect URI needs nothing more.

**Trust boundary.** The provider authenticates; vora authorizes. vora decides
through `AuthUserPolicy` whether an account may proceed (disabled, deleted,
age gate) and where it lands. The provider is trusted for identity and
nothing else. Accounts are bound by the provider name and its opaque subject,
never by email, so a provider-side email change cannot take over an unbound
account. Sessions not created through the provider end at the next request.

**Install**
1. Register the client at the provider with the redirect URIs above.
2. Link any existing unbound accounts so first sign-in does not collide on email:
   `php artisan oauth:bind-subject <account-id> <subject>`. For bulk moves use
   the directory import in [auth-manager#105](https://github.com/bherila/auth-manager/issues/105).
3. Set the `OAUTH_*` keys and `AUTH_SIGN_IN=provider`.
4. `php artisan config:cache` (the mode is read from cached config).
5. Sign in. The first account to sign in becomes administrator.

**Sign-out** ends vora's session and the provider's (`/oauth/end-session`),
then returns to the home page. Script callers get `{"redirect": ...}` as JSON.

**Security notes**
- Keep `OAUTH_CLIENT_SECRET` and the invitation private key out of the web root
  and out of git.
- Use HTTPS for both origins.
- Authorization responses are bound to the session that started the flow.

## Embedded

An auth-manager instance runs inside vora under `/auth`. There is one deployment,
but the provider owns its own directory, credentials, session and prefixed tables.
vora remains an OAuth relying party: the authorize, token, identity and end-session
requests use the same protocol as external mode.

**Choose it** for a self-hosted installation that wants auth-manager's identity
features without running another service. `.env.example` suggests it for a new
installation, but `AUTH_SIGN_IN` has no default and upgrading never switches an
installation between modes.

**Config**

| Key | Meaning |
| --- | --- |
| `AUTH_SIGN_IN=embedded` | Mounts the provider and turns on provider sign-in |
| `APP_URL` | This installation's HTTPS origin, e.g. `https://app.example.test` |
| `AUTH_MANAGER_EMBEDDED_PREFIX` | Mount path, default `auth` |
| `AUTH_MANAGER_OAUTH_ISSUER` | Exact provider issuer, default `APP_URL` plus the mount path |
| `OAUTH_PROVIDER` | Stable provider name; keep it unchanged when moving the directory |
| `OAUTH_PROVIDER_URL` | Defaults to `APP_URL` plus the mount path in embedded mode |
| `OAUTH_CLIENT_ID`, `OAUTH_CLIENT_SECRET` | A confidential client registered in the embedded provider |
| `OAUTH_REDIRECT_URI` | Default `APP_URL/oauth/callback`, outside the provider mount |
| `AUTH_MANAGER_EMBEDDED_DB_CONNECTION` | Optional source connection; defaults to the host's connection |
| `AUTH_MANAGER_EMBEDDED_TABLE_PREFIX` | Default `auth_manager_`; keep it unchanged after setup |
| `AUTH_MANAGER_EMBEDDED_SESSION_COOKIE` | Default `auth_manager_session`; distinct from vora's cookie |
| `AUTH_MANAGER_EMBEDDED_KEYS_PATH` | Default `storage/app/private/auth-manager/oauth` |

Use the identity profile (`AUTH_MANAGER_PROFILE=identity`) for ordinary sign-in.
The provider shares the host's mailer, scheduler, cache and `APP_KEY`. The provider's
session cookie is host-only and scoped to the mount path. Provider administrators
manage the directory at `/auth/admin/users`; vora administrators manage application
permissions at `/admin/users`. Those are separate roles and separate people records.

**Install**

The Composer lock pins the signed auth-manager [source release](https://github.com/bherila/auth-manager/releases/tag/v0.1.62).
CI and deployment reuse the compiled `public/build` assets that ship with it.
Vora disables automatic package discovery and registers the provider only
when `AUTH_SIGN_IN=embedded`. External installations serve no
embedded provider routes.

1. Configure the embedded values above in private runtime configuration. Keep the
   instance closed to visitors during first setup, and configure working email.
2. Clear and rebuild cached configuration so the provider's commands are registered:

   ```sh
   php artisan config:clear
   php artisan config:cache
   ```

3. During the installation's explicitly scheduled schema update, create the provider's
   tables separately from vora's, then generate its signing keys once:

   ```sh
   php artisan auth-manager:migrate --force --no-interaction
   php artisan passport:keys --no-interaction
   ```

   These commands use the provider's connection and prefixed migration repository.
   Preserve its tables, key directory and `APP_KEY` across releases. Do not regenerate
   keys on every deploy.
4. Bootstrap the first provider administrator in an empty provider directory:

   ```sh
   php artisan ops:embedded-admin admin@example.test "Administrator"
   ```

   It prompts for a hidden password and confirmation, refuses a nonempty directory,
   and creates no vora account. For an existing provider directory, use the
   dry-run-first [identity copy procedure](https://github.com/bherila/auth-manager/blob/v0.1.62/docs/identity-copy.md),
   then grant a chosen existing identity with
   `php artisan auth-manager:user-roles admin@example.test --add=admin`.
   Neither path copies or binds existing vora accounts automatically.
5. Register vora's confidential authorization-code client in the provider. Capture
   the one-time client secret into a private file outside the repository and web root:

   ```sh
   umask 077
   php artisan passport:client --name="Example application" \
     --redirect_uri="https://app.example.test/oauth/callback" \
     --no-interaction > "$PRIVATE_DIR/vora-oauth-client.txt"
   ```

   Set `OAUTH_CLIENT_ID` and `OAUTH_CLIENT_SECRET` from that file without posting them
   in logs or tickets, remove the capture file, and rebuild cached configuration.
   Grant intended people this client in `/auth/admin/users`. The provider's
   [application connection guide](https://github.com/bherila/auth-manager/blob/v0.1.62/docs/connecting-an-application.md)
   explains client grants and optional application registration.
   No application needs registering for vora itself: `home`
   (`AUTH_MANAGER_EMBEDDED_HOME`, set to `/login` in `config/auth-manager-embedded.php`)
   sends a member who signs in at `/auth/login` directly, opens the provider's home, or
   finishes a password reset on to vora's own sign-in, which the provider session
   completes at once. The redirect grants nothing: vora's sign-in still goes through
   authorization, so a member without a client grant is refused there. Administrators
   still see the provider home. The provider's pages use vora's colours through
   `branding.colors` in the same file, as plain configuration with no stylesheet route;
   a deployment's own `AUTH_BRANDING_*` settings still load after them and win.
6. Verify a granted account can complete `/login` → `/auth/...` → `/oauth/callback`
   and reach vora, and an ungranted account cannot. Log out and check both sessions
   end. Confirm provider settings and vora settings open their respective surfaces.
   Then enable `BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED=true` and verify revocation.

**Local HTTP workers.** Embedded OAuth makes server-to-server requests back to this
same installation during the callback and provider-status checks. The HTTP server
must handle those requests while the original request is still running. For local
development on a platform supporting PHP CLI workers, run:

```sh
PHP_CLI_SERVER_WORKERS=4 php artisan serve --no-reload
```

Laravel requires `--no-reload` to honor that worker setting. A plain single-worker
`php artisan serve` can stall while waiting for its own token request. PHP-FPM or
another server with concurrent workers also works. Keep `APP_URL` and the OAuth
callback URL consistent with the reachable local origin.

**Assets and deployment.** Provider pages serve compiled assets at
`/auth/build/assets/...`. CI and container builds run
`bash scripts/build-embedded-auth-assets.sh`, reusing packaged assets when present
as they are in the pinned release. The source-only development fallback builds
matching assets in a disposable directory. Deployment archives
include the provider and its matching assets under `vendor/`; the server needs no
frontend build or asset publication. When explicitly developing embedded mode
from a source-only Composer package, run that script before serving provider pages.
After caching configuration and checking the instance profile, the deploy script
runs vora's migrations and, only in embedded mode,
`auth-manager:migrate --force --no-interaction`, followed by the nonmutating
`bherila-auth:provider-identity-cutover check`. A failed provider migration or
cutover check fails the deployment. Vora's migration repository never owns the provider's schema.

**Invitations.** Vora's `/invitations` uses the same provider invitation contract as
external mode. The signing key, provider-side public key and client permission must
still be configured; mounting the provider does not grant invitation privileges.
Use the issuer with its full mount path when configuring invitation assertions.

**Synthetic browser-test logins.** Embedded operators can explicitly provision
short-lived synthetic identities with `php artisan auth-manager:test-logins`; see
the provider
[private-file provisioning and lifecycle guide](https://github.com/bherila/auth-manager/blob/v0.1.62/docs/test-logins.md).
Creation requires an allowed testing address, a future UTC expiry, explicit static
OAuth client grants and a new private credential file outside the application and
web roots. Password-only sign-in skips the emailed factor only for these flagged
identities and records single-factor assurance; it grants no provider administrator
role and does not satisfy requested MFA or fresh passkey proof. Ordinary host and
provider accounts retain their existing policy. Provider expiry denies authentication
immediately, and the shared scheduler disables expired provider identities. Enable
`BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED=true` after verifying the status endpoint
so existing Vora sessions are checked within the provider-status freshness window
(up to one minute); provider expiry is not instant cross-application revocation.
Retire these identities through the dedicated CLI lifecycle
before exporting a live directory.

**Release updates.** The provider uses the signed and attested `0.1.62`
[source release](https://github.com/bherila/auth-manager/releases/tag/v0.1.62),
from commit `43f7e0336bd6492748d8592f89950fb13985532b`. Its
[embedded guide](https://github.com/bherila/auth-manager/blob/v0.1.62/docs/embedded-mode.md)
covers the isolated provider integration. The archive requires auth-laravel `^0.35.5`
and bherila/ui `^0.4.0`. Vora uses auth-laravel 0.35.7 and both UI packages at
0.4.0. The site and mounted sign-in pages share the chosen accent, with Rust
as the default.

Version 0.1.62 adds one provider migration. It records which invitation codes
the provider generated. Existing codes keep their previous limits. The bundled
provider now supports [group links](provider-invites.md#group-links), which
remain off by default in embedded mode. No grants or Vora tables change.

Version 0.1.59 adds groups on invitations and
an automatic-linking setting on sign-in rules that stays off. It also tells vora who
accepted an invitation, and asks an administrator for a recent sign-in before giving
access. Version 0.1.60 adds one migration: a provider administrator can merge two accounts
of one person, and `bherila-auth:consume-identity-merges` then moves their vora account.
It also offers a passkey after a password reset and emails people about new passkeys.

Version 0.1.61 adds [Manage sign-in access](https://github.com/bherila/auth-manager/blob/v0.1.62/docs/application-access-ui.md#manage-sign-in-access).
Provider administrators can delegate sign-in grants for one registered application
from **Applications → Security → Show advanced permissions**. It adds no migration
and grants nothing by default. For a single Event in a shared application, keep
using Event membership controls. A separate provider follows its own release schedule.

The upgrade from `0.1.53` adds nullable email confirmation and locale
fields on provider users and minimum sign-in settings on registered applications.
Existing applications keep their sign-in rules.

Provider migrations since `0.1.32`, all applied by the deploy script's
`auth-manager:migrate`: federation tables (`0.1.34`; federated sign-in stays off until
configured), a unique `users.email_key` (`0.1.35`) and a nullable
`registered_applications.icon_source` (`0.1.36`). The email-key migration refuses,
before changing anything, when two provider accounts share an address apart from
capitalization, and names their account ids; give all but one of each group another
address and migrate again (deleting an account does not free its address). Accounts
are never merged.

When upgrading from `0.1.45`, back up the provider schema and keys first.
The embedded deployment runs the provider migrations separately. These record
password removal, provider settings and client secrets, add personal tokens,
consents and agent fingerprints, and correct grant expiry and timestamp behavior.
Existing optional federation rules become preferred. Check those rules and
verify sign-in and recovery before and after activation. Installing the provider
does not configure a new upstream or turn on provider API tokens. A code rollback
leaves the schema and data changes in place. Keep passwordless accounts recoverable.

The 0.1.43 provider migration `2026_12_21_000000_create_api_agents` adds
`api_agents`, `api_grants` and `api_refreshes` to the provider schema.
[Renewable upload connections](media/upload-agent.md#enable-oauth) require
separate operator setup. The upgrade leaves issuance and acceptance off by
default. Existing manual connections and browser sign-in remain available.

Upgrading from `0.1.38` adds nested access groups and federation policy state.
The provider moves existing application grants and delegated roles onto access
lists and protects stored email challenges. A code rollback leaves these data
changes in place. Pending challenges can require a fresh sign-in, and an older
provider can deny delegated administration until the current code is restored.

The client's 0.33 line adds the expand-only
`2026_12_10_000000_add_acting_subject_to_auth_audit_log` host migration, copied into
`database/migrations` and run with vora's other migrations; until it runs the package
records a view-as actor in the audit metadata only. Its Passport-server migrations
(refresh-token families, client metadata documents) do not apply to the host, which
runs no authorization server. The 0.34 client checks current account eligibility on
credential use; its default policy recognizes vora's `is_disabled`. The `0.1.24`
provider release adds four provider migrations (application access entries,
admissions, invite allowances and invite codes), which the deploy script's
`auth-manager:migrate` applies; the client adds no host migrations. Older baselines
must apply the additive link-secret hash migration
to both the host and embedded provider through their existing isolated migration
paths. Existing mailed links expire on upgrade; their six-digit codes remain
available until normal expiry. Older provider upgrades must also retain the
synthetic-login flag and expiry migration from `0.1.5`.
Older upgrades also require the host's nullable `recipient_hash` column; legacy
challenges keep working but do not prove a delivery destination. The existing
host cutover, remembered-login and recovery-epoch migrations remain required.
The host also scopes its SQLite remembered-login index before provider migration
to avoid a database-wide name collision; MariaDB indexes are unchanged.
Embedded provider migrations additionally preserve existing numeric subjects,
support opt-in opaque subjects for new accounts, and add access groups and directory
administration. Local identity imports explicitly preserve their numeric subject.
Use the provider's [recovery runbook](https://github.com/bherila/auth-manager/blob/v0.1.62/docs/recovery.md)
when restoring: the recovery epoch and off-host audit destination remain operator
configuration, never values inferred or enabled by this dependency update.
Related-origin passkeys remain opt-in; no origins, grants, roles or auth modes
are activated by upgrading. The custom host middleware honors a recorded cutover
even when its configuration flag is later off, retaining cached checks for
ordinary requests and fresh checks for administrator writes. Only a native
`email_verified: true` verifies the local address; missing claims retain the
existing sign-in policy but cannot grant verification, and an unproven changed
address loses its previous verification.
The `0.1.20` provider release adds the `2026_11_28_000000_add_access_group_auto_join`
migration, which the deploy script's `auth-manager:migrate` applies with the host's
other migrations. Default-access groups start with no `auto_join` group and join nobody;
the previewed `auth-manager:access-group-backfill` command and
`auth-manager:import-host-identities` (configured through the provider's
`host_import.*` settings) are operator actions and never run on deploy.
The provider now uses the shared sign-in window for delegated access changes.
After it expires, follow **Sign in again** to return to the access page.
The default is 15 minutes. Set `AUTH_MANAGER_FRESH_SIGN_IN_MINUTES=5`
on the provider to keep the previous five-minute window for access changes.
This setting also applies to other actions requiring a fresh sign-in.

The existing host nonce and receipt tables remain required for delegated access.
Updating either package creates no account and enables no integration.
For an upgrade from `0.1.3`, also review the
[0.1.4 upgrade guide](https://github.com/bherila/auth-manager/blob/v0.1.4/docs/releases/v0.1.4.md).
Embedded confirmation/report names use `auth-manager.two-factor.*`; vora registers
no credential routes of its own. Rebuild route caches when activating this version.

The adopted `auth-manager-source-v0.1.62.zip` has SHA-256
`3ec6fdfe19c9caf8454840e382de819733219666a41925c425adc33e64026340`.
Its `SHA256SUMS-source` and provenance were verified against the exact source
commit, `refs/tags/v0.1.62` and the provider's release workflow. The Composer
package definition repeats the archive's actual dependency/autoload/provider
metadata and pins its release URL, version, source reference and SHA-1 checksum.
For future updates, repeat the checksum and provenance checks in the provider's
[packaging guide](https://github.com/bherila/auth-manager/blob/v0.1.62/docs/embedded-mode.md#packaging),
then run the host and embedded CI checks against the resulting lock file.

The shared `auth-laravel` client uses the tagged `0.35.7` release. Mailed
confirmation/report links require the independent secret captured from the email;
the public challenge token cannot finish sign-in or claim a mailbox-owner report.
vora uses none of the package's email-code or password routes. vora's settings link to the provider and expose no
credential controls of their own.
The Composer lock fixes the exact installed release; no development alias is
needed for the client.

The admin invitations page uses the `InvitationTree` component from `bwh-auth`.
Sign-in forms remain with the identity provider.

**Same-origin caveat.** Because auth-manager is served from vora's origin,
its cookies, session and any script on `/auth` share an origin with vora. A
cross-site scripting flaw in either side exposes the other, and vora cannot
rely on the origin boundary that external mode gives. Treat both as one trust
domain.

### Embedded release and recovery checks

Use the current release workflow on protected main, including for a manual rollback.
Restrict deployment environments to that branch and retire older workflow pins
and emergency launchers that skip these checks. On Linux, revert the application
change on main and release that reviewed commit. On cPanel, a reviewed
`source_ref` can select an earlier application under the current workflow.

For embedded mode the controller takes [the approved provider revisions](../scripts/deploy/verify-embedded-provider.php)
from main independently of the selected release. The installed Composer metadata
and lock must agree on an approved provider. The approved versions enforce
individual address rules, application sign-in minimums and refresh minimums.
Keep this requirement even when settings are empty, since an administrator
can tighten a rule during activation. No policy data is read or changed.

Before a provider upgrade, verify the signed tag, source archive checksum and
provenance, review enforcement and schema compatibility, and add its commit
and Composer checksum to the checker. Retain a tested compatible release for
recovery. A successful metadata check does not establish schema compatibility.

Under the Linux deployment lock, preflight checks both the incoming tree and
the selected tree that can return to service before migrations. After database
risk the existing maintenance policy keeps traffic and jobs paused. cPanel
checks the incoming tree before publishing in place and has no automatic switch
back. If proof is missing, stop and verify the files under maintenance. Recover
with a compatible build through the guarded workflow, leaving provider data,
settings and keys in place.

**Rollback.** Before first enabling embedded, retain the previous private auth
configuration and back up the host/provider databases, keys and `APP_KEY`. To undo
a staged switch, restore the previous auth configuration, clear/rebuild the config
cache and verify sign-in using that mode. Keep the provider tables and keys; do not
run migration rollbacks or delete its directory. After people begin using a new
directory, switching credentials back is a migration and must be rehearsed rather
than treated as a config-only rollback.

**Switching** from external to embedded means moving accounts between
directories. Copying an existing provider directory preserves subjects; keep
`OAUTH_PROVIDER` unchanged.

## Moving between modes

Follow [provider account-management acceptance](consumer-auth-acceptance.md) for
break-glass access, lifecycle/outage evidence and optional
delegated administrator management. Both auth modes have their own configuration
prerequisites; deployment health alone does not approve cutover.

Accounts are bound by provider name and subject, so moving between providers is an
account migration, not just a config change. A prepared identity can be bound to an
existing account individually with `oauth:bind-subject`.

For embedded-to-external, follow the provider's
[portable directory procedure](https://github.com/bherila/auth-manager/blob/v0.1.62/docs/portable-directory.md)
to preserve exact subjects, compatible credentials, client registrations and grants
in a fresh destination. Keep `OAUTH_PROVIDER` unchanged so vora's bindings identify
the same people. Verify the destination's client registration and supported secret,
change the provider base URL/issuer and set `AUTH_SIGN_IN=provider`.
The archive excludes runtime keys, sessions and transient sign-in material; align
the destination's sign-in assurance, password hasher and effective passkey RP ID as
the procedure requires. Rehearse the complete move on an isolated copy; this
release performs no account migration.

## Tests

`tests/Feature/Auth/AuthModesTest.php` covers mode selection, the refusal of a
missing or removed mode, and route resolution. `ProviderSignInTest` covers the OAuth
sign-in flow and `SignInLinkAccessTest` (with `EmbeddedSignInLinkAccessTest`) break-glass
sign-in. `phpunit.xml` turns sign-in links on. PHPUnit runs in
external mode (`phpunit.xml`); `Tests\TestCase::be()` (and so `actingAs()`) binds
signed-in test accounts to the provider the way a first provider sign-in would, and
`actingAsUnbound()` signs in without a binding, for tests of a refused or break-glass
session. The Playwright browser harness (`tests/browser`) signs in through vora's
real `/login` and `/oauth/callback`, with the PHPUnit worker playing the provider.
`tests/Feature/Auth/EmbeddedAuthTest.php` covers the mounted provider's isolation;
`tests/embedded/auth.spec.ts` exercises real HTTP OAuth sign-in and sign-out through
the mounted provider. Full suites and browser builds run in CI.
