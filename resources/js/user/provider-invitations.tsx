import { type FormEvent, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { READING_PAGE_WIDTH } from '@/components/page-width';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { formatLocale, t } from '@/lib/i18n';

export type InvitationStatus = 'pending' | 'expired' | 'revoked' | 'superseded' | 'accepted' | 'closed';

/** Whether whoever accepts becomes an administrator: chosen, then given or not once they join. */
export type AdminRight = 'requested' | 'granted' | 'declined';

export interface InvitationRow {
  id: number;
  email: string;
  status: InvitationStatus;
  email_sent: boolean;
  expires_at: string;
  created_at: string | null;
  invited_by: string | null;
  /** Only shown to administrators. */
  admin_right: AdminRight | null;
}

export type LinkStatus = 'active' | 'used' | 'revoked' | 'expired';

export interface InviteLinkRow {
  id: number;
  status: LinkStatus;
  /** Only for the person who made the link, while it works. */
  url: string | null;
  expires_at: string;
  created_at: string | null;
  invited_by: string | null;
}

export interface InvitationsData {
  is_admin: boolean;
  /** Whether to offer making the invited person an administrator. */
  can_grant_admin: boolean;
  /** Null: no limit. */
  balance: number | null;
  can_invite: boolean;
  /** Whether people here can invite with a link they share themselves. */
  links_available: boolean;
  group_links_available: boolean;
  links: InviteLinkRow[];
  invitations: InvitationRow[];
}

/** The link just issued: shown once, to the person who asked, and never stored. */
interface IssuedLink {
  email: string;
  link: string;
  emailSent: boolean;
}

function formatDate(value: string | null): string {
  if (!value) {
    return '—';
  }
  return new Date(value).toLocaleDateString(formatLocale(), { year: 'numeric', month: 'short', day: 'numeric' });
}

function statusBadge(status: InvitationStatus) {
  switch (status) {
    case 'pending':
      return <Badge>{t('Sent')}</Badge>;
    case 'accepted':
      return <Badge variant="secondary">{t('Joined')}</Badge>;
    case 'expired':
      return <Badge variant="outline">{t('Expired')}</Badge>;
    case 'revoked':
      return <Badge variant="outline">{t('Revoked')}</Badge>;
    case 'superseded':
      return <Badge variant="outline">{t('Replaced')}</Badge>;
    default:
      return <Badge variant="outline">{t('Closed')}</Badge>;
  }
}

function adminRightBadge(right: AdminRight) {
  switch (right) {
    case 'requested':
      return <Badge>{t('Will be an administrator')}</Badge>;
    case 'granted':
      return <Badge variant="secondary">{t('Administrator')}</Badge>;
    default:
      return <Badge variant="outline">{t('Not made an administrator')}</Badge>;
  }
}

function linkStatusBadge(status: LinkStatus) {
  switch (status) {
    case 'active':
      return <Badge>{t('Not used yet')}</Badge>;
    case 'used':
      return <Badge variant="secondary">{t('Joined')}</Badge>;
    case 'expired':
      return <Badge variant="outline">{t('Expired')}</Badge>;
    default:
      return <Badge variant="outline">{t('Cancelled')}</Badge>;
  }
}

function errorMessage(err: unknown, fallback: string): string {
  return typeof err === 'string' && err !== '' ? err : fallback;
}

interface GroupLink {
  id: number;
  label: string;
  uses: number;
  max_uses: number;
  expires_at: string;
  status: 'active' | 'expired' | 'revoked' | 'used_up';
}

const groupsApi = '/api/admin/group-invite-links';

function GroupLinks({ balance, canInvite, refresh, copy }: {
  balance: number | null;
  canInvite: boolean;
  refresh: () => Promise<void>;
  copy: (value: string) => Promise<void>;
}) {
  const limit = Math.min(balance ?? 500, 500);
  const [open, setOpen] = useState(false);
  const [links, setLinks] = useState<GroupLink[] | null>(null);
  const [issued, setIssued] = useState<{ id: number; url: string } | null>(null);
  const [cancel, setCancel] = useState<number | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [label, setLabel] = useState('');
  const [places, setPlaces] = useState(String(Math.min(10, Math.max(limit, 1))));
  const [days, setDays] = useState('30');

  const toggle = async () => {
    setOpen(!open);
    if (open) {
      setCancel(null);
      return;
    }
    setError('');
    setBusy(true);
    try {
      const result = await fetchWrapper.get(groupsApi);
      if (!result.success) throw result.message;
      const rows = result.data.links as GroupLink[];
      setLinks(rows);
      setIssued((prev) => rows.some((row) => row.id === prev?.id && row.status === 'active') ? prev : null);
    } catch (err) {
      setError(errorMessage(err, t('Could not load group links.')));
    } finally {
      setBusy(false);
    }
  };

  const submit = async (id?: number) => {
    if (busy) return;
    setError('');
    setBusy(true);
    try {
      const result = id === undefined
        ? await fetchWrapper.post(groupsApi, { label: label.trim(), max_uses: Number(places), expires_in_days: Number(days) })
        : await fetchWrapper.post(groupsApi + '/' + id + '/revoke', {});
      if (!result.success) throw result.message;
      const row = result.data.link as GroupLink;
      setLinks((current) => [row, ...(current ?? []).filter((item) => item.id !== row.id)]);
      setCancel(null);
      if (id === undefined) {
        setIssued({ id: row.id, url: result.data.url });
        setLabel('');
      } else {
        setIssued((prev) => prev?.id === id ? null : prev);
      }
    } catch (err) {
      setError(errorMessage(err, id === undefined ? t('Could not create the group link.') : t('Could not cancel the link.')));
    } finally {
      await refresh().catch(() => undefined);
      setBusy(false);
    }
  };

  return (
    <section className="space-y-3 rounded-md border p-4 text-sm">
      <Button type="button" variant="outline" aria-expanded={open} disabled={busy} onClick={() => void toggle()}>
        {t('Group links')}
      </Button>
      {open && (
        <>
          <p className="text-muted-foreground">{t('Anyone with the link can join this site. Each spot reserves one invite. Unused spots return to an active balance on cancellation or expiry.')}</p>
          {error && <p role="alert" className="text-destructive">{error}</p>}
          {busy && <p role="status">{t('Loading…')}</p>}
          {links !== null && (
            <form className="grid gap-3 sm:grid-cols-2" onSubmit={(event) => { event.preventDefault(); void submit(); }}>
              <div className="space-y-2 sm:col-span-2">
                <Label htmlFor="group-name">{t('Group name (optional)')}</Label>
                <Input id="group-name" value={label} maxLength={80} onChange={(e) => setLabel(e.target.value)} />
              </div>
              <div className="space-y-2">
                <Label htmlFor="group-places">{t('Number of people')}</Label>
                <Input id="group-places" type="number" required min={1} max={Math.max(1, limit)} value={places} onChange={(e) => setPlaces(e.target.value)} />
              </div>
              <div className="space-y-2">
                <Label htmlFor="group-days">{t('Expires in days')}</Label>
                <Input id="group-days" type="number" required min={1} max={90} value={days} onChange={(e) => setDays(e.target.value)} />
              </div>
              {Number(places) > limit && <p className="sm:col-span-2">{t('You need one available invite per person.')}</p>}
              <Button type="submit" className="justify-self-start" disabled={busy || !canInvite || Number(places) > limit}>{t('Create group link')}</Button>
            </form>
          )}
          {issued && (
            <div className="space-y-2 rounded-md bg-muted p-3">
              <p role="status">{t('Copy this link now. It will not be shown again.')}</p>
              <div className="flex gap-2">
                <Input readOnly value={issued.url} aria-label={t('Group link')} className="font-mono text-xs" onFocus={(event) => event.target.select()} />
                <Button type="button" variant="outline" onClick={() => void copy(issued.url)}>{t('Copy link')}</Button>
              </div>
            </div>
          )}
          <ul className="divide-y">
            {links?.map((row) => (
              <li key={row.id} className="flex flex-wrap items-center justify-between gap-3 py-3">
                <div className="min-w-0 space-y-1">
                  <p className="wrap-anywhere font-medium">{row.label}</p>
                  <p>{t(':used of :total joined', { used: row.uses, total: row.max_uses })}</p>
                  <p className="text-muted-foreground">
                    {row.status === 'active' ? t('Works until :expires_at', { expires_at: formatDate(row.expires_at) })
                      : row.status === 'expired' ? t('Expired') : row.status === 'revoked' ? t('Cancelled') : t('Full')}
                  </p>
                </div>
                {row.status === 'active' && (cancel === row.id ? (
                  <div className="flex flex-wrap gap-2">
                    <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => setCancel(null)}>{t('Keep link')}</Button>
                    <Button type="button" size="sm" variant="destructive" disabled={busy} onClick={() => void submit(row.id)}>{t('Confirm cancellation')}</Button>
                  </div>
                ) : (
                  <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => setCancel(row.id)}>{t('Cancel link')}</Button>
                ))}
              </li>
            ))}
          </ul>
        </>
      )}
    </section>
  );
}

