import { useCallback, useEffect, useRef, useState } from 'react';

import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';
import { warmThumbnails } from '@/media/galleryLoading';
import type { MediaItem, MediaTypeFilter, PagedResponse,PageMeta } from '@/media/types';

interface MediaListingFilters {
  type: MediaTypeFilter;
  interestIds: number[];
  /**
   * Extra endpoint-specific query params (e.g. the profile's `character_id`
   * scope). Kept generic so this hook stays shared across surfaces.
   */
  extraParams?: Record<string, string | number>;
}

/**
 * Build the query string shared by every media listing endpoint: an optional
 * type constraint and repeated interest_ids, plus the page. Keeping this in one
 * place means the owner library and exploration send identical params.
 */
export function buildListingQuery(filters: MediaListingFilters, page: number): string {
  const params = new URLSearchParams();
  params.set('page', String(page));
  if (filters.type !== 'all') {
    params.set('type', filters.type);
  }
  for (const id of filters.interestIds) {
    params.append('interest_ids[]', String(id));
  }
  for (const [key, value] of Object.entries(filters.extraParams ?? {})) {
    params.set(key, String(value));
  }
  return params.toString();
}

interface UseMediaListing {
  items: MediaItem[];
  page: number;
  loading: boolean;
  loadingMore: boolean;
  hasMore: boolean;
  error: string | null;
  /** The first page's meta, e.g. the owner listing's audience counts. */
  meta: PageMeta | null;
  loadMore: () => void;
  /** Reload from page 1 (e.g. after an upload or filter change). */
  reload: () => void;
  /** Drop an item from local state without refetching (e.g. after delete). */
  removeLocal: (id: number) => void;
}

function getErrorMessage(err: unknown): string {
  return typeof err === 'string' ? err : err instanceof Error ? err.message : t('Request failed.');
}

/**
 * Loads a paginated, filterable media listing from `endpoint` (e.g. `/api/media`
 * or `/api/explore`). The two surfaces differ only by endpoint and which actions
 * they render — the fetching, filtering, and pagination are identical and live
 * here so they cannot drift.
 */
export function useMediaListing(endpoint: string, filters: MediaListingFilters, initial?: PagedResponse<MediaItem>): UseMediaListing {
  const [items, setItems] = useState<MediaItem[]>(initial?.data ?? []);
  const [loading, setLoading] = useState(initial === undefined);
  const [loadingMore, setLoadingMore] = useState(false);
  const [hasMore, setHasMore] = useState(initial?.meta?.has_more ?? false);
  const [page, setPage] = useState(1);
  const [error, setError] = useState<string | null>(null);
  const [meta, setMeta] = useState<PageMeta | null>(initial?.meta ?? null);
  const skipInitialLoadRef = useRef(initial !== undefined);
  // Only the latest request may write state, so a slow response for old
  // filters cannot replace the results for the current ones.
  const requestRef = useRef(0);

  const { type, interestIds, extraParams } = filters;
  // Serialize the interest list so the effect re-runs on content change, not identity.
  const interestKey = interestIds.join(',');
  // Same idea for the extra params object: depend on its contents, not identity.
  const extraKey = JSON.stringify(extraParams ?? {});

  const loadPage = useCallback(
    async (target: number): Promise<void> => {
      if (target > 1) {
        setLoadingMore(true);
      } else {
        setHasMore(false);
        setLoading(true);
      }
      setError(null);
      const request = ++requestRef.current;
      try {
        const query = buildListingQuery({ type, interestIds, extraParams: extraParams ?? {} }, target);
        const response = (await fetchWrapper.get(`${endpoint}?${query}`)) as PagedResponse<MediaItem>;
        if (request !== requestRef.current) return;
        const next = response.data ?? [];
        if (endpoint === '/api/explore' && target > 1) warmThumbnails(next);
        setItems((current) => {
          if (target === 1) return next;
          const seen = new Set(current.map((item) => item.id));
          return [...current, ...next.filter((item) => !seen.has(item.id))];
        });
        setHasMore(response.meta?.has_more ?? false);
        if (target === 1) setMeta(response.meta ?? null);
        setPage(target);
      } catch (err) {
        if (request !== requestRef.current) return;
        setError(getErrorMessage(err));
      } finally {
        if (request === requestRef.current) {
          setLoading(false);
          setLoadingMore(false);
        }
      }
    },
    // interestKey/extraKey stand in for the object deps; endpoint/type are primitives.
    // eslint-disable-next-line react-hooks/exhaustive-deps
    [endpoint, type, interestKey, extraKey],
  );

  // Reload from page 1 whenever the endpoint or filters change.
  useEffect(() => {
    if (skipInitialLoadRef.current) {
      skipInitialLoadRef.current = false;
      return;
    }

    void loadPage(1);
  }, [loadPage]);

  const loadMore = useCallback(() => {
    if (!loading && !loadingMore && hasMore) {
      void loadPage(page + 1);
    }
  }, [loadPage, loading, loadingMore, hasMore, page]);

  const reload = useCallback(() => {
    void loadPage(1);
  }, [loadPage]);

  const removeLocal = useCallback((id: number) => {
    setItems((current) => current.filter((m) => m.id !== id));
  }, []);

  return { items, page, loading, loadingMore, hasMore, error, meta, loadMore, reload, removeLocal };
}
