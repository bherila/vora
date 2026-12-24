import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { AdminPage } from '@/admin/AdminPage';
import { statusLabel } from '@/admin/status-labels';
import { ProtectedImage } from '@/components/protected-image';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { formatNumber, t, tc } from '@/lib/i18n';
import { mediaTypeLabel } from '@/media/types';

import { type DerivativeKind, rebuildOne as defaultRebuildOne } from './thumbnails/rebuildOne';
import { type QueueSummary, type QueueUpdate, type RebuildStatus, runQueue } from './thumbnails/rebuildQueue';
import { isAbortError } from './thumbnails/retry';
import {
  createScanPacer,
  type DerivativeCandidate,
  type FetchScanPage,
  fetchScanPage,
  SCAN_MIN_INTERVAL_MS,
  scanLoop,
  type ScanPage,
  type TypeFilter,
} from './thumbnails/scan';

export type { DerivativeCandidate } from './thumbnails/scan';

/** Items rebuilt at once: each holds a decoded original in memory. */
export const REBUILD_CONCURRENCY = 2;
/** "Scan to the end" stops once this many items need attention, so the list stays bounded. */
export const SCAN_FOUND_CAP = 200;
/** "Fix all" lists only the most recent rows; its totals count every item. */
export const FIX_ROWS = 200;

interface ItemState {
  status: RebuildStatus;
  step?: string;
  error?: string;
}

type Activity = 'idle' | 'scanning' | 'collecting' | 'rebuilding' | 'fixing';

interface FixTotals {
  scanned: number;
  unchecked: number;
  rebuilt: number;
  failed: number;
  stopped: number;
  needsTranscoder: number;
  skipped: number;
  running: boolean;
}

const ISSUE_LABELS: Record<string, string> = {
  missing: t('Missing'),
  preview_missing: t('HEIC preview missing'),
  object_missing: t('Object missing'),
  empty: t('Empty object'),
  oversized: t('Oversized'),
  reviewed_copy_missing: t('No reviewed copy'),
};

const BLOCKED_LABELS: Record<string, string> = {
  needs_transcoder: t('Video poster: needs the transcoder'),
  chosen_poster: t('Poster chosen by the owner: never replaced'),
  review_snapshot: t('Review copy exists: review the item instead'),
  rejected: t('Rejected'),
  unavailable: t('Unavailable'),
  not_applicable: t('Videos have no display copy'),
  not_needed: t('Small enough to show as is'),
};

const KIND_LABELS: Record<DerivativeKind, string> = {
  thumbnail: t('Thumbnails'),
  display: t('Display copies'),
};

const STATUS_LABELS: Record<RebuildStatus, string> = {
  queued: t('Queued'),
  running: t('Working'),
  done: t('Rebuilt'),
  failed: t('Failed'),
  stopped: t('Stopped'),
};

function errorText(error: unknown): string {
  if (error instanceof Error && error.message !== '') return error.message;
  return typeof error === 'string' && error !== '' ? error : t('Request failed.');
}

function count(value: number): string {
  return formatNumber(value);
}

function fixProgressText(totals: FixTotals): string {
  const parts = [t('Scanned :scanned', { scanned: count(totals.scanned) }), t('rebuilt :rebuilt', { rebuilt: count(totals.rebuilt) }), t('failed :failed', { failed: count(totals.failed) })];
  if (totals.needsTranscoder > 0) parts.push(tc(':count needs the transcoder|:count need the transcoder', totals.needsTranscoder));
  if (totals.skipped > 0) parts.push(tc(':count skipped', totals.skipped));
  if (totals.unchecked > 0) parts.push(t(':unchecked could not be checked', { unchecked: count(totals.unchecked) }));
  if (totals.stopped > 0) parts.push(tc(':count stopped', totals.stopped));
  return parts.join(' · ');
}

interface AdminMediaThumbnailsPageProps {
  /** Injected in tests; the page otherwise rebuilds in this browser. */
  rebuild?: (mediaId: number, kind: DerivativeKind, signal: AbortSignal, step: (label: string) => void) => Promise<void>;
  /** Injected in tests; the page otherwise scans through the API. */
  scanPage?: FetchScanPage;
  /** Least time between two scan requests (tests shorten it). */
  scanIntervalMs?: number;
}

