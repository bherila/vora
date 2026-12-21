import { InvitationTree } from 'bwh-auth';
import { useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { Alert, AlertDescription } from '@/components/ui/alert';
import {
  AlertDialog,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { fetchWrapper } from '@/fetchWrapper';

interface SignupSettings {
  minimum_age: number | null;
  age_verification_required: boolean;
  /** Balances are allowances at the identity provider, whose expiry covers the whole allowance. */
  provider_invite_rules?: boolean;
}

interface TreeUser {
  id: number;
  display_name: string | null;
  referrer_user_id: number | null;
  trusted_inviter: boolean;
  is_banned: boolean;
  balance: number;
}

interface InvitesData {
  settings: SignupSettings;
  /** How many accounts "Issue to all users" gives invites to. */
  issue_to_all_recipients?: number;
  users: TreeUser[];
}

/** Matches PROVIDER_ISSUES_PER_MINUTE in AdminInviteController. */
const PROVIDER_ISSUES_PER_MINUTE = 30;

function plural(count: number, one: string, many: string): string {
  return `${count} ${count === 1 ? one : many}`;
}

interface IssueToAllSummary {
  title: string;
  details: string[];
}

/** The confirmation for "Issue to all users": exactly what will happen, before it does. */
function issueToAllSummary(quantity: number, expiryDays: number | null, recipients: number, atProvider: boolean): IssueToAllSummary {
  const invites = plural(quantity, 'invite', 'invites');
  const title = recipients === 1 ? `Give ${invites} to 1 person?` : `Give ${invites} to each of ${recipients} people?`;
  const who = atProvider
    ? 'Everyone who can receive invites, has signed in through the identity provider, and is not deactivated, disabled or suspended'
    : 'Everyone who can receive invites and is not deactivated, disabled or suspended';
  const details = [`${who} gets ${invites} added to their balance. No invitations are sent.`];

  if (atProvider) {
    const expiry = expiryDays === null ? 'none of their invites will expire' : `all of their invites will expire in ${plural(expiryDays, 'day', 'days')}`;
    const minutes = Math.max(1, Math.ceil(recipients / PROVIDER_ISSUES_PER_MINUTE));
    details.push(`The identity provider applies the expiry to each person's whole allowance, so ${expiry}, including invites they already have.`);
    details.push(`Changes are queued at about ${PROVIDER_ISSUES_PER_MINUTE} a minute, so this takes about ${plural(minutes, 'minute', 'minutes')}.`);
  } else {
    details.push(expiryDays === null ? 'These invites never expire.' : `These invites expire in ${plural(expiryDays, 'day', 'days')}.`);
  }

  return { title, details };
}

export function AdminInvitesPage() {
  const [data, setData] = useState<InvitesData | null>(null);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [busy, setBusy] = useState(false);

  // Settings form state.
  const [minimumAge, setMinimumAge] = useState('18');
  // An explicit choice, so a cleared field is never mistaken for "no minimum".
  const [noMinimumAge, setNoMinimumAge] = useState(false);
  const [ageVerificationRequired, setAgeVerificationRequired] = useState(false);

  // Issue-to-all form state.
  const [issueQuantity, setIssueQuantity] = useState('1');
  const [issueExpiryDays, setIssueExpiryDays] = useState('');
  const [confirmingIssue, setConfirmingIssue] = useState(false);

  const load = async () => {
    try {
      const response = await fetchWrapper.get('/api/admin/invites');
      if (response.success) {
        const payload = response.data as InvitesData;
        setData(payload);
        setNoMinimumAge(payload.settings.minimum_age === null);
        // Keep a number to restore if the minimum is switched back on.
        setMinimumAge(String(payload.settings.minimum_age ?? 18));
        setAgeVerificationRequired(payload.settings.age_verification_required === true);
      }
    } catch (err) {
      setError(typeof err === 'string' ? err : 'Could not load invites.');
    }
  };

  useEffect(() => {
    void load();
  }, []);

  const saveSettings = async () => {
    if (data === null) return;
    setError('');
    setNotice('');
    const age = Number(minimumAge);
    if (!noMinimumAge && (minimumAge.trim() === '' || !Number.isInteger(age) || age < 1 || age > 120)) {
      setError('Enter a minimum age from 1 to 120, or choose No minimum age.');
      return;
    }
    setBusy(true);
    try {
      await fetchWrapper.put('/api/admin/invites/settings', {
        minimum_age: noMinimumAge ? null : age,
        age_verification_required: ageVerificationRequired,
      });
      setNotice('Settings saved.');
      await load();
    } catch (err) {
      setError(typeof err === 'string' ? err : 'Could not save settings.');
    } finally {
      setBusy(false);
    }
  };

  const issueQuantityValue = Number(issueQuantity);
  const issueExpiryValue = issueExpiryDays.trim() === '' ? null : Number(issueExpiryDays);
  const issueRecipients = data?.issue_to_all_recipients ?? 0;
  const issueInputValid = Number.isInteger(issueQuantityValue) && issueQuantityValue >= 1 && issueQuantityValue <= 1000
    && (issueExpiryValue === null || (Number.isInteger(issueExpiryValue) && issueExpiryValue >= 1 && issueExpiryValue <= 3650));
  const issueSummary = issueInputValid
    ? issueToAllSummary(issueQuantityValue, issueExpiryValue, issueRecipients, data?.settings.provider_invite_rules === true)
    : null;

  const issueToAll = async () => {
    setError('');
    setNotice('');
    setBusy(true);
    try {
      const response = await fetchWrapper.post('/api/admin/invites/issue', {
        quantity: issueQuantityValue,
        expires_in_days: issueExpiryValue,
      });
      setNotice(response.message || 'Invites issued.');
      await load();
    } catch (err) {
      setError(typeof err === 'string' ? err : 'Could not issue invites.');
    } finally {
      setConfirmingIssue(false);
      setBusy(false);
    }
  };

  const members = useMemo(() => (data?.users ?? []).map((user) => ({
    ...user,
    label: user.display_name ?? `User #${user.id}`,
    parent: user.referrer_user_id,
  })), [data]);

  return (
    <div className="mx-auto max-w-5xl space-y-6 px-4 py-8">
      <h1 className="text-2xl font-bold">Admin — Invites &amp; Signups</h1>
      <p className="text-sm text-muted-foreground">
        People join through the identity provider. Invitations are sent from the Invites page, funded by the balances issued here.
      </p>

      {error && (
        <Alert variant="destructive">
          <AlertDescription>{error}</AlertDescription>
        </Alert>
      )}
      {notice && (
        <Alert>
          <AlertDescription>{notice}</AlertDescription>
        </Alert>
      )}

      <Card>
        <CardHeader>
          <CardTitle>Account age</CardTitle>
          <CardDescription>
            The minimum age to hold an account, and whether an administrator confirms it.
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="space-y-2">
            <label className="flex items-center gap-2 text-sm">
              <Checkbox checked={noMinimumAge} onCheckedChange={(checked) => setNoMinimumAge(checked === true)} disabled={busy} />
              No minimum age
            </label>
            <Label htmlFor="minimum-age">Minimum account age (years)</Label>
            <Input id="minimum-age" type="number" min={1} max={120} value={noMinimumAge ? '' : minimumAge} placeholder={noMinimumAge ? 'No minimum' : undefined} onChange={(event) => setMinimumAge(event.target.value)} disabled={busy || noMinimumAge} />
            <p className="text-sm text-muted-foreground">
              {noMinimumAge
                ? 'Nobody is asked for a birth date. Changes also apply to existing accounts.'
                : 'People enter their birth date once and must be at least this old. Changes also apply to existing accounts. These are site settings, not a determination of legal eligibility.'}
            </p>
          </div>
          <label className="flex items-center gap-2 text-sm">
            <Checkbox checked={ageVerificationRequired} onCheckedChange={(checked) => setAgeVerificationRequired(checked === true)} disabled={busy} />
            Require administrator age verification
          </label>
          <p className="text-sm text-muted-foreground">When enabled, approved attendees wait for an administrator to confirm their age in Users before accessing shared content. Administrators keep access to manage the site. Email verification and account approval still apply.</p>
          <Button type="button" onClick={() => void saveSettings()} disabled={busy || data === null}>
            Save age settings
          </Button>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Issue invites to everyone</CardTitle>
          <CardDescription>
            Top up every user permitted to receive invites. Unused invites expire after the configured number of days.
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-2">
              <Label htmlFor="issue-all-quantity">Quantity per user</Label>
              <Input
                id="issue-all-quantity"
                type="number"
                min={1}
                max={1000}
                value={issueQuantity}
                onChange={(e) => setIssueQuantity(e.target.value)}
              />
            </div>
            <div className="space-y-2">
              <Label htmlFor="issue-all-expiry">Expires in (days)</Label>
              <Input
                id="issue-all-expiry"
                type="number"
                min={1}
                max={3650}
                placeholder="No expiry"
                value={issueExpiryDays}
                onChange={(e) => setIssueExpiryDays(e.target.value)}
              />
            </div>
          </div>
          {data !== null && (
            <p className="text-sm text-muted-foreground">
              {issueRecipients === 0
                ? 'Nobody can receive invites right now.'
                : `${plural(issueRecipients, 'person', 'people')} can receive invites.`}
            </p>
          )}
          <AlertDialog open={confirmingIssue} onOpenChange={(next) => { if (!busy) setConfirmingIssue(next); }}>
            <Button
              type="button"
              onClick={() => setConfirmingIssue(true)}
              disabled={busy || data === null || issueSummary === null || issueRecipients === 0}
            >
              Issue to all users
            </Button>
            {issueSummary !== null && (
              <AlertDialogContent>
                <AlertDialogHeader>
                  <AlertDialogTitle>{issueSummary.title}</AlertDialogTitle>
                  {issueSummary.details.map((detail) => (
                    <AlertDialogDescription key={detail}>{detail}</AlertDialogDescription>
                  ))}
                </AlertDialogHeader>
                <AlertDialogFooter>
                  <AlertDialogCancel disabled={busy}>Cancel</AlertDialogCancel>
                  <Button type="button" onClick={() => void issueToAll()} disabled={busy}>
                    {busy ? 'Issuing…' : `Give ${plural(issueQuantityValue, 'invite', 'invites')} to ${plural(issueRecipients, 'person', 'people')}`}
                  </Button>
                </AlertDialogFooter>
              </AlertDialogContent>
            )}
          </AlertDialog>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Invite tree</CardTitle>
          <CardDescription>Who invited whom, rooted at users who joined without an invite.</CardDescription>
        </CardHeader>
        <CardContent>
          {members.length === 0 ? (
            <p className="text-sm text-muted-foreground">No users yet.</p>
          ) : (
            <InvitationTree members={members} details={(user) => (
              <span className="inline-flex items-center gap-2">
                {user.trusted_inviter && <Badge>Trusted</Badge>}
                {user.is_banned && <Badge variant="destructive">Suspended</Badge>}
                <span className="text-xs text-muted-foreground">{user.balance} invite(s)</span>
              </span>
            )} />
          )}
        </CardContent>
      </Card>

    </div>
  );
}

const mountEl = document.getElementById('admin-invites');
if (mountEl) {
  createRoot(mountEl).render(<AdminInvitesPage />);
}
