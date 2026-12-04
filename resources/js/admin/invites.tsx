import { useEffect, useMemo, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { Alert, AlertDescription } from '@/components/ui/alert';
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
  users: TreeUser[];
}

interface TreeNodeProps {
  user: TreeUser;
  childrenByParent: Map<number, TreeUser[]>;
}

function TreeNode({ user, childrenByParent }: TreeNodeProps) {
  const children = childrenByParent.get(user.id) ?? [];
  return (
    <li>
      <div className="flex items-center gap-2 py-1">
        <span className="font-medium">{user.display_name ?? `User #${user.id}`}</span>
        {user.trusted_inviter && <Badge>Trusted</Badge>}
        {user.is_banned && <Badge variant="destructive">Banned</Badge>}
        <span className="text-xs text-muted-foreground">{user.balance} invite(s)</span>
        {children.length > 0 && (
          <span className="text-xs text-muted-foreground">· {children.length} invited</span>
        )}
      </div>
      {children.length > 0 && (
        // Static class-based indentation per nesting level keeps the tree readable
        // without inline styles, which the app's CSP (style-src 'self') would block.
        <ul className="ml-5 border-l border-border pl-2">
          {children.map((child) => (
            <TreeNode key={child.id} user={child} childrenByParent={childrenByParent} />
          ))}
        </ul>
      )}
    </li>
  );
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

  const issueToAll = async () => {
    setError('');
    setNotice('');
    setBusy(true);
    try {
      const response = await fetchWrapper.post('/api/admin/invites/issue', {
        quantity: Number(issueQuantity),
        expires_in_days: issueExpiryDays.trim() === '' ? null : Number(issueExpiryDays),
      });
      setNotice(response.message || 'Invites issued.');
      await load();
    } catch (err) {
      setError(typeof err === 'string' ? err : 'Could not issue invites.');
    } finally {
      setBusy(false);
    }
  };

  const { roots, childrenByParent } = useMemo(() => {
    const users = data?.users ?? [];
    const byParent = new Map<number, TreeUser[]>();
    const ids = new Set(users.map((u) => u.id));
    const rootNodes: TreeUser[] = [];

    for (const user of users) {
      if (user.referrer_user_id !== null && ids.has(user.referrer_user_id)) {
        const list = byParent.get(user.referrer_user_id) ?? [];
        list.push(user);
        byParent.set(user.referrer_user_id, list);
      } else {
        rootNodes.push(user);
      }
    }

    return { roots: rootNodes, childrenByParent: byParent };
  }, [data]);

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
                placeholder="No expiry"
                value={issueExpiryDays}
                onChange={(e) => setIssueExpiryDays(e.target.value)}
              />
            </div>
          </div>
          <Button type="button" onClick={() => void issueToAll()} disabled={busy || Number(issueQuantity) < 1}>
            Issue to all users
          </Button>
        </CardContent>
      </Card>

      <Card>
        <CardHeader>
          <CardTitle>Invite tree</CardTitle>
          <CardDescription>Who invited whom, rooted at users who joined without an invite.</CardDescription>
        </CardHeader>
        <CardContent>
          {roots.length === 0 ? (
            <p className="text-sm text-muted-foreground">No users yet.</p>
          ) : (
            <ul className="text-sm">
              {roots.map((user) => (
                <TreeNode key={user.id} user={user} childrenByParent={childrenByParent} />
              ))}
            </ul>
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
