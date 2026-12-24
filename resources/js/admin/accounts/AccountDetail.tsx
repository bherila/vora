import type { ReactNode } from 'react';

import { ApproveAccount, blockedMessage, EventUploadReview } from '@/admin/AccountControls';
import type { AccountDialog } from '@/admin/accounts/AccountDialogs';
import { activeRestrictions, displayName, formatDate, identityLine, primaryStatus, storageLabel, userFlags } from '@/admin/accounts/status';
import type { AdminIdentity, AdminUser } from '@/admin/accounts/types';
import type { AccountActions } from '@/admin/accounts/useAccountActions';
import { AppealReview } from '@/admin/AppealReview';
import { HeldAppeals } from '@/admin/HeldAppeals';
import { Avatar } from '@/components/avatar';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { moduleEnabled } from '@/instance';

interface IdentityOwnershipProps {
  identity: AdminIdentity;
}

function IdentityOwnership({ identity }: IdentityOwnershipProps) {
  const mode = { provider: 'External provider sign-in', embedded: 'Embedded provider sign-in' }[identity.sign_in_mode];
  const binding = {
    local: 'Unbound account — no provider binding (break-glass sign-in link only)',
    configured_provider: 'Bound to the configured provider',
    other_provider: 'Bound to a different provider',
    incomplete: 'Incomplete provider binding',
  }[identity.binding];

  return <section aria-label="Sign-in ownership" className="space-y-2 rounded-lg border p-3 text-sm">
    <h3 className="font-medium">Sign-in ownership</h3>
    <p>{mode} · Configured provider: <code className="break-all">{identity.configured_provider}</code></p>
    <p>{binding}</p>
    {identity.provider !== null && <p>Binding provider: <code className="break-all">{identity.provider}</code></p>}
    {identity.subject !== null && <p>Provider subject: <code className="whitespace-pre-wrap break-all">{identity.subject}</code></p>}
    {(identity.binding === 'configured_provider' || identity.binding === 'other_provider') && <p className="text-muted-foreground">Email, password and passkeys belong to the identity provider. The local email lock does not govern provider email changes.</p>}
    {identity.binding === 'other_provider' && <p className="text-muted-foreground">Check this binding before directing the person to the configured provider.</p>}
    {identity.binding === 'incomplete' && <p className="text-muted-foreground">Check both provider and subject with the identity operator. This page cannot repair bindings.</p>}
    {identity.provider_account_url !== null && <p><a href={identity.provider_account_url} rel="noopener noreferrer" className="underline underline-offset-4">Provider self-service</a><span className="text-muted-foreground"> uses this browser’s provider session. Ask this person to open it in their own session.</span></p>}
    {identity.binding === 'configured_provider' && identity.provider_account_url === null && <p className="text-muted-foreground">The provider self-service link is unavailable. Check the configured provider connection.</p>}
  </section>;
}

interface ActionGroupProps {
  title: string;
  children: ReactNode;
  danger?: boolean;
}

function ActionGroup({ title, children, danger = false }: ActionGroupProps) {
  return (
    <section className={danger ? 'space-y-2 rounded-lg border border-destructive/40 p-3' : 'space-y-2'}>
      <h3 className={`text-xs font-semibold uppercase tracking-wide ${danger ? 'text-destructive' : 'text-muted-foreground'}`}>{title}</h3>
      <div className="flex flex-wrap gap-2">{children}</div>
    </section>
  );
}

interface CalloutProps {
  children: ReactNode;
}

function Callout({ children }: CalloutProps) {
  return <div className="space-y-2 rounded-lg border border-amber-500/30 bg-amber-500/10 p-3 text-sm">{children}</div>;
}

/** Admin lists narrowed to this account. Each links back here. */
function recordLinks(id: number): Array<{ label: string; href: string }> {
  return [
    { label: 'View Vora audit history', href: `/admin/audit-log?user_id=${id}` },
    { label: 'Reports about them', href: `/admin/reports?status=all&user_id=${id}` },
    { label: 'Reports they sent', href: `/admin/reports?status=all&reporter_id=${id}` },
    { label: 'Media', href: `/admin/media?status=all&user_id=${id}` },
    { label: 'Views and downloads', href: `/admin/media-stats?user_id=${id}` },
  ];
}

interface AccountDetailProps {
  user: AdminUser;
  libraryForAll: boolean;
  /** Something is loading or being saved, so no control may start another change. */
  busy: boolean;
  actions: AccountActions;
  onOpen: (dialog: AccountDialog, user: AdminUser) => void;
  /** The account came back changed from its appeal's review. */
  onAccount: (user: AdminUser) => void;
  onReviewed: () => void;
}

