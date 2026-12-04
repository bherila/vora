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
| Issue invites (Admin → Users, Admin → Invites) | Adds a grant here | Adds to the person's allowance at the provider. The expiry covers their whole allowance. "Issue to everyone" queues one change per person, about 30 a minute. |
| Invites left, shown in the admin pages and on Invites | From the grants here | From the provider |
| The invite tree | Inviters recorded here (invitations, and the invite links of the removed local sign-in) | Also the provider's admissions: whoever invited each person the first time they were admitted. |
| Default invites for new accounts | None: `default_new_user_invites` applied only to local registration, which was removed | The provider's default allowance for the application. |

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
