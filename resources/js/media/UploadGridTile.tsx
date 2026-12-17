import { Check, Hourglass, Info, LoaderCircle, X } from 'lucide-react';
import { memo, type ReactNode, useEffect, useRef, useState } from 'react';

import { cn } from '@/lib/utils';
import { heifMimeType } from '@/media/heifPhoto';
import { TileTypeBadges } from '@/media/TileBadges';
import { requestPreview } from '@/media/uploadPreview';
import type { GridTile } from '@/media/useUploadGrid';
import { safeLocalBlobUrl } from '@/security/dom-url';

/** Circumference of the progress ring (r = 16), rounded up so 100% closes it. */
const RING = 101;

interface TilePreviewProps {
  tile: GridTile;
}

/** Reuse the upload's small derivative. While it waits, preview only nearby files. */
function TilePreview({ tile }: TilePreviewProps) {
  const [url, setUrl] = useState<string | null>(null);
  const placeholder = useRef<HTMLSpanElement>(null);
  const { file, preview, type } = tile;
  useEffect(() => {
    if (!file || typeof URL.createObjectURL !== 'function') return;
    let local: string | null = null;
    const show = (blob: Blob): void => {
      local = URL.createObjectURL(blob);
      setUrl(safeLocalBlobUrl(local));
    };
    let cancel: (() => void) | undefined;
    if (preview) show(preview);
    else if (type === 'photo' && heifMimeType(file) === null && placeholder.current) {
      cancel = requestPreview(file, placeholder.current, show);
    }
    return () => {
      cancel?.();
      if (local) URL.revokeObjectURL(local);
    };
  }, [file, preview, type]);

  const src = url ?? tile.thumbnailUrl;
  if (src) return <img src={src} alt="" loading="lazy" decoding="async" className="absolute inset-0 size-full object-cover" />;
  const extension = tile.name.includes('.') ? `.${tile.name.split('.').pop()?.toUpperCase()}` : '';
  return <span ref={placeholder} aria-hidden="true" className="absolute inset-0 flex items-center justify-center text-[13px] font-semibold text-muted-foreground">
    {tile.type === null || (file && heifMimeType(file) !== null) ? extension : ''}
  </span>;
}

interface ProgressRingProps {
  percent: number;
  label: string;
  compact: boolean;
  spinning?: boolean;
}

function ProgressRing({ percent, label, compact, spinning = false }: ProgressRingProps) {
  const size = compact ? 36 : 44;
  return <span className="pointer-events-none absolute inset-0 flex flex-col items-center justify-center gap-1 text-white">
    <svg width={size} height={size} viewBox="0 0 40 40" aria-hidden="true" className={spinning ? 'animate-spin motion-reduce:animate-[spin_2.4s_linear_infinite]' : undefined}>
      <circle cx="20" cy="20" r="16" fill="none" stroke="rgba(255,255,255,.35)" strokeWidth={compact ? 4 : 3.5} />
      <circle cx="20" cy="20" r="16" fill="none" stroke="#fff" strokeWidth={compact ? 4 : 3.5} strokeLinecap="round"
        strokeDasharray={`${Math.max(0, Math.min(100, percent))} ${RING}`} transform="rotate(-90 20 20)" />
    </svg>
    <span className="text-xs font-semibold drop-shadow-[0_1px_2px_rgba(0,0,0,0.5)]">{label}</span>
  </span>;
}

function StatusDot({ children, light = false }: { children: ReactNode; light?: boolean }) {
  return <span className={cn(
    'pointer-events-none absolute bottom-1.5 left-1.5 flex size-[22px] items-center justify-center rounded-full shadow-[0_1px_3px_rgba(0,0,0,0.3)]',
    light ? 'bg-white' : 'bg-zinc-900/70',
  )}>{children}</span>;
}

/** What the tile's own label says, for screen readers. */
export function tileLabel(tile: GridTile): string {
  const percent = Math.round(tile.progress);
  switch (tile.status) {
    case 'checking': return `${tile.name}, checking for duplicates`;
    case 'waiting': return `${tile.name}, waiting`;
    case 'preparing': return `${tile.name}, preparing`;
    case 'uploading': return `${tile.name}, uploading ${percent}%`;
    case 'uploaded': return tile.processing ? `${tile.name}, uploaded, processing` : `${tile.name}, uploaded`;
    case 'failed': return tile.file ? `${tile.name}, failed. Retry` : `${tile.name}, did not finish uploading`;
    case 'skipped': return `${tile.name}, skipped. Show why`;
  }
}

interface UploadGridTileProps {
  position: number;
  total: number;
  columns: number | undefined;
  tile: GridTile;
  compact: boolean;
  /** The upload was submitted: files can no longer be removed or retried. */
  submitted: boolean;
  /** Select mode on a phone: the tile toggles its selection. */
  selecting: boolean;
  selected: boolean;
  /** Whether this skipped tile's reason is showing (desktop popover). */
  expanded: boolean;
  reasonId: string;
  onActivate: (tile: GridTile) => void;
  onRemove: (ids: number[]) => void;
  /** The desktop reason popover, rendered under the tile when expanded. */
  reason?: ReactNode;
}