/** One account's state, and everything an admin can do about it. */
export function AccountDetail({ user, libraryForAll, busy, actions, onOpen, onAccount, onReviewed }: AccountDetailProps) {
  const status = primaryStatus(user);
  const restrictions = activeRestrictions(user);

  return (
    <>
      <div className="space-y-3 border-b p-4">
        <div className="flex items-center gap-3">
          <Avatar name={displayName(user)} src={null} sizeClassName="h-12 w-12" />
          <div className="min-w-0 flex-1">
            <h2 className="truncate text-lg font-semibold">{displayName(user)}</h2>
            <p className="truncate text-sm text-muted-foreground">{identityLine(user)}</p>
          </div>
          {!user.is_deleted && moduleEnabled('galleries') && (
            <a className="shrink-0 text-sm text-muted-foreground underline-offset-4 hover:underline" href={`/users/${user.id}`}>Profile</a>
          )}
        </div>
        <div className="flex flex-wrap gap-1.5">
          <Badge className={status.className}>{status.label}</Badge>
          {userFlags(user, libraryForAll).map((flag) => <Badge key={flag} variant="outline">{flag}</Badge>)}
        </div>
        <IdentityOwnership identity={user.identity} />
        <nav aria-label="Records for this account" className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
          {recordLinks(user.id).map((link) => <a key={link.href} className="underline underline-offset-4" href={link.href}>{link.label}</a>)}
        </nav>

        {user.is_deleted && (
          <Callout>
            <p>This account is deleted. Restore it, or purge it permanently below.</p>
            <Button size="sm" disabled={busy} onClick={() => void actions.restore(user)} data-test="admin-users-restore">Restore</Button>
          </Callout>
        )}
        {!user.is_deleted && !user.is_approved && (
          <Callout>
            <p>
              {blockedMessage(user.approval_blocker) ?? `Waiting for approval since ${formatDate(user.created_at)}.`}
              {user.referrer_display_name && ` Invited by ${user.referrer_display_name}.`}
            </p>
            <ApproveAccount busy={busy} blocker={blockedMessage(user.approval_blocker)} onChange={(change) => actions.change(user, change)} />
          </Callout>
        )}
        {!user.is_deleted && user.is_banned && (
          <Callout>
            <p><span className="font-medium">Suspension reason:</span> {user.ban_reason ?? 'No reason given.'}</p>
          </Callout>
        )}
        {!user.is_deleted && restrictions.map((restriction) => (
          <Callout key={restriction.id}>
            <p>
              <span className="font-medium">{restriction.label}:</span>{' '}
              {restriction.reason ?? 'No reason provided.'}
              {restriction.expires_at ? ` Expires ${new Date(restriction.expires_at).toLocaleString()}.` : ' No expiry.'}
            </p>
            <Button size="sm" variant="outline" disabled={busy} onClick={() => void actions.liftRestriction(user, restriction)}>
              Lift {restriction.label}
            </Button>
          </Callout>
        ))}
        {!user.is_deleted && (user.is_banned || restrictions.length > 0) && (
          <AppealReview
            key={user.id}
            account={user}
            busy={busy}
            onAccount={onAccount}
            onReviewed={onReviewed}
          />
        )}
        <HeldAppeals appeals={user.held_appeals} />
      </div>

      <dl className="grid grid-cols-[7.5rem_minmax(0,1fr)] gap-x-3 gap-y-2 border-b p-4 text-sm">
        <dt className="text-muted-foreground">Birth date</dt>
        <dd title={user.id_verified_at ? `Verified ${new Date(user.id_verified_at).toLocaleString()}` : undefined}>
          {user.birth_date ? `${user.birth_date} · ${user.birth_date_verified ? 'verified' : 'unverified'}` : '—'}
        </dd>
        <dt className="text-muted-foreground">Joined</dt>
        <dd>{formatDate(user.created_at)}</dd>
        <dt className="text-muted-foreground">Last login</dt>
        <dd>{user.last_login_at ? formatDate(user.last_login_at) : 'Never'}</dd>
        <dt className="text-muted-foreground">Invited by</dt>
        <dd>{user.referrer_display_name ?? '—'}</dd>
        <dt className="text-muted-foreground">Storage</dt>
        <dd>{storageLabel(user)}</dd>
        {moduleEnabled('library') && (
          <>
            <dt className="text-muted-foreground">Library</dt>
            <dd>{libraryForAll ? 'Library available to all attendees' : user.library_enabled ? 'Enabled' : 'Off'}</dd>
          </>
        )}
        <dt className="text-muted-foreground">Invites left</dt>
        <dd>{user.invite_balance}</dd>
      </dl>

      <div className="space-y-4 p-4">
        {/* Normal controls 404 for soft-deleted users (routes aren't trashed-aware); only Restore/Purge apply. */}
        {!user.is_deleted && (
          <>
            <ActionGroup title="Vora application access">
              <p className="basis-full text-sm text-muted-foreground">These controls govern Vora access. Provider credentials and provider administrator roles are managed separately.</p>
              <Button size="sm" variant="outline" disabled={busy} onClick={() => onOpen('restriction', user)} data-test="admin-users-restrict">Restrict…</Button>
              <Button size="sm" variant="outline" disabled={busy} onClick={() => void actions.toggleDisabled(user)} data-test="admin-users-toggle-disabled">
                {user.is_disabled ? 'Enable Vora account' : 'Disable Vora account'}
              </Button>
              <Button size="sm" variant="outline" disabled={busy} onClick={() => void actions.toggleAdmin(user)} data-test="admin-users-toggle-admin">
                {user.is_admin ? 'Remove Vora admin' : 'Make Vora admin'}
              </Button>
            </ActionGroup>

            <ActionGroup title="Vora profile & age">
              <Button size="sm" variant="outline" disabled={busy} onClick={() => void actions.toggleIdVerification(user)} data-test="admin-users-toggle-id-verified">
                {user.id_verified ? 'Clear ID/age verification' : 'Verify ID/age'}
              </Button>
              <Button size="sm" variant="outline" disabled={busy} onClick={() => onOpen('birthDate', user)} data-test="admin-users-edit-birth-date">Edit birth date</Button>
              <Button size="sm" variant="outline" disabled={busy} onClick={() => void actions.toggleNameLock(user)} data-test="admin-users-toggle-name-lock">
                {user.name_locked ? 'Unlock real name' : 'Lock real name'}
              </Button>
            </ActionGroup>

            <ActionGroup title="Storage">
              <Button size="sm" variant="outline" disabled={busy} onClick={() => onOpen('storage', user)}>Set storage limit</Button>
              {!libraryForAll && moduleEnabled('library') && (
                <Button size="sm" variant="outline" disabled={busy} onClick={() => void actions.toggleLibrary(user)}>
                  {user.library_enabled ? 'Disable Library storage' : 'Enable Library storage'}
                </Button>
              )}
            </ActionGroup>

            <ActionGroup title="Upload review">
              <Button size="sm" variant="outline" disabled={busy} onClick={() => void actions.toggleUploadApproval(user)}>
                {user.uploads_auto_approved ? 'Require upload review' : 'Skip upload review'}
              </Button>
              <p className="basis-full text-xs text-muted-foreground">
                Covers this account&apos;s profile pictures, profile uploads and Library uploads{moduleEnabled('events') ? ', not Event uploads' : ''}. Needs a verified email. Applies when future uploads finish; already approved items stay approved if you remove it.
              </p>
            </ActionGroup>

            {moduleEnabled('events') && (
              <ActionGroup title="Event uploads">
                <EventUploadReview busy={busy} name={displayName(user)} exempt={user.event_uploads_auto_approved} onChange={(change) => actions.change(user, change)} />
              </ActionGroup>
            )}

            {moduleEnabled('galleries') && (
              <ActionGroup title="Public share links">
                <Button size="sm" variant="outline" disabled={busy} onClick={() => void actions.toggleShareLinks(user)} data-test="admin-users-toggle-share-links">
                  {user.share_links_enabled ? 'Turn off public share links' : 'Turn on public share links'}
                </Button>
                <p className="basis-full text-xs text-muted-foreground">
                  Lets this account make expiring, read-only links to one photo or video that anyone can open without signing in: its own media, or other media shared with Everyone. Turning this off stops its existing links working.
                </p>
              </ActionGroup>
            )}

            <ActionGroup title="Invites">
              <Button size="sm" variant="outline" disabled={busy} onClick={() => onOpen('invites', user)} data-test="admin-users-issue-invites">Issue invites</Button>
              <Button size="sm" variant="outline" disabled={busy} onClick={() => void actions.toggleTrustedInviter(user)} data-test="admin-users-toggle-trusted">
                {user.trusted_inviter ? 'Untrust inviter' : 'Trust inviter'}
              </Button>
              <Button size="sm" variant="outline" disabled={busy} onClick={() => void actions.toggleCanReceiveInvites(user)} data-test="admin-users-toggle-can-receive">
                {user.can_receive_invites ? 'Block invites' : 'Allow invites'}
              </Button>
            </ActionGroup>
          </>
        )}

        <ActionGroup title="Danger zone" danger>
          {!user.is_deleted && (
            <>
              <Button
                size="sm"
                variant={user.is_banned ? 'outline' : 'destructive'}
                disabled={busy}
                onClick={() => (user.is_banned ? void actions.unban(user) : onOpen('ban', user))}
                data-test="admin-users-ban"
              >
                {user.is_banned ? 'Lift suspension' : 'Suspend…'}
              </Button>
              <Button
                size="sm"
                variant="outline"
                disabled={busy}
                onClick={() => (user.is_on_legal_hold ? void actions.releaseLegalHold(user) : onOpen('legalHold', user))}
                data-test="admin-users-legal-hold"
              >
                {user.is_on_legal_hold ? 'Lift legal hold' : 'Legal hold…'}
              </Button>
            </>
          )}
          <Button size="sm" variant="destructive" disabled={busy} onClick={() => onOpen('delete', user)} data-test="admin-users-delete">
            {user.is_deleted ? 'Purge…' : 'Delete…'}
          </Button>
        </ActionGroup>
      </div>
    </>
  );
}
