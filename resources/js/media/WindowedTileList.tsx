import { type Key, type ReactNode, useLayoutEffect, useRef, useState } from 'react';

import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';

interface TileWindow {
  first: number;
  end: number;
  columns: number;
  size: number;
}

export const WINDOW_THRESHOLD = 60;

interface WindowedTileListProps {
  count: number;
  layout: 'upload' | 'compact-upload' | 'gallery';
  expanded?: number;
  /** A tile kept mounted outside the scroll window, e.g. the one a viewer shows, so a page can return to it. */
  keepMounted?: number;
  itemKey: (index: number) => Key;
  canFocus?: (index: number) => boolean;
  children: (index: number) => ReactNode;
}

/** CSS owns the responsive columns. Reserve every square row so the page and
 * sticky sidebar don't shift as tiles mount and release their preview URLs. */
export function WindowedTileList({ count, layout, expanded = -1, keepMounted = -1, itemKey, canFocus, children }: WindowedTileListProps) {
  const gallery = layout === 'gallery';
  const list = useRef<HTMLUListElement>(null);
  const [range, setRange] = useState<TileWindow | null>();
  const [focused, setFocused] = useState(-1);
  const large = count > WINDOW_THRESHOLD;

  useLayoutEffect(() => {
    const element = list.current;
    if (!element || !large) return;
    const measure = (): void => {
      const css = getComputedStyle(element);
      // Explicit placement can leave implicit columns during a resize, so
      // derive the track count from the available width and CSS minimum.
      const width = element.clientWidth - parseFloat(css.paddingLeft) - parseFloat(css.paddingRight);
      const gap = parseFloat(css.columnGap);
      const columns = layout === 'upload'
        ? Math.max(1, Math.floor((width + gap) / (124 + gap)))
        : layout === 'compact-upload' ? 3 : Number(css.getPropertyValue('--columns'));
      const stride = (width + gap) / columns;
      const size = stride - gap;
      if (!Number.isFinite(stride) || stride <= 0) {
        setRange(null);
        return;
      }
      const offset = -element.getBoundingClientRect().top - parseFloat(css.paddingTop);
      const first = Math.max(0, Math.floor(offset / stride) - 2) * columns;
      const end = (Math.ceil((offset + window.innerHeight) / stride) + 2) * columns;
      setRange((old) => old && old.first === first && old.end === end && old.size === size && old.columns === columns
        ? old : { first, end, size, columns });
    };
    measure();
    const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(measure);
    observer?.observe(element);
    window.addEventListener('scroll', measure, { passive: true, capture: true });
    window.addEventListener('resize', measure);
    return () => {
      observer?.disconnect();
      window.removeEventListener('scroll', measure, true);
      window.removeEventListener('resize', measure);
    };
  }, [large, layout]);

  const view = large ? range : null;
  const indices = new Set<number>();
  // Bound the first render before layout. If measurement is unavailable,
  // leave the complete list accessible using the responsive CSS alone.
  const end = view === undefined ? Math.min(48, count) : Math.min(count, view?.end ?? count);
  for (let i = view?.first ?? 0; i < end; i++) indices.add(i);
  // Keep focused controls, their tab neighbours and open popovers mounted
  // even when the user scrolls with the mouse. Allow tabbing in at either end.
  if (view) {
    const keepControl = (start: number, direction: 1 | -1): void => {
      for (let i = start; i >= 0 && i < count; i += direction) {
        if (!canFocus || canFocus(i)) {
          indices.add(i);
          return;
        }
      }
    };
    keepControl(0, 1);
    keepControl(count - 1, -1);
    if (expanded >= 0) indices.add(expanded);
    if (keepMounted >= 0 && keepMounted < count) indices.add(keepMounted);
    if (focused >= 0 && focused < count) {
      indices.add(focused);
      keepControl(focused - 1, -1);
      keepControl(focused + 1, 1);
    }
  }

  const rows = view ? `repeat(${Math.ceil(count / view.columns)}, ${view.size}px)` : '';
  useLayoutEffect(() => {
    if (list.current) list.current.style.gridTemplateRows = rows;
  }, [rows]);

  return <ul role="list" ref={list} aria-label={gallery ? undefined : t('Files in this upload')} data-layout={gallery ? 'media-thumbnails' : undefined}
    onFocus={(event) => setFocused(Number(event.target.closest('li')?.getAttribute('aria-posinset')) - 1)}
    onBlur={(event) => {
      // Tab dispatches blur before focus. Keep the neighbour mounted until
      // it receives focus even if both tiles are outside the scroll window.
      if (!event.currentTarget.contains(event.relatedTarget)) setFocused(-1);
    }}
    className={cn('grid', gallery
      ? '-mx-4 [--columns:3] grid-cols-[repeat(var(--columns),minmax(0,1fr))] gap-0.5 sm:mx-0 sm:[--columns:4] sm:gap-1 lg:[--columns:6]'
      : layout === 'compact-upload' ? 'grid-cols-3 gap-0.5' : 'grid-cols-[repeat(auto-fill,minmax(124px,1fr))] gap-1 px-3.5 pb-4.5 pt-3.5')}>
    {Array.from(indices).sort((a, b) => a - b).map((index) => <li
      key={itemKey(index)} aria-posinset={index + 1} aria-setsize={count}
      ref={(element) => {
        if (!element) return;
        element.style.gridColumn = view ? String(index % view.columns + 1) : '';
        element.style.gridRow = view ? String(Math.floor(index / view.columns) + 1) : '';
      }}
      className={cn('relative aspect-square list-none', gallery ? 'overflow-hidden bg-muted' : index === expanded ? 'z-10' : '[content-visibility:auto]')}>
      {children(index)}
    </li>)}
  </ul>;
}
