import { type ReactNode, useEffect, useRef, useState } from 'react';

import { HlsVideoPlayer } from '@/media/HlsVideoPlayer';
import type { LiveStatus } from '@/media/types';

/** Whether the viewer asked the system for less motion. */
export function prefersReducedMotion(): boolean {
  return typeof window.matchMedia === 'function' && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
}

/** The "LIVE" tile badge for a Live Photo. */
export function LiveBadge({ overlay = false }: { overlay?: boolean }) {
  return <span className={overlay
    ? 'rounded bg-black/65 px-1 py-0.5 text-[11px] font-semibold tracking-wide text-white'
    : 'rounded border px-1.5 py-0.5 text-xs font-semibold tracking-wide'}>
    <span aria-hidden="true">LIVE</span><span className="sr-only">Live Photo</span>
  </span>;
}

/** A press on the still itself, not on a control the still's surface carries. */
function pressesThePhoto(target: EventTarget, frame: HTMLElement): boolean {
  return target instanceof Element && frame.firstElementChild?.contains(target) === true
    && target.closest('button, a, input, select, textarea, [role="button"]') === null;
}

/** The still, wrapped for Live playback when the item has a clip. */
export function withLivePlayback(still: ReactNode, live: LiveStatus | null | undefined, key?: string | number): ReactNode {
  return live ? <LivePhotoView key={key} still={still} live={live} /> : still;
}

interface LivePhotoViewProps {
  /** The still, as the viewer would show it on its own. */
  still: ReactNode;
  live: LiveStatus;
}

/**
 * A Live Photo: the still, with its clip played over it. A mouse plays it
 * on hover (unless the viewer prefers reduced motion), touch plays it while
 * pressed, and the LIVE button plays it once from any input. The clip plays
 * muted, so the browser lets it start without a click.
 */
export function LivePhotoView({ still, live }: LivePhotoViewProps) {
  const [playing, setPlaying] = useState(false);
  const [failed, setFailed] = useState(false);
  const held = useRef(false);
  const masterUrl = live.status === 'ready' && !failed ? live.master_url : null;
  useEffect(() => { setFailed(false); setPlaying(false); }, [live.master_url]);

  const start = (): void => { if (masterUrl !== null) setPlaying(true); };
  const stop = (): void => { held.current = false; setPlaying(false); };

  // Full width, like the photo alone, so the clip covers the still's own box.
  return <div className="relative w-full"
    onPointerEnter={(event) => { if (event.pointerType === 'mouse' && !prefersReducedMotion()) start(); }}
    onPointerLeave={(event) => { if (event.pointerType === 'mouse') stop(); }}
    onPointerDown={(event) => { if (event.pointerType !== 'mouse' && pressesThePhoto(event.target, event.currentTarget)) { held.current = true; start(); } }}
    onPointerUp={() => { if (held.current) stop(); }}
    onPointerCancel={() => { if (held.current) stop(); }}
    onContextMenu={(event) => { if (held.current) event.preventDefault(); }}>
    {/* No iOS long-press callout: pressing plays the motion. */}
    <div className="select-none [-webkit-touch-callout:none]">{still}</div>
    {playing && masterUrl !== null && <HlsVideoPlayer src={masterUrl} controls={false} autoPlayMuted
      className="pointer-events-none absolute inset-0 size-full object-contain" onEnded={stop} onError={() => { setFailed(true); stop(); }} />}
    <button type="button" className="absolute left-2 top-2 rounded bg-black/65 px-1.5 py-0.5 text-xs font-semibold tracking-wide text-white disabled:opacity-60"
      aria-pressed={playing} disabled={masterUrl === null}
      title={masterUrl === null ? (failed ? 'The Live Photo’s motion could not be played.' : 'The Live Photo’s motion is still being prepared.') : 'Play the Live Photo'}
      onClick={() => (playing ? stop() : start())}>
      LIVE<span className="sr-only">{playing ? ': playing; select to stop' : ': play the motion'}</span>
    </button>
  </div>;
}
