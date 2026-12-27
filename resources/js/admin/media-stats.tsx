import { type FormEvent, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { AccountActivity, mediaItemHref } from '@/admin/AccountActivity';
import { AccountFilterNotice, type FilteredAccount } from '@/admin/AccountFilterNotice';
import { AdminPage } from '@/admin/AdminPage';
import { accountHref, readUrlAccount, writeUrlFilter } from '@/admin/url-filters';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { fetchWrapper } from '@/fetchWrapper';
import { formatNumber, t, tc } from '@/lib/i18n';
import { formatBytes } from '@/media/types';

type Sort = 'views' | 'downloads' | 'bytes';

interface Numbers {
  views: number;
  plays: number;
  downloads: number;
  bytes_sent: number;
}

interface EventRow extends Numbers {
  event: { ulid: string; name: string } | null;
  items: number;
}

interface EventsResponse {
  range: { from: string; to: string };
  totals: Numbers & { items: number };
  filtered_user?: FilteredAccount | null;
  data: EventRow[];
}

interface ItemRow extends Numbers {
  ulid: string;
  title: string | null;
  type: string;
  uploader: { id: number; name: string } | null;
}

interface ItemsResponse {
  event: { ulid: string; name: string } | null;
  data: ItemRow[];
}

const SORT_LABELS: Record<Sort, string> = { views: t('Views'), downloads: t('Downloads'), bytes: t('Bandwidth') };

function isoDay(date: Date): string {
  return date.toISOString().slice(0, 10);
}

function daysAgo(days: number): string {
  const date = new Date();
  date.setUTCDate(date.getUTCDate() - days);
  return isoDay(date);
}

function failure(error: unknown, fallback: string): string {
  return typeof error === 'string' ? error : error instanceof Error ? error.message : fallback;
}

/**
 * Admins only: how often media was viewed, played and downloaded, and the
 * bandwidth original downloads used, by Event and item. The viewer's Activity
 * section says who.
 */
export function MediaStatsPage() {
  // The default range: the last 30 days, through today (UTC).
  const [initial] = useState(() => ({ from: daysAgo(29), to: daysAgo(0) }));
  const [from, setFrom] = useState(initial.from);
  const [to, setTo] = useState(initial.to);
  const [applied, setApplied] = useState(initial);
  const [sort, setSort] = useState<Sort>('views');
  const [response, setResponse] = useState<EventsResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [open, setOpen] = useState<string | null>(null);
  // A link from the Users page shows one account: its uploads, and what it viewed.
  const [accountId, setAccountId] = useState(() => readUrlAccount());

  useEffect(() => {
    let active = true;
    setResponse(null);
    setLoading(true);
    setError('');
    const params = new URLSearchParams({ from: applied.from, to: applied.to, sort });
    if (accountId !== null) params.set('user_id', String(accountId));
    (fetchWrapper.get(`/api/admin/media-stats/events?${params}`) as Promise<EventsResponse>)
      .then((result) => { if (active) setResponse(result); })
      .catch((caught: unknown) => { if (active) setError(failure(caught, t('Failed to load views and downloads.'))); })
      .finally(() => { if (active) setLoading(false); });
    return () => { active = false; };
  }, [applied, sort, accountId]);

  const apply = (event: FormEvent): void => {
    event.preventDefault();
    setOpen(null);
    setApplied({ from, to });
  };
  const lastDays = (days: number) => ({ from: daysAgo(days - 1), to: daysAgo(0) });
  const preset = (days: number): void => {
    const next = lastDays(days);
    setFrom(next.from);
    setTo(next.to);
    setOpen(null);
    setApplied(next);
  };
  const totals = response?.totals;

  return <AdminPage
    title={t('Views & downloads')}
    description={(
      <>
        {t('How often media was viewed, played and downloaded, by Event. A view or play counts once per person and day, downloads every time, and the uploader’s own use never counts. Bandwidth is what original downloads sent; display copies and video stream from storage and are not included. Open an Event item to see recent activity and how long names are kept.')}
      </>
    )}
  >
    {accountId !== null && <AccountFilterNotice label={t('Uploads by')} id={accountId} account={response?.filtered_user ?? null} onClear={() => { writeUrlFilter('user_id', '', ''); setOpen(null); setAccountId(null); }} />}
    <form onSubmit={apply} className="flex flex-wrap items-end gap-3">
      <div className="grid gap-1"><Label htmlFor="stats-from">{t('From')}</Label><Input id="stats-from" type="date" required value={from} max={to} onChange={(event) => setFrom(event.target.value)} /></div>
      <div className="grid gap-1"><Label htmlFor="stats-to">{t('To')}</Label><Input id="stats-to" type="date" required value={to} min={from} onChange={(event) => setTo(event.target.value)} /></div>
      <Button type="submit">{t('Show')}</Button>
      <div role="group" aria-label={t('Quick ranges')} className="flex gap-1">
        {[7, 30, 90, 365].map((days) => {
          const active = applied.from === lastDays(days).from && applied.to === lastDays(days).to;
          return <Button key={days} type="button" variant={active ? 'secondary' : 'ghost'} size="sm" aria-pressed={active} onClick={() => preset(days)}>{days === 365 ? t('Year') : t(':days days', { days })}</Button>;
        })}
      </div>
      <div className="ml-auto grid gap-1"><Label htmlFor="stats-sort">{t('Sort by')}</Label>
        <select id="stats-sort" className="h-9 rounded-md border bg-background px-2 text-sm" value={sort} onChange={(event) => { setSort(event.target.value as Sort); setOpen(null); }}>
          {(Object.keys(SORT_LABELS) as Sort[]).map((key) => <option key={key} value={key}>{SORT_LABELS[key]}</option>)}
        </select>
      </div>
    </form>
    {response && response.range.from !== applied.from && <p role="status" className="text-sm text-muted-foreground">{t('Ranges are limited to a year: showing :from to :to.', { from: response.range.from, to: response.range.to })}</p>}
    {totals && <dl className="grid grid-cols-2 gap-3 sm:grid-cols-5" aria-label={t('Totals for the range')}>
      {([[t('Views'), formatNumber(totals.views)], [t('Plays'), formatNumber(totals.plays)], [t('Downloads'), formatNumber(totals.downloads)], [t('Bandwidth'), formatBytes(totals.bytes_sent)], [t('Items'), formatNumber(totals.items)]] as const)
        .map(([label, value]) => <div key={label} className="rounded border p-3"><dt className="text-xs text-muted-foreground">{label}</dt><dd className="text-xl font-semibold">{value}</dd></div>)}
    </dl>}
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    {loading ? <p role="status" className="text-sm text-muted-foreground">{t('Loading views and downloads…')}</p> : response && <div className="overflow-x-auto">
      <Table scrollRegionLabel={t('Views and downloads by event')}>
        <TableHeader><TableRow><TableHead>{t('Event')}</TableHead><TableHead className="text-right">{t('Views')}</TableHead><TableHead className="text-right">{t('Plays')}</TableHead><TableHead className="text-right">{t('Downloads')}</TableHead><TableHead className="text-right">{t('Bandwidth')}</TableHead><TableHead className="text-right">{t('Items')}</TableHead></TableRow></TableHeader>
        <TableBody>
          {response.data.map((row) => {
            const key = row.event?.ulid ?? 'none';
            const name = row.event?.name ?? t('Not in an Event');
            return [
              <TableRow key={key}>
                <TableCell>
                  <button type="button" className="text-left font-medium underline-offset-4 hover:underline" aria-expanded={open === key} onClick={() => setOpen(open === key ? null : key)}>{name}</button>
                </TableCell>
                <TableCell className="text-right tabular-nums">{formatNumber(row.views)}</TableCell>
                <TableCell className="text-right tabular-nums">{formatNumber(row.plays)}</TableCell>
                <TableCell className="text-right tabular-nums">{formatNumber(row.downloads)}</TableCell>
                <TableCell className="text-right tabular-nums">{formatBytes(row.bytes_sent)}</TableCell>
                <TableCell className="text-right tabular-nums">{formatNumber(row.items)}</TableCell>
              </TableRow>,
              open === key && <TableRow key={`${key}-items`}><TableCell colSpan={6} className="bg-muted/30"><EventItems eventKey={key} range={applied} sort={sort} accountId={accountId} /></TableCell></TableRow>,
            ];
          })}
          {response.data.length === 0 && <TableRow><TableCell colSpan={6} className="text-center text-muted-foreground">{t('Nothing was viewed or downloaded in this range.')}</TableCell></TableRow>}
        </TableBody>
      </Table>
    </div>}
    {accountId !== null && <AccountActivity key={accountId} userId={accountId} />}
  </AdminPage>;
}

interface EventItemsProps {
  eventKey: string;
  range: { from: string; to: string };
  sort: Sort;
  accountId: number | null;
}

/** The Event's top 50 items for the range and sort. */
function EventItems({ eventKey, range, sort, accountId }: EventItemsProps) {
  const [response, setResponse] = useState<ItemsResponse | null>(null);
  const [error, setError] = useState('');
  useEffect(() => {
    let active = true;
    const params = new URLSearchParams({ from: range.from, to: range.to, sort });
    if (accountId !== null) params.set('user_id', String(accountId));
    (fetchWrapper.get(`/api/admin/media-stats/events/${encodeURIComponent(eventKey)}/items?${params}`) as Promise<ItemsResponse>)
      .then((result) => { if (active) setResponse(result); })
      .catch((caught: unknown) => { if (active) setError(failure(caught, t('Failed to load this Event’s items.'))); });
    return () => { active = false; };
  }, [eventKey, range, sort, accountId]);

  if (error) return <p role="alert" className="text-sm text-destructive">{error}</p>;
  if (!response) return <p role="status" className="text-sm text-muted-foreground">{t('Loading items…')}</p>;
  return <div className="grid gap-2">
    <p className="text-xs text-muted-foreground">{sort === 'views' ? tc('Top :count by views.', response.data.length) : sort === 'downloads' ? tc('Top :count by downloads.', response.data.length) : tc('Top :count by bandwidth.', response.data.length)}{' '}{t('Open one to see who viewed and downloaded it.')}</p>
    <Table aria-label={response.event ? t('Top items in :name', { name: response.event.name }) : t('Top items')}>
      <TableHeader><TableRow><TableHead>{t('Item')}</TableHead><TableHead>{t('Uploader')}</TableHead><TableHead className="text-right">{t('Views')}</TableHead><TableHead className="text-right">{t('Plays')}</TableHead><TableHead className="text-right">{t('Downloads')}</TableHead><TableHead className="text-right">{t('Bandwidth')}</TableHead></TableRow></TableHeader>
      <TableBody>
        {response.data.map((item) => <TableRow key={item.ulid}>
          <TableCell><a className="underline underline-offset-4" href={mediaItemHref(response.event?.ulid ?? null, item.ulid)}>{item.title || t('Untitled')}</a>{item.type === 'video' && <span className="ml-1 text-xs text-muted-foreground">{t('video')}</span>}</TableCell>
          <TableCell className="text-sm">{item.uploader ? <a className="underline underline-offset-4" href={accountHref(item.uploader.id)}>{item.uploader.name}</a> : '—'}</TableCell>
          <TableCell className="text-right tabular-nums">{formatNumber(item.views)}</TableCell>
          <TableCell className="text-right tabular-nums">{formatNumber(item.plays)}</TableCell>
          <TableCell className="text-right tabular-nums">{formatNumber(item.downloads)}</TableCell>
          <TableCell className="text-right tabular-nums">{formatBytes(item.bytes_sent)}</TableCell>
        </TableRow>)}
      </TableBody>
    </Table>
  </div>;
}

const mountEl = document.getElementById('admin-media-stats');
if (mountEl) createRoot(mountEl).render(<MediaStatsPage />);
