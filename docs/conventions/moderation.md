# Moderation and account states

## Publish immediately, moderate retroactively

Short-form user content — posts and comments — **publishes immediately** and is
moderated reactively. There is no pre-publication queue for them. A feed that
only fills after admin review is dead on arrival, so the trade is deliberate:
publish fast, take down fast.

Media and stories are different: they gate on review before they can be attached,
announced, or played. See `docs/media/moderation-and-privacy.md`.

The shared plumbing is the `Moderatable` trait (`moderation_status`,
`moderated_by_user_id`, `moderated_at`, `moderation_notes`). Content authored by
the viewer is visible to that viewer in **any** review state — an author can
always see that their own item was rejected. Everyone else sees approved content
only.

## Removal paths are distinct and must stay distinct

There is more than one way for a contribution to stop being visible, and
collapsing them loses information the product depends on:

| Path | In-thread result | Author's own view |
| --- | --- | --- |
| **Author deletion** | Tombstone if it has visible replies; removed outright if a leaf | Gone |
| **Owner removal** (post owner moderating their own discussion) | Tombstone, actor recorded | **Still listed** — the author is not silently erased |
| **Admin rejection** | Hidden outright; orphaned replies hidden with it | Still visible to the author, marked rejected |

Admin rejection deliberately produces **no tombstone**. A tombstone advertises
that moderation occurred, which is exactly what an admin takedown should not do.

One user's deletion must never delete another user's content. Replies are never
silently promoted when their parent goes away — either the parent leaves a
tombstone to hold the context, or the replies are hidden with it.

Internal retention for abuse reports, moderation, or legal/audit purposes is
separate from the user-facing deletion contract. "Deleted" to a user means "no
longer visible in the discussion."

## Account states

These are independent levers, not a ladder:

| State | Column(s) | Effect |
| --- | --- | --- |
| Deactivated | self-service | User-initiated; reversible via `account.reactivate` |
| Disabled | `is_disabled` | Admin kill switch; `EnsureApproved` rejects outright |
| Banned | `banned_at`, `ban_reason`, `banned_by_user_id` | Stays logged in; `EnsureNotBanned` gates to the ban notice, appeal, deactivate, delete |
| Ban hides content | `ban_hides_content` | Optional. Off = memorialized, on = content hidden |
| Legal hold | `legal_hold_at` | Admin-only. Blocks account **deletion** regardless of ban |
| Scoped restriction | `user_restrictions` | Per-capability, does not remove the account |

Admin pages call a ban a **suspension** (Suspend…, Lift suspension), as reports
do. The routes, columns, events and code keep the `ban` name.

`User::active()` and `User::scopeActive()` encode the composite "is this account
currently presentable" rule. Query through them rather than re-deriving the
condition, or a new surface becomes a bypass for a state the per-record policies
would reject.

## Scoped restrictions

`App\Enums\RestrictionCapability` withdraws one capability without removing the
account: `media.upload`, `media.view`, `comment.create`. Rules that hold for all
of them:

- **Historical, never destructive.** Lifting sets `lifted_at` /
  `lifted_by_user_id`; rows are not deleted. Expiry is evaluated on read
  (`UserRestriction::scopeActive`) — there is no scheduler on shared hosting.
- **Enforce at every layer independently.** `media.view` filters the query
  *and* gates the asset and HLS routes. Query-layer filtering alone is bypassed
  by requesting the object URL directly.
- **A restriction never touches the user's own content.** Their media stays
  visible to them and stays in their export.
- Go through `RestrictionGate`, which memoizes per user per request.

Restrictions are transparent to their subject — see below.

## Self-service data access survives every state

A user must be able to reach, export, and delete their own data in **every**
account state, including banned and restricted. This is a standing commitment,
not a per-feature decision.

Concretely, these must stay reachable:

- `/api/account/export`
- the user's own activity listing
- author-scoped deletion of their own posts and comments

Legal hold blocks account *deletion*. It must never block data *download*.

When adding a gate — middleware, policy, capability check — verify it does not
catch these paths. `EnsureNotBanned` maintains explicit route-name and
path-prefix allowlists for exactly this reason.

## Admin sanctions are transparent to their subject

Unlike blocking, an admin sanction has no counterparty to protect. The restricted
or banned user is told what applies to them, why if a reason was given, when it
expires if it does, and how to appeal.

