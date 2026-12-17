import { useEffect, useRef } from 'react';

import { prefetchAllowed, preloadImage } from '@/media/prefetch';
import type { MediaItem } from '@/media/types';

/** At most one wide row. Never substitute the original for a missing thumbnail. */
export function warmThumbnails(items: MediaItem[]): void {
  if (!prefetchAllowed()) return;
  for (const item of items.slice(0, 6)) {
    if (item.thumbnail_url && item.upload_status === 'ready') {
      void preloadImage(item.thumbnail_url).catch(() => undefined);
    }
  }
}

/** A single intersection can request only one page, even before React commits. */
export function useGallerySentinel(enabled: boolean, onMore: () => void, margin: number) {
  const ref = useRef<HTMLDivElement>(null);
  useEffect(() => {
    const el = ref.current;
    if (!enabled || !el || typeof IntersectionObserver === 'undefined') return;
    let active = true;
    const observer = new IntersectionObserver((entries) => {
      if (!active || !entries.some((entry) => entry.isIntersecting)) return;
      active = false;
      observer.disconnect();
      onMore();
    }, { rootMargin: `${margin}px 0px` });
    observer.observe(el);
    return () => { active = false; observer.disconnect(); };
  }, [enabled, onMore, margin]);
  return ref;
}
