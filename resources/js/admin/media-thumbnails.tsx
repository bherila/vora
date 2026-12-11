import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { ProtectedImage } from '@/components/protected-image';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { fetchWrapper } from '@/fetchWrapper';

import { type DerivativeKind, rebuildOne as defaultRebuildOne } from './thumbnails/rebuildOne';
import { type QueueUpdate, type RebuildStatus, runQueue } from './thumbnails/rebuildQueue';

/** Items rebuilt at once: each holds a decoded original in memory. */
export const REBUILD_CONCURRENCY = 2;
const BATCH_SIZE = 50;

export interface DerivativeCandidate {
  id: number;
  ulid: string;
  type: 'photo' | 'video';
  purpose: string | null;
  mime_type: string;
  title: string | null;
  original_filename: string;
  moderation_status: string | null;
  created_at: string | null;
  issues: string[];
  rebuildable: boolean;
  blocked_reason: string | null;
  user: { id: number | null; name: string | null; email: string | null };
  character_id: number | null;
}

interface ScanResponse {
  data: DerivativeCandidate[];
  meta: { scanned: number; unchecked: number; next_cursor: number | null };
}

interface ItemState {
  status: RebuildStatus;
  step?: string;
  error?: string;
}

type TypeFilter = 'all' | 'photo' | 'video';

const ISSUE_LABELS: Record<string, string> = {
  missing: 'Missing',
  preview_missing: 'HEIC preview missing',
  object_missing: 'Object missing',
  empty: 'Empty object',
  oversized: 'Oversized',
  reviewed_copy_missing: 'No reviewed copy',
};

const BLOCKED_LABELS: Record<string, string> = {
  needs_transcoder: 'Video poster: needs the transcoder',
  chosen_poster: 'Poster chosen by the owner: never replaced',
  review_snapshot: 'Review copy exists: review the item instead',
  rejected: 'Rejected',
  unavailable: 'Unavailable',
};

const STATUS_LABELS: Record<RebuildStatus, string> = {
  queued: 'Queued',
  running: 'Working',
  done: 'Rebuilt',
  failed: 'Failed',
  stopped: 'Stopped',
};

function errorText(error: unknown): string {
  return typeof error === 'string' && error !== '' ? error : 'Request failed.';
}

interface AdminMediaThumbnailsPageProps {
  /** Injected in tests; the page otherwise rebuilds in this browser. */
  rebuild?: (mediaId: number, kind: DerivativeKind, signal: AbortSignal, step: (label: string) => void) => Promise<void>;
}