Do not apply the deny-versus-hide asymmetry from
[privacy-and-visibility.md](privacy-and-visibility.md#blocking-is-asymmetric-by-design)
to admin action. A user who cannot see why an action fails cannot appeal it.

The reason shown to them is its own field, written for them. An admin's note
for the record never becomes it. On a report, **Note for the record** stays with
the report (and with a legal hold), and **Reason shown to the person** is the only
text that reaches `ban_reason`. Bans and legal holds from the Users page and from
a report both go through `App\Services\Moderation\AccountModeration`.

### Appeals

A ban and any scoped restrictions share one appeal per account
(`ban_appeal_message`, `ban_appeal_at`), sent from the ban notice or
`/account/restrictions`. It waits under **Appeals** in the admin work queue until
an admin does one of two things in Users:

- **Lifts the sanction.** The appeal is cleared with the ban, or with the last
  restriction. While another sanction is left, the appeal still waits.
- **Marks it reviewed and keeps the sanction**, with an optional note. The person
  sees on their notice that it was reviewed, when, and that the sanction stays.
  They never see the note or who reviewed it.

Rules for code that touches an appeal:

- Every write goes through `AccountModeration`, under the account's row lock.
- A review names the exact appeal the admin read (`User::appealVersion()`). If the
  person has sent another one since, the review is refused with 409 and the page
  shows the new one.
- A new appeal always waits again, and the old review and its note go with the
  message they answered. So does a finished appeal when a new sanction starts.
- The review and its note stay with the message through a legal hold and while a
  deleted account can still be restored, and go when the account is purged.
- On an account under legal hold, an appeal that is cleared or replaced is first
  copied, with its review and note, to `held_appeals`. Admins see it in Users under
  **Kept for the legal hold**. The person does not, and is told nothing about the
  hold. The copies go when the hold is lifted or the account is purged. Appeals
  cleared before the hold was placed cannot be brought back.

## Acting on a report

Every action except Dismiss asks first and lists what it does:

| Action | Reported item | Other open reports on it | Account |
| --- | --- | --- | --- |
| Dismiss | stays | stay open | unchanged |
| Remove content | removed | resolved | unchanged |
| Remove content and suspend | removed | resolved | banned, all content hidden |
| Remove content and place legal hold | removed | resolved | cannot be deleted; not banned |

A reported profile or message has no content row to remove, so only the account
actions apply to it.

## The admin work queue

`/admin` lists what waits for an administrator. Every admin page extends
`layouts.admin`, which puts the list of admin pages beside it, or in a menu bar
on phones and tablets, with each queue's count at its page.
`App\Services\Admin\AdminWorkQueue` counts the queues once per page, and the
**Admin** link shows their total. If counting fails, `/admin` offers a retry and
the numbers are left out.

- A row's count is exactly what its link lists. Add a row only for something an
  administrator's decision clears, with a link to a list of just those items.
- An account waiting for approval that also sent an appeal is under accounts
  awaiting approval only, until it is approved.
- Nothing is in two rows, so the total counts each item once. Event uploads
  awaiting review have their own row and are left out of Media. While Events is
  off they are counted under Media.
- A feature that is off has no row and no menu link
  (`App\Services\Admin\AdminMenu`).
- Post comments publish approved, so none wait. Duplicate clusters, photo
  borders and deleted content have no "reviewed" state to clear.

## Admin activity is recorded

Changes an administrator makes to someone's account or to the site write a row
to the auth audit table through `App\Services\Admin\AdminActivityLog`, shown
on Admin → Sign-in & admin activity (`/admin/audit-log`). Each row names the
administrator, the account acted on when there is one, and a few details.

- Recorded: approvals, account setting changes (each value before and after),
  suspensions and their lifting, appeals reviewed with
  the sanction kept, legal holds, restrictions, invites given to
  one person or to everyone (a count, not the names), permanent account deletions, restored accounts, refused sign-ins
  allowed again, Event access and hosts (also when a host changes their guest list), report actions, deleted content restored or
  permanently deleted, page edits, default pages added, the app icon and short
  name, and the default storage limit. Administrator role changes and site features already
  had their own records and keep them.
- Not recorded as text: anything an administrator typed (ban reasons, notes,
  page bodies) and a person's birth date. Details hold identifiers, setting
  names and their values, and the page shows them through an allowlist
  (`resources/js/admin/admin-activity.tsx`).
- The record of a permanent deletion keeps only the account number, not its email, and is
  written in the transaction that deletes the account. Earlier sign-in and admin rows about
  the person stay without their account link, email, network address, browser and session. An
  administrator's own network details stay on what they did to the account.
- Where the change is a database write, the row is written in the same
  transaction, so a change that cannot be recorded is not made. Invites given
  to everyone at the identity provider are queued, which cannot be undone, so
  that row is written before anything is queued.
- An action that changes nothing (lifting a suspension that is not there,
  adding default pages that all exist) writes no row.

## How long logs are kept

Each limit is a number of days in `.env`. Blank, `0` or anything else that is not a whole
number keeps the records.

| Records | Setting | Default | Pruned by |
|---|---|---|---|
| Sign-in and admin activity (`auth_audit_log`) | `BHERILA_AUTH_AUDIT_RETENTION_DAYS` | 365 | `bherila-auth:prune-audit-log` |
| The embedded provider's own sign-in and admin activity (`auth_manager_audit_log`) | `BHERILA_AUTH_AUDIT_RETENTION_DAYS` | 365 | `auth-manager:prune-audit-log` |
| Email, network address, browser and session on that activity | `BHERILA_AUTH_AUDIT_ANONYMIZE_AFTER_DAYS` | 90 | `bherila-auth:anonymize-audit-log` |
| Privacy, block and follow request history | `ACCOUNT_HISTORY_RETENTION_DAYS` | 365 | `accounts:prune-logs` |
| Network address and browser on a privacy change | `ACCOUNT_HISTORY_NETWORK_RETENTION_DAYS` | 90 | `accounts:prune-logs` |
| Who viewed, played or downloaded media | `MEDIA_ACCESS_LOG_RETENTION_DAYS` | 90 | `media:prune-access-logs` |
| Playback security trail | `MEDIA_PLAYBACK_AUDIT_RETENTION_DAYS` | 90 | `media:prune-access-logs` |

- Every command runs daily.
- Records naming an account under a legal hold are kept. Sign-in and admin activity cannot
  yet be split by account, so a hold on any account pauses its commands for everyone, the
  embedded provider's included.
  The commands check again when they start, even when run manually. They use the same
  database lock as placing or lifting a hold. If cleanup starts first, the hold waits
  for it to finish. Once the hold commits, no such command can change records until
  all holds are released.
  The other two commands take the same lock for each batch of records, so a hold waits for
  one batch and then protects the rest of that account's records.
- A permanent deletion clears these details from the person's sign-in and admin activity,
  privacy changes and playback records at once.
- Site feature changes (`site_feature_changes`) are kept: they are the record of how the
  site was configured.

## See also

- [Privacy and visibility](privacy-and-visibility.md)
- `docs/media/moderation-and-privacy.md`
