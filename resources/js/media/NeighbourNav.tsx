import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useEffect } from 'react';

import { Button } from '@/components/ui/button';
import { prefetchAllowed, preloadImage } from '@/media/prefetch';
import { isShortcutBlocked } from '@/media/VideoToolbar';
import { safeInternalUrl } from '@/security/dom-url';

/** An item before or after the one shown, as the server computed it for this viewer. */
export interface Neighbour {
  ulid: string;
  href: string;
  type: string;
  submitted?: boolean;
  /** The photo its page shows, for warming; null for videos, notes and anything not worth fetching early. */
  image_url: string | null;
}

export interface Neighbours {
  previous: Neighbour | null;
  next: Neighbour | null;
}

interface NeighbourNavProps {
  neighbours: Neighbours | null | undefined;
  /** True once the shown item has loaded (or has no image), so warming no longer competes with it. */
  settled: boolean;
  /** Names the navigation landmark, e.g. "Gallery". */
  label: string;
  /** Follows a link chosen with the keyboard; a full page load by default. */
  onNavigate?: ((href: string) => void) | undefined;
  /**
   * `compact` draws two joined arrow buttons for a page header, keeping a
   * missing side as a disabled button so the header does not shift; the
   * default spreads labelled Previous/Next buttons across their own row.
   */
  variant?: 'row' | 'compact';
}

function noun(type: string): string {
  return type === 'photo' || type === 'video' || type === 'note' ? type : 'item';
}

/** Arrow keys pressed here belong to the control: text, video, sliders, menus and dialogs. */
export function ownsArrowKeys(target: EventTarget | null): boolean {
  return isShortcutBlocked(target)
    || (target instanceof Element && target.closest('video,audio,[role="slider"],[role="listbox"],[role="menu"],[role="tablist"],[role="radiogroup"]') !== null);
}

function follow(href: string): void {
  window.location.assign(href);
}

/**
 * Previous/Next links through the list the viewer came from, with ArrowLeft
 * and ArrowRight as shortcuts. Once the shown item has settled, and only when
 * the connection allows, the neighbours' photos are warmed into the browser
 * cache; videos are never fetched early.
 */
export function NeighbourNav({ neighbours, settled, label, onNavigate = follow, variant = 'row' }: NeighbourNavProps) {
  const previousHref = safeInternalUrl(neighbours?.previous?.href);
  const nextHref = safeInternalUrl(neighbours?.next?.href);
  const previousImage = safeInternalUrl(neighbours?.previous?.image_url);
  const nextImage = safeInternalUrl(neighbours?.next?.image_url);

  useEffect(() => {
    if (previousHref === null && nextHref === null) return undefined;
    const onKeyDown = (event: KeyboardEvent): void => {
      if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || ownsArrowKeys(event.target)) return;
      const href = event.key === 'ArrowLeft' ? previousHref : event.key === 'ArrowRight' ? nextHref : null;
      if (href === null) return;
      event.preventDefault();
      onNavigate(href);
    };
    window.addEventListener('keydown', onKeyDown);
    return () => window.removeEventListener('keydown', onKeyDown);
  }, [previousHref, nextHref, onNavigate]);

  useEffect(() => {
    const images = [nextImage, previousImage].filter((image): image is string => image !== null);
    if (!settled || images.length === 0 || !prefetchAllowed()) return undefined;
    const controller = new AbortController();
    for (const image of images) {
      preloadImage(image, { signal: controller.signal }).catch(() => undefined);
    }
    return () => controller.abort();
  }, [settled, previousImage, nextImage]);

  if (previousHref === null && nextHref === null) return null;

  if (variant === 'compact') {
    const previous = previousHref !== null ? neighbours?.previous ?? null : null;
    const next = nextHref !== null ? neighbours?.next ?? null : null;
    const name = (side: 'Previous' | 'Next', neighbour: Neighbour): string =>
      `${side} ${noun(neighbour.type)}${neighbour.submitted === false ? ' (not submitted)' : ''}`;
    return (
      <nav aria-label={label} className="flex items-center">
        {previous !== null && previousHref !== null ? (
          <Button asChild variant="outline" size="icon-sm" className="rounded-r-none">
            <a href={previousHref} rel="prev" aria-label={name('Previous', previous)} title={`${name('Previous', previous)} (←)`} aria-keyshortcuts="ArrowLeft">
              <ChevronLeft aria-hidden="true" />
            </a>
          </Button>
        ) : (
          <Button type="button" variant="outline" size="icon-sm" className="rounded-r-none" disabled aria-label="No previous item"><ChevronLeft aria-hidden="true" /></Button>
        )}
        {next !== null && nextHref !== null ? (
          <Button asChild variant="outline" size="icon-sm" className="-ml-px rounded-l-none">
            <a href={nextHref} rel="next" aria-label={name('Next', next)} title={`${name('Next', next)} (→)`} aria-keyshortcuts="ArrowRight">
              <ChevronRight aria-hidden="true" />
            </a>
          </Button>
        ) : (
          <Button type="button" variant="outline" size="icon-sm" className="-ml-px rounded-l-none" disabled aria-label="No next item"><ChevronRight aria-hidden="true" /></Button>
        )}
      </nav>
    );
  }

  return (
    <nav aria-label={label} className="flex items-center justify-between gap-2">
      {previousHref !== null && neighbours?.previous ? (
        <Button asChild variant="outline" size="sm">
          <a href={previousHref} rel="prev" aria-label={`Previous ${noun(neighbours.previous.type)}`} aria-keyshortcuts="ArrowLeft">
            <ChevronLeft aria-hidden="true" /> Previous{neighbours.previous.submitted === false && <span className="text-xs">Not submitted</span>}
          </a>
        </Button>
      ) : <span />}
      {nextHref !== null && neighbours?.next && (
        <Button asChild variant="outline" size="sm">
          <a href={nextHref} rel="next" aria-label={`Next ${noun(neighbours.next.type)}`} aria-keyshortcuts="ArrowRight">
            Next{neighbours.next.submitted === false && <span className="text-xs">Not submitted</span>} <ChevronRight aria-hidden="true" />
          </a>
        </Button>
      )}
    </nav>
  );
}