export function AdminMediaThumbnailsPage({ rebuild = defaultRebuildOne }: AdminMediaThumbnailsPageProps) {
  const [type, setType] = useState<TypeFilter>('all');
  const [candidates, setCandidates] = useState<DerivativeCandidate[]>([]);
  const [cursor, setCursor] = useState<number | null>(null);
  const [scanned, setScanned] = useState(0);
  const [unchecked, setUnchecked] = useState(0);
  const [finished, setFinished] = useState(false);
  const [scanning, setScanning] = useState(false);
  const [selected, setSelected] = useState<Set<number>>(() => new Set());
  const [states, setStates] = useState<Record<number, ItemState>>({});
  const [running, setRunning] = useState<{ total: number } | null>(null);
  const abortRef = useRef<AbortController | null>(null);

  useEffect(() => () => abortRef.current?.abort(), []);

  const scan = async (from: number | null, filter: TypeFilter): Promise<void> => {
    setScanning(true);
    try {
      const query = new URLSearchParams({ kind: 'thumbnail', limit: String(BATCH_SIZE) });
      if (from !== null) query.set('cursor', String(from));
      if (filter !== 'all') query.set('type', filter);
      const response = (await fetchWrapper.get(`/api/admin/media/thumbnails/scan?${query.toString()}`)) as ScanResponse;
      setCandidates(response.data);
      setSelected(new Set());
      setStates({});
      setScanned((count) => (from === null ? 0 : count) + response.meta.scanned);
      setUnchecked((count) => (from === null ? 0 : count) + response.meta.unchecked);
      setCursor(response.meta.next_cursor);
      setFinished(response.meta.next_cursor === null);
    } catch (error) {
      toast.error(errorText(error));
    } finally {
      setScanning(false);
    }
  };

  useEffect(() => {
    void scan(null, type);
    // eslint-disable-next-line react-hooks/exhaustive-deps -- rescan from the start only when the type filter changes
  }, [type]);

  const rebuildable = candidates.filter((item) => item.rebuildable);

  const start = async (items: DerivativeCandidate[]): Promise<void> => {
    const queue = items.filter((item) => item.rebuildable && states[item.id]?.status !== 'done');
    if (queue.length === 0 || running !== null) return;
    const controller = new AbortController();
    abortRef.current = controller;
    setRunning({ total: queue.length });
    const onUpdate = (update: QueueUpdate): void => {
      const next: ItemState = { status: update.status };
      if (update.step !== undefined) next.step = update.step;
      if (update.error !== undefined) next.error = update.error;
      setStates((current) => ({ ...current, [update.id]: next }));
    };
    const summary = await runQueue(queue, (item, signal, step) => rebuild(item.id, 'thumbnail', signal, step), {
      concurrency: REBUILD_CONCURRENCY,
      signal: controller.signal,
      onUpdate,
    });
    abortRef.current = null;
    setRunning(null);
    const stopped = summary.stopped > 0 ? `, ${summary.stopped} stopped` : '';
    if (summary.failed > 0) toast.error(`${summary.done} rebuilt, ${summary.failed} failed${stopped}.`);
    else toast.success(`${summary.done} rebuilt${stopped}.`);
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
  const busy = running !== null;

  return (
    <div className={`${BROWSING_PAGE_WIDTH} space-y-6 px-4 py-8`}>
      <div className="space-y-1">
        <h1 className="text-2xl font-bold">Thumbnail rebuild</h1>
        <p className="text-muted-foreground">
          Media whose thumbnail or HEIC display preview is missing or bad. Rebuilding reads the original through the app, makes the
          image in this browser with the upload code, and swaps it in once the server has checked it. Approved media is rebuilt from
          its reviewed original; video posters need the transcoder and are only listed.
        </p>
      </div>

      <div className="flex flex-wrap items-center gap-2" aria-label="Media type">
        {(['all', 'photo', 'video'] as const).map((filter) => (
          <Button key={filter} type="button" size="sm" variant={type === filter ? 'default' : 'outline'} disabled={busy || scanning} onClick={() => setType(filter)}>
            {filter === 'all' ? 'All media' : filter === 'photo' ? 'Photos' : 'Videos'}
          </Button>
        ))}
        <span className="text-sm text-muted-foreground" aria-live="polite">
          {scanning ? 'Scanning…' : `Scanned ${scanned} items${finished ? ' (all)' : ''}; ${candidates.length} need attention in this batch.`}
          {unchecked > 0 && ` ${unchecked} could not be checked.`}
        </span>
      </div>

      <div className="flex flex-wrap gap-2">
        <Button type="button" size="sm" variant="outline" disabled={busy || scanning} onClick={() => void scan(null, type)}>Scan from the start</Button>
        <Button type="button" size="sm" variant="outline" disabled={busy || scanning || finished} onClick={() => void scan(cursor, type)}>Scan next batch</Button>
        <Button type="button" size="sm" disabled={busy || selected.size === 0} onClick={() => void start(candidates.filter((item) => selected.has(item.id)))}>
          Rebuild selected ({selected.size})
        </Button>
        <Button type="button" size="sm" disabled={busy || rebuildable.length === 0} onClick={() => void start(rebuildable)}>
          Rebuild all in this batch ({rebuildable.length})
        </Button>
        {busy && <Button type="button" size="sm" variant="destructive" onClick={() => abortRef.current?.abort()}>Stop</Button>}
      </div>

      {running !== null && (
        <div className="space-y-1">
          <progress className="h-2 w-full" max={running.total} value={Math.min(settled, running.total)} aria-label="Rebuild progress" />
          <p className="text-sm text-muted-foreground">{Math.min(settled, running.total)} of {running.total} finished, {REBUILD_CONCURRENCY} at a time.</p>
        </div>
      )}

      {!scanning && candidates.length === 0 ? (
        <p className="text-muted-foreground">{finished ? 'Nothing to rebuild.' : 'Nothing in this batch. Scan the next one.'}</p>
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
                  <span className="sr-only">Select {item.title || item.original_filename}</span>
                </label>
                <div className="min-w-0 flex-1 space-y-1 text-sm">
                  <a className="font-medium underline underline-offset-4" href={`/m/${item.ulid}`} target="_blank" rel="noreferrer">
                    {item.title || item.original_filename}
                  </a>
                  <p className="text-muted-foreground">
                    {item.type} · {item.mime_type} · {item.moderation_status ?? 'unknown'} ·{' '}
                    <a className="underline underline-offset-4" href={`/admin/users#user-${item.user.id ?? ''}`}>
                      {item.user.name ?? item.user.email ?? `Account #${item.user.id ?? '?'}`}
                    </a>
                    {item.character_id !== null && ' (persona)'}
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
                  <ProtectedImage src={`/api/media/by-ulid/${item.ulid}/asset/thumbnail`} alt="Rebuilt thumbnail" className="h-16 w-16 rounded object-cover" />
                )}
                <Button type="button" size="sm" variant="outline" disabled={!item.rebuildable || busy || state?.status === 'done'} onClick={() => void start([item])}>
                  Rebuild
                </Button>
              </li>
            );
          })}
        </ul>
      )}
      <Toaster position="top-right" richColors closeButton />
    </div>
  );
}

const mountEl = document.getElementById('admin-media-thumbnails');
if (mountEl) {
  createRoot(mountEl).render(<AdminMediaThumbnailsPage />);
}
