import { type FormEvent, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { AdminPage } from '@/admin/AdminPage';
import { accountHref, readUrlAccount, writeUrlFilter } from '@/admin/url-filters';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { fetchWrapper } from '@/fetchWrapper';
import { formatLocale, t, tc } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';

import { ADMIN_EVENT_LABELS, adminDetailLines } from './admin-activity';

interface AuditLogEntry {
  id: number;
  event: string;
  email: string | null;
  ip_address: string | null;
  created_at: string;
  user_id: number | null;
  acting_user_id: number | null;
  auth_method: string | null;
  succeeded: boolean;
  is_suspicious: boolean;
  reason: string | null;
  metadata: Record<string, unknown> | null;
}

interface PaginatedResponse {
  data: AuditLogEntry[];
  total: number;
  current_page: number;
  last_page: number;
}

interface Filters {
  userId: string;
  event: string;
  email: string;
  perPage: string;
}

const EMPTY_FILTERS: Filters = { userId: '', event: '', email: '', perPage: '50' };
const REASONS = new Map([
  ['invalid_credentials', t('Invalid credentials')],
  ['account_disabled', t('Account disabled')],
  ['rate_limited', t('Rate limited')],
  ['administrator_not_eligible', t('Whoever chose it could no longer make administrators')],
  ['account_restricted', t('The account was disabled, suspended, deactivated, deleted or not approved')],
]);

function initialFilters(): Filters {
  return { ...EMPTY_FILTERS, userId: String(readUrlAccount() ?? '') };
}

interface LocalUserProps {
  id: number | null;
}

interface AuditDetailsProps {
  entry: AuditLogEntry;
}

function LocalUser({ id }: LocalUserProps) {
  // Only host audit identity columns identify local users. Provider subjects and
  // other metadata must never be interpreted as local user IDs.
  return typeof id === 'number' && Number.isSafeInteger(id) && id > 0
    ? <a className="text-primary underline" href={accountHref(id)}>{t('User #:id', { id })}</a>
    : <span className="text-muted-foreground">{t('Not recorded')}</span>;
}

function adminAccess(value: unknown): boolean | null {
  if (typeof value !== 'object' || value === null) return null;
  if ('is_admin' in value && typeof value.is_admin === 'boolean') return value.is_admin;
  if ('application_admin' in value && typeof value.application_admin === 'boolean') return value.application_admin;
  return null;
}

function AuditDetails({ entry }: AuditDetailsProps) {
  // Explicit scalar allowlist: never stringify arbitrary metadata, credential
  // identifiers, tokens, session IDs, provider subjects or exception reasons.
  const before = adminAccess(entry.metadata?.before);
  const after = adminAccess(entry.metadata?.after);
  const reason = entry.reason ? REASONS.get(entry.reason) ?? t('A reason was recorded; raw diagnostic text is omitted.') : null;
  const admin = entry.metadata?.admin;
  const adminLines = entry.auth_method === 'admin' && typeof admin === 'object' && admin !== null && !Array.isArray(admin)
    ? adminDetailLines(entry.event, admin as Record<string, unknown>)
    : [];
  return <details className="max-w-sm text-sm">
    <summary className="cursor-pointer whitespace-nowrap">{tx('Details <span>for event #:id</span>', { span: (text) => <span className="sr-only">{text}</span>, id: entry.id })}</summary>
    <dl className="mt-2 space-y-2 break-words">
      <div><dt className="font-medium">{t('Authentication method')}</dt><dd>{entry.auth_method ?? t('Not recorded')}</dd></div>
      <div><dt className="font-medium">{t('IP address')}</dt><dd>{entry.ip_address ?? t('Not recorded')}</dd></div>
      {reason && <div><dt className="font-medium">{t('Reason')}</dt><dd>{reason}</dd></div>}
      {typeof entry.metadata?.attempt_suspicious === 'boolean' && <div><dt className="font-medium">{t('Suspicious challenge')}</dt><dd>{entry.metadata.attempt_suspicious ? t('Yes') : t('No')}</dd></div>}
      {before !== null && after !== null && <div><dt className="font-medium">{t('Application administrator')}</dt><dd>{before ? t('Yes') : t('No')} → {after ? t('Yes') : t('No')}</dd></div>}
      {adminLines.map((line) => <div key={line.label}><dt className="font-medium">{line.label}</dt><dd>{line.value}</dd></div>)}
    </dl>
  </details>;
}

export function AuditLogPage() {
  const [draft, setDraft] = useState<Filters>(initialFilters);
  const [query, setQuery] = useState(() => ({ ...initialFilters(), page: 1 }));
  const [response, setResponse] = useState<PaginatedResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState(false);

  useEffect(() => {
    let active = true;
    setLoading(true);
    setError(false);
    setResponse(null);
    const params = new URLSearchParams({ page: String(query.page), per_page: query.perPage });
    if (query.userId) params.set('user_id', query.userId);
    if (query.event) params.set('event', query.event);
    if (query.email) params.set('email', query.email);
    (fetchWrapper.get(`/api/auth/audit-log/all?${params}`) as Promise<PaginatedResponse>)
      .then((result) => { if (active) setResponse(result); })
      .catch(() => { if (active) setError(true); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [query]);

  function applyFilters(event: FormEvent): void {
    event.preventDefault();
    // Only the account goes in the address: an email is personal data.
    writeUrlFilter('user_id', draft.userId.trim(), '');
    setQuery({ userId: draft.userId.trim(), event: draft.event.trim(), email: draft.email.trim(), perPage: draft.perPage, page: 1 });
  }

  return <AdminPage
    title={t('Sign-in & admin activity')}
    description={t('Sign-ins and other access events, and changes administrators made to accounts and to the site, such as suspensions, legal holds, restrictions, deletions and page edits. Provider directory events are separate. Details show selected fields; credential and session data, and text admins typed, are omitted.')}
  >
    <form onSubmit={applyFilters} className="flex flex-wrap items-end gap-3">
      <div className="grid gap-1"><Label htmlFor="audit-user">{t('Local user ID')}</Label><Input id="audit-user" type="number" min="1" max={Number.MAX_SAFE_INTEGER} step="1" value={draft.userId} onChange={(event) => setDraft({ ...draft, userId: event.target.value })} /></div>
      <div className="grid min-w-48 flex-1 gap-1"><Label htmlFor="audit-email">{t('Email (exact)')}</Label><Input id="audit-email" type="search" maxLength={255} value={draft.email} onChange={(event) => setDraft({ ...draft, email: event.target.value })} /></div>
      <div className="grid min-w-48 flex-1 gap-1"><Label htmlFor="audit-event">{t('Event (exact)')}</Label><Input id="audit-event" type="search" maxLength={255} placeholder={t('Choose from the list, or type an event name')} list="audit-event-names" value={draft.event} onChange={(event) => setDraft({ ...draft, event: event.target.value })} /></div>
      <div className="grid gap-1"><Label htmlFor="audit-page-size">{t('Per page')}</Label><select id="audit-page-size" className="h-9 rounded-md border bg-background px-2 text-sm" value={draft.perPage} onChange={(event) => setDraft({ ...draft, perPage: event.target.value })}>{[25, 50, 100, 200].map((size) => <option key={size} value={size}>{size}</option>)}</select></div>
      <datalist id="audit-event-names">{Object.entries(ADMIN_EVENT_LABELS).map(([name, label]) => <option key={name} value={name}>{label}</option>)}</datalist>
      <Button type="submit">{t('Apply filters')}</Button>
      <Button type="button" variant="outline" onClick={() => { writeUrlFilter('user_id', '', ''); setDraft(EMPTY_FILTERS); setQuery({ ...EMPTY_FILTERS, page: 1 }); }}>{t('Clear filters')}</Button>
    </form>
    {error && <div role="alert" className="flex flex-wrap items-center gap-3 rounded border border-destructive p-3 text-sm"><p>{t('Could not load the audit log. Check your connection and administrator access, then try again.')}</p><Button variant="outline" onClick={() => setQuery({ ...query })}>{t('Retry')}</Button></div>}
    {loading && <p role="status" className="text-muted-foreground">{t('Loading audit log…')}</p>}
    {!loading && response && <>
      <p role="status" className="text-sm text-muted-foreground">{tc(':count event match.|:count events match.', response.total)}</p>
      <Table>
        <TableHeader><TableRow><TableHead>{t('Date')}</TableHead><TableHead>{t('Event')}</TableHead><TableHead>{t('Target')}</TableHead><TableHead>{t('Actor')}</TableHead><TableHead>{t('Result')}</TableHead><TableHead>{t('Details')}</TableHead></TableRow></TableHeader>
        <TableBody>
          {response.data.map((entry) => <TableRow key={entry.id}>
            <TableCell className="whitespace-nowrap text-sm text-muted-foreground">{new Date(entry.created_at).toLocaleString(formatLocale())}</TableCell>
            <TableCell className="font-medium">{ADMIN_EVENT_LABELS[entry.event] ?? entry.event}{ADMIN_EVENT_LABELS[entry.event] && <span className="block text-xs font-normal text-muted-foreground">{entry.event}</span>}</TableCell>
            <TableCell><LocalUser id={entry.user_id} />{entry.email && <span className="block break-all text-xs text-muted-foreground">{entry.email}</span>}</TableCell>
            <TableCell><LocalUser id={entry.acting_user_id} /></TableCell>
            <TableCell><Badge variant={entry.succeeded ? 'secondary' : 'destructive'}>{entry.succeeded ? t('Succeeded') : t('Failed')}</Badge>{entry.is_suspicious && <span className="mt-1 block text-xs text-destructive">{t('Flagged suspicious')}</span>}</TableCell>
            <TableCell><AuditDetails entry={entry} /></TableCell>
          </TableRow>)}
          {response.data.length === 0 && <TableRow><TableCell colSpan={6} className="text-center text-muted-foreground">{t('No audit log entries match these filters.')}</TableCell></TableRow>}
        </TableBody>
      </Table>
      <nav aria-label={t('Activity pages')} className="flex items-center justify-between gap-3">
        <Button variant="outline" disabled={response.current_page <= 1} onClick={() => setQuery({ ...query, page: response.current_page - 1 })}>{t('Previous')}</Button>
        <span className="text-sm">{t('Page :page of :pages', { page: response.current_page, pages: response.last_page })}</span>
        <Button variant="outline" disabled={response.current_page >= response.last_page} onClick={() => setQuery({ ...query, page: response.current_page + 1 })}>{t('Next')}</Button>
      </nav>
    </>}
  </AdminPage>;
}

const mountEl = document.getElementById('admin-audit-log');
if (mountEl) createRoot(mountEl).render(<AuditLogPage />);