/**
 * One square tile of the upload grid: the file's preview with its type badges
 * and an overlay for where it is (checking, waiting, uploading, uploaded,
 * processing, failed or skipped).
 */
export const UploadGridTile = memo(function UploadGridTile({ position, total, columns, tile, compact, submitted, selecting, selected, expanded, reasonId, onActivate, onRemove, reason }: UploadGridTileProps) {
  const active = tile.status === 'preparing' || tile.status === 'uploading';
  const skipped = tile.status === 'skipped';
  const failed = tile.status === 'failed';
  const removable = !compact && !submitted && tile.status !== 'checking';
  const label = selecting ? `Select ${tile.name}` : tileLabel(tile);

  return <li style={columns ? { gridColumn: (position - 1) % columns + 1, gridRow: Math.ceil(position / columns) } : undefined} aria-posinset={position} aria-setsize={total} className={cn('relative aspect-square list-none', expanded ? 'z-10' : '[content-visibility:auto]')}>
    <button
      type="button"
      onClick={() => onActivate(tile)}
      aria-label={label}
      {...(selecting ? { 'aria-pressed': selected } : {})}
      {...(skipped && !compact && !selecting ? { 'aria-expanded': expanded, 'aria-controls': reasonId } : {})}
      className={cn(
        'relative block aspect-square w-full overflow-hidden bg-muted focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-ring',
        compact ? 'rounded-none' : 'rounded-md',
        skipped && 'opacity-50',
      )}
    >
      <TilePreview tile={tile} />
      {tile.type !== null && <TileTypeBadges type={tile.type} durationMs={tile.durationMs} live={tile.live} />}
      {(active || tile.status === 'checking') && <span className="pointer-events-none absolute inset-0 bg-zinc-900/45" />}
      {tile.status === 'waiting' && <span className="pointer-events-none absolute inset-0 bg-zinc-900/25" />}
      {failed && <span className="pointer-events-none absolute inset-0 bg-zinc-900/55" />}
      {tile.status === 'checking' && <ProgressRing percent={25} label="Checking" compact={compact} spinning />}
      {tile.status === 'preparing' && <ProgressRing percent={tile.progress} label="Preparing" compact={compact} />}
      {tile.status === 'uploading' && <>
        <ProgressRing percent={tile.progress} label={compact ? `${Math.round(tile.progress)}%` : `Uploading ${Math.round(tile.progress)}%`} compact={compact} />
        <svg aria-hidden="true" viewBox="0 0 100 4" preserveAspectRatio="none" className="pointer-events-none absolute inset-x-0 bottom-0 h-1 w-full">
          <rect width="100" height="4" fill="rgba(255,255,255,.4)" />
          <rect width={Math.max(0, Math.min(100, tile.progress))} height="4" fill="#fff" />
        </svg>
      </>}
      {tile.status === 'waiting' && <StatusDot><Hourglass aria-hidden="true" className="size-[13px] text-white" strokeWidth={2.4} /><span className="sr-only">Waiting</span></StatusDot>}
      {tile.status === 'uploaded' && (tile.processing
        ? <StatusDot><LoaderCircle aria-hidden="true" className="size-3.5 animate-spin text-white motion-reduce:animate-[spin_2.4s_linear_infinite]" strokeWidth={3} /></StatusDot>
        : <StatusDot light><Check aria-hidden="true" className="size-3.5 text-green-700" strokeWidth={3} /></StatusDot>)}
      {failed && <span className="pointer-events-none absolute bottom-1.5 left-1.5 max-w-[calc(100%-12px)] truncate rounded-full bg-white px-2 text-[11.5px] font-semibold text-red-700">
        {tile.file ? (compact ? 'Failed · retry' : 'Failed · tap to retry') : 'Didn’t finish'}
      </span>}
      {skipped && <span className="pointer-events-none absolute bottom-1.5 left-1.5 flex items-center gap-1 rounded-full bg-white py-px pl-1 pr-2 text-[11.5px] font-semibold text-zinc-900 shadow-[0_1px_3px_rgba(0,0,0,0.25)]">
        <Info aria-hidden="true" className="size-[13px] text-zinc-700" strokeWidth={2.4} />Skipped
      </span>}
      {selecting && <span className={cn(
        'pointer-events-none absolute bottom-1.5 right-1.5 flex size-6 items-center justify-center rounded-full border-2 border-white shadow-[0_1px_3px_rgba(0,0,0,0.35)]',
        selected ? 'bg-blue-600' : 'bg-zinc-900/25',
      )}>{selected && <Check aria-hidden="true" className="size-[13px] text-white" strokeWidth={3.4} />}</span>}
    </button>
    {removable && <button
      type="button"
      aria-label={`Remove ${tile.name} from this upload`}
      onClick={() => onRemove([tile.id])}
      className="absolute right-0.5 top-0.5 flex size-9 items-center justify-center focus-visible:outline-2 focus-visible:outline-ring"
    >
      <span className="flex size-[22px] items-center justify-center rounded-full bg-zinc-900/65"><X aria-hidden="true" className="size-3 text-white" strokeWidth={3} /></span>
    </button>}
    {expanded && reason}
  </li>;
});
