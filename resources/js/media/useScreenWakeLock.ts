import { useEffect, useState } from 'react';

/**
 * Whether the screen is being kept on:
 * - `idle`: not asked to (no work is running), and nothing is held.
 * - `requesting`: a request is pending, or waits for the page to be shown again.
 * - `held`: the screen stays on.
 * - `unavailable`: the browser has no Wake Lock API or refused the request.
 * - `released`: the browser let go while the page stayed visible (Low Power
 *   Mode, battery saver).
 */
export type ScreenWakeState = 'idle' | 'requesting' | 'held' | 'unavailable' | 'released';

/**
 * Keep the screen on while `active` (Safari 16.4+; Home Screen apps from iOS
 * 18.4). The platform releases the lock whenever the page is hidden, so it is
 * requested again when the page is shown, only while still active. A refusal
 * or a release while visible is retried only after the page has been hidden
 * and shown again, never in a loop. A grant that arrives after the work ended
 * is released at once, and an old lock's events never overwrite a newer state.
 */
export function useScreenWakeLock(active: boolean): ScreenWakeState {
  const [state, setState] = useState<ScreenWakeState>('idle');

  useEffect(() => {
    if (!active) return;
    if (typeof navigator === 'undefined' || !('wakeLock' in navigator) || !navigator.wakeLock) {
      setState('unavailable');
      return () => setState('idle');
    }
    let ended = false;
    let pending = false;
    let sentinel: WakeLockSentinel | null = null;
    // Set by a refusal or a release while visible; cleared when the page is hidden.
    let waitForHide = false;
    // Counts hides, to tell a release or refusal caused by hiding the page from one that was not.
    let hides = 0;
    const visible = (): boolean => document.visibilityState === 'visible';

    const acquire = async (): Promise<void> => {
      if (ended || pending || waitForHide || sentinel !== null || !visible()) return;
      pending = true;
      setState('requesting');
      const hidesAtRequest = hides;
      let lock: WakeLockSentinel;
      try {
        lock = await navigator.wakeLock.request('screen');
      } catch {
        pending = false;
        if (ended) return;
        if (!visible()) setState('requesting');
        else if (hides !== hidesAtRequest) void acquire();
        else { waitForHide = true; setState('unavailable'); }
        return;
      }
      pending = false;
      if (ended) { lock.release().catch(() => undefined); return; }
      sentinel = lock;
      const released = (): void => {
        if (ended || sentinel !== lock) return;
        sentinel = null;
        if (!visible()) setState('requesting');
        else if (hides !== hidesAtRequest) void acquire();
        else { waitForHide = true; setState('released'); }
      };
      lock.addEventListener('release', released);
      if (lock.released) released();
      else setState('held');
    };

    const onVisibility = (): void => {
      if (visible()) void acquire();
      else { hides++; waitForHide = false; }
    };
    document.addEventListener('visibilitychange', onVisibility);
    setState('requesting');
    void acquire();
    return () => {
      ended = true;
      document.removeEventListener('visibilitychange', onVisibility);
      sentinel?.release().catch(() => undefined);
      sentinel = null;
      setState('idle');
    };
  }, [active]);

  return state;
}
