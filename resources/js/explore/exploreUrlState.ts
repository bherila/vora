import { useEffect } from 'react';

import type { MediaTypeFilter } from '@/media/types';

/**
 * Explore keeps its view state in the URL — `/explore?tab=stories&type=video&interests=3,7`
 * — so a filtered view can be linked, and Back from an item returns to it.
 * Each param is left out at its default, so the plain `/explore` stays clean:
 *
 * - `tab`: media (default), stories or personas.
 * - `type`: photo or video; absent means all.
 * - `interests`: comma-separated interest ids. Absent means the viewer's own
 *   interests (which differ per viewer); `interests=` (empty) means everything.
 *
 * The "Show my media" switch is an account preference, not view state, so it
 * stays out of the URL. ExplorePageRequest parses the same params on the
 * server, so the seeded first page matches the URL.
 */

export type ExploreTab = 'media' | 'stories' | 'personas';

export const EXPLORE_TABS: readonly ExploreTab[] = ['media', 'stories', 'personas'];

const DEFAULT_TAB: ExploreTab = 'media';

/** The listing APIs' `interest_ids` limit (`max:100` in ListMediaRequest and ExplorePageRequest). */
export const MAX_EXPLORE_INTERESTS = 100;

/** The params this module owns; any other param in the URL is left alone. */
const OWN_PARAMS = ['tab', 'type', 'interests'] as const;

export interface ExploreViewState {
  tab: ExploreTab;
  type: MediaTypeFilter;
  interestIds: number[];
}

export interface ParsedExploreQuery extends Omit<ExploreViewState, 'interestIds'> {
  /** null when the URL names no interests, so the viewer's defaults apply. */
  interestIds: number[] | null;
}

export function isExploreTab(value: unknown): value is ExploreTab {
  return typeof value === 'string' && (EXPLORE_TABS as readonly string[]).includes(value);
}

function isMediaType(value: unknown): value is Exclude<MediaTypeFilter, 'all'> {
  return value === 'photo' || value === 'video';
}

/** Same members, ignoring order. */
export function sameInterestIds(a: readonly number[], b: readonly number[]): boolean {
  if (a.length !== b.length) return false;
  const set = new Set(a);
  return b.every((id) => set.has(id));
}

/**
 * `3,7,x,7` becomes [3, 7]: positive integers of at most 15 digits (as the
 * server accepts), first occurrence kept, capped at the APIs' limit.
 */
export function parseInterestIds(raw: string): number[] {
  const ids: number[] = [];
  for (const token of raw.split(',')) {
    const trimmed = token.trim();
    if (!/^\d{1,15}$/.test(trimmed)) continue;
    const id = Number(trimmed);
    if (id > 0 && !ids.includes(id)) ids.push(id);
    if (ids.length === MAX_EXPLORE_INTERESTS) break;
  }
  return ids;
}

/** Read the view state from a query string, falling back to defaults for anything unknown. */
export function parseExploreQuery(search: string): ParsedExploreQuery {
  const params = new URLSearchParams(search);
  const tab = params.get('tab');
  const type = params.get('type');
  const interests = params.get('interests');

  return {
    tab: isExploreTab(tab) ? tab : DEFAULT_TAB,
    type: isMediaType(type) ? type : 'all',
    interestIds: interests === null ? null : parseInterestIds(interests),
  };
}

/**
 * The query string (without `?`) for a view state, leaving out defaults. Built
 * by hand so the interest list keeps readable commas: every value is an enum
 * member or digits, so nothing needs escaping.
 */
export function serializeExploreQuery(state: ExploreViewState, defaultInterestIds: readonly number[]): string {
  const parts: string[] = [];
  if (state.tab !== DEFAULT_TAB) parts.push(`tab=${state.tab}`);
  if (state.type !== 'all') parts.push(`type=${state.type}`);
  if (!sameInterestIds(state.interestIds, defaultInterestIds)) {
    parts.push(`interests=${state.interestIds.slice(0, MAX_EXPLORE_INTERESTS).join(',')}`);
  }
  return parts.join('&');
}

/**
 * The media page for an item in the Explore Media grid, carrying the view it
 * was opened from as `from` (the Explore URL, defaults left out as above). The
 * media page reads it to step Previous/Next through the same filtered list and
 * to return to it; without `from` it steps through the owner's gallery.
 */
export function exploreItemHref(ulid: string, state: Omit<ExploreViewState, 'tab'>, defaultInterestIds: readonly number[]): string {
  const query = serializeExploreQuery({ ...state, tab: 'media' }, defaultInterestIds);
  const from = `/explore${query === '' ? '' : `?${query}`}`;
  return `/m/${encodeURIComponent(ulid)}?from=${encodeURIComponent(from)}`;
}

/** The full URL for `query` (from serializeExploreQuery), keeping any other params and the hash. */
export function exploreUrl(query: string, location: Pick<Location, 'pathname' | 'search' | 'hash'>): string {
  const others = new URLSearchParams(location.search);
  for (const key of OWN_PARAMS) others.delete(key);
  const search = [others.toString(), query].filter((part) => part !== '').join('&');
  return `${location.pathname}${search === '' ? '' : `?${search}`}${location.hash}`;
}

/**
 * Mirror the view state into the address bar. Every change, tab switches
 * included, uses `history.replaceState`: the current entry always describes
 * what is on screen, so Back from an item returns to the same view, while
 * tweaking filters adds no history entries (and needs no popstate handling).
 * The first run also tidies a hand-edited URL to its canonical form.
 */
export function useExploreUrlSync(state: ExploreViewState, defaultInterestIds: readonly number[]): void {
  const query = serializeExploreQuery(state, defaultInterestIds);

  useEffect(() => {
    const next = exploreUrl(query, window.location);
    const current = `${window.location.pathname}${window.location.search}${window.location.hash}`;
    if (next !== current) {
      window.history.replaceState(window.history.state, '', next);
    }
  }, [query]);
}
