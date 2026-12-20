import { useCallback, useEffect, useRef, useState } from 'react';

import { eventError, type EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import type { PageMeta } from '@/media/types';

interface VariantsResponse {
  data: EventMediaItem[];
  meta: PageMeta;
  preferred_ulid: string;
}

/** One visible version of a group, numbered in the group's preferred order (1 is the preferred one). */
export interface PhotoVersion {
  variant: EventMediaItem;
  number: number;
}

export interface PhotoVersionList {
  /** Versions loaded so far, page by page, in preferred order. */
  entries: PhotoVersion[];
  /** How many versions the viewer can see in the group. */
  total: number;
  preferredUlid: string;
  /** More pages remain on the server. */
  hasMore: boolean;
}

export interface PhotoVersionsState {
  list: PhotoVersionList | null;
  /** Loading the first page failed. */
  error: string;
  /** Loading a later page failed. */
  moreError: string;
  loadingMore: boolean;
  loadMore: () => void;
  /** Load the group again from its first page, after a change or an error. */
  reload: () => void;
}

interface Loaded extends PhotoVersionList {
  page: number;
  lastPage: number;
  perPage: number;
}

function versionsUrl(ulid: string, page: number): string {
  return `/api/events/media/${encodeURIComponent(ulid)}/variants?page=${page}`;
}

function numbered(response: VariantsResponse, page: number): PhotoVersion[] {
  return response.data.map((variant, index) => ({ variant, number: (page - 1) * response.meta.per_page + index + 1 }));
}

/**
 * The visible versions of the photo's group, from the paginated variants
 * endpoint. The first page loads at once; later pages load on request (the
 * version picker and the Ungroup panel), so a group of any size is reachable
 * without holding more than the viewer asked for.
 */
export function usePhotoVersions(ulid: string, enabled: boolean): PhotoVersionsState {
  const [loaded, setLoaded] = useState<Loaded | null>(null);
  const [error, setError] = useState('');
  const [moreError, setMoreError] = useState('');
  const [loadingMore, setLoadingMore] = useState(false);
  const [revision, setRevision] = useState(0);
  // Bumped on every load from the first page, so a late page from before it is dropped.
  const generation = useRef(0);

  useEffect(() => {
    if (!enabled) return;
    const current = ++generation.current;
    setLoaded(null);
    setError('');
    setMoreError('');
    setLoadingMore(false);
    fetchWrapper.get(versionsUrl(ulid, 1))
      .then((response: VariantsResponse) => {
        if (generation.current !== current) return;
        setLoaded({
          entries: numbered(response, 1), total: response.meta.total, preferredUlid: response.preferred_ulid,
          hasMore: response.meta.has_more, page: 1, lastPage: Math.max(1, response.meta.last_page), perPage: response.meta.per_page,
        });
      })
      .catch((reason: unknown) => { if (generation.current === current) setError(eventError(reason)); });
  }, [ulid, enabled, revision]);

  const loadMore = useCallback((): void => {
    if (!loaded || !loaded.hasMore || loadingMore) return;
    const current = generation.current;
    const page = loaded.page + 1;
    setLoadingMore(true);
    setMoreError('');
    fetchWrapper.get(versionsUrl(ulid, page))
      .then((response: VariantsResponse) => {
        if (generation.current !== current) return;
        setLoaded((previous) => {
          if (!previous || previous.page + 1 !== page) return previous;
          // Versions can leave the group between pages; never list one twice.
          const known = new Set(previous.entries.map(({ variant }) => variant.ulid));
          const added = numbered(response, page).filter(({ variant }) => !known.has(variant.ulid));
          const more = response.data.length > 0 && response.meta.has_more;
          return { ...previous, entries: [...previous.entries, ...added], total: response.meta.total || previous.total, hasMore: more, page, lastPage: Math.max(1, response.meta.last_page) };
        });
      })
      .catch((reason: unknown) => { if (generation.current === current) setMoreError(eventError(reason)); })
      .finally(() => { if (generation.current === current) setLoadingMore(false); });
  }, [loaded, loadingMore, ulid]);

  const reload = useCallback((): void => setRevision((value) => value + 1), []);

  const list = enabled && loaded ? { entries: loaded.entries, total: loaded.total, preferredUlid: loaded.preferredUlid, hasMore: loaded.hasMore } : null;
  return { list, error: enabled ? error : '', moreError, loadingMore, loadMore, reload };
}
