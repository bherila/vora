import { useEffect, useRef, useState } from 'react';

import { formatNumber, t } from '@/lib/i18n';
import { formatBytes } from '@/media/types';
import { type GridTile, isBusy } from '@/media/useUploadGrid';

interface Sample {
  at: number;
  sent: number;
}

function transferred(tile: GridTile): number {
  if (tile.status === 'uploaded') return 100;
  return tile.status === 'uploading' ? tile.progress : 0;
}

function timeLeft(seconds: number): string {
  if (seconds < 60) return t(':count sec', { count: Math.ceil(seconds) });
  if (seconds < 3600) return t(':count min', { count: Math.round(seconds / 60) });
  return t(':count hr', { count: formatNumber(seconds / 3600, { minimumFractionDigits: 1, maximumFractionDigits: 1 }) });
}

/** Average across the job, including pauses between uploads and preparing the next files. */
function sample(tiles: readonly GridTile[], recent: Sample[]): string | null {
  const now = performance.now();
  let total = 0;
  let sent = 0;
  for (const tile of tiles) {
    if (!tile.file || tile.status === 'skipped' || tile.status === 'failed') continue;
    // Direct upload reports a single percentage for the still and its Live clip.
    const size = tile.file.size + (tile.liveClip?.file.size ?? 0);
    total += size;
    sent += size * transferred(tile) / 100;
  }

  // A short moving window smooths bursts. Use actual elapsed time even when
  // the browser throttles timers. One progress jump alone isn't a rate.
  recent.push({ at: now, sent });
  while (recent[0] && now - recent[0].at > 12_000) recent.shift();
  const first = recent[0];
  if (!first || now - first.at < 4_000 || sent >= total) return null;
  if (now - first.at >= 6_000 && !recent.some((point) => now - point.at <= 6_000 && point.sent < sent)) {
    // A stalled transfer needs fresh evidence when it starts moving again.
    recent.splice(0, recent.length - 1);
    return null;
  }
  if (!recent.some((point) => point.sent > first.sent && point.sent < sent)) return null;

  const speed = (sent - first.sent) * 1000 / (now - first.at);
  if (speed < 1) return null;
  return t(':speed/s · ~:time left', { speed: formatBytes(Math.round(speed)), time: timeLeft((total - sent) / speed) });
}

/** Estimate only the current local job. Discard history on retries and changes to the queue. */
export function useUploadEstimate(tiles: readonly GridTile[], online: boolean): string | null {
  const [estimate, setEstimate] = useState<string | null>(null);
  const active = online && tiles.some(isBusy);
  const latest = useRef(tiles);
  const recent = useRef<Sample[]>([]);

  useEffect(() => {
    const previous = latest.current;
    latest.current = tiles;
    if (!active || previous.length !== tiles.length || tiles.some((tile, index) => {
      const before = previous[index];
      if (before === tile) return false;
      return !before || before.id !== tile.id || (before.status === 'failed' && isBusy(tile))
        || transferred(tile) < transferred(before);
    })) {
      recent.current = [];
      setEstimate(null);
    }
  }, [tiles, active]);

  useEffect(() => {
    if (!active) return;
    const update = (): void => setEstimate(sample(latest.current, recent.current));
    update();
    const timer = window.setInterval(update, 1000);
    return () => window.clearInterval(timer);
  }, [active]);

  return active ? estimate : null;
}
