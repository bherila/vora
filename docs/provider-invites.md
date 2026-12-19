# The identity provider's invite rules

Invitations are sent through the identity provider (external or embedded), but by default vora
decides who may send them. Administrators may always send them.
Anyone else needs invites left from a balance an administrator issued here (`invite_grants`).
`VORA_PROVIDER_INVITE_RULES=true` hands that decision to the provider's access list for this
application. Two things change:

| | Off | On |
|---|---|---|
| Who may invite | Administrators, and anyone with a balance here | Whoever the provider's access list allows to invite: its `invite` entries, deny wins. While the list sets no invite rules, it is as if this were off. |
| How many | Balances here (`invite_grants`) | Each person's allowance at the provider. Each invitation spends one, revoking it refunds it, and replacing your own invitation is free. |
| Issue invites (Admin → Users, Admin → Invites & signups) | Adds a grant here | Adds to the person's allowance at the provider. The expiry covers their whole allowance. "Issue to everyone" queues one change per person, about 30 a minute. |
| Invites left, shown in the admin pages and on Invites | From the grants here | From the provider |
| The invite tree (unless overridden) | Already recorded links | Also the provider's admissions: whoever invited each person the first time they were admitted. |
| Default invites for new accounts | None | The provider's default allowance for the application. |

## Sending an invitation

Open `/invitations` to invite someone by email, check status, resend or revoke a pending
invitation. Issuing a balance in the admin pages gives someone permission to invite others.
It does not send an invitation to a recipient. A site invitation also differs from a story
co-author invitation.

Both [authentication modes](auth-modes.md) use `ProviderInvitationService`. The provider
handles delivery, address verification and admission to the site's sign-in client. Embedding
the provider keeps that flow in place. Configure the invitation client and signing key in
either mode. Admission alone does not confer administrator privileges.

### Agent access

