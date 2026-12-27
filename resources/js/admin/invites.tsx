import { InvitationTree } from 'bwh-auth';
import { useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { AdminPage } from '@/admin/AdminPage';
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
import { t, tc } from '@/lib/i18n';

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

interface IssueToAllSummary {
  title: string;
  details: string[];
}

/** The confirmation for "Issue to all users": exactly what will happen, before it does. */
function issueToAllSummary(quantity: number, expiryDays: number | null, recipients: number, atProvider: boolean): IssueToAllSummary {
  const invites = tc(':count invite|:count invites', quantity);
  const title = tc('Give :invites to :count person?|Give :invites to each of :count people?', recipients, { invites });
  const details = [`${atProvider
    ? t('Everyone who can receive invites, has signed in through the identity provider, and is not deactivated, disabled or suspended gets :invites added to their balance.', { invites })
    : t('Everyone who can receive invites and is not deactivated, disabled or suspended gets :invites added to their balance.', { invites })} ${t('No invitations are sent.')}`];

  if (atProvider) {
    const minutes = Math.max(1, Math.ceil(recipients / PROVIDER_ISSUES_PER_MINUTE));
    details.push(expiryDays === null
      ? t('The identity provider applies the expiry to each person\'s whole allowance, so none of their invites will expire, including invites they already have.')
      : tc('The identity provider applies the expiry to each person\'s whole allowance, so all of their invites will expire in :count day, including invites they already have.|The identity provider applies the expiry to each person\'s whole allowance, so all of their invites will expire in :count days, including invites they already have.', expiryDays));
    details.push(tc('Changes are queued at about :provider_issues_per_minute a minute, so this takes about :count minute.|Changes are queued at about :provider_issues_per_minute a minute, so this takes about :count minutes.', minutes, { provider_issues_per_minute: PROVIDER_ISSUES_PER_MINUTE }));
  } else {
    details.push(expiryDays === null ? t('These invites never expire.') : tc('These invites expire in :count day.|These invites expire in :count days.', expiryDays));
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
      setError(typeof err === 'string' ? err : t('Could not load invites.'));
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
      setError(t('Enter a minimum age from 1 to 120, or choose No minimum age.'));
      return;
    }
    setBusy(true);
    try {
      await fetchWrapper.put('/api/admin/invites/settings', {
        minimum_age: noMinimumAge ? null : age,
        age_verification_required: ageVerificationRequired,
      });
      setNotice(t('Settings saved.'));
      await load();
    } catch (err) {
      setError(typeof err === 'string' ? err : t('Could not save settings.'));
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
      setNotice(response.message || t('Invites issued.'));
      await load();
    } catch (err) {
      setError(typeof err === 'string' ? err : t('Could not issue invites.'));
    } finally {
      setConfirmingIssue(false);
      setBusy(false);
    }
  };

  const members = useMemo(() => (data?.users ?? []).map((user) => ({
    ...user,
    label: user.display_name ?? t('User #:id', { id: user.id }),
    parent: user.referrer_user_id,
  })), [data]);

  return (
    <AdminPage
      title={t('Invites & signups')}
      description={t('People join through the identity provider. Invitations are sent from the Invites page, funded by the balances issued here.')}
    >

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
          <CardTitle className="text-ui-title">{t('Account age')}</CardTitle>
          <CardDescription>
            {t('The minimum age to hold an account, and whether an administrator confirms it.')}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="space-y-2">
            <label className="flex items-center gap-2 text-sm">
              <Checkbox checked={noMinimumAge} onCheckedChange={(checked) => setNoMinimumAge(checked === true)} disabled={busy} />
              {t('No minimum age')}
            </label>
            <Label htmlFor="minimum-age">{t('Minimum account age (years)')}</Label>
            <Input id="minimum-age" type="number" min={1} max={120} value={noMinimumAge ? '' : minimumAge} placeholder={noMinimumAge ? t('No minimum') : undefined} onChange={(event) => setMinimumAge(event.target.value)} disabled={busy || noMinimumAge} />
            <p className="text-sm text-muted-foreground">
              {noMinimumAge
                ? t('Nobody is asked for a birth date. Changes also apply to existing accounts.')
                : t('People enter their birth date once and must be at least this old. Changes also apply to existing accounts. These are site settings, not a determination of legal eligibility.')}
            </p>
          </div>
          <label className="flex items-center gap-2 text-sm">
            <Checkbox checked={ageVerificationRequired} onCheckedChange={(checked) => setAgeVerificationRequired(checked === true)} disabled={busy} />
            {t('Require administrator age verification')}
          </label>
          <p className="text-sm text-muted-foreground">{t('When enabled, approved attendees wait for an administrator to confirm their age in Users before accessing shared content. Administrators keep access to manage the site. Email verification and account approval still apply.')}</p>
          <Button type="button" onClick={() => void saveSettings()} disabled={busy || data === null}>
            {t('Save age settings')}
          </Button>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-ui-title">{t('Issue invites to everyone')}</CardTitle>
          <CardDescription>
            {t('Top up every user permitted to receive invites. Unused invites expire after the configured number of days.')}
          </CardDescription>
        </CardHeader>
        <CardContent className="space-y-4">
          <div className="grid gap-4 sm:grid-cols-2">
            <div className="space-y-2">
              <Label htmlFor="issue-all-quantity">{t('Quantity per user')}</Label>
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
              <Label htmlFor="issue-all-expiry">{t('Expires in (days)')}</Label>
              <Input
                id="issue-all-expiry"
                type="number"
                min={1}
                max={3650}
                placeholder={t('No expiry')}
                value={issueExpiryDays}
                onChange={(e) => setIssueExpiryDays(e.target.value)}
              />
            </div>
          </div>
          {data !== null && (
            <p className="text-sm text-muted-foreground">
              {issueRecipients === 0
                ? t('Nobody can receive invites right now.')
                : tc(':count person can receive invites.|:count people can receive invites.', issueRecipients)}
            </p>
          )}
          <AlertDialog open={confirmingIssue} onOpenChange={(next) => { if (!busy) setConfirmingIssue(next); }}>
            <Button
              type="button"
              onClick={() => setConfirmingIssue(true)}
              disabled={busy || data === null || issueSummary === null || issueRecipients === 0}
            >
              {t('Issue to all users')}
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
                  <AlertDialogCancel disabled={busy}>{t('Cancel')}</AlertDialogCancel>
                  <Button type="button" onClick={() => void issueToAll()} disabled={busy}>
                    {busy ? t('Issuing…') : tc('Give :invites to :count person|Give :invites to :count people', issueRecipients, { invites: tc(':count invite|:count invites', issueQuantityValue) })}
                  </Button>
                </AlertDialogFooter>
              </AlertDialogContent>
            )}
          </AlertDialog>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle className="text-ui-title">{t('Invite tree')}</CardTitle>
          <CardDescription>{t('Who invited whom, rooted at users who joined without an invite.')}</CardDescription>
        </CardHeader>
        <CardContent>
          {members.length === 0 ? (
            <p className="text-sm text-muted-foreground">{t('No users yet.')}</p>
          ) : (
            <InvitationTree members={members} details={(user) => (
              <span className="inline-flex items-center gap-2">
                {user.trusted_inviter && <Badge>{t('Trusted')}</Badge>}
                {user.is_banned && <Badge variant="destructive">{t('Suspended')}</Badge>}
                <span className="text-xs text-muted-foreground">{t(':balance invite(s)', { balance: user.balance })}</span>
              </span>
            )} />
          )}
        </CardContent>
      </Card>

    </AdminPage>
  );
}

const mountEl = document.getElementById('admin-invites');
if (mountEl) {
  createRoot(mountEl).render(<AdminInvitesPage />);
}
