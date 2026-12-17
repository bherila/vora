import { type ReactNode, useLayoutEffect, useRef, useState } from 'react';

import { cn } from '@/lib/utils';

interface TileWindow {
  first: number;
  end: number;
  columns: number;
  size: number;
}

interface UploadTileListProps {
  count: number;
  compact: boolean;
  expanded: number;
  children: (index: number, columns?: number) => ReactNode;
}

/** CSS owns the responsive columns. Reserve every square row so the page and
 * sticky sidebar don't shift as tiles mount and release their preview URLs. */
export function UploadTileList({ count, compact, expanded, children }: UploadTileListProps) {
  const list = useRef<HTMLUListElement>(null);
  const [range, setRange] = useState<TileWindow | null>(null);
  const [focused, setFocused] = useState(-1);
  const large = count > 60;

  useLayoutEffect(() => {
    const element = list.current;
    if (!element || !large) return;
    const measure = (): void => {
      const css = getComputedStyle(element);
      // Explicit placement can leave implicit columns during a resize, so
      // derive the track count from the available width and CSS minimum.
      const width = element.clientWidth - parseFloat(css.paddingLeft) - parseFloat(css.paddingRight);
      const gap = parseFloat(css.columnGap);
      const columns = compact ? 3 : Math.max(1, Math.floor((width + gap) / (124 + gap)));
      const stride = (width + gap) / columns;
      const size = stride - gap;
      if (!Number.isFinite(stride) || stride <= 0) return;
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
  }, [large, compact]);

  const view = large ? range : null;
  const indices = new Set<number>();
  for (let i = view?.first ?? 0; i < Math.min(count, view?.end ?? (large ? 48 : count)); i++) indices.add(i);
  // Keep focused controls, their tab neighbours and open popovers mounted
  // even when the user scrolls with the mouse. Allow tabbing in at either end.
  if (view) {
    indices.add(0);
    indices.add(count - 1);
    if (expanded >= 0) indices.add(expanded);
    if (focused >= 0 && focused < count) {
      indices.add(focused);
      if (focused > 0) indices.add(focused - 1);
      if (focused + 1 < count) indices.add(focused + 1);
    }
  }

  return <ul role="list" ref={list} aria-label="Files in this upload"
    onFocus={(event) => setFocused(Number(event.target.closest('li')?.getAttribute('aria-posinset')) - 1)}
    onBlur={() => setFocused(-1)}
    style={view ? { gridTemplateRows: 'repeat(' + Math.ceil(count / view.columns) + ', ' + view.size + 'px)' } : undefined}
    className={cn('grid', compact ? 'grid-cols-3 gap-0.5' : 'grid-cols-[repeat(auto-fill,minmax(124px,1fr))] gap-1 px-3.5 pb-4.5 pt-3.5')}>
    {Array.from(indices).sort((a, b) => a - b).map((index) => children(index, view?.columns))}
  </ul>;
}