interface ProviderInvitationsPageProps {
  initial: InvitationsData | null;
}

export function ProviderInvitationsPage({ initial }: ProviderInvitationsPageProps) {
  const [data, setData] = useState<InvitationsData | null>(initial);
  const [email, setEmail] = useState('');
  const [grantsAdmin, setGrantsAdmin] = useState(false);
  const [issued, setIssued] = useState<IssuedLink | null>(null);
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const load = async () => {
    const response = await fetchWrapper.get('/api/invitations');
    if (response.success) {
      setData(response.data as InvitationsData);
    }
  };

  const run = async (request: () => Promise<{ success: boolean; message?: string; data?: { link?: string | InviteLinkRow; invitation?: InvitationRow } }>, fallback: string) => {
    setError('');
    setIssued(null);
    setBusy(true);
    try {
      const response = await request();
      if (!response.success) {
        setError(response.message || fallback);
        return;
      }
      const invitation = response.data?.invitation;
      if (invitation) {
        // Shown even if the refresh below fails.
        setData((current) => current && { ...current, invitations: current.invitations.map((row) => (row.id === invitation.id ? invitation : row)) });
      }
      if (typeof response.data?.link === 'string' && invitation) {
        setIssued({ email: invitation.email, link: response.data.link, emailSent: invitation.email_sent });
      }
      return true;
    } catch (err) {
      setError(errorMessage(err, fallback));
    } finally {
      setBusy(false);
      // A refusal can still change an invitation's state (accepted elsewhere, say).
      await load().catch(() => undefined);
    }
  };

  const invite = async (event: FormEvent) => {
    event.preventDefault();
    if (await run(() => fetchWrapper.post('/api/invitations', { email, ...(grantsAdmin ? { grants_admin: true } : {}) }), t('Could not send the invitation.'))) {
      setEmail('');
      setGrantsAdmin(false);
    }
  };

  const copy = async (link: string) => {
    try {
      await navigator.clipboard.writeText(link);
      toast.success(t('Copied'));
    } catch {
      toast.error(t('Could not copy the link. Copy it manually instead.'));
    }
  };

  const balance = data?.balance ?? null;
  const canInvite = data?.can_invite === true;
  const canGrantAdmin = data?.can_grant_admin === true;
  const links = data?.links ?? [];

  const createLink = () => run(() => fetchWrapper.post('/api/invite-links', {}), t('Could not make a link.'));
  const chooseAdministrator = (invitation: InvitationRow) => run(
    () => fetchWrapper.patch(`/api/invitations/${invitation.id}/administrator`, { grants_admin: invitation.admin_right !== 'requested' }),
    t('Could not change the invitation.'),
  );
  const cancelLink = (id: number) => run(() => fetchWrapper.post(`/api/invite-links/${id}/cancel`, {}), t('Could not cancel the link.'));

  return (
    <div className={`${READING_PAGE_WIDTH} px-4 py-8`}>
      <Toaster position="top-right" richColors closeButton />
      <Card>
        <CardHeader>
          <CardTitle>{t('Invites')}</CardTitle>
          <CardDescription>
            {data?.links_available
              ? t('Email someone an invitation, or make a link to send them yourself. Each one is for one person.')
              : t('We email each person an invitation from the sign-in service. Their first sign-in creates their account here.')}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-6">
          {error && (
            <Alert variant="destructive">
              <AlertDescription>{error}</AlertDescription>
            </Alert>
          )}

          <form className="space-y-3 rounded-md border p-4" onSubmit={(event) => void invite(event)}>
            <div className="space-y-1.5">
              <Label htmlFor="invite-email">{t('Email address')}</Label>
              <Input
                id="invite-email"
                type="email"
                autoComplete="off"
                required
                maxLength={255}
                value={email}
                onChange={(event) => setEmail(event.target.value)}
                disabled={busy || !canInvite}
              />
            </div>
            {(canGrantAdmin || grantsAdmin) && (
              <div className="flex items-start gap-2">
                <Checkbox
                  id="invite-grants-admin"
                  className="mt-0.5"
                  aria-describedby="invite-grants-admin-help"
                  checked={grantsAdmin}
                  onCheckedChange={(checked) => setGrantsAdmin(checked === true)}
                  disabled={busy || !canInvite}
                />
                <div className="space-y-1">
                  <Label htmlFor="invite-grants-admin">{t('Make this person an administrator')}</Label>
                  <p id="invite-grants-admin-help" className="text-sm text-muted-foreground">
                    {t('When they join, they can manage people, content and settings for this whole site.')}
                  </p>
                </div>
              </div>
            )}
            <div className="flex flex-wrap items-center justify-between gap-3">
              <p className="text-sm text-muted-foreground">
                {balance !== null ? t('Invites available: :balance', { balance }) : data?.is_admin ? t('Administrators can invite anyone.') : t('You can invite anyone.')}
              </p>
              <Button type="submit" disabled={busy || !canInvite || email.trim() === ''}>
                {t('Send invitation')}
              </Button>
            </div>
            {!canInvite && (
              <p className="text-sm text-muted-foreground">
                {t('You have no invites available right now. An administrator can issue you more.')}
              </p>
            )}
          </form>

          {issued && (
            <Alert>
              <AlertDescription className="space-y-2">
                <p>
                  {issued.emailSent
                    ? t('Invitation emailed to :email. You can also share this link with them directly; it works once and is shown only now.', { email: issued.email })
                    : t('The email to :email could not be sent. Share this link with them directly; it works once and is shown only now.', { email: issued.email })}
                </p>
                <div className="flex items-center gap-2">
                  <Input readOnly value={issued.link} aria-label={t('Invitation link')} className="font-mono text-xs" onFocus={(event) => event.target.select()} />
                  <Button type="button" variant="outline" size="sm" onClick={() => void copy(issued.link)}>
                    {t('Copy')}
                  </Button>
                </div>
              </AlertDescription>
            </Alert>
          )}

          {data?.is_admin && canGrantAdmin && data.links_available && data.group_links_available && (
            <GroupLinks balance={balance} canInvite={canInvite} refresh={load} copy={copy} />
          )}

          {(data?.links_available || links.length > 0) && (
            <section className="space-y-3 rounded-md border p-4" aria-labelledby="invite-links-heading">
              <div className="flex flex-wrap items-center justify-between gap-3">
                <div className="space-y-1">
                  <h2 id="invite-links-heading" className="text-sm font-medium">{t('Invite links')}</h2>
                  <p className="text-sm text-muted-foreground">
                    {t('Anyone with the link can join, and it shows them your name. It works for one person.')}
                  </p>
                </div>
                {data?.links_available && (
                  <Button type="button" variant="outline" disabled={busy || !canInvite} onClick={() => void createLink()}>
                    {t('Make a link')}
                  </Button>
                )}
              </div>
              {links.length > 0 && (
                <ul className="divide-y" aria-label={t('Invite links')}>
                  {links.map((link) => (
                    <li key={link.id} className="space-y-2 py-3">
                      <div className="flex flex-wrap items-center justify-between gap-2">
                        <div className="flex flex-wrap items-center gap-2 text-sm">
                          {linkStatusBadge(link.status)}
                          <span className="text-muted-foreground">
                            {link.status === 'active' ? t('Works until :expires_at', { expires_at: formatDate(link.expires_at) }) : t('Made :created_at', { created_at: formatDate(link.created_at) })}
                            {link.invited_by ? ` · ${link.invited_by}` : ''}
                          </span>
                        </div>
                        {link.status === 'active' && (
                          <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => void cancelLink(link.id)}>
                            {t('Cancel link')}
                          </Button>
                        )}
                      </div>
                      {link.url && (
                        <div className="flex items-center gap-2">
                          <Input readOnly value={link.url} aria-label={t('Invite link')} className="font-mono text-xs" onFocus={(event) => event.target.select()} />
                          <Button type="button" variant="outline" size="sm" onClick={() => void copy(link.url ?? '')}>
                            {t('Copy')}
                          </Button>
                        </div>
                      )}
                    </li>
                  ))}
                </ul>
              )}
            </section>
          )}

          {data && data.invitations.length > 0 && (
            <ul className="divide-y" aria-label={t('Invites')}>
              {data.invitations.map((invitation) => (
                <li key={invitation.id} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 py-3">
                  <div className="min-w-0 space-y-1 text-sm">
                    <p className="font-medium wrap-anywhere">{invitation.email}</p>
                    <div className="flex flex-wrap items-center gap-2">
                      {statusBadge(invitation.status)}
                      {invitation.admin_right && adminRightBadge(invitation.admin_right)}
                    </div>
                    <p className="text-muted-foreground">
                      {[
                        invitation.status === 'pending' && t('Expires :expires_at', { expires_at: formatDate(invitation.expires_at) }),
                        data.is_admin && invitation.invited_by && `${t('Invited by')} ${invitation.invited_by}`,
                      ].filter(Boolean).join(' · ')}
                    </p>
                  </div>
                  {(invitation.status === 'pending' || invitation.status === 'expired') && (
                    <div className="flex flex-wrap gap-2">
                      {canGrantAdmin && invitation.status === 'pending' && (
                        <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => void chooseAdministrator(invitation)}>
                          {invitation.admin_right === 'requested' ? t('Don’t make administrator') : t('Make administrator')}
                        </Button>
                      )}
                      <Button
                        type="button"
                        size="sm"
                        variant="outline"
                        disabled={busy}
                        onClick={() => void run(() => fetchWrapper.post(`/api/invitations/${invitation.id}/resend`, {}), t('Could not resend the invitation.'))}
                      >
                        {t('Resend')}
                      </Button>
                      <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        disabled={busy}
                        onClick={() => void run(() => fetchWrapper.post(`/api/invitations/${invitation.id}/revoke`, {}), t('Could not revoke the invitation.'))}
                      >
                        {t('Revoke')}
                      </Button>
                    </div>
                  )}
                </li>
              ))}
            </ul>
          )}
        </CardContent>
      </Card>
    </div>
  );
}

const mountEl = document.getElementById('provider-invitations');
if (mountEl) {
  createRoot(mountEl).render(<ProviderInvitationsPage initial={readInitialData<{ invitations?: InvitationsData }>().invitations ?? null} />);
}
