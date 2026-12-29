import { type TouchEvent, useRef } from 'react';

type Direction = -1 | 1;

// Leave edge swipes to the browser or OS (Back and Forward).
const EDGE_PX = 24;
const controls = 'a,button,input,textarea,select,video,audio,[contenteditable="true"],[role="slider"],[data-video-controls]';

/** Attach only to the photo stage. Vertical drags and pinch zoom stay with the browser. */
export function usePhotoSwipe(navigate: ((direction: Direction) => void) | undefined) {
  const start = useRef<{ id: number; x: number; y: number } | null>(null);
  const zoomed = (): boolean => (window.visualViewport?.scale ?? 1) > 1;

  if (!navigate) return undefined;
  return {
    onTouchStart(event: TouchEvent<HTMLDivElement>) {
      const touch = event.touches[0];
      const control = event.target instanceof Element && event.target.closest(controls);
      const edge = touch && (touch.clientX < EDGE_PX || touch.clientX > window.innerWidth - EDGE_PX);
      start.current = !edge && !control && !zoomed() && event.touches.length === 1 && touch
        ? { id: touch.identifier, x: touch.clientX, y: touch.clientY } : null;
    },
    onTouchCancel() {
      start.current = null;
    },
    onTouchEnd(event: TouchEvent<HTMLDivElement>) {
      const from = start.current;
      start.current = null;
      const end = event.changedTouches[0];
      if (!from || !end || end.identifier !== from.id || event.touches.length || zoomed()) return;
      const dx = end.clientX - from.x;
      const dy = end.clientY - from.y;
      // A short thumb sweep on a narrow phone, up to 60 CSS pixels on a tablet.
      const threshold = Math.min(60, Math.max(36, event.currentTarget.clientWidth * 0.12));
      if (Math.abs(dx) >= threshold && Math.abs(dx) > Math.abs(dy) * 1.5) navigate(dx < 0 ? 1 : -1);
    },
  };
}
