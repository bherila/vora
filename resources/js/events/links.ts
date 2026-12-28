import { safeInternalUrl } from '@/security/dom-url';

/** Pages that link to the event form, and so the only places it returns to. */
const RETURN_PATHS = [/^\/events$/, /^\/events\/organizer$/, /^\/attendees$/, /^\/attendees\/\d+$/];

/**
 * The Create event page, or an event's Edit page, carrying the page to return
 * to when it is not the Events page itself.
 */
export function eventFormHref(ulid: string | null, from = '/events'): string {
  const href = ulid === null ? '/events/new' : `/events/${encodeURIComponent(ulid)}/edit`;

  return from === '/events' ? href : `${href}?from=${encodeURIComponent(from)}`;
}

/** An Event's guest list, for its hosts and administrators. */
export function eventGuestsHref(ulid: string): string {
  return `/events/${encodeURIComponent(ulid)}/guests`;
}

/** The page where an organizer makes the Event's one link for all guests. */
export function eventGuestLinkHref(ulid: string): string {
  return `/events/${encodeURIComponent(ulid)}/guest-link`;
}

/**
 * Where the event form goes back to: the Events view or organizer page the
 * admin came from, taken from `?from=` or a same-origin referrer. Anything
 * else falls back to the Events page.
 */
export function eventFormReturnPath(from: string | null, referrer: string, origin: string): string {
  let candidate = from;
  if (candidate === null && referrer !== '') {
    try {
      const url = new URL(referrer);
      if (url.origin === origin) candidate = `${url.pathname}${url.search}`;
    } catch {
      candidate = null;
    }
  }
  const safe = safeInternalUrl(candidate);
  if (safe === null) return '/events';
  const url = new URL(safe, 'https://vora.invalid');

  return RETURN_PATHS.some((path) => path.test(url.pathname)) ? `${url.pathname}${url.search}` : '/events';
}

/** The full-screen slideshow of an event's approved photos. */
export function slideshowHref(ulid: string): string {
  return `/events/${encodeURIComponent(ulid)}/slideshow`;
}

/** Load another page; a seam so tests can see where the form went. */
export function openPage(href: string): void {
  window.location.assign(href);
}
