import { type PointerEvent, useEffect, useRef } from 'react';

/** In a large grid, warm only the photo the pointer or keyboard pauses on. */
export function usePhotoIntent(warm: ((ulid: string) => void) | undefined) {
  const timer = useRef<number | undefined>(undefined);
  useEffect(() => () => window.clearTimeout(timer.current), [warm]);

  return (ulid: string) => {
    if (!warm) return undefined;
    const cancel = (): void => window.clearTimeout(timer.current);
    const schedule = (): void => {
      cancel();
      timer.current = window.setTimeout(() => warm(ulid), 150);
    };
    return {
      onPointerEnter(event: PointerEvent) { if (event.pointerType === 'mouse') schedule(); },
      onPointerLeave: cancel,
      onFocus: schedule,
      onBlur: cancel,
      onPointerDown: cancel,
    };
  };
}
