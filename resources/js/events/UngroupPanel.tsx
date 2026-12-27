import { Lock, X } from 'lucide-react';

import { Button } from '@/components/ui/button';
import type { EventMediaItem } from '@/events/types';
import type { PhotoVersion, PhotoVersionsState } from '@/events/usePhotoVersions';
import { severalUploaders, versionName, VersionThumb } from '@/events/version-parts';
import { t, tc } from '@/lib/i18n';
import { cn } from '@/lib/utils';

/** The most versions one Ungroup takes out, as the organize endpoint allows. */
export const MAX_UNGROUP = 50;

export type UngroupTileState = 'taking-out' | 'preferred' | 'admins-only' | 'has-to-stay' | 'stays';

const stateLabel: Record<UngroupTileState, string> = {
  'taking-out': t('Taking out'),
  // The tile's name already says Preferred.
  preferred: t('Stays'),
  'admins-only': t('Admins only'),
  'has-to-stay': t('Has to stay'),
  stays: t('Stays'),
};

/**
 * What a version's tile says. The preferred version stays, so the group keeps
 * its cover; another uploader's version is an Event admin's to take out; and
 * once every other version is marked the last one has to stay.
 */
export function ungroupTileState(version: PhotoVersion, preferredUlid: string, marked: readonly string[], total: number, separable: (version: EventMediaItem) => boolean): UngroupTileState {
  if (marked.includes(version.variant.ulid)) return 'taking-out';
  if (version.variant.ulid === preferredUlid) return 'preferred';
  if (!separable(version.variant)) return 'admins-only';
  if (marked.length >= total - 1 || marked.length >= MAX_UNGROUP) return 'has-to-stay';
  return 'stays';
}

interface UngroupPanelProps {
  versions: PhotoVersionsState;
  /** 3 across in the wide sidebar, 4 across in the phone details region. */
  columns: 3 | 4;
  marked: readonly string[];
  /** The version on the stage, ringed. */
  stageUlid: string;
  separable: (version: EventMediaItem) => boolean;
  busy: boolean;
  error: string;
  onTap: (version: PhotoVersion) => void;
  onCancel: () => void;
  onCommit: () => void;
}

/** Ungroup runs where it starts: this replaces the sidebar or the phone details region until it commits or cancels. */
export function UngroupPanel({ versions, columns, marked, stageUlid, separable, busy, error, onTap, onCancel, onCommit }: UngroupPanelProps) {
  const { list } = versions;
  const entries = list?.entries ?? [];
  const preferredUlid = list?.preferredUlid ?? '';
  const total = list?.total ?? entries.length;
  const named = severalUploaders(entries);
  const count = marked.length;
  const locked = entries.some((entry) => ungroupTileState(entry, preferredUlid, marked, total, separable) === 'admins-only');
  const help = count
    ? tc(':count marked. It becomes its own photo; nothing is deleted.|:count marked. They become their own photos; nothing is deleted.', count)
    : locked ? t('Tap the versions to take out. The preferred version stays. 🔒 is another uploader’s version: only Event admins can take it out.') : t('Tap the versions to take out. The preferred version stays.');

  return <section aria-labelledby="ungroup-title" className="flex min-h-0 flex-1 flex-col gap-3">
    <div className="grid gap-1">
      <h2 id="ungroup-title" className="text-base font-semibold">{t('Ungroup')}</h2>
      <p className="text-sm text-muted-foreground" aria-live="polite">{help}</p>
    </div>
    <div className="min-h-0 flex-1 overflow-y-auto p-1">
      <ul aria-label={t('Versions to take out')} className={cn('grid content-start gap-2.5', columns === 3 ? 'grid-cols-3' : 'grid-cols-4')}>
        {entries.map((entry) => {
          const state = ungroupTileState(entry, preferredUlid, marked, total, separable);
          const toggles = state === 'taking-out' || state === 'stays';
          const name = versionName(entry, preferredUlid) + (named ? ` · ${entry.variant.uploader.display_name}` : '');
          return <li key={entry.variant.ulid} className="min-w-0">
            <button
              type="button"
              aria-label={`${name}: ${stateLabel[state]}`}
              aria-pressed={toggles ? state === 'taking-out' : undefined}
              disabled={busy}
              className="grid w-full min-w-0 cursor-pointer gap-1 text-left focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-ring disabled:cursor-default"
              onClick={() => onTap(entry)}
            >
              <span className="relative block">
                <span className={cn(
                  'block h-24 overflow-hidden rounded-md bg-muted',
                  entry.variant.ulid === stageUlid && 'ring-2 ring-primary ring-offset-2 ring-offset-background',
                  state === 'taking-out' && 'opacity-50',
                  state === 'has-to-stay' && 'opacity-45',
                )}>
                  <VersionThumb variant={entry.variant} fit="cover" className="h-full w-full" />
                </span>
                {state === 'taking-out' && <span aria-hidden="true" className="absolute top-1 right-1 grid size-6 place-items-center rounded-full border-2 border-white bg-destructive text-white"><X className="size-3" /></span>}
                {state === 'admins-only' && <span aria-hidden="true" className="absolute top-1 right-1 grid size-6 place-items-center rounded-full border-2 border-white bg-zinc-600 text-white"><Lock className="size-3" /></span>}
              </span>
              <span className={cn('truncate text-xs', state === 'taking-out' ? 'text-destructive' : 'text-muted-foreground')}>
                {state === 'admins-only' && <span aria-hidden="true">🔒 </span>}{stateLabel[state]}
              </span>
              <span className="truncate text-xs">{name}</span>
            </button>
          </li>;
        })}
      </ul>
      {list?.hasMore && <Button type="button" variant="outline" size="sm" className="mt-3" disabled={busy || versions.loadingMore} onClick={versions.loadMore}>
        {versions.loadingMore ? t('Loading…') : t('More versions')}
      </Button>}
      {versions.moreError && <p role="alert" className="mt-2 text-sm text-destructive">{versions.moreError}</p>}
    </div>
    {count >= MAX_UNGROUP && <p className="text-xs text-muted-foreground">{t('Up to :max_ungroup versions at a time.', { max_ungroup: MAX_UNGROUP })}</p>}
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    <div className="flex shrink-0 gap-2">
      <Button type="button" variant="outline" className="flex-1" disabled={busy} onClick={onCancel}>{t('Cancel')}</Button>
      <Button type="button" className="flex-1" disabled={busy || count === 0} onClick={onCommit}>
        {busy ? t('Ungrouping…') : count === 0 ? t('Ungroup') : tc('Ungroup :count version|Ungroup :count versions', count)}
      </Button>
    </div>
  </section>;
}
