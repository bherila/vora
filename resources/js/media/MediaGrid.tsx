import type { ReactNode } from 'react';

import { Avatar } from '@/components/avatar';
import { ProtectedImage } from '@/components/protected-image';
import { Card, CardContent } from '@/components/ui/card';
import { t } from '@/lib/i18n';
import { CroppedImage, type ImageLoadProps } from '@/media/CroppedImage';
import { TileTypeBadges, VersionsBadge } from '@/media/TileBadges';
import type { MediaByline, MediaItem } from '@/media/types';
import { useNearbyPreview } from '@/media/useNearbyPreview';
import { WINDOW_THRESHOLD } from '@/media/WindowedTileList';
import { safeInternalUrl } from '@/security/dom-url';

interface MediaGridProps {
  items: MediaItem[];
  /**
   * Use fewer columns when the surrounding surface should emphasize previews,
   * or `compact` for a dense two-column phone gallery with square previews.
   */
  thumbnailSize?: 'standard' | 'large' | 'compact';
  /** Optional per-item action buttons (e.g. delete) rendered in the card footer. */
  renderActions?: (item: MediaItem) => ReactNode;
  getHref?: (item: MediaItem) => string | null;
  selectedIds?: number[];
  onSelectionChange?: (ids: number[]) => void;
  canSelect?: (item: MediaItem) => boolean;
  /**
   * How many leading tiles load at once with high priority: the first row at
   * the grid's widest layout by default. Later tiles load lazily.
   */
  priorityCount?: number;
}

/** Columns at each size's widest breakpoint, so its first row loads first. */
const FIRST_ROW_TILES = { standard: 5, large: 4, compact: 5 } as const;

/**
 * Loading hints for a grid tile: the first row loads at once with high
 * priority, as it is likely on screen; the rest wait until scrolled near.
 * Decoding never blocks the page. Tiles sit in fixed aspect-ratio boxes, so
 * images arriving cause no layout shift.
 */
export function tileImageProps(priority: boolean): Pick<ImageLoadProps, 'loading' | 'decoding' | 'fetchPriority'> {
  return priority
    ? { loading: 'eager', fetchPriority: 'high', decoding: 'async' }
    : { loading: 'lazy', decoding: 'async' };
}

/**
 * Unified, thumbnail-first grid of photos and videos. Listings render the small
 * signed thumbnail/poster (never the full original or the HLS stream) so a page
 * of media stays cheap; the full item loads only on the single-media view.
 */
export function MediaGrid({
  items,
  thumbnailSize = 'standard',
  renderActions,
  getHref = (item) => `/m/${item.ulid}`,
  selectedIds = [],
  onSelectionChange,
  canSelect = () => true,
  priorityCount = FIRST_ROW_TILES[thumbnailSize],
}: MediaGridProps) {
  const selected = new Set(selectedIds);
  const compact = thumbnailSize === 'compact';
  const gridColumns = thumbnailSize === 'large'
    ? 'gap-4 sm:grid-cols-2 lg:grid-cols-3 2xl:grid-cols-4'
    : compact
      ? 'grid-cols-2 gap-2 sm:grid-cols-3 sm:gap-4 lg:grid-cols-4 xl:grid-cols-5'
      : 'gap-4 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-5';
  const toggle = (item: MediaItem, checked: boolean): void => {
    if (checked) {
      onSelectionChange?.([...selectedIds, item.id]);
    } else {
      onSelectionChange?.(selectedIds.filter((id) => id !== item.id));
    }
  };

  return (
    <div className={`grid ${gridColumns}`} data-layout="media-grid">
      {items.map((item, index) => (
        <MediaCard
          key={item.id}
          item={item}
          priority={index < priorityCount}
          actions={renderActions?.(item)}
          href={getHref(item)}
          compact={compact}
          windowPreviews={items.length > WINDOW_THRESHOLD}
          selected={selected.has(item.id)}
          onSelectedChange={onSelectionChange && canSelect(item) ? (checked) => toggle(item, checked) : undefined}
        />
      ))}
    </div>
  );
}

interface MediaCardProps {
  item: MediaItem;
  actions?: ReactNode;
  href: string | null;
  compact: boolean;
  windowPreviews: boolean;
  priority: boolean;
  selected: boolean;
  onSelectedChange?: ((checked: boolean) => void) | undefined;
}

/** What a tile without a picture says instead, or null when it has one. */
function placeholderText(item: MediaItem): string | null {
  if (item.thumbnail_url ?? (item.type === 'photo' ? item.url : null)) return null;
  return item.upload_status === 'ready' ? t('No preview') : t('Processing…');
}

