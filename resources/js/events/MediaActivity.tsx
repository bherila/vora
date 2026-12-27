import { ChevronDown } from 'lucide-react';
import { useCallback, useEffect, useId, useRef, useState } from 'react';

import { accountHref } from '@/admin/url-filters';
import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { formatNumber, t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { ACCESS_FILTERS, type AccessEvent, type AccessKind, describeAccess, formatAccessTime } from '@/media/access-events';
import { formatBytes, type PageMeta } from '@/media/types';

interface ItemAccessEvent extends AccessEvent {
  user: { id: number; name: string } | null;
}

interface AccessResponse {
  totals: { views: number; plays: number; downloads: number; bytes_sent: number };
  retention_days: number | null;
  data: ItemAccessEvent[];
  meta: PageMeta;
}

/**
 * Admins only: who viewed, played and downloaded this item, newest first.
 * Collapsed until opened, so it costs nothing while browsing.
 */
export function MediaActivity({ ulid }: { ulid: string }) {
  const panelId = useId();
  const [open, setOpen] = useState(false);
  const [kind, setKind] = useState<AccessKind | ''>('');
  const [events, setEvents] = useState<ItemAccessEvent[]>([]);
  const [response, setResponse] = useState<AccessResponse | null>(null);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const latest = useRef(0);
  const load = useCallback(async (page: number): Promise<void> => {
    const request = ++latest.current;
    if (page === 1) {
      setEvents([]);
      setResponse(null);
    }
    setLoading(true);
    setError('');
    try {
      const params = new URLSearchParams({ page: String(page) });
      if (kind) params.set('kind', kind);
      const result = await fetchWrapper.get(`/api/admin/media/${encodeURIComponent(ulid)}/access?${params}`) as AccessResponse;
      if (request !== latest.current) return;
      setResponse(result);
      setEvents((current) => page === 1 ? result.data : [...current, ...result.data]);
    } catch (caught) {
      if (request !== latest.current) return;
      setError(typeof caught === 'string' ? caught : t('Couldn’t load the activity.'));
    } finally {
      if (request === latest.current) setLoading(false);
    }
  }, [ulid, kind]);

  useEffect(() => {
    if (open) void load(1);
    else latest.current++; // Ignore a response that arrives after closing the panel.
  }, [open, load]);

  const totals = response?.totals;
  return <section aria-label={t('Activity')} className="grid gap-2 border-t pt-3">
    <button type="button" className="flex items-center gap-2 text-left" aria-expanded={open} aria-controls={open ? panelId : undefined} onClick={() => setOpen(!open)}>
      <span className="text-sm font-medium">{t('Activity')}</span>
      <span className="text-xs text-muted-foreground">{t('Admins only')}</span>
      <ChevronDown aria-hidden="true" className={cn('ml-auto size-4 transition-transform', open && 'rotate-180')} />
    </button>
    {open && <div id={panelId} className="grid gap-2">
      {totals && <p className="text-xs text-muted-foreground">
        {t(':views views · :plays plays · :downloads downloads · :bytes_sent sent.', { views: formatNumber(totals.views), plays: formatNumber(totals.plays), downloads: formatNumber(totals.downloads), bytes_sent: formatBytes(totals.bytes_sent) })}{' '}{response.retention_days === null ? t('Names are kept.') : t('Names are kept :retention_days days.', { retention_days: response.retention_days })}
      </p>}
      <div role="group" aria-label={t('Show')} className="flex flex-wrap gap-1">
        {ACCESS_FILTERS.map((filter) => <Button key={filter.label} type="button" size="sm" variant={kind === filter.kind ? 'secondary' : 'ghost'} aria-pressed={kind === filter.kind} onClick={() => setKind(filter.kind)}>{filter.label}</Button>)}
      </div>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      {response && events.length === 0 && !loading && <p className="text-sm text-muted-foreground">{t('Nobody yet.')}</p>}
      <ul className="grid gap-1">
        {events.map((event) => <li key={event.id} className="flex flex-wrap items-baseline gap-x-2 text-sm">
          {event.user ? <a className="font-medium underline-offset-4 hover:underline" href={accountHref(event.user.id)}>{event.user.name}</a> : <span className="font-medium">{t('Deleted account')}</span>}
          <span className="text-muted-foreground">{describeAccess(event)}</span>
          <time className="ml-auto text-xs text-muted-foreground" dateTime={event.at}>{formatAccessTime(event.at)}</time>
        </li>)}
      </ul>
      {loading && <p role="status" className="text-xs text-muted-foreground">{t('Loading…')}</p>}
      {response?.meta.has_more && !loading && <Button type="button" variant="ghost" size="sm" className="justify-self-start" onClick={() => void load(response.meta.current_page + 1)}>{t('Show more')}</Button>}
    </div>}
  </section>;
}
