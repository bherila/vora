import { type MouseEvent, type ReactNode, useCallback, useState } from 'react';

import { cn } from '@/lib/utils';

/**
 * The stage a full-screen media view shows its photo or video in: most of the
 * viewport height, and all of it on a phone held sideways.
 */
export const MEDIA_STAGE_CLASS = 'flex h-[78svh] items-center justify-center overflow-hidden rounded-md bg-muted phone-landscape:h-[100svh] phone-landscape:rounded-none phone-landscape:bg-black';

/** Hidden on a phone held sideways, where the media takes the whole screen. */
export const HIDDEN_IN_PHONE_LANDSCAPE = 'phone-landscape:hidden';

interface MediaViewerHeaderProps {
  /** The way back: a link or a close button. */
  leading: ReactNode;
  avatar?: ReactNode;
  /** The view's heading. */
  title: ReactNode;
  /** A line under the title: who posted it, and the like. */
  subtitle?: ReactNode;
  /** Previous/Next, beside the actions. */
  nav?: ReactNode;
  actions?: ReactNode;
  /**
   * On a phone held sideways the header is hidden until a tap on the media
   * reveals it, and then floats over the media.
   */
  revealed: boolean;
}

/**
 * One row for a full-screen media view: back, who and what on the left;
 * moving and acting on it on the right. On a narrow phone it wraps to two
 * short rows.
 */
export function MediaViewerHeader({ leading, avatar, title, subtitle, nav, actions, revealed }: MediaViewerHeaderProps) {
  return (
    <header
      data-revealed={revealed ? 'true' : 'false'}
      className={cn(
        'flex flex-wrap items-center justify-between gap-x-4 gap-y-2',
        'phone-landscape:fixed phone-landscape:inset-x-0 phone-landscape:top-0 phone-landscape:z-20 phone-landscape:flex-nowrap phone-landscape:bg-background/90 phone-landscape:px-3 phone-landscape:py-2 phone-landscape:shadow-sm phone-landscape:backdrop-blur',
        !revealed && HIDDEN_IN_PHONE_LANDSCAPE,
      )}
    >
      <div className="flex min-w-0 flex-1 items-center gap-3">
        {leading}
        {avatar}
        <div className="min-w-0">
          {title}
          {subtitle}
        </div>
      </div>
      <div className="flex w-full items-center justify-between gap-2 sm:w-auto sm:justify-end phone-landscape:w-auto">
        {nav}
        <div className="ml-auto flex flex-wrap items-center justify-end gap-2 sm:ml-0">{actions}</div>
      </div>
    </header>
  );
}

/** Taps here belong to the control: video, links, buttons and form fields. */
function ownsTap(target: EventTarget): boolean {
  return target instanceof Element && target.closest('video,audio,a,button,input,textarea,select,[role="slider"],[data-video-controls]') !== null;
}

/**
 * Whether a full-screen view's header shows on a phone held sideways, and the
 * click handler that toggles it from the stage. Elsewhere the header always
 * shows and the toggle changes nothing visible.
 */
export function useHeaderReveal(): { revealed: boolean; toggleFromStage: (event: MouseEvent<HTMLElement>) => void } {
  const [revealed, setRevealed] = useState(false);
  const toggleFromStage = useCallback((event: MouseEvent<HTMLElement>): void => {
    if (!ownsTap(event.target)) setRevealed((current) => !current);
  }, []);
  return { revealed, toggleFromStage };
}