export function AdminMediaThumbnailsPage({
  rebuild = defaultRebuildOne,
  scanPage = fetchScanPage,
  scanIntervalMs = SCAN_MIN_INTERVAL_MS,
}: AdminMediaThumbnailsPageProps) {
  const [kind, setKind] = useState<DerivativeKind>('thumbnail');
  const [type, setType] = useState<TypeFilter>('all');
  const [candidates, setCandidates] = useState<DerivativeCandidate[]>([]);
  const [cursor, setCursor] = useState<number | null>(null);
  const [scanned, setScanned] = useState(0);
  const [unchecked, setUnchecked] = useState(0);
  const [finished, setFinished] = useState(false);
  const [activity, setActivity] = useState<Activity>('idle');
  const [selected, setSelected] = useState<Set<number>>(() => new Set());
  const [states, setStates] = useState<Record<number, ItemState>>({});
  const [running, setRunning] = useState<{ total: number } | null>(null);
  const [fixTotals, setFixTotals] = useState<FixTotals | null>(null);
  const abortRef = useRef<AbortController | null>(null);
  const pacerRef = useRef(createScanPacer(scanIntervalMs));

  useEffect(() => () => abortRef.current?.abort(), []);

  const begin = (next: Activity): AbortController => {
    const controller = new AbortController();
    abortRef.current = controller;
    setActivity(next);
    return controller;
  };

  const end = (controller: AbortController): void => {
    if (abortRef.current === controller) abortRef.current = null;
    setActivity('idle');
  };

  /** Records a scanned batch: where to continue and the running counts. */
  const advance = (page: ScanPage): void => {
    setScanned((total) => total + page.meta.scanned);
    setUnchecked((total) => total + page.meta.unchecked);
    setCursor(page.meta.next_cursor);
    setFinished(page.meta.next_cursor === null);
  };

  const onUpdate = (update: QueueUpdate): void => {
    const next: ItemState = { status: update.status };
    if (update.step !== undefined) next.step = update.step;
    if (update.error !== undefined) next.error = update.error;
    setStates((current) => ({ ...current, [update.id]: next }));
  };

  /** One batch: replaces the list (the first load, "Scan from the start", "Scan next batch"). */
  const scanOnce = async (from: number | null, filter: TypeFilter, derivative: DerivativeKind = kind): Promise<void> => {
    const controller = begin('scanning');
    setFixTotals(null);
    try {
      await pacerRef.current.next(controller.signal);
      const page = await scanPage(from, filter, controller.signal, derivative);
      controller.signal.throwIfAborted();
      if (from === null) {
        setScanned(0);
        setUnchecked(0);
      }
      setCandidates(page.data);
      setSelected(new Set());
      setStates({});
      advance(page);
    } catch (error) {
      if (!isAbortError(error)) toast.error(errorText(error));
    } finally {
      end(controller);
    }
  };

  useEffect(() => {
    void scanOnce(null, type, kind);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- rescan from the start only when the type filter or derivative changes
  }, [type, kind]);

  const rebuildable = candidates.filter((item) => item.rebuildable);
  const untried = rebuildable.filter((item) => states[item.id] === undefined || ['queued', 'stopped'].includes(states[item.id]?.status ?? ''));

  /**
   * Scans on from the cursor until the end or until SCAN_FOUND_CAP items need
   * attention. Listed items not yet tried stay listed; rebuilt, failed and
   * not-rebuildable ones were already shown and make room.
   */
  const scanToEnd = async (): Promise<void> => {
    if (activity !== 'idle' || finished || untried.length >= SCAN_FOUND_CAP) return;
    const controller = begin('collecting');
    setFixTotals(null);
    const found = new Map(untried.map((item) => [item.id, item]));
    setCandidates([...found.values()]);
    setSelected(new Set());
    setStates({});
    try {
      await scanLoop(scanPage, {
        from: cursor,
        type,
        kind,
        signal: controller.signal,
        pacer: pacerRef.current,
        onPage: (page) => {
          for (const item of page.data) if (!found.has(item.id)) found.set(item.id, item);
          setCandidates([...found.values()]);
          advance(page);
          return found.size < SCAN_FOUND_CAP;
        },
      });
    } catch (error) {
      if (!isAbortError(error)) toast.error(errorText(error));
    } finally {
      end(controller);
    }
  };

  const start = async (items: DerivativeCandidate[]): Promise<void> => {
    const queue = items.filter((item) => item.rebuildable && states[item.id]?.status !== 'done');
    if (queue.length === 0 || activity !== 'idle') return;
    const controller = begin('rebuilding');
    setRunning({ total: queue.length });
    const summary = await runQueue(queue, (item, signal, step) => rebuild(item.id, kind, signal, step), {
      concurrency: REBUILD_CONCURRENCY,
      signal: controller.signal,
      onUpdate,
    });
    end(controller);
    setRunning(null);
    const { done, failed, stopped } = summary;
    if (failed > 0) toast.error(stopped > 0 ? t(':done rebuilt, :failed failed, :stopped stopped.', { done, failed, stopped }) : t(':done rebuilt, :failed failed.', { done, failed }));
    else toast.success(stopped > 0 ? t(':done rebuilt, :stopped stopped.', { done, stopped }) : t(':done rebuilt.', { done }));
  };

  /**
   * Rebuilds the listed items, then scans on from the cursor and rebuilds what
   * each batch finds, until the end or Stop. Only the last FIX_ROWS rows stay
   * listed; the totals count everything.
   */
  const fixAll = async (): Promise<void> => {
    if (activity !== 'idle') return;
    const controller = begin('fixing');
    const { signal } = controller;
    const totals: FixTotals = { scanned: 0, unchecked: 0, rebuilt: 0, failed: 0, stopped: 0, needsTranscoder: 0, skipped: 0, running: true };
    const publish = (): void => setFixTotals({ ...totals });
    let rows = candidates.filter((item) => item.rebuildable && states[item.id]?.status !== 'done');
    setCandidates(rows);
    setSelected(new Set());
    setStates({});
    publish();

    const addRows = (items: DerivativeCandidate[]): void => {
      const known = new Set(rows.map((row) => row.id));
      rows = [...rows, ...items.filter((item) => !known.has(item.id))].slice(-FIX_ROWS);
      const kept = new Set(rows.map((row) => row.id));
      setCandidates(rows);
      setStates((current) => Object.fromEntries(Object.entries(current).filter(([id]) => kept.has(Number(id)))));
    };
    const rebuildAll = async (items: DerivativeCandidate[]): Promise<void> => {
      if (items.length === 0) return;
      const summary: QueueSummary = await runQueue(items, (item, itemSignal, step) => rebuild(item.id, kind, itemSignal, step), {
        concurrency: REBUILD_CONCURRENCY,
        signal,
        onUpdate,
      });
      totals.rebuilt += summary.done;
      totals.failed += summary.failed;
      totals.stopped += summary.stopped;
      publish();
    };

    try {
      await rebuildAll(rows);
      if (!finished && !signal.aborted) {
        await scanLoop(scanPage, {
          from: cursor,
          type,
          kind,
          signal,
          pacer: pacerRef.current,
          onPage: async (page) => {
            totals.scanned += page.meta.scanned;
            totals.unchecked += page.meta.unchecked;
            for (const item of page.data) {
              if (item.rebuildable) continue;
              if (item.blocked_reason === 'needs_transcoder') totals.needsTranscoder += 1;
              else totals.skipped += 1;
            }
            publish();
            const found = page.data.filter((item) => item.rebuildable);
            addRows(found);
            await rebuildAll(found);
            // A batch cut short by Stop is scanned again next time.
            if (!signal.aborted) advance(page);
            return true;
          },
        });
      }
    } catch (error) {
      if (!isAbortError(error)) toast.error(errorText(error));
    } finally {
      totals.running = false;
      publish();
      end(controller);
    }
    const message = signal.aborted
      ? t('Stopped: :rebuilt rebuilt, :failed failed.', { rebuilt: totals.rebuilt, failed: totals.failed })
      : t('Fix all finished: :rebuilt rebuilt, :failed failed.', { rebuilt: totals.rebuilt, failed: totals.failed });
    if (totals.failed > 0) toast.error(message);
    else toast.success(message);
  };

  const toggle = (id: number, checked: boolean): void => {
    setSelected((current) => {
      const next = new Set(current);
      if (checked) next.add(id);
      else next.delete(id);
      return next;
    });
  };

  const settled = Object.values(states).filter((state) => ['done', 'failed', 'stopped'].includes(state.status)).length;
  const busy = activity !== 'idle';
  const listFull = untried.length >= SCAN_FOUND_CAP;

  const scanStatus = (): string => {
    if (activity === 'scanning') return t('Scanning…');
    const prefix = activity === 'collecting' ? `${t('Scanning…')} ` : '';
    const suffix = unchecked > 0 ? ` ${t(':unchecked could not be checked.', { unchecked: count(unchecked) })}` : '';
    const totals = { scanned: count(scanned), listed: count(candidates.length) };
    if (fixTotals !== null) return (finished ? t('Scanned :scanned items (all).', totals) : t('Scanned :scanned items.', totals)) + suffix;
    return prefix + (finished ? t('Scanned :scanned items (all); :listed listed need attention.', totals) : t('Scanned :scanned items; :listed listed need attention.', totals)) + suffix;
  };

  return (
    <AdminPage
      title={t('Thumbnails')}
      description={(
        <>
          {t('Media whose thumbnail or display copy is missing or bad. Thumbnails fill grids; display copies, at most 2048 pixels on the longest edge, are what viewers load instead of the original, and a HEIC photo\'s display copy is its JPEG preview. Rebuilding reads the original through the app, makes the image in this browser with the upload code, and swaps it in once the server has checked it. Approved media is rebuilt from its reviewed original; video posters need the transcoder and are only listed.')}
        </>
      )}
    >

      <div className="flex flex-wrap items-center gap-2" aria-label={t('Derivative')}>
        {(['thumbnail', 'display'] as const).map((option) => (
          <Button key={option} type="button" size="sm" variant={kind === option ? 'default' : 'outline'} disabled={busy} aria-pressed={kind === option} onClick={() => setKind(option)}>
            {KIND_LABELS[option]}
          </Button>
        ))}
      </div>

      <div className="flex flex-wrap items-center gap-2" aria-label={t('Media type')}>
        {(['all', 'photo', 'video'] as const).map((filter) => (
          <Button key={filter} type="button" size="sm" aria-pressed={type === filter} variant={type === filter ? 'default' : 'outline'} disabled={busy} onClick={() => setType(filter)}>
            {filter === 'all' ? t('All media') : filter === 'photo' ? t('Photos') : t('Videos')}
          </Button>
        ))}
        <span className="text-sm text-muted-foreground" aria-live="polite">{scanStatus()}</span>
      </div>

      <div className="flex flex-wrap gap-2">
        <Button type="button" size="sm" variant="outline" disabled={busy} onClick={() => void scanOnce(null, type)}>{t('Scan from the start')}</Button>
        <Button type="button" size="sm" variant="outline" disabled={busy || finished} onClick={() => void scanOnce(cursor, type)}>{t('Scan next batch')}</Button>
        <Button
          type="button"
          size="sm"
          variant="outline"
          disabled={busy || finished || listFull}
          title={listFull ? t(':scan_found_cap listed items are waiting: rebuild them first.', { scan_found_cap: SCAN_FOUND_CAP }) : undefined}
          onClick={() => void scanToEnd()}
        >
          {t('Scan to the end')}
        </Button>
        <Button type="button" size="sm" disabled={busy || selected.size === 0} onClick={() => void start(candidates.filter((item) => selected.has(item.id)))}>
          {tc('Rebuild selected (:count)', selected.size)}
        </Button>
        <Button type="button" size="sm" disabled={busy || rebuildable.length === 0} onClick={() => void start(rebuildable)}>
          {tc('Rebuild all listed (:count)', rebuildable.length)}
        </Button>
        <Button type="button" size="sm" disabled={busy || (finished && rebuildable.length === 0)} onClick={() => void fixAll()}>
          {t('Fix all')}
        </Button>
        {busy && <Button type="button" size="sm" variant="destructive" onClick={() => abortRef.current?.abort()}>{t('Stop')}</Button>}
      </div>

      {running !== null && (
        <div className="space-y-1">
          <progress className="h-2 w-full" max={running.total} value={Math.min(settled, running.total)} aria-label={t('Rebuild progress')} />
          <p className="text-sm text-muted-foreground">{tc(':settled of :count finished, :rebuild_concurrency at a time.', running.total, { settled: Math.min(settled, running.total), rebuild_concurrency: REBUILD_CONCURRENCY })}</p>
        </div>
      )}

      {fixTotals !== null && (
        <p className="text-sm" role="status" aria-label={t('Fix all progress')}>
          {fixProgressText(fixTotals)}
          {fixTotals.running ? '…' : '.'}{!fixTotals.running && finished ? ` ${t('Done.')}` : null}
        </p>
      )}

      {!busy && candidates.length === 0 ? (
        <p className="text-muted-foreground">{finished ? t('Nothing to rebuild.') : t('Nothing listed. Scan on.')}</p>
      ) : (
        <ul className="divide-y divide-border rounded-md border border-border">
          {candidates.map((item) => {
            const state = states[item.id];
            return (
              <li key={item.id} className="flex flex-wrap items-start gap-3 p-3" data-testid={`candidate-${item.id}`}>
                <label className="flex items-center pt-0.5">
                  <Checkbox
                    checked={selected.has(item.id)}
                    disabled={!item.rebuildable || busy}
                    onCheckedChange={(checked) => toggle(item.id, checked === true)}
                  />
                  <span className="sr-only">{t('Select :title', { title: item.title || item.original_filename })}</span>
                </label>
                <div className="min-w-0 flex-1 space-y-1 text-sm">
                  <a className="font-medium underline underline-offset-4" href={`/m/${item.ulid}`} target="_blank" rel="noreferrer">
                    {item.title || item.original_filename}
                  </a>
                  <p className="text-muted-foreground">
                    {mediaTypeLabel(item.type)} · {item.mime_type} · {item.moderation_status ? statusLabel(item.moderation_status) : t('Unknown')} ·{' '}
                    <a className="underline underline-offset-4" href={`/admin/users#user-${item.user.id ?? ''}`}>
                      {item.user.name ?? item.user.email ?? t('Account #:id', { id: item.user.id ?? '?' })}
                    </a>
                    {item.character_id !== null && ` ${t('(persona)')}`}
                  </p>
                  <div className="flex flex-wrap gap-1">
                    {item.issues.map((issue) => <Badge key={issue} variant="outline">{ISSUE_LABELS[issue] ?? issue}</Badge>)}
                    {!item.rebuildable && item.blocked_reason !== null && (
                      <Badge variant="secondary">{BLOCKED_LABELS[item.blocked_reason] ?? item.blocked_reason}</Badge>
                    )}
                  </div>
                  {state !== undefined && (
                    <p role={state.status === 'failed' ? 'alert' : 'status'} className={state.status === 'failed' ? 'text-destructive' : 'text-muted-foreground'}>
                      {STATUS_LABELS[state.status]}
                      {state.status === 'running' && state.step !== undefined && `: ${state.step}…`}
                      {state.error !== undefined && `: ${state.error}`}
                    </p>
                  )}
                </div>
                {state?.status === 'done' && (
                  <ProtectedImage
                    src={`/api/media/by-ulid/${item.ulid}/asset/${kind}`}
                    alt={kind === 'display' ? t('Rebuilt display copy') : t('Rebuilt thumbnail')}
                    loading="lazy"
                    className="h-16 w-16 rounded object-cover"
                  />
                )}
                <Button type="button" size="sm" variant="outline" disabled={!item.rebuildable || busy || state?.status === 'done'} onClick={() => void start([item])}>
                  {t('Rebuild')}
                </Button>
              </li>
            );
          })}
        </ul>
      )}
      <Toaster position="top-right" richColors closeButton />
    </AdminPage>
  );
}

const mountEl = document.getElementById('admin-media-thumbnails');
if (mountEl) {
  createRoot(mountEl).render(<AdminMediaThumbnailsPage />);
}