Choose **Invitation access only** on `/uploads/agent`. Revoke any current manual
connection first. Use the resulting 30-minute bearer in the trusted client's private
token field for [Code Mode](media/upload-agent.md#code-mode). This grant excludes
upload operations. Ordinary upload, OAuth and admin photo connections cannot use it.

Run `search` with `() => operations`. In `execute`, these operations are available:

- `() => vora.call("invite_permissions")` returns the current policy, permission and remaining balance. Null remaining means no quota.
- `() => vora.call("invite_history")` returns the sender's invitation IDs and statuses. An administrator sees the site's history. Recipient addresses and acceptance links stay private.
- `() => vora.call("invite_tree")` returns local account IDs and their inviter IDs for administrators. Both lists support pages of 50 by passing `next_after` as `after`.
- `() => vora.call("preview_invites", {action: "send", recipients: ["guest@example.test"]})` proposes up to 20 new invitations. For `resend` or `revoke`, supply pending invitation IDs as strings instead. New sends cannot replace an existing pending invitation through this flow.

Only share addresses with a trusted agent. Addresses supplied in programs may also be sent
to its model provider. Review the action and every recipient in your signed-in browser before
confirming. Reviews are single-use and last up to ten minutes, subject to the original grant.
Revocation and changes to administrator status prevent confirmation. Recheck **Invites**
after any interruption or partial result. Earlier sends may have succeeded. Do not
automatically retry a batch, and never send an acceptance link to an agent.

## Synchronizing the tree independently

Set `VORA_PROVIDER_INVITE_LINEAGE=true` and rebuild cached configuration to read first
admissions without changing who may invite or spending any balances. Run
`php artisan vora:sync-invite-lineage --from-start` to catch up. False disables both
the scheduled read and the sign-in read. When unset, this switch follows
`VORA_PROVIDER_INVITE_RULES` for compatibility. Turning sync off preserves existing links.

If the provider reports no active invite entries, both admin grant forms and the
Invites page continue using local grants. An unavailable authority check prevents
issuing a grant. Recheck failed or interrupted bulk transfers before retrying them.
A queued provider credit cannot silently become a local grant.

## The invite tree

Each account has at most one inviter, `users.invited_by_user_id`. It is set from the provider's
admission (`App\Services\Auth\InviteLineage`); accounts registered under the removed local
sign-in keep the inviter of the invite link they used. Only the first admission counts. An inviter, once set, is
never moved, and an edge that would close a cycle is refused. Admissions are read in two places,
and both are idempotent:

- at sign-in, the person's own;
- every five minutes, the whole feed onward from a cursor kept in the cache
  (`vora:sync-invite-lineage`; `--from-start` reads it again from the beginning).

Someone whose inviter has no account here yet is linked at their own next sign-in. A provider
outage never stops a sign-in.

## Switching it on (once)

This needs auth-manager and auth-laravel versions with invite rules, allowances, admissions and
application administration.

1. Set up email invitations first (`BHERILA_AUTH_INVITATION_KEY_ID`,
   `BHERILA_AUTH_INVITATION_PRIVATE_KEY_PATH`, and the provider's side in auth-manager's
   `docs/application-invitations.md`).
2. At the provider:
   - add this application to `AUTH_MANAGER_APPLICATION_ADMINISTRATION`;
   - make its access list active (`auth-manager:access-lists import <key>`, then `--apply`);
   - add the `invite` entries and the default allowance you want.
3. Deploy with `VORA_PROVIDER_INVITE_RULES` off. The migration adds `users.invited_by_user_id`,
   filled in from the invite links already redeemed.
4. Set `VORA_PROVIDER_INVITE_RULES=true` and rebuild the configuration cache.
5. Straight away, move the balances people have here. If this installation once ran the removed
   local sign-in, first run `php artisan vora:revoke-local-invite-links --apply`
   ([auth modes](auth-modes.md#local-sign-in-was-removed)) so the invites of unused links move too:
   `php artisan vora:move-invite-balances-to-provider --actor=<administrator id>` to preview, then
   the same with `--apply`. Each person's balance is added to their allowance at the provider,
   until the latest expiry of their grants (none if any grant never lapses). Their grants here are
   then spent. People not bound to the provider keep theirs here.
6. `php artisan vora:sync-invite-lineage --from-start` links everyone the provider admitted
   before.

To go back, turn it off. The balances moved to the provider are not moved back, so issue them
again here if needed. Inviters already linked stay linked.

## How invitations show their status

Every ten minutes, while any invitation here is pending, `vora:refresh-invitation-statuses`
asks the provider how up to 100 of them stand, least recently checked first. It asks as the
inviter, or as a bound administrator when the inviter can no longer act. An accepted or
revoked invitation is recorded as such, so the Invites page does not show an accepted
invitation as expired once its link's date passes. An invitation the provider no longer has
is closed. Invitations that lapsed more than 30 days ago are not asked about again. If the
provider cannot answer (unreachable, rate limited or misconfigured), the command fails and the next run
continues where it stopped.

## Restricting an inviter

Banning (including keeping content visible), disabling, deactivating or deleting
an account retires its outstanding invitations. This includes expired invitations
that could otherwise be resent. The provider confirms each revocation. An
invitation already consumed grants no further admission. Review that person's
access separately if necessary.

If the provider cannot confirm a revocation, the account action stops with a
retryable error. **Do not assume the restriction took effect.** Restore provider
connectivity or have an administrator revoke the pending invitations, then retry
the action. Revocations already completed at the provider remain effective even
if the local transaction rolls back. Provider deletion notices stay unacknowledged
until processing succeeds. Permanent deletion disables the account before storage
cleanup, so a partial cleanup leaves the account disabled while awaiting retry.

For accounts restricted before this change, review outstanding invitations at
the provider and revoke any still active. Check the provider's records even
when the local list shows an address as joined. A matching sign-in address
does not establish which link was used.
