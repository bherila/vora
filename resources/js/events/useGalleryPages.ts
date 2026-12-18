import { useCallback, useMemo, useState } from 'react';

import type { EventMediaItem } from '@/events/types';
import type { MediaTag } from '@/media/tags';
import type { PageMeta } from '@/media/types';

export interface ListingResponse { tags?: MediaTag[]; data: EventMediaItem[]; meta: PageMeta }

/** Only the mounted gallery owns the pages. No media or signed URLs in history. */
export function useGalleryPages() {
  const [pages, setPages] = useState<Map<number, ListingResponse>>(() => new Map());
  const items = useMemo(() => {
    // New uploads between requests can push a tile across a page boundary.
    const unique = new Map<number, EventMediaItem>();
    for (const page of pages.values()) {
      for (const item of page.data) if (!unique.has(item.id)) unique.set(item.id, item);
    }
    return Array.from(unique.values());
  }, [pages]);
  const meta = Array.from(pages.values()).at(-1)?.meta ?? null;
  const reset = useCallback(() => setPages(new Map()), []);
  const put = useCallback((result: ListingResponse) => {
    setPages((previous) => {
      const next = new Map(previous);
      next.set(result.meta.current_page, result);
      for (const page of next.keys()) if (page > result.meta.last_page) next.delete(page);
      return next;
    });
  }, []);
  const remove = useCallback((ulid: string) => {
    setPages((previous) => new Map(Array.from(previous, ([page, result]) => [
      page, { ...result, data: result.data.filter((item) => item.ulid !== ulid) },
    ])));
  }, []);
  return { pages, items, meta, reset, put, remove };
}
