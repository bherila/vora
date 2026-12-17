import { useSyncExternalStore } from 'react';

/** Below this width the upload page's right column becomes a bar pinned to the bottom. */
const COMPACT_QUERY = '(max-width: 759px)';

function query(): MediaQueryList | null {
  return typeof window !== 'undefined' && typeof window.matchMedia === 'function' ? window.matchMedia(COMPACT_QUERY) : null;
}

function subscribe(onChange: () => void): () => void {
  const list = query();
  list?.addEventListener('change', onChange);
  return () => list?.removeEventListener('change', onChange);
}

/** Whether the page is laid out for a phone: an edge-to-edge grid and a bottom bar. */
export function useCompactLayout(): boolean {
  return useSyncExternalStore(subscribe, () => query()?.matches ?? false, () => false);
}
