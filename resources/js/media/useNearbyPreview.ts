import { useCallback, useState } from 'react';

import { prefetchAllowed } from '@/media/prefetch';

const listeners = new Map<Element, (visible: boolean) => void>();
let observer: IntersectionObserver | null = null;

/**
 * One observer for variable-height cards and small day groups. Keep the
 * captions, controls and fixed-size preview box so the grid's geometry and
 * local state survive while the offscreen images and their decoders go away.
 */
export function useNearbyPreview(enabled: boolean, priority: boolean) {
  const [nearby, setNearby] = useState(priority);
  const watch = enabled && typeof IntersectionObserver !== 'undefined';
  const ref = useCallback((element: Element | null) => {
    if (!element || !watch) return;
    observer ??= new IntersectionObserver((entries) => {
      for (const entry of entries) listeners.get(entry.target)?.(entry.isIntersecting);
    }, { rootMargin: prefetchAllowed() ? '480px 0px' : '0px' });
    listeners.set(element, setNearby);
    observer.observe(element);
    return () => {
      listeners.delete(element);
      observer?.unobserve(element);
      if (listeners.size === 0) {
        observer?.disconnect();
        observer = null;
      }
    };
  }, [watch]);
  return { ref, visible: !watch || nearby };
}
