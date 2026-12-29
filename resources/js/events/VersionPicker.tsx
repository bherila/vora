import { type KeyboardEvent, useEffect, useRef } from 'react';

import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import type { PhotoVersionsState } from '@/events/usePhotoVersions';
import { severalUploaders, versionName, VersionThumb } from '@/events/version-parts';
import { t, tc } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { usePhotoIntent } from '@/media/usePhotoIntent';

interface VersionPickerProps {
  versions: PhotoVersionsState;
  onWarmPhoto?: ((ulid: string) => void) | undefined;
  /** The version on screen, ringed. */
  currentUlid: string;
  /** A bottom sheet on narrow screens, a centred dialog on wide ones. */
  sheet: boolean;
  onChoose: (ulid: string) => void;
  onClose: () => void;
  /** Offered when the viewer may take at least one version out. */
  onUngroup?: (() => void) | undefined;
}

/**
 * Every visible version, large enough to compare. Choosing one shows it and
 * closes the picker; ← and → move between versions.
 */
export function VersionPicker({ onWarmPhoto, versions, currentUlid, sheet, onChoose, onClose, onUngroup }: VersionPickerProps) {
  const intent = usePhotoIntent(onWarmPhoto);
  const grid = useRef<HTMLUListElement>(null);
  const { list } = versions;
  const entries = list?.entries ?? [];
  const named = severalUploaders(entries);

  useEffect(() => {
    // Start on the version on screen, so the arrow keys step from it.
    const frame = window.requestAnimationFrame(() => {
      const tiles = grid.current?.querySelectorAll<HTMLButtonElement>('button[data-version]');
      const current = grid.current?.querySelector<HTMLButtonElement>('button[aria-current="true"]');
      (current ?? tiles?.[0])?.focus();
    });
    return () => window.cancelAnimationFrame(frame);
  }, []);

  const step = (event: KeyboardEvent<HTMLUListElement>): void => {
    if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
    event.preventDefault();
    event.stopPropagation();
    const tiles = Array.from(grid.current?.querySelectorAll<HTMLButtonElement>('button[data-version]') ?? []);
    const at = tiles.findIndex((tile) => tile === document.activeElement);
    const next = at < 0 ? 0 : at + (event.key === 'ArrowLeft' ? -1 : 1);
    if (next >= tiles.length && list?.hasMore) versions.loadMore();
    tiles[Math.max(0, Math.min(tiles.length - 1, next))]?.focus();
  };

  return <Dialog open onOpenChange={(open) => { if (!open) onClose(); }}>
    <DialogContent
      showCloseButton={false}
      onOpenAutoFocus={(event) => event.preventDefault()}
      className={sheet
        ? 'top-auto bottom-0 left-0 max-h-[85dvh] max-w-full translate-x-0 translate-y-0 gap-3 rounded-b-none rounded-t-2xl px-4 pt-3 pb-6 sm:max-w-full data-[open]:zoom-in-100 data-[open]:slide-in-from-bottom-8 data-[closed]:zoom-out-100'
        : 'max-h-[85dvh] sm:max-w-3xl'}
    >
      <DialogHeader>
        <DialogTitle>{list ? tc(':count versions', list.total) : t('Versions')}</DialogTitle>
        <DialogDescription>{t('Choose one to show it. Favorite, Save and Download act on the version on screen.')}</DialogDescription>
      </DialogHeader>
      <ul ref={grid} aria-label={t('Versions')} className={cn('grid min-h-0 content-start gap-3 overflow-y-auto p-1', sheet ? 'grid-cols-3' : 'grid-cols-3 sm:grid-cols-4')} onKeyDown={step}>
        {entries.map((entry) => {
          const current = entry.variant.ulid === currentUlid;
          const label = versionName(entry, list?.preferredUlid ?? '') + (named ? ` · ${entry.variant.uploader.display_name}` : '');
          return <li key={entry.variant.ulid} className="min-w-0">
            <button
              type="button"
              data-version
              {...(!current && intent(entry.variant.ulid))}
              aria-current={current ? 'true' : undefined}
              className="grid w-full min-w-0 cursor-pointer gap-1.5 rounded-md text-left focus-visible:outline-2 focus-visible:outline-offset-4 focus-visible:outline-ring"
              onClick={() => { if (!current) onChoose(entry.variant.ulid); onClose(); }}
            >
              <span className={cn('block overflow-hidden rounded-md bg-muted', sheet ? 'h-32' : 'h-40', current ? 'ring-2 ring-primary ring-offset-2 ring-offset-background' : 'hover:ring-2 hover:ring-ring')}>
                <VersionThumb variant={entry.variant} fit="contain" className="h-full w-full" />
              </span>
              <span className="truncate text-sm">{label}</span>
            </button>
          </li>;
        })}
      </ul>
      {versions.moreError && <p role="alert" className="text-sm text-destructive">{versions.moreError}</p>}
      <DialogFooter className={cn('items-center', onUngroup && 'sm:justify-between')}>
        {onUngroup && <Button type="button" variant="link" className="px-0" onClick={onUngroup}>{t('Ungroup…')}</Button>}
        <span className="flex flex-col-reverse gap-2 sm:flex-row">
          {list?.hasMore && <Button type="button" variant="outline" disabled={versions.loadingMore} onClick={versions.loadMore}>{versions.loadingMore ? t('Loading…') : t('More versions')}</Button>}
          <Button type="button" variant="secondary" onClick={onClose}>{t('Close')}</Button>
        </span>
      </DialogFooter>
    </DialogContent>
  </Dialog>;
}
