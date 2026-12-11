import { safeInternalUrl } from '@/security/dom-url';

/** A Library item's own page, carrying the Library view to return to when it is not the default. */
export function libraryItemHref(ulid: string, from = '/library'): string {
  const href = `/library/items/${encodeURIComponent(ulid)}`;

  return from === '/library' ? href : `${href}?from=${encodeURIComponent(from)}`;
}

/**
 * Where "Back to Library" goes: the Library section or collection the viewer
 * came from, taken from `?from=` or a same-origin referrer. Anything that is
 * not the Library page itself falls back to the Library's default view.
 */
export function libraryReturnPath(from: string | null, referrer: string, origin: string): string {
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
  if (safe === null) return '/library';
  const url = new URL(safe, 'https://vora.invalid');

  return url.pathname === '/library' ? `/library${url.search}` : '/library';
}
