# The identity provider's invite rules

Invitations are sent through the identity provider (external or embedded), but by default vora
decides who may send them. Administrators may always send them.
Anyone else needs invites left from a balance an administrator issued here (`invite_grants`).
`VORA_PROVIDER_INVITE_RULES=true` hands that decision to the provider's access list for this
application. The table assumes active provider invite rules in the On column.

| | Off | On |
|---|---|---|
| Who may invite | Administrators, and anyone with a balance here | Whoever the provider's access list allows to invite: its `invite` entries, deny wins. While the list sets no invite rules, it is as if this were off. |
| How many | Balances here (`invite_grants`) | Each person's allowance at the provider. Each invitation spends one, revoking it refunds it, and replacing your own invitation is free. |
| Issue invites (Admin → Users, Admin → Invites & signups) | Adds a grant here | Adds to the person's allowance at the provider. The expiry covers their whole allowance. "Issue to all users" queues one change per person, about 30 a minute. |
| Invites left, shown in the admin pages and on Invites | From the grants here | From the provider |
| The invite tree (unless overridden) | Already recorded links | Also the provider's admissions: whoever invited each person the first time they were admitted. |
| Default invites for new accounts | None | The provider's default allowance for the application. |

"Issue to all users" first asks for confirmation, naming how many invites each person gets, how
many people that is, and how the expiry applies. It reaches everyone who may receive invites and
is not deactivated, disabled or banned; under the provider's rules, only those who have signed in
through it. Each administrator can use it 3 times an hour (`admin-invites-issue-all`), and can
issue to one person 20 times a minute (`admin-user-invites`).

## Sending an invitation

Open `/invitations` to invite someone by email, check status, resend or revoke a pending
invitation. Issuing a balance in the admin pages gives someone permission to invite others.
It does not send an invitation to a recipient. A site invitation also differs from a story
co-author invitation.

Both [authentication modes](auth-modes.md) use `ProviderInvitationService`. The provider
handles delivery, address verification and admission to the site's sign-in client. Embedding
the provider keeps that flow in place. Configure the invitation client and signing key in
either mode. Admission alone does not confer administrator privileges: the provider only lets the
person in. An administrator can add the right to the invitation here, as described next.

### Inviting an administrator

An administrator can tick **Make this person an administrator** when sending an email invitation.
On a pending invitation, including one sent before this existed or by someone else,
**Make administrator** and **Don’t make administrator** change it without sending another email or
changing the link. The list marks these invitations **Will be an administrator**. The person has the
right from their first visit.

