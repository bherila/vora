import { useEffect, useMemo, useRef, useState } from 'react';

import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { type DebugMarks, formatDebugReading, nextMarks, type TileCounts, type UploadDebugMode } from '@/media/uploadDebug';
import { type QueueStats } from '@/media/uploadQueueStore';
import { type TileStatus } from '@/media/useUploadGrid';

/** A gap between frames longer than this counts as a stall. */
const STALL_MS = 50;
const POLL_MS = 1_000;

export function countTiles(tiles: readonly { status: TileStatus }[]): TileCounts {
  const counts: TileCounts = { total: tiles.length, uploading: 0, uploaded: 0, failed: 0 };
  for (const tile of tiles) {
    if (tile.status === 'preparing' || tile.status === 'uploading') counts.uploading++;
    else if (tile.status === 'uploaded') counts.uploaded++;
    else if (tile.status === 'failed') counts.failed++;
  }
  return counts;
}

/** Longest gaps between animation frames while the page is visible. Started only by the readout. */
function useFrameStalls(): { stalls: number; longestMs: number } {
  const [frames, setFrames] = useState({ stalls: 0, longestMs: 0 });
  const totals = useRef({ stalls: 0, longestMs: 0 });
  useEffect(() => {
    let last: number | null = null;
    let handle = 0;
    const tick = (now: number): void => {
      if (last !== null && document.visibilityState === 'visible') {
        const gap = now - last;
        if (gap > STALL_MS) totals.current = { stalls: totals.current.stalls + 1, longestMs: Math.max(totals.current.longestMs, gap) };
      }
      last = now;
      handle = requestAnimationFrame(tick);
    };
    // Hidden pages get no frames: that wait is not a stall.
    const reset = (): void => { last = null; };
    document.addEventListener('visibilitychange', reset);
    handle = requestAnimationFrame(tick);
    const publish = window.setInterval(() => setFrames({ ...totals.current }), POLL_MS);
    return () => {
      cancelAnimationFrame(handle);
      window.clearInterval(publish);
      document.removeEventListener('visibilitychange', reset);
    };
  }, []);
  return frames;
}

interface UploadDebugReadoutProps {
  mode: UploadDebugMode;
  tiles: readonly { status: TileStatus }[];
  kept: { stored: number; bytes: number };
  stats: () => QueueStats | null;
  className?: string;
}

/**
 * The opt-in #510 measurement readout. Shown only on the owner's own upload
 * page when the local flag is set. Counters, byte totals and times only; it
 * sends nothing and writes no logs. "Copy" puts the same lines on the
 * clipboard for the person recording the run.
 */
export function UploadDebugReadout({ mode, tiles, kept, stats, className }: UploadDebugReadoutProps) {
  const counts = useMemo(() => countTiles(tiles), [tiles]);
  const frames = useFrameStalls();
  const [marks, setMarks] = useState<DebugMarks>({ selected: null, firstUpload: null, firstStored: null, allUploaded: null });
  const [snapshot, setSnapshot] = useState<{ stats: QueueStats | null; usage: number | null; quota: number | null; peakUsage: number | null }>(
    { stats: null, usage: null, quota: null, peakUsage: null });
  const [copied, setCopied] = useState(false);
  const statsRef = useRef(stats);
  useEffect(() => { statsRef.current = stats; });

  useEffect(() => {
    setMarks((current) => {
      const next = nextMarks(current, counts, kept.stored, performance.now());
      return (Object.keys(next) as (keyof DebugMarks)[]).some((key) => next[key] !== current[key]) ? next : current;
    });
  }, [counts, kept.stored]);

  useEffect(() => {
    let live = true;
    const poll = async (): Promise<void> => {
      let estimate: StorageEstimate | null = null;
      try {
        estimate = typeof navigator.storage?.estimate === 'function' ? await navigator.storage.estimate() : null;
      } catch { /* No estimate on this browser. */ }
      if (!live) return;
      const usage = estimate?.usage ?? null;
      setSnapshot((current) => ({
        stats: statsRef.current(),
        usage,
        quota: estimate?.quota ?? null,
        peakUsage: usage === null ? current.peakUsage : Math.max(current.peakUsage ?? 0, usage),
      }));
    };
    void poll();
    const timer = window.setInterval(() => { void poll(); }, POLL_MS);
    return () => { live = false; window.clearInterval(timer); };
  }, []);

  const lines = formatDebugReading({
    mode, tiles: counts, kept: { files: kept.stored, bytes: kept.bytes }, stats: snapshot.stats,
    estimate: { usage: snapshot.usage, quota: snapshot.quota, peakUsage: snapshot.peakUsage }, frames, marks,
  });

  const copy = (): void => {
    void navigator.clipboard?.writeText(lines.join('\n')).then(() => setCopied(true), () => setCopied(false));
  };

  return <section aria-label={t('Upload measurement')} className={cn('rounded-lg border border-dashed px-3 py-2 font-mono text-[12px] leading-snug', className)}>
    <div className="mb-1 flex items-center justify-between gap-2 font-sans text-[12px] font-semibold">
      <span>{t('Upload measurement (this device only)')}</span>
      <button type="button" className="underline underline-offset-[3px]" onClick={copy}>{copied ? t('Copied') : t('Copy')}</button>
    </div>
    {lines.map((line) => <p key={line.slice(0, line.indexOf(':'))}>{line}</p>)}
  </section>;
}
