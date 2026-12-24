import { Layers, Video } from 'lucide-react';

import { t, tc } from '@/lib/i18n';
import { formatClock } from '@/media/videoTime';

/** The "LIVE" tile badge for a Live Photo. */
export function LiveBadge({ overlay = false }: { overlay?: boolean }) {
  return <span className={overlay
    ? 'rounded bg-black/65 px-1 py-0.5 text-[11px] font-semibold tracking-wide text-white'
    : 'rounded border px-1.5 py-0.5 text-xs font-semibold tracking-wide'}>
    <span aria-hidden="true">{t('LIVE')}</span><span className="sr-only">{t('Live Photo')}</span>
  </span>;
}

interface VersionsBadgeProps {
  /** Versions of the photo the viewer can see, this one included. */
  count: number;
  /** Whether this tile is the preferred version. */
  preferred?: boolean;
}

/**
 * How many versions of one photo a tile stands for: copies from different
 * uploaders, or one uploader's edits. Reads "3 versions" to screen readers.
 */
export function VersionsBadge({ count, preferred = false }: VersionsBadgeProps) {
  return <span className="flex items-center gap-0.5 rounded bg-black/65 px-1 py-0.5 text-[11px] text-white" data-test="tile-versions-badge">
    <Layers aria-hidden="true" className="size-3" />
    <span aria-hidden="true">{count}</span>
    <span className="sr-only">{preferred ? tc(':count versions · Preferred', count) : tc(':count versions', count)}</span>
  </span>;
}

/** A video's length as a tile label: `0:08`, `1:15`, `1:02:30`; a clip under a second reads `0:01`. */
export function tileDuration(durationMs: number): string {
  return formatClock(durationMs > 0 ? Math.max(1, Math.round(durationMs / 1000)) : 0);
}

interface TileTypeBadgesProps {
  type: 'photo' | 'video';
  /** A video's length, when the transcoder has reported it. */
  durationMs?: number | null | undefined;
  /** Whether the photo is a Live Photo. */
  live?: boolean;
  /** Start the top-left badge past a selection checkbox in that corner. */
  clearSelection?: boolean;
}

/**
 * What kind of item a grid tile is, at a glance: a video camera (top left) and
 * the length (bottom right) on videos, LIVE on Live Photos, nothing on plain
 * photos. Shared by the Explore and upload grids. Purely visual: the tile's own
 * label names the item, and these add "Video" or "Live Photo" for screen readers.
 */
export function TileTypeBadges({ type, durationMs = null, live = false, clearSelection = false }: TileTypeBadgesProps) {
  const corner = `pointer-events-none absolute top-1.5 ${clearSelection ? 'left-11' : 'left-1.5'}`;
  if (type === 'video') {
    return <>
      <span className={`${corner} flex h-5 w-6 items-center justify-center rounded bg-black/65 text-white`} data-test="tile-video-badge">
        <Video aria-hidden="true" className="size-4" strokeWidth={2} />
        <span className="sr-only">{t('Video')}</span>
      </span>
      {durationMs !== null && durationMs > 0 && <span className="pointer-events-none absolute bottom-1.5 right-1.5 text-xs font-semibold text-white drop-shadow-[0_1px_2px_rgba(0,0,0,0.7)]" data-test="tile-video-duration">
        <span className="sr-only">, </span>{tileDuration(durationMs)}
      </span>}
    </>;
  }

  return live ? <span className={corner}><LiveBadge overlay /></span> : null;
}