vora keeps the choice on its own invitation record and asks nothing of the provider's roles, so
delegated access is not needed. It does need a provider that reports who accepted an invitation
(`accepted_by`). With an older one the person joins without the right, and
gets it from the scheduled check once the provider is updated, for as long as that check still asks
about the invitation (see [below](#how-invitations-show-their-status)), or at their next sign-in.

- **Who may choose.** Only an administrator who could change the role under **Admin → Users**. A
  request with the choice from anyone else is refused, not sent without it. Whoever last turned it on
  must still be such an administrator when the person joins. Otherwise the person joins without the right.
- **Who gets it.** The account whose provider subject the provider says accepted that exact
  invitation. The email address only decides which invitations to ask about at sign-in. Someone who
  signs in with the invited address without having accepted the invitation gets nothing.
- **Once.** The choice is acted on one time. Removing the role later is final, and nothing gives it
  back. A disabled, suspended, deactivated, deleted or unapproved account does not get it, then or
  after the restriction is lifted.
- **When it ends.** A revoked, replaced or closed invitation drops the choice. Inviting the
  same address again starts without it, whoever sends the new invitation. Sending an invitation again keeps it.
- **After acceptance** the choice can no longer change, on or off. Use **Admin → Users** once the person
  has joined.
- **Where it can't be made.** Invite links and agent connections cannot ask for it.

Turning the choice on or off is recorded as `invitation_admin_changed`. Giving the right is recorded as
`application_admin_changed`, like a change made by hand, naming the administrator who chose it.
Joining without it is recorded as `invitation_admin_declined`. If the account of the administrator who
chose it has been purged, the choice went with it: the person joins without the right and nothing is recorded.

If the provider cannot be reached at sign-in, the person still gets in. The scheduled check asks again
every ten minutes and gives them the right once the provider answers. More than 30 days after the
invitation expired it no longer asks, and their next sign-in does.

### Invite links

While the provider's invite rules are on and in force, `/invitations` also offers **Make a link**,
for someone to send themselves. Anyone who has the link can join, one person per link, with
whichever email address they prove. To invite one address only, email it.

The provider owns the link: it decides who may make one, spends one invite, sets the expiry, gives
the invite back when the link is cancelled (or expires unused, where that is turned on), and
admits whoever uses it. vora keeps the link encrypted in `invite_links` so the person who made it
can copy it again, and deletes it from there once it is used, cancelled or expired.

`/join/{code}` is the page a link opens. It shows the display name of whoever made it to anyone
with the link, and leads to the provider, which checks everything again. Opening it changes
nothing, so link previews in message apps do not use a link up. It is not cached or indexed, and
sends no referrer.

Only the person who made a link sees its address; administrators see that it exists and can cancel
it. An agent connection never sees links. The provider and auth-laravel releases need personal
invite links; with an older provider, **Make a link** reports that invitations are unavailable.

To invite everyone to one Event with a single link, use the Event's
[guest link](event-instances.md#guest-links) instead.

### Group links

An eligible site administrator can open **Invites → Group links**, give the group
an optional name, choose 1–500 people and set a lifetime of 1–90 days (default 30).
Copy the address immediately. Anyone with it can join the site, so share it only
with the intended group. The address is shown once. It grants neither administrator
rights nor access to a restricted Event.

Each place reserves one personal invite when the link is created. The provider checks
the entire balance before issuing it. Administrators can see how many people joined
and cancel a link. Unused spots return to the sender's active balance at cancellation
or during the scheduled expiry sweep. People who already joined keep their access.

The provider must support reserved codes, active invite rules and delegated code
administration. Group links default on for a separate provider. Set
`VORA_PROVIDER_GROUP_LINKS=false` before deploying against an older one.
The bundled provider supports [reserved group links](https://github.com/bherila/auth-manager/blob/v0.1.62/docs/application-invitations.md#reserved-group-links).
Embedded sites still default to off. Set `VORA_PROVIDER_GROUP_LINKS=true` only
after the provider migration and invitation permissions are in place.
The browser loads the list on demand. The agent API has no group link access.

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

The site allows 20 invitation actions per minute across individual and batch requests.
Each confirmed recipient counts separately. Only share addresses with a trusted agent. Addresses supplied in programs may also be sent
to its model provider. Review the action and every recipient in your signed-in browser before
confirming. Reviews are single-use and last up to ten minutes, subject to the original grant.
Revocation and changes to administrator status prevent confirmation. Recheck **Invites**
after any interruption or partial result. Earlier sends may have succeeded. Do not
automatically retry a batch, and never send an acceptance link to an agent.

### Embedded provider reports

A **provider administrator** can separately connect a client for ten minutes from
**Applications → Who may invite** after recent authentication. This grants read-only
access to one application's provider reports, including member names and relationships.
Use the endpoint shown there (`POST /auth/api/mcp/invitations` for the default mount).
Site administrator access and site invitation tokens do not authorize these reports.
Use the site connection above for proposals. Only a signed-in person can confirm them.

The provider release includes its own report runner. PHP workers need `proc_open` and
Node 24 on PATH. If needed, set `AUTH_MANAGER_INVITATION_NODE` to the absolute Node
executable and rebuild cached configuration. Creating a report connection checks the
worker runtime. Verify `search` with `() => operations`, then revoke the connection.
See the [provider report guide](https://github.com/bherila/auth-manager/blob/v0.1.62/docs/invitation-agent.md).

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
application administration. Pause invitation changes and drain outstanding grant jobs.
Save both sets of balances, their expiry dates, the provider rules and configuration.
Record administrators with unlimited access separately. A finite allowance could cap
their access. Review the preview carefully, as the move command includes administrators
with unused grants and combines mixed expiries into the latest expiry.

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

Check each resulting allowance, the effective permissions of an administrator and
a member, and pending invitation counts before resuming. If interrupted, compare the
provider and local balances first. A credit may have succeeded before a local write failed.
Do not repeat an additive transfer without reconciling it.

To roll back while changes are paused, restore provider invite rules and allowances
and restore corresponding local grants, accounting for any intervening use. Restore the
original flags and rebuild cached configuration. Restart long-running workers. Turning
off the host switch alone does not restore balances or disable provider enforcement.
Already linked inviters stay linked.

## How invitations show their status

Every ten minutes, while any invitation here is pending, `vora:refresh-invitation-statuses`
asks the provider how up to 100 of them stand, least recently checked first. It asks as the
inviter, or as a bound administrator when the inviter can no longer act. An accepted or
revoked invitation is recorded as such, so the Invites page does not show an accepted
invitation as expired once its link's date passes. An invitation the provider no longer has
is closed. An accepted invitation whose administrator choice has not been acted on yet is still asked
about. The same run asks about the active invite links of up to 100 people; opening Invites
also refreshes your own. Invitations that lapsed more than 30 days ago are not asked about again. If the
provider cannot answer (unreachable, rate limited or misconfigured), the command fails and the next run
continues where it stopped.

## Restricting an inviter

Banning (including keeping content visible), disabling, deactivating or deleting
an account retires its outstanding invitations and cancels its invite links. This includes expired invitations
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
