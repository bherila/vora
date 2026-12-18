import { useEffect, useRef } from 'react';

/** How often to look for a gap in the page's own timers. */
const HEARTBEAT_MS = 5_000;
/** A heartbeat this late means the device slept with the page visible. */
const GAP_MS = 15_000;

/**
 * Report each moment the page may have been suspended or cut off: it became
 * visible again, came back from the back/forward cache, reconnected, or its
 * timers stopped for a while (a laptop lid, a locked phone that never fired
 * visibilitychange). The callback receives the wall-clock time it came back.
 * Callers coalesce: several of these usually arrive together.
 */
export function useForegroundReturn(enabled: boolean, onReturn: (returnedAt: number) => void): void {
  const callback = useRef(onReturn);
  useEffect(() => {
    callback.current = onReturn;
  });

  useEffect(() => {
    if (!enabled) return;
    const fire = (): void => {
      if (document.visibilityState !== 'hidden') callback.current(Date.now());
    };
    let last = Date.now();
    const beat = window.setInterval(() => {
      const now = Date.now();
      if (now - last > GAP_MS) fire();
      last = now;
    }, HEARTBEAT_MS);
    document.addEventListener('visibilitychange', fire);
    window.addEventListener('pageshow', fire);
    window.addEventListener('online', fire);
    return () => {
      window.clearInterval(beat);
      document.removeEventListener('visibilitychange', fire);
      window.removeEventListener('pageshow', fire);
      window.removeEventListener('online', fire);
    };
  }, [enabled]);
}
