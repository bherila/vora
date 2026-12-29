import { Check, Play } from 'lucide-react';
import type { ReactNode } from 'react';

import { t } from '@/lib/i18n';
import { MediaThumbnail } from '@/media/MediaGrid';
import type { MediaItem } from '@/media/types';
import { useNearbyPreview } from '@/media/useNearbyPreview';
import { usePhotoIntent } from '@/media/usePhotoIntent';
import { WINDOW_THRESHOLD, WindowedTileList } from '@/media/WindowedTileList';
import { safeInternalUrl } from '@/security/dom-url';

interface MediaThumbnailGridProps {
  items: MediaItem[];
  onWarmPhoto?: ((ulid: string) => void) | undefined;
  /** The gallery may consist of many small days, each below the row threshold. */
  gallerySize?: number;
  getHref: (item: MediaItem) => string | null;
  /** While selecting, tiles toggle selection instead of opening the item. */
  selecting?: boolean;
  selectedIds?: number[];
  onSelectionChange?: (ids: number[]) => void;
  canSelect?: (item: MediaItem) => boolean;
  /** Small corner badges drawn over each tile (status, favorites, versions). */
  renderOverlay?: (item: MediaItem) => ReactNode;
  /**
   * How many leading tiles load at once with high priority: one six-column
   * row by default. A gallery split into sections passes what remains of it.
   */
  priorityCount?: number;
  /** The tile of the item a viewer shows, kept mounted so closing it can return there. */
  keepMountedUlid?: string | undefined;
}

/** Columns at the widest gallery breakpoint in WindowedTileList. */
export const THUMBNAIL_GRID_FIRST_ROW = 6;

/**
 * Caption-free square gallery, edge to edge on phones like a camera roll.
 * Order runs left to right, row by row, matching the viewer's next/previous.
 */
export function MediaThumbnailGrid({
  items,
  onWarmPhoto,
  getHref,
  gallerySize = items.length,
  selecting = false,
  selectedIds = [],
  onSelectionChange,
  canSelect = () => true,
  renderOverlay,
  priorityCount = THUMBNAIL_GRID_FIRST_ROW,
  keepMountedUlid,
}: MediaThumbnailGridProps) {
  const intent = usePhotoIntent(onWarmPhoto);
  const selected = new Set(selectedIds);
  const smallDay = items.length <= WINDOW_THRESHOLD && gallerySize > WINDOW_THRESHOLD;
  const toggle = (item: MediaItem, checked: boolean): void => {
    onSelectionChange?.(checked ? [...selectedIds, item.id] : selectedIds.filter((id) => id !== item.id));
  };

  return (
    <WindowedTileList layout="gallery" count={items.length} itemKey={(index) => items[index]!.id}
      keepMounted={keepMountedUlid ? items.findIndex((item) => item.ulid === keepMountedUlid) : -1}
      canFocus={(index) => selecting ? canSelect(items[index]!) : !!safeInternalUrl(getHref(items[index]!))}>
      {(index) => {
        const item = items[index]!;
        const label = item.title || item.original_filename || t('Untitled media');
        const href = safeInternalUrl(getHref(item));
        const selectable = selecting && !!onSelectionChange && canSelect(item);
        const tile = smallDay
          ? <DayThumbnail item={item} priority={index < priorityCount} />
          : <MediaThumbnail item={item} priority={index < priorityCount} />;

        return (
          <>
            {selectable ? (
              <label className="block h-full w-full">
                {/* Covers the tile, so tapping anywhere on it is tapping the checkbox. */}
                <input
                  type="checkbox"
                  className="peer absolute inset-0 z-10 h-full w-full cursor-pointer appearance-none opacity-0"
                  aria-label={t('Select :label', { label })}
                  checked={selected.has(item.id)}
                  onChange={(event) => toggle(item, event.target.checked)}
                />
                {tile}
                <span aria-hidden="true" className="pointer-events-none absolute inset-0 peer-checked:bg-black/25 peer-checked:ring-4 peer-checked:ring-inset peer-checked:ring-primary peer-focus-visible:ring-4 peer-focus-visible:ring-inset peer-focus-visible:ring-ring" />
                <span aria-hidden="true" className="pointer-events-none absolute right-1.5 top-1.5 z-10 flex size-6 items-center justify-center rounded-full border-2 border-white bg-black/30 text-primary-foreground shadow peer-checked:border-primary peer-checked:bg-primary [&>svg]:opacity-0 peer-checked:[&>svg]:opacity-100">
                  <Check className="size-4" strokeWidth={3} />
                </span>
              </label>
            ) : href && !selecting ? (
              <a href={href} {...(item.type === 'photo' && intent(item.ulid))} className="block h-full w-full focus-visible:outline-none focus-visible:ring-4 focus-visible:ring-inset focus-visible:ring-ring" aria-label={t('Open :label', { label })}>{tile}</a>
            ) : (
              <div className={`h-full w-full ${selecting ? 'opacity-40' : ''}`}>{tile}</div>
            )}
            {item.type === 'video' && (
              <span aria-hidden="true" className="pointer-events-none absolute inset-0 flex items-center justify-center">
                <span className="flex size-8 items-center justify-center rounded-full bg-black/55 text-white"><Play className="size-4 fill-current" /></span>
              </span>
            )}
            {renderOverlay?.(item)}
          </>
        );
      }}
    </WindowedTileList>
  );
}

interface DayThumbnailProps {
  item: MediaItem;
  priority: boolean;
}

function DayThumbnail({ item, priority }: DayThumbnailProps) {
  const { ref, visible } = useNearbyPreview(true, priority);
  return <span ref={ref} className="block size-full">{visible && <MediaThumbnail item={item} priority={priority} />}</span>;
}
