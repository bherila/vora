import { type HTMLAttributes, type MouseEvent, type PointerEvent, type ReactNode, type RefObject, useCallback, useEffect, useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';

import { Button } from '@/components/ui/button';
import type { EventMediaItem } from '@/events/types';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { insetCrop } from '@/media/CroppedImage';

/** The `phone-landscape` variant's query (resources/css/app.css): a phone held sideways. */
export const PHONE_LANDSCAPE_QUERY = '(orientation: landscape) and (max-height: 32rem) and (pointer: coarse)';

/** How far a mouse moves, in CSS px, before a press pans instead of clicking. */
const DRAG_THRESHOLD = 5;

/** Taps here belong to the control, as in MediaViewerHeader. */
const OWNS_TAP = 'video,audio,a,button,input,textarea,select,[role="slider"],[data-video-controls]';

interface Size {
  width: number;
  height: number;
}

/**
 * Where full size starts: the share of the picture (fx, fy) that is under the
 * point (px, py) of the stage's visible box.
 */
interface Anchor {
  fx: number;
  fy: number;
  px: number;
  py: number;
}

interface PointerPoint {
  clientX: number;
  clientY: number;
}

function subscribeLandscape(change: () => void): () => void {
  const query = typeof window.matchMedia === 'function' ? window.matchMedia(PHONE_LANDSCAPE_QUERY) : null;
  query?.addEventListener?.('change', change);
  return () => query?.removeEventListener?.('change', change);
}

function landscapeNow(): boolean {
  return typeof window.matchMedia === 'function' && window.matchMedia(PHONE_LANDSCAPE_QUERY).matches;
}

const clamp01 = (value: number): number => Math.min(1, Math.max(0, value));

/**
 * The anchor for a click at `point` (or the middle, for Z and the chip), read
 * from the fitted layout before it changes. The picture is contained and
 * centred in the shown element: the image itself, or the box of a photo
 * shown inside its border.
 */
function anchorFor(stage: HTMLElement, display: Size, point: PointerPoint | null): Anchor {
  const view = stage.getBoundingClientRect();
  const anchor: Anchor = { fx: 0.5, fy: 0.5, px: stage.clientWidth / 2, py: stage.clientHeight / 2 };
  const shown = stage.querySelector('[data-testid="cropped-image"]') ?? stage.querySelector('img');
  const rect = shown?.getBoundingClientRect();
  if (!point || !rect || rect.width <= 0 || rect.height <= 0) return anchor;
  const scale = Math.min(rect.width / display.width, rect.height / display.height);
  const width = display.width * scale;
  const height = display.height * scale;
  return {
    fx: clamp01((point.clientX - rect.left - (rect.width - width) / 2) / width),
    fy: clamp01((point.clientY - rect.top - (rect.height - height) / 2) / height),
    px: point.clientX - view.left - stage.clientLeft,
    py: point.clientY - view.top - stage.clientTop,
  };
}

export interface PhotoZoom {
  /** The photo is shown at full size: one display-copy pixel per CSS pixel. */
  zoomed: boolean;
  /** A click, Z or the chip can switch to full size: the photo is larger than the stage. */
  zoomable: boolean;
  /** Fit or full size, centred on the middle of the stage. */
  toggle: () => void;
  fit: () => void;
  /** Whether keys from `target` scroll the photo at full size instead of reaching the viewer. */
  pans: (target: EventTarget) => boolean;
  /** For ZoomStage. */
  setStage: (stage: HTMLDivElement | null) => void;
  contentRef: RefObject<HTMLDivElement | null>;
  toggleAt: (point: PointerPoint) => void;
}

/**
 * Fit or full size for the viewer's photo. Full size uses the display copy
 * already loaded, never the original, and only a ready photo that is larger
 * than the stage has it: not videos, items under organizer review, or a phone
 * held sideways, where a tap belongs to the header and pinch zooms. A new
 * item (another photo or version) starts at fit, and so does turning
 * `disabled` on (Ungroup holds the stage).
 */
export function usePhotoZoom(item: EventMediaItem, disabled = false): PhotoZoom {
  // In state for the effects, as the viewer's dialog mounts the stage after
  // the viewer; in a ref for scrolling it.
  const [stage, setStageState] = useState<HTMLDivElement | null>(null);
  const stageRef = useRef<HTMLDivElement | null>(null);
  const setStage = useCallback((element: HTMLDivElement | null): void => {
    stageRef.current = element;
    setStageState(element);
  }, []);
  const contentRef = useRef<HTMLDivElement | null>(null);
  const anchor = useRef<Anchor | null>(null);
  const [zoomedOn, setZoomedOn] = useState<string | null>(null);
  const [natural, setNatural] = useState<(Size & { key: string }) | null>(null);
  const [box, setBox] = useState<Size | null>(null);
  const landscape = useSyncExternalStore(subscribeLandscape, landscapeNow, () => false);
  const allowed = item.type === 'photo' && item.upload_status === 'ready' && !!item.url && !item.review;
  const key = `${item.ulid}\0${item.url ?? ''}`;
  const crop = item.display_crop ? insetCrop(item.display_crop) : null;
  const display = allowed && natural?.key === key
    ? { width: natural.width * (crop?.width ?? 1), height: natural.height * (crop?.height ?? 1) }
    : null;
  const zoomable = !disabled && !!display && !!box && !landscape && (display.width > box.width + 0.5 || display.height > box.height + 0.5);
  const zoomed = zoomable && zoomedOn === item.ulid;

  // The loaded image and the stage it fits in, measured again as either changes.
  useEffect(() => {
    if (!stage || !allowed) return;
    const read = (): void => {
      const width = stage.clientWidth;
      const height = stage.clientHeight;
      setBox((current) => current?.width === width && current.height === height ? current : { width, height });
      const image = stage.querySelector('img');
      if (image?.complete && image.naturalWidth > 0 && image.naturalHeight > 0) {
        const size = { key, width: image.naturalWidth, height: image.naturalHeight };
        setNatural((current) => current?.key === size.key && current.width === size.width && current.height === size.height ? current : size);
      }
    };
    read();
    // Load does not bubble, so listen while it travels down to the image.
    stage.addEventListener('load', read, true);
    const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(read);
    observer?.observe(stage);
    return () => {
      stage.removeEventListener('load', read, true);
      observer?.disconnect();
    };
  }, [stage, allowed, key]);

  // Another item, or a photo that now fits, starts again at fit.
  useEffect(() => { setZoomedOn(null); }, [item.ulid]);
  useEffect(() => { if (!zoomable) setZoomedOn(null); }, [zoomable]);

  const width = zoomed ? display?.width : undefined;
  const height = zoomed ? display?.height : undefined;
  // Size the picture through the CSSOM (CSP blocks style attributes) and keep
  // the clicked point under the pointer.
  useLayoutEffect(() => {
    const scroller = stageRef.current;
    const content = contentRef.current;
    if (!scroller || !content) return;
    if (width === undefined || height === undefined) {
      content.style.removeProperty('width');
      content.style.removeProperty('height');
      return;
    }
    content.style.setProperty('width', `${width}px`);
    content.style.setProperty('height', `${height}px`);
    const start = anchor.current ?? { fx: 0.5, fy: 0.5, px: scroller.clientWidth / 2, py: scroller.clientHeight / 2 };
    anchor.current = null;
    const view = scroller.getBoundingClientRect();
    const placed = content.getBoundingClientRect();
    scroller.scrollLeft = placed.left - view.left - scroller.clientLeft + scroller.scrollLeft + start.fx * width - start.px;
    scroller.scrollTop = placed.top - view.top - scroller.clientTop + scroller.scrollTop + start.fy * height - start.py;
  }, [stage, width, height]);

  const zoomFrom = (point: PointerPoint | null): void => {
    if (!zoomable || !display) return;
    if (zoomed) { setZoomedOn(null); return; }
    anchor.current = stage ? anchorFor(stage, display, point) : null;
    setZoomedOn(item.ulid);
  };

  return {
    zoomed,
    zoomable,
    toggle: () => zoomFrom(null),
    fit: () => setZoomedOn(null),
    pans: (target) => zoomed && target instanceof Node && !!stage?.contains(target),
    setStage,
    contentRef,
    toggleAt: (point) => zoomFrom(point),
  };
}

interface ZoomStageProps extends Omit<HTMLAttributes<HTMLDivElement>, 'children' | 'onClick' | 'onPointerDown' | 'onPointerMove' | 'onPointerUp' | 'onPointerCancel'> {
  zoom: PhotoZoom;
  /** A click or tap on the stage that does not switch fit and full size. */
  onTap?: (event: MouseEvent<HTMLDivElement>) => void;
  children: ReactNode;
}

/**
 * The viewer's stage. At fit the photo is contained in it; at full size the
 * stage scrolls: drag with a mouse, scroll with a wheel, trackpad or keys,
 * pan with a finger. A chip over it says so and fits the photo again.
 */
export function ZoomStage({ zoom, onTap, className, children, ...props }: ZoomStageProps) {
  const { zoomed, zoomable, setStage, contentRef } = zoom;
  const drag = useRef<{ id: number; x: number; y: number; left: number; top: number; moved: boolean } | null>(null);
  const dragged = useRef(false);
  const [dragging, setDragging] = useState(false);

  const pointerDown = (event: PointerEvent<HTMLDivElement>): void => {
    dragged.current = false;
    if (!zoomed || event.pointerType !== 'mouse' || event.button !== 0) return;
    const stage = event.currentTarget;
    drag.current = { id: event.pointerId, x: event.clientX, y: event.clientY, left: stage.scrollLeft, top: stage.scrollTop, moved: false };
  };
  const pointerMove = (event: PointerEvent<HTMLDivElement>): void => {
    const current = drag.current;
    if (!current || current.id !== event.pointerId) return;
    const dx = event.clientX - current.x;
    const dy = event.clientY - current.y;
    if (!current.moved) {
      if (Math.hypot(dx, dy) < DRAG_THRESHOLD) return;
      current.moved = true;
      setDragging(true);
      event.currentTarget.setPointerCapture?.(event.pointerId);
    }
    event.currentTarget.scrollLeft = current.left - dx;
    event.currentTarget.scrollTop = current.top - dy;
  };
  const pointerEnd = (event: PointerEvent<HTMLDivElement>): void => {
    const current = drag.current;
    if (!current || current.id !== event.pointerId) return;
    drag.current = null;
    if (!current.moved) return;
    // The click that ends a drag does not switch back to fit.
    dragged.current = true;
    setDragging(false);
  };
  const click = (event: MouseEvent<HTMLDivElement>): void => {
    if (dragged.current) { dragged.current = false; return; }
    if (zoomable && !(event.target instanceof Element && event.target.closest(OWNS_TAP))) zoom.toggleAt(event);
    else onTap?.(event);
  };

  return <div className="relative flex min-h-0 flex-1 flex-col phone-landscape:flex-none">
    <div
      {...props}
      ref={setStage}
      // In the tab order at full size, so keys can scroll it. Still focusable
      // at fit, so focus is not lost when Esc or Z fits the photo.
      {...(zoomed ? { role: 'group', 'aria-label': t('Photo at full size'), tabIndex: 0 } : zoomable ? { tabIndex: -1 } : {})}
      className={cn(
        className,
        'touch-pan-y touch-pinch-zoom',
        zoomable && 'cursor-zoom-in outline-none focus-visible:ring-[3px] focus-visible:ring-ring/50',
        zoomed && 'touch-pan-x items-start justify-start overflow-auto overscroll-contain cursor-zoom-out',
        dragging && 'cursor-grabbing',
      )}
      onPointerDown={pointerDown}
      onPointerMove={pointerMove}
      onPointerUp={pointerEnd}
      onPointerCancel={pointerEnd}
      onClick={click}
    >
      <div ref={contentRef} className={cn('flex items-center justify-center', zoomed ? 'm-auto shrink-0 select-none' : 'h-full w-full')}>
        {children}
      </div>
    </div>
    {zoomable && <div className={cn('absolute top-2 right-2 z-10 flex items-center gap-2', zoomed && 'rounded-md bg-background/90 py-1 pr-1 pl-3 text-sm font-medium shadow-sm backdrop-blur')}>
      {zoomed && <span>{t('Full size')}</span>}
      {/* One button in both states, so keyboard focus stays on it. */}
      <Button type="button" size="sm" variant={zoomed ? 'outline' : 'secondary'} className={cn(!zoomed && 'not-focus-visible:sr-only')}
        aria-label={zoomed ? t('Fit the photo to the screen') : t('View at full size')} aria-keyshortcuts="Z" title={zoomed ? t('Fit (Z or Esc)') : t('Full size (Z)')}
        onClick={zoom.toggle}>
        {zoomed ? t('Fit') : t('View at full size')}
      </Button>
    </div>}
  </div>;
}
