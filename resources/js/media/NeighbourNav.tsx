import { ChevronLeft, ChevronRight } from 'lucide-react';
import { useEffect } from 'react';

import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { prefetchAllowed, preloadImage } from '@/media/prefetch';
import { usePhotoSwipe } from '@/media/usePhotoSwipe';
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

function previousLabel(type: string): string {
  switch (type) {
    case 'photo': return t('Previous photo');
    case 'video': return t('Previous video');
    case 'note': return t('Previous note');
    default: return t('Previous item');
  }
}

function nextLabel(type: string): string {
  switch (type) {
    case 'photo': return t('Next photo');
    case 'video': return t('Next video');
    case 'note': return t('Next note');
    default: return t('Next item');
  }
}

/** Arrow keys pressed here belong to the control: text, video, sliders, menus and dialogs. */
export function ownsArrowKeys(target: EventTarget | null): boolean {
  return isShortcutBlocked(target)
    || (target instanceof Element && target.closest('video,audio,[role="slider"],[role="listbox"],[role="menu"],[role="tablist"],[role="radiogroup"]') !== null);
}

function follow(href: string): void {
  window.location.assign(href);
}

/** Follow the same server-selected, filtered neighbours as the page arrows. */
export function useNeighbourSwipe(neighbours: Neighbours | null | undefined, onNavigate = follow) {
  return usePhotoSwipe(neighbours ? (direction) => {
    const href = safeInternalUrl((direction === 1 ? neighbours.next : neighbours.previous)?.href);
    if (href) onNavigate(href);
  } : undefined);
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
      preloadImage(image, { signal: controller.signal, decode: true }).catch(() => undefined);
    }
    return () => controller.abort();
  }, [settled, previousImage, nextImage]);

  if (previousHref === null && nextHref === null) return null;

  if (variant === 'compact') {
    const previous = previousHref !== null ? neighbours?.previous ?? null : null;
    const next = nextHref !== null ? neighbours?.next ?? null : null;
    const name = (text: string, neighbour: Neighbour): string => (
      neighbour.submitted === false ? t(':name (not submitted)', { name: text }) : text
    );
    const previousName = previous && name(previousLabel(previous.type), previous);
    const nextName = next && name(nextLabel(next.type), next);
    return (
      <nav aria-label={label} className="flex items-center">
        {previous !== null && previousHref !== null ? (
          <Button asChild variant="outline" size="icon-sm" className="rounded-r-none">
            <a href={previousHref} rel="prev" aria-label={previousName ?? undefined} title={`${previousName} (←)`} aria-keyshortcuts="ArrowLeft">
              <ChevronLeft aria-hidden="true" />
            </a>
          </Button>
        ) : (
          <Button type="button" variant="outline" size="icon-sm" className="rounded-r-none" disabled aria-label={t('No previous item')}><ChevronLeft aria-hidden="true" /></Button>
        )}
        {next !== null && nextHref !== null ? (
          <Button asChild variant="outline" size="icon-sm" className="-ml-px rounded-l-none">
            <a href={nextHref} rel="next" aria-label={nextName ?? undefined} title={`${nextName} (→)`} aria-keyshortcuts="ArrowRight">
              <ChevronRight aria-hidden="true" />
            </a>
          </Button>
        ) : (
          <Button type="button" variant="outline" size="icon-sm" className="-ml-px rounded-l-none" disabled aria-label={t('No next item')}><ChevronRight aria-hidden="true" /></Button>
        )}
      </nav>
    );
  }

  return (
    <nav aria-label={label} className="flex items-center justify-between gap-2">
      {previousHref !== null && neighbours?.previous ? (
        <Button asChild variant="outline" size="sm">
          <a href={previousHref} rel="prev" aria-label={previousLabel(neighbours.previous.type)} aria-keyshortcuts="ArrowLeft">
            <ChevronLeft aria-hidden="true" />{' '}{t('Previous')}{neighbours.previous.submitted === false && <span className="text-xs">{t('Not submitted')}</span>}
          </a>
        </Button>
      ) : <span />}
      {nextHref !== null && neighbours?.next && (
        <Button asChild variant="outline" size="sm">
          <a href={nextHref} rel="next" aria-label={nextLabel(neighbours.next.type)} aria-keyshortcuts="ArrowRight">
            {t('Next')}{neighbours.next.submitted === false && <span className="text-xs">{t('Not submitted')}</span>} <ChevronRight aria-hidden="true" />
          </a>
        </Button>
      )}
    </nav>
  );
}
