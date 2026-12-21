import { ChevronDown } from 'lucide-react';
import { useCallback, useEffect, useId, useRef, useState } from 'react';

import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { cn } from '@/lib/utils';
import { formatBytes, type PageMeta } from '@/media/types';

type Kind = 'view' | 'play' | 'download' | 'archive_download';

interface AccessEvent {
  id: number;
  kind: Kind;
  user: { id: number; name: string } | null;
  bytes_sent: number | null;
  completed: boolean | null;
  at: string;
}

interface AccessResponse {
  totals: { views: number; plays: number; downloads: number; bytes_sent: number };
  retention_days: number | null;
  data: AccessEvent[];
  meta: PageMeta;
}

const FILTERS: { kind: Kind | ''; label: string }[] = [
  { kind: '', label: 'All' },
  { kind: 'view', label: 'Views' },
  { kind: 'play', label: 'Plays' },
  { kind: 'download', label: 'Downloads' },
  { kind: 'archive_download', label: 'In a ZIP' },
];

function describe(event: AccessEvent): string {
  switch (event.kind) {
    case 'view': return 'Viewed';
    case 'play': return 'Played';
    case 'download':
    case 'archive_download': {
      const how = event.kind === 'download' ? 'Downloaded' : 'Downloaded in a ZIP';
      if (event.completed) return `${how} · ${formatBytes(event.bytes_sent)}`;
      return `${how}, stopped at ${formatBytes(event.bytes_sent ?? 0)}`;
    }
  }
}

/**
 * Admins only: who viewed, played and downloaded this item, newest first.
 * Collapsed until opened, so it costs nothing while browsing.
 */
export function MediaActivity({ ulid }: { ulid: string }) {
  const panelId = useId();
  const [open, setOpen] = useState(false);
  const [kind, setKind] = useState<Kind | ''>('');
  const [events, setEvents] = useState<AccessEvent[]>([]);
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
      setError(typeof caught === 'string' ? caught : 'Couldn’t load the activity.');
    } finally {
      if (request === latest.current) setLoading(false);
    }
  }, [ulid, kind]);

  useEffect(() => {
    if (open) void load(1);
    else latest.current++; // Ignore a response that arrives after closing the panel.
  }, [open, load]);

  const totals = response?.totals;
  return <section aria-label="Activity" className="grid gap-2 border-t pt-3">
    <button type="button" className="flex items-center gap-2 text-left" aria-expanded={open} aria-controls={open ? panelId : undefined} onClick={() => setOpen(!open)}>
      <span className="text-sm font-medium">Activity</span>
      <span className="text-xs text-muted-foreground">Admins only</span>
      <ChevronDown aria-hidden="true" className={cn('ml-auto size-4 transition-transform', open && 'rotate-180')} />
    </button>
    {open && <div id={panelId} className="grid gap-2">
      {totals && <p className="text-xs text-muted-foreground">
        {totals.views.toLocaleString()} views · {totals.plays.toLocaleString()} plays · {totals.downloads.toLocaleString()} downloads · {formatBytes(totals.bytes_sent)} sent. {response.retention_days === null ? 'Names are kept.' : `Names are kept ${response.retention_days} days.`}
      </p>}
      <div role="group" aria-label="Show" className="flex flex-wrap gap-1">
        {FILTERS.map((filter) => <Button key={filter.label} type="button" size="sm" variant={kind === filter.kind ? 'secondary' : 'ghost'} aria-pressed={kind === filter.kind} onClick={() => setKind(filter.kind)}>{filter.label}</Button>)}
      </div>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      {response && events.length === 0 && !loading && <p className="text-sm text-muted-foreground">Nobody yet.</p>}
      <ul className="grid gap-1">
        {events.map((event) => <li key={event.id} className="flex flex-wrap items-baseline gap-x-2 text-sm">
          <span className="font-medium">{event.user?.name ?? 'Deleted account'}</span>
          <span className="text-muted-foreground">{describe(event)}</span>
          <time className="ml-auto text-xs text-muted-foreground" dateTime={event.at}>{new Date(event.at).toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })}</time>
        </li>)}
      </ul>
      {loading && <p role="status" className="text-xs text-muted-foreground">Loading…</p>}
      {response?.meta.has_more && !loading && <Button type="button" variant="ghost" size="sm" className="justify-self-start" onClick={() => void load(response.meta.current_page + 1)}>Show more</Button>}
    </div>}
  </section>;
}
