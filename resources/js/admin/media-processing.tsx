import { tabIds, Tabs } from 'bwh-ui';
import { RefreshCw } from 'lucide-react';
import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { Toaster } from 'sonner';

import { AdminPage } from '@/admin/AdminPage';
import { Button } from '@/components/ui/button';
import { formatNumber, t } from '@/lib/i18n';
import { useAdaptivePolling } from '@/lib/useAdaptivePolling';

import { PhotosTab } from './processing/PhotosTab';
import { ago } from './processing/time';
import type { ProcessingStatus } from './processing/types';
import { VideosTab } from './processing/VideosTab';
import { messageOf, requestJson } from './thumbnails/retry';
import { readUrlFilter, writeUrlFilter } from './url-filters';

export const STATUS_POLL_MS = 8000;

const TABS = ['videos', 'photos'] as const;
type Tab = (typeof TABS)[number];
const TAB_IDS = 'media-processing';

/** Counts up by itself, so that the lists need not render every second. */
function UpdatedAgo({ at }: { at: number }) {
  const [now, setNow] = useState(Date.now);
  useEffect(() => {
    const timer = setInterval(() => setNow(Date.now()), 1000);
    return () => clearInterval(timer);
  }, []);
  return <span className="text-sm text-ui-fg-muted tabular-nums">{t('Updated :ago', { ago: ago((Math.max(now, at) - at) / 1000) })}</span>;
}

function tabLabel(label: string, needsYou: number | undefined): string {
  return needsYou === undefined || needsYou === 0 ? label : t(':label (:count)', { label, count: formatNumber(needsYou) });
}

export function MediaProcessingPage() {
  const [tab, setTab] = useState<Tab>(() => readUrlFilter('tab', TABS, 'videos'));
  // Photos keep converting while the Videos tab is open, so a tab stays once opened.
  const [opened, setOpened] = useState<ReadonlySet<Tab>>(() => new Set([tab]));
  const [status, setStatus] = useState<ProcessingStatus | null>(null);
  const [updatedAt, setUpdatedAt] = useState(0);
  const [error, setError] = useState<string | null>(null);
  const [refreshing, setRefreshing] = useState(false);

  const { pollNow } = useAdaptivePolling({
    enabled: true,
    intervalMs: STATUS_POLL_MS,
    onPoll: async () => {
      try {
        const response = await requestJson('GET', '/api/admin/media/processing');
        const body = response.data as { data?: ProcessingStatus } | null;
        if (!response.ok || body?.data === undefined) throw new Error(messageOf(response, t('Couldn’t load the queues.')));
        setStatus(body.data);
        setUpdatedAt(Date.now());
        setError(null);
      } catch (failure) {
        setError(failure instanceof Error && !(failure instanceof TypeError) ? failure.message : t('Couldn’t reach the site.'));
        throw failure;
      } finally {
        setRefreshing(false);
      }
    },
  });

  useEffect(() => pollNow(), [pollNow]);

  const refresh = (): void => {
    if (document.visibilityState !== 'hidden' && navigator.onLine !== false) setRefreshing(true);
    pollNow();
  };

  const open = (next: Tab): void => {
    setTab(next);
    setOpened((current) => new Set([...current, next]));
    writeUrlFilter('tab', next, 'videos');
  };

  const now = status === null ? 0 : Date.parse(status.now);

  return (
    <AdminPage
      title={t('Media processing')}
      description={t('Getting uploaded videos and photos ready to watch and view')}
      actions={(
        <div className="flex flex-wrap items-center gap-3">
          {status !== null && <UpdatedAgo at={updatedAt} />}
          <Button type="button" variant="outline" disabled={refreshing} onClick={refresh}><RefreshCw aria-hidden="true" />{t('Refresh')}</Button>
        </div>
      )}
    >
      <Tabs
        label={t('Kind of media')}
        idPrefix={TAB_IDS}
        items={[
          { id: 'videos', label: tabLabel(t('Videos'), status?.videos.needs_you) },
          { id: 'photos', label: tabLabel(t('Photos'), status?.photos.needs_you) },
        ]}
        value={tab}
        onChange={open}
      />
      {error !== null && (
        <p role="alert" className="rounded-xl bg-ui-alert-tint px-4 py-3 text-sm">
          {error} {status !== null && t('This page keeps trying.')}
        </p>
      )}
      {TABS.map((id) => {
        const ids = tabIds(TAB_IDS, id);
        return (
          <div key={id} role="tabpanel" id={ids.panel} aria-labelledby={ids.tab} hidden={id !== tab}>
            {status === null
              ? error === null && <p role="status" className="text-sm text-ui-fg-muted">{t('Loading…')}</p>
              : opened.has(id) && (id === 'videos'
                ? <VideosTab videos={status.videos} now={now} onChanged={pollNow} />
                : <PhotosTab photos={status.photos} now={now} onChanged={pollNow} />)}
          </div>
        );
      })}
      <Toaster position="top-right" richColors closeButton />
    </AdminPage>
  );
}

const mountEl = document.getElementById('admin-media-processing');
if (mountEl) createRoot(mountEl).render(<MediaProcessingPage />);