function MediaCard({ item, actions, href, compact, priority, selected, onSelectedChange, windowPreviews }: MediaCardProps) {
  const { ref, visible } = useNearbyPreview(windowPreviews, priority);
  const label = item.title || item.original_filename || t('Untitled media');
  const placeholder = placeholderText(item);
  const safeHref = safeInternalUrl(href);
  const versionCount = item.versions?.count ?? 0;
  const preview = (
    <div className={`relative bg-muted ${compact ? 'aspect-square' : 'aspect-video'}`}>
      {visible && <MediaThumbnail item={item} priority={priority} />}
      <TileTypeBadges type={item.type} durationMs={item.video_duration_ms} live={item.live != null} clearSelection={onSelectedChange !== undefined} />
      {versionCount > 1 && <span className="pointer-events-none absolute right-1.5 top-1.5"><VersionsBadge count={versionCount} /></span>}
    </div>
  );

  return (
    <Card ref={ref} className="gap-0 overflow-hidden py-0">
      <div className="relative">
        {onSelectedChange && (
          <label className="absolute left-2 top-2 z-10 flex h-8 w-8 items-center justify-center rounded border border-background/80 bg-background/90 shadow-sm">
            <span className="sr-only">{t('Select :label', { label })}</span>
            <input
              type="checkbox"
              checked={selected}
              onChange={(event) => onSelectedChange(event.target.checked)}
              className="h-4 w-4"
            />
          </label>
        )}
        {safeHref ? (
          <a href={safeHref} className="block" aria-label={placeholder ? t('Open :label, :placeholder', { label, placeholder }) : t('Open :label', { label })}>
            {preview}
          </a>
        ) : preview}
      </div>
      <CardContent className={`grid min-w-0 ${compact ? 'gap-1 p-2' : 'gap-2 p-3'}`}>
        <p className="truncate text-sm font-medium" title={label}>
          {label}
        </p>
        {item.byline && <UploaderByline uploader={item.byline} showAvatar={visible} />}
        {versionCount > 1 && item.versions?.uploaders && item.versions.uploaders.length > 0 && <VersionUploaders uploaders={item.versions.uploaders} />}
        {item.interests.length > 0 && (
          <p className="truncate text-xs text-muted-foreground">
            {item.interests.map((i) => i.name).join(', ')}
          </p>
        )}
        {actions && <div className="flex min-w-0 gap-2">{actions}</div>}
      </CardContent>
    </Card>
  );
}

interface UploaderBylineProps {
  uploader: NonNullable<MediaItem['byline']>;
  showAvatar: boolean;
}

function UploaderByline({ uploader, showAvatar }: UploaderBylineProps) {
  const href = safeInternalUrl(uploader.href);
  const name = uploader.is_self ? t(':name (you)', { name: uploader.display_name }) : uploader.display_name;
  const content = (
    <>
      <Avatar name={uploader.display_name} src={showAvatar ? uploader.avatar_url : null} crop={uploader.avatar_crop} sizeClassName="h-5 w-5" />
      <span className="truncate">{name}</span>
    </>
  );

  return href ? (
    <a href={href} className="flex min-w-0 items-center gap-1.5 text-xs text-muted-foreground hover:text-foreground" data-test="media-uploader">
      {content}
    </a>
  ) : (
    <p className="flex min-w-0 items-center gap-1.5 text-xs text-muted-foreground" data-test="media-uploader">{content}</p>
  );
}

interface VersionUploadersProps {
  uploaders: MediaByline[];
}

/** Who shared the versions a card stands for, when bylines are on. */
function VersionUploaders({ uploaders }: VersionUploadersProps) {
  const names = uploaders.map((uploader) => uploader.is_self ? t(':name (you)', { name: uploader.display_name }) : uploader.display_name).join(', ');

  return <p className="truncate text-xs text-muted-foreground" title={t('Versions shared by :names', { names })} data-test="media-version-uploaders">
    {t('Versions shared by :names', { names })}
  </p>;
}

interface MediaThumbnailProps {
  item: MediaItem;
  /** Load now with high priority, for tiles likely on screen at first. */
  priority?: boolean;
}

export function MediaThumbnail({ item, priority = false }: MediaThumbnailProps) {
  const alt = item.title || item.original_filename || t('Untitled media');

  // Prefer the lightweight thumbnail/poster. Photos can fall back to the signed
  // original; videos without a poster show a neutral placeholder rather than
  // pulling the full source into a grid.
  const src = item.thumbnail_url ?? (item.type === 'photo' ? item.url : null);
  const fallback = item.thumbnail_url ? item.thumbnail_url_fallback : item.url_fallback;

  if (src) {
    const loading = tileImageProps(priority);
    return item.display_crop
      ? <CroppedImage src={src} fallbackSrc={fallback} alt={alt} crop={item.display_crop} fit="cover" {...loading} className="h-full w-full" />
      : <ProtectedImage src={src} fallbackSrc={fallback} alt={alt} {...loading} className="h-full w-full object-cover" />;
  }

  return (
    <span className="flex h-full w-full items-center justify-center text-xs text-muted-foreground">
      {placeholderText(item)}
    </span>
  );
}
