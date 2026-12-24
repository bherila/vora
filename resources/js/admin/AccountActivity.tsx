import { useCallback, useEffect, useRef, useState } from 'react';

import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { t, tc } from '@/lib/i18n';
import { ACCESS_FILTERS, type AccessEvent, type AccessKind, describeAccess, formatAccessTime } from '@/media/access-events';
import type { PageMeta } from '@/media/types';

interface AccountAccessEvent extends AccessEvent {
  media: { ulid: string; title: string | null; event_ulid: string | null; deleted: boolean } | null;
}

interface AccountActivityResponse {
  user: { id: number; name: string };
  retention_days: number | null;
  data: AccountAccessEvent[];
  meta: PageMeta;
}

/** Where to see an item: the Event viewer, or its media page outside any Event. */
export function mediaItemHref(eventUlid: string | null, ulid: string): string {
  return eventUlid === null ? `/m/${encodeURIComponent(ulid)}` : `/events?event_ulid=${encodeURIComponent(eventUlid)}&item=${encodeURIComponent(ulid)}`;
}

interface AccountActivityProps {
  userId: number;
}

/** Admins only: what one person viewed, played and downloaded, newest first. */
export function AccountActivity({ userId }: AccountActivityProps) {
  const [kind, setKind] = useState<AccessKind | ''>('');
  const [events, setEvents] = useState<AccountAccessEvent[]>([]);
  const [response, setResponse] = useState<AccountActivityResponse | null>(null);
  const [loading, setLoading] = useState(true);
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
      const result = await fetchWrapper.get(`/api/admin/media-stats/users/${userId}/access?${params}`) as AccountActivityResponse;
      if (request !== latest.current) return;
      setResponse(result);
      setEvents((current) => {
        if (page === 1) return result.data;
        // Something recorded since moves rows onto the next page.
        const shown = new Set(current.map((event) => event.id));
        return [...current, ...result.data.filter((event) => !shown.has(event.id))];
      });
    } catch (caught) {
      if (request === latest.current) setError(typeof caught === 'string' ? caught : t('Couldn’t load the activity.'));
    } finally {
      if (request === latest.current) setLoading(false);
    }
  }, [userId, kind]);

  useEffect(() => {
    void load(1);
    return () => { latest.current += 1; };
  }, [load]);

  return (
    <section aria-labelledby="account-activity-heading" className="space-y-3 rounded-lg border p-4">
      <div className="space-y-1">
        <h2 id="account-activity-heading" className="font-semibold">{t('What :name viewed and downloaded', { name: response?.user.name ?? t('this person') })}</h2>
        <p className="text-xs text-muted-foreground">
          {t('Newest first, whatever dates are chosen for the totals. Only admins see this.')}
          {response && ` ${response.retention_days === null ? t('Records are kept.') : tc('Records are kept :count day.|Records are kept :count days.', response.retention_days)}`}
        </p>
      </div>
      <div role="group" aria-label={t('Show')} className="flex flex-wrap gap-1">
        {ACCESS_FILTERS.map((filter) => (
          <Button key={filter.label} type="button" size="sm" variant={kind === filter.kind ? 'secondary' : 'ghost'} aria-pressed={kind === filter.kind} onClick={() => setKind(filter.kind)}>{filter.label}</Button>
        ))}
      </div>
      {error && (
        <div role="alert" className="flex flex-wrap items-center gap-3 text-sm text-destructive">
          <p>{error}</p>
          <Button type="button" variant="outline" size="sm" onClick={() => void load(response ? response.meta.current_page + 1 : 1)}>{t('Try again')}</Button>
        </div>
      )}
      {response && events.length === 0 && !loading && <p className="text-sm text-muted-foreground">{t('Nothing recorded.')}</p>}
      <ul className="grid gap-1.5">
        {events.map((event) => (
          <li key={event.id} className="flex flex-wrap items-baseline gap-x-2 text-sm">
            <span className="text-muted-foreground">{describeAccess(event)}</span>
            <span className="min-w-0 break-words">
              {event.media === null ? t('Deleted item')
                : event.media.deleted ? <>{event.media.title || t('Untitled')} <span className="text-xs text-muted-foreground">{t('deleted')}</span></>
                  : <a className="underline underline-offset-4" href={mediaItemHref(event.media.event_ulid, event.media.ulid)}>{event.media.title || t('Untitled')}</a>}
            </span>
            <time className="ml-auto text-xs text-muted-foreground" dateTime={event.at}>{formatAccessTime(event.at)}</time>
          </li>
        ))}
      </ul>
      {loading && <p role="status" className="text-xs text-muted-foreground">{t('Loading…')}</p>}
      {response?.meta.has_more && !loading && !error && <Button type="button" variant="outline" size="sm" onClick={() => void load(response.meta.current_page + 1)}>{t('Show more')}</Button>}
    </section>
  );
}
