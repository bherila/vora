import { Icon } from 'bwh-ui';
import { type ReactNode, useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { formatNumber, t, tc } from '@/lib/i18n';
import { formatBytes } from '@/media/types';

import { type DerivativeKind, rebuildOne } from '../thumbnails/rebuildOne';
import { type QueueUpdate, runQueue } from '../thumbnails/rebuildQueue';
import { isAbortError } from '../thumbnails/retry';
import { createScanPacer, type FetchScanPage, fetchScanPage, SCAN_MIN_INTERVAL_MS, scanLoop } from '../thumbnails/scan';
import { AllDone, QueueRow, QueueRows, QueueSection, Strip, UploadedName } from './parts';
import { type FetchPhotoPage, fetchPhotoPage, fromCandidate, mergePhotos, type PhotoToConvert } from './photoList';
import { clockTime, longDuration, secondsSince } from './time';
import type { PhotosStatus } from './types';

/** Photos converted at once: each holds a decoded original in memory. */
export const CONVERT_CONCURRENCY = 2;
/** The most rows a long run keeps; its progress counts every photo. */
export const ROWS_KEPT = 200;
/** A storage check stops at this many photos: converting them comes first. */
export const FOUND_CAP = 200;

const GRID = 'md:grid-cols-[minmax(0,5fr)_minmax(0,5fr)_minmax(8rem,3fr)]';

type Rebuild = (mediaId: number, kind: DerivativeKind, signal: AbortSignal, step: (label: string) => void) => Promise<void>;

interface PhotosTabProps {
  photos: PhotosStatus;
  /** The server's time now, in milliseconds. */
  now: number;
  /** Asks for the page's status again after a change. */
  onChanged: () => void;
  /** Injected in tests; photos are otherwise converted in this browser. */
  rebuild?: Rebuild;
  fetchPage?: FetchPhotoPage;
  scanPage?: FetchScanPage;
  scanIntervalMs?: number;
}

function errorText(error: unknown): string {
  return error instanceof Error && error.message !== '' ? error.message : t('Request failed.');
}

function MissingCopies({ photo }: { photo: PhotoToConvert }) {
  const display = photo.missing.includes('display');
  const lines: [string, string][] = [];
  if (display && photo.heic && !photo.oversized) {
    lines.push([t('The copy people see'), t('Nobody can view this photo')]);
  } else if (display) {
    const slow = photo.oversized ? t('It’s bigger than it should be, so it loads slowly')
      : photo.size_bytes === null ? t('People load the original') : t('People load the :size original', { size: formatBytes(photo.size_bytes) });
    lines.push([t('Copy for viewing'), slow]);
  }
  if (photo.missing.includes('thumbnail')) {
    lines.push([t('Small picture for the gallery'), photo.oversized ? t('It’s bigger than it should be, so it loads slowly') : t('The gallery shows a blank tile')]);
  }
  return <div className="space-y-1.5">{lines.map(([what, effect]) => <p key={what} className="text-ui-fg">{what}<span className="block text-ui-fg-muted">{effect}</span></p>)}</div>;
}

function ConvertStatus({ photo, update }: { photo: PhotoToConvert; update: QueueUpdate | undefined }): ReactNode {
  switch (update?.status) {
    case 'queued': return <span className="text-ui-fg-muted">{t('Queued')}</span>;
    case 'running': return <span className="font-medium text-ui-heading">{t('Converting')}</span>;
    case 'done': return <span className="inline-flex items-center gap-1.5 font-medium text-ui-ok"><Icon name="circle-check" />{t('Done')}</span>;
    case 'failed': return <><span className="font-medium text-ui-alert">{t('Couldn’t convert')}</span><span className="block text-ui-fg-muted wrap-anywhere">{update.error}</span></>;
    default: return <span className="text-ui-fg-muted">{photo.blocked ? t('Review this photo first') : t('Not converted yet')}</span>;
  }
}

function DuplicateCheck({ duplicates, now }: { duplicates: NonNullable<PhotosStatus['duplicates']>; now: number }) {
  const { waiting, oldest_at: oldest, worker } = duplicates;
  const longest = t('The longest wait is :time.', { time: longDuration(secondsSince(oldest, now)) });
  if (worker.state === 'stopped') {
    return (
      <Strip tone="alert" icon="copy" title={t('The duplicate check hasn’t run for :time', { time: longDuration(secondsSince(worker.seen_at, now)) })}>
        {tc(':count new photo is waiting for it.|:count new photos are waiting for it.', waiting)}{' '}
        {t('Photos can still be viewed. Check that the image worker is running on the host.')}
      </Strip>
    );
  }
  return (
    <Strip tone="accent" icon="copy" title={waiting === 0 ? t('Every photo has been checked for duplicates') : tc('Checking :count new photo for duplicates|Checking :count new photos for duplicates', waiting)}>
      {t('This one runs on the server. Photos can be viewed while they wait.')}{waiting > 0 && ` ${longest}`}
    </Strip>
  );
}

export function PhotosTab({ photos, now, onChanged, rebuild = rebuildOne, fetchPage = fetchPhotoPage, scanPage = fetchScanPage, scanIntervalMs = SCAN_MIN_INTERVAL_MS }: PhotosTabProps) {
  const [rows, setRows] = useState<PhotoToConvert[]>([]);
  const [cursor, setCursor] = useState<number | null>(null);
  const [loaded, setLoaded] = useState<'no' | 'loading' | 'yes' | 'failed'>('no');
  const [updates, setUpdates] = useState<Record<number, QueueUpdate>>({});
  const [run, setRun] = useState<{ total: number; settled: number } | null>(null);
  const [checked, setChecked] = useState<number | null>(null);
  const abort = useRef<AbortController | null>(null);
  const pacer = useRef(createScanPacer(scanIntervalMs));

  const busy = run !== null || checked !== null;
  const toConvert = rows.filter((row) => !row.blocked);
  const extras = rows.filter((row) => row.extra && !row.blocked).length;
  const total = Math.max(toConvert.length, photos.missing + extras);

  const loadPage = useCallback(async (from: number | null): Promise<void> => {
    setLoaded('loading');
    try {
      const page = await fetchPage(from, new AbortController().signal);
      setRows((current) => mergePhotos(from === null ? [] : current, page.items));
      setCursor(page.next);
      setLoaded('yes');
    } catch (error) {
      setLoaded(from === null ? 'failed' : 'yes');
      if (from !== null) toast.error(errorText(error));
    }
  }, [fetchPage]);

  useEffect(() => {
    void loadPage(null);
    return () => abort.current?.abort();
  }, [loadPage]);

  /** Converts what is listed, then page after page of the rest, until the end or Stop. */
  const convertAll = async (): Promise<void> => {
    const controller = new AbortController();
    abort.current = controller;
    const { signal } = controller;
    let list = rows;
    let next = cursor;
    let batch = toConvert;
    const tally = { done: 0, failed: 0 };
    const outcomes = new Map<number, QueueUpdate>();
    const seen = new Set(rows.map((row) => row.id));
    setUpdates({});
    setRun({ total, settled: 0 });
    try {
      for (;;) {
        const summary = await runQueue(batch, async (photo, itemSignal, step) => {
          for (const kind of photo.missing) {
            await rebuild(photo.id, kind, itemSignal, step);
          }
        }, {
          concurrency: CONVERT_CONCURRENCY,
          signal,
          onUpdate: (update) => {
            outcomes.set(update.id, update);
            setUpdates((current) => ({ ...current, [update.id]: update }));
            if (update.status === 'done' || update.status === 'failed') setRun((current) => current && { ...current, settled: current.settled + 1 });
          },
        });
        tally.done += summary.done;
        tally.failed += summary.failed;
        if (signal.aborted || next === null) break;
        const page = await fetchPage(next, signal);
        next = page.next;
        const fresh = page.items.filter((item) => !seen.has(item.id));
        fresh.forEach((item) => seen.add(item.id));
        batch = fresh;
        // Converted photos make room; a failure stays, with its reason.
        list = mergePhotos(list.filter((row) => outcomes.get(row.id)?.status !== 'done'), fresh).slice(-ROWS_KEPT);
        setRows(list);
        setCursor(next);
      }
    } catch (error) {
      if (!isAbortError(error)) toast.error(errorText(error));
    }
    if (abort.current !== controller) return;
    abort.current = null;
    // What was converted leaves the list. A failure stays, with its reason.
    const left = list.filter((row) => outcomes.get(row.id)?.status !== 'done');
    setRows(left);
    setUpdates(Object.fromEntries([...outcomes].filter(([, update]) => update.status === 'failed')));
    setRun(null);
    onChanged();
    if (left.length === 0 && next !== null) void loadPage(next);
    const done = tc(':count photo converted.|:count photos converted.', tally.done);
    if (tally.failed > 0) toast.error(`${done} ${tc('Couldn’t convert :count photo.|Couldn’t convert :count photos.', tally.failed)}`);
    else toast.success(done);
  };

  /** Looks in storage for copies that the database says are there. */
  const checkStorage = async (): Promise<void> => {
    const controller = new AbortController();
    abort.current = controller;
    const { signal } = controller;
    let list = rows;
    let looked = 0;
    let capped = false;
    let unchecked = 0;
    setChecked(0);
    setUpdates({});
    try {
      for (const kind of ['thumbnail', 'display'] as const) {
        await scanLoop(scanPage, {
          from: null, type: 'photo', kind, signal, pacer: pacer.current,
          onPage: (page) => {
            looked += page.meta.scanned;
            unchecked += page.meta.unchecked;
            list = mergePhotos(list, page.data.map((found) => fromCandidate(found, kind)).filter((row) => row !== null));
            setRows(list);
            setChecked(looked);
            capped = list.filter((row) => row.extra && !row.blocked).length >= FOUND_CAP;
            return !capped;
          },
        });
        if (capped) break;
      }
      const found = list.filter((row) => row.extra).length;
      if (unchecked > 0) toast.error(tc('Storage didn’t answer for :count copy. Check again later.|Storage didn’t answer for :count copies. Check again later.', unchecked));
      else if (capped) toast.info(t('Convert these photos first, then check again for the rest.'));
      else if (found > 0) toast.info(tc('Found :count photo whose copy is lost or damaged.|Found :count photos whose copies are lost or damaged.', found));
      else toast.success(t('Every copy is in storage.'));
    } catch (error) {
      if (!isAbortError(error)) toast.error(errorText(error));
    }
    if (abort.current !== controller) return;
    abort.current = null;
    setChecked(null);
    onChanged();
  };

  const stop = <Button type="button" variant="outline" onClick={() => abort.current?.abort()}>{t('Stop')}</Button>;
  const checkedAgo = photos.checked_at === null ? t('Storage hasn’t been checked yet.') : t('Last checked :time.', { time: clockTime(photos.checked_at, now) });

  return (
    <div className="space-y-6">
      <p className="max-w-[70ch] text-sm text-ui-fg-muted">
        {t('Photos are converted on the phone or computer that uploads them, so they don’t wait in a line here. This page lists the ones that arrived with a copy missing.')}
      </p>

      {run !== null && (
        <div className="space-y-3 rounded-xl bg-ui-panel px-4 py-4 text-ui-fg">
          <div className="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
            <div className="min-w-0 space-y-0.5">
              <p className="font-semibold text-ui-fg">{tc('Converting :count photo in this browser|Converting :count photos in this browser', run.total)}</p>
              <p className="text-sm text-ui-fg-muted">{t('Keep this page open. If you leave, the rest stay on the list.')}</p>
            </div>
            <div className="flex items-center gap-4">
              <span role="status" className="text-sm font-semibold tabular-nums">{t(':done of :total done', { done: formatNumber(Math.min(run.settled, run.total)), total: formatNumber(run.total) })}</span>
              {stop}
            </div>
          </div>
          <progress className="block h-1.5 w-full overflow-hidden rounded-full [&::-moz-progress-bar]:bg-primary [&::-webkit-progress-bar]:bg-ui-line [&::-webkit-progress-value]:bg-primary" max={run.total} value={Math.min(run.settled, run.total)} aria-label={t('Photos converted')} />
        </div>
      )}

      {loaded === 'failed' && (
        <div role="alert" className="flex flex-wrap items-center gap-3 rounded-xl bg-ui-panel px-4 py-4 text-sm">
          {t('Couldn’t load the photos.')}<Button type="button" size="sm" variant="outline" onClick={() => void loadPage(null)}>{t('Try again')}</Button>
        </div>
      )}
      {rows.length > 0 ? (
        <QueueSection
          id="photos-missing"
          title={t('Missing a copy')}
          count={Math.max(rows.length, photos.missing + rows.filter((row) => row.extra).length)}
          note={t('People see these slowly, or not at all')}
          action={run === null && <Button type="button" className="max-sm:w-full" disabled={busy || toConvert.length === 0} onClick={() => void convertAll()}>{tc('Convert :count photo in this browser|Convert all :count in this browser', total)}</Button>}
        >
          <QueueRows labelledBy="photos-missing" columns={[t('Photo'), t('What’s missing'), t('Status')]} grid={GRID}>
            {rows.map((photo) => (
              <QueueRow key={photo.id} grid={GRID}>
                <UploadedName item={photo} kind="photo" />
                <MissingCopies photo={photo} />
                <div className="min-w-0 md:text-right"><ConvertStatus photo={photo} update={updates[photo.id]} /></div>
              </QueueRow>
            ))}
          </QueueRows>
          {cursor !== null && run === null && <Button type="button" variant="secondary" disabled={loaded === 'loading' || busy} onClick={() => void loadPage(cursor)}>{t('Show more')}</Button>}
        </QueueSection>
      ) : loaded === 'yes' && (
        <AllDone title={t('Every photo has its copies')}>{t('Nothing needs converting.')}</AllDone>
      )}

      {photos.duplicates !== null && <DuplicateCheck duplicates={photos.duplicates} now={now} />}

      <Strip
        tone="accent"
        icon="search"
        title={t('Check storage')}
        end={checked === null
          ? <Button type="button" variant="outline" disabled={busy} onClick={() => void checkStorage()}>{t('Check all photos')}</Button>
          : stop}
      >
        {checked === null
          ? <>{t('Looks at every photo’s copies in storage and finds the ones that are lost or damaged.')} {checkedAgo}</>
          : <span role="status">{tc('Checked :count copy so far. Keep this page open.|Checked :count copies so far. Keep this page open.', checked)}</span>}
      </Strip>
    </div>
  );
}
