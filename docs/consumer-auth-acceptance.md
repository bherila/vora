# Provider account-management acceptance

Vora keeps application accounts, approval, age gates, moderation, invitations,
preferences and historical records. In both sign-in modes, external and
embedded, the provider owns credentials and identity. Use this guide with
[auth modes](auth-modes.md) and the provider's
[consumer cutover procedure](https://github.com/bherila/auth-manager/blob/main/docs/consumer-account-cutover.md).
Code availability, reviewed schema updates, feature activation and live account
cutover are separate steps. None of the defaults below activates a live change.

## Control inventory

| Control | Vora behavior under provider sign-in |
| --- | --- |
| Password, passkeys, recovery and email identity | Settings links to the provider's `/settings`. vora registers no credential routes of its own, and `PATCH /api/account` refuses an address change (403). |
| Account binding | Configured provider plus case-sensitive subject. A matching email never adopts a local account. |
| Name and display name | Application-owned names are retained for existing accounts; sign-in refreshes the provider email projection subject to local uniqueness. |
| Approval, ages, local disable/ban/deactivation, storage and invitations | Continue to use Vora's local policies. Provider identity and grants do not override them. |
| Existing browser sessions and application JSON APIs | Same Vora web/session lane, with optional configured provider status enforcement and fresh checks before administrator writes. |
| Host API/MCP bearer credentials | The [upload organizer](media/upload-agent.md) accepts a 30-minute manual bearer and optionally an Auth Manager access token scoped to this endpoint. Only a signed-in browser can confirm proposals. Vora runs no separate OAuth issuer. |
| Account retirement and historical attribution | Existing Vora deletion service and provider tombstone handler; held and protected accounts remain pending without a false acknowledgement. |
| Delegated access | Only the application-administrator projection described below. No copied provider directory or fabricated workspace permissions. |

Provider status enforcement remains opt-in through
`BHERILA_AUTH_PROVIDER_IDENTITY_ENABLED`. Verify the configured status endpoint
before enabling it. Provider expiry alone does not instantly terminate an
independent Vora session; see [synthetic test accounts](auth-modes.md#embedded).

## Break-glass access

Break-glass access is a single-use link an operator issues from a shell on the
application host; see [break-glass sign-in](auth-modes.md#break-glass-sign-in). It is
not an automatic response to a provider outage, and it creates no account, grants no
role and binds nothing. Only an eligible administrator can spend a link, checked when
it is spent. The session skips provider checks for at most 60 minutes and signs out
without contacting the provider. Every issue, use and refusal is audited.

Rollout: set `BHERILA_AUTH_SIGN_IN_LINKS_ENABLED=true` on every instance before the
release that ships the `auth_sign_in_links` migration, then issue one link to an
isolated administrator to prove it. The old `AUTH_EMERGENCY_ACCESS_*` variables do
nothing and can be deleted.

Rehearse with isolated accounts while the provider transport is unavailable.
Record the exact tested revision; an enabled switch is not evidence of a working
break-glass sign-in.

## Delegated application administrator management

The shared `bherila/auth-laravel` contract-version-3 endpoint handles actor
assertions, trusted configuration, nonces, request bounds and durable operation
receipts. Vora's adapter owns local authorization and changes. A valid provider
signature proves the actor's identity, not their Vora administrator permission.

The local administrator UI and delegated adapter share Vora's administrator
eligibility, protected-account rules and ordered directory locks. Role changes
refuse self-demotion and changes to the primary administrator, and recheck the
actor inside the mutation transaction. Local role changes record the actor,
target and previous/new application-administrator flag in the shared host audit
table; an audit failure rolls back the account update. This does not grant or
change a provider directory role, client grant or credential.

Keep both consumer switches off until the schema and configured read path pass:

```dotenv
DELEGATED_ACCESS_ENABLED=false
DELEGATED_ACCESS_WRITES_ENABLED=false
DELEGATED_ACCESS_ISSUER=https://identity.example.test
DELEGATED_ACCESS_ENDPOINT=https://app.example.test/application-access
DELEGATED_ACCESS_APPLICATION=example-app
DELEGATED_ACCESS_PUBLIC_KEYS=example-app-key|/private/example-app.pub.pem
```

Set `OAUTH_PROVIDER` explicitly to the same provider namespace used by local
bindings. Pin the exact configured issuer, endpoint and this application's own
public key. The key must be dedicated to this integration; never reuse OAuth
keys, the provider's instance-wide fallback key or another application's key.
For an embedded provider, use its exact HTTPS issuer including the configured
mount, such as `https://app.example.test/auth`, on both sides and in the sign-in
base URL. The adopted provider and shared PHP releases ([auth modes](auth-modes.md#embedded))
support that exact issuer; a different origin or mount is refused. Do not remove the mount to bypass
a configuration error. Do not obtain trusted destinations or keys from browser
input or OAuth metadata.

The nonce and receipt migrations are part of the reviewed host schema update.
Leave them installed during rollback. The host scheduler runs
`bherila-auth:prune-delegated-nonces` daily, even when the endpoint is later
disabled, to clear expired nonces and receipts older than 30 days. Every worker
must share durable storage; provider-context cleanup must not replace host cleanup.
Do not manually run schema commands against a live instance as a verification
shortcut.

The advertised capabilities are deliberately narrow:

- Existing eligible Vora administrators can manage the administrator flag for
  accounts bound to the configured provider, subject to protected-administrator
  and stale-revision checks.
- No workspace roles or provisioning are advertised. A provider grant does not
  create a Vora account, supply its email/age/approval requirements or grant an
  application role.
- Removing delegated access removes only the advertised administrator role.
  The account, ordinary sign-in, approval, moderation, Library/Event access and
  historical records remain. This is not account deletion or a promise to
  revoke all Vora access.

Local changes recheck actor authority and target state under a transaction and
commit the application audit with the role change. Unsupported controls and
foreign-provider subjects are refused. A stale revision requires a new read;
an uncertain write requires receipt/canonical-state reconciliation rather than
an automatic second mutation.

Complete the provider's
[per-application setup and verification](https://github.com/bherila/auth-manager/blob/v0.1.24/docs/connecting-an-application.md)
separately: its registry, explicit client grant, access-management roles,
per-application signing key and write switches remain provider-owned. Verify
reads before enabling writes on either side. A provider-only administrator must
remain unable to manage Vora roles.

## Acceptance and rollback evidence

Repository evidence is kept in the following focused tests, in addition to the
existing sign-in, account and deletion suites:

| Test | Scope |
| --- | --- |
| `SignInLinkAccessTest`, `EmbeddedSignInLinkAccessTest` | Break-glass link: administrators only, single use, provider never asked, session expiry and switch-off, marker never vouches for another account, local logout, embedded route registration. |
| `DelegatedApplicationAccessTest` | Shared adapter conformance, actual signed endpoint and durable receipt replay, role/scope/revision safeguards, disclosed removal and transactional audit failures. |
| `EmbeddedDelegatedApplicationAccessTest` | Host/provider account and context separation with actual mounted-issuer verification. |
| `EmbeddedDelegationRoundTripTest` | Actual provider login and recent password confirmation, per-application roles/grant/key, signed transport and Vora adapter mutation; independent host authority, replay and wrong-issuer refusal. |
| `EmbeddedDelegatedPruningTest` | Daily host scheduler registration and actual host receipt cleanup while the endpoint is disabled; provider receipts remain untouched. |
| `ProviderConsumerLifecycleAcceptanceTest` | Real provider PKCE sign-in, token/identity bootstrap, password change/reset/disable/delete at 59/60 seconds, fresh administrator checks, retryable outages, actual deletion/feed/acknowledgement and committed local cleanup. |

The lifecycle suite runs actual registered provider route middleware and
controllers through a test-only in-process HTTP transport while Vora requests
use its HTTP kernel. It does not run a deployed network or browser. The
delegated roundtrip also runs real provider controllers and the shared host
endpoint, with an in-process network hop that restores each realm. Its nonce
store is an in-memory test fixture: it tests assertion replay, not durable
production nonce storage. The pruning fixture exercises actual receipt cleanup
but skips nonce deletion because the production store correctly refuses SQLite
`:memory:` as non-durable.
Provider and shared-package fixtures remain responsible for reusable protocol
failure cases and synthetic workspace adapters.

Track configured-instance checks separately in
[#301](https://github.com/bherila/vora/issues/301). Keep them open until the
operator records actual configured results; no test fixture enables the
corresponding live switch.

Run focused SQLite tests locally and let exact-candidate CI run the full backend,
isolated MariaDB, frontend and browser gates required by the change. Preserve
the distinction between actual provider-handler tests, browser journeys and
deployed behavior. Neither a synthetic fixture nor green deployment health
proves a live directory or consumer switch has been cut over.

Before a live change, record sign-in/security navigation, immutable generation
and the 60-second boundary, fresh privileged checks, retryable outages,
password change/reset/disable/delete, cascade-before-acknowledgement and a
break-glass sign-in. Keep private hostnames, accounts, keys and deployment assignments
in operational records. Interactive RP-specific passkey enrollment and actual
recovery delivery remain operator checks when not exercised by the recorded test.

To pause delegated edits, turn off writes before disabling the endpoint. A
navigation rollback does not alter subject bindings or restore deleted records.
Restore a coherent reviewed auth configuration (local sign-in no longer exists to
fall back to). Preserve nonce/receipt tables, provider
generation enforcement and historical attribution. Rehearse break-glass access
through rollback; `php artisan bherila-auth:sign-in-link <account> --revoke` cancels unused links.

## Checkpoints for older installations

The former local sign-in mode and its migration command were removed in
[#363](https://github.com/bherila/vora/pull/363). Do not use an old
`ops:local-identities` command or assume the shared import command recognizes
an old checkpoint. See [the upgrade notes](auth-modes.md#local-sign-in-was-removed).
A site with legacy rows needs a separate rehearsal on synthetic data matching
its source schema before any account import.

- Record the application, provider and client revisions, sign-in mode, issuer,
  relying party ID and feature switches privately. Verify the original provider
  and subject pair against the ownership ledger. Stop on a mismatch or an
  unrecognized checkpoint. Email equality alone cannot establish ownership.
- Compare row counts and binding state before and after preview. Rehearse an
  interruption, resume and unchanged rerun. Verify account eligibility,
  privileges and assurance settings independently of a successful import.
- For the same relying party ID, compare synthetic credential IDs, public keys,
  counters, user handles, ownership and the preserved source. Test interactive
  sign-in separately. A new relying party ID requires fresh enrollment.
- Rehearse restore in isolation. Verify the directory, account bindings,
  replay records, receipts, attribution, emergency access and revocation state
  together before allowing traffic. Include the upload organizer's manual and
  provider-issued access paths when checking account status. A browser sign-in
  check alone does not cover them.
