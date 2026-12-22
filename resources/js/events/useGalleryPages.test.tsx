import { act, renderHook } from '@testing-library/react';

import type { EventMediaItem } from '@/events/types';
import { type ListingResponse, useGalleryPages } from '@/events/useGalleryPages';

function page(current: number, ids: number[], total: number, last: number): ListingResponse {
  return {
    data: ids.map((id) => ({ id, ulid: `media-${id}` }) as EventMediaItem),
    meta: { current_page: current, last_page: last, per_page: 2, total, has_more: current < last },
  };
}

it('takes the totals from the newest answer, whichever page it was for', () => {
  const { result } = renderHook(() => useGalleryPages());
  act(() => { result.current.put(page(1, [1, 2], 4, 2)); result.current.put(page(2, [3, 4], 4, 2)); });
  // Item 1 was hidden, and only its own page was read again.
  act(() => { result.current.remove('media-1'); result.current.put(page(1, [2, 3], 3, 2)); });
  expect(result.current.items.map(({ id }) => id)).toEqual([2, 3, 4]);
  expect(result.current.meta).toMatchObject({ current_page: 2, total: 3, last_page: 2, has_more: false });
  // Back again, with a page more than was loaded.
  act(() => { result.current.put(page(1, [1, 2], 5, 3)); });
  expect(result.current.meta).toMatchObject({ current_page: 2, total: 5, has_more: true });
  // A page past the end goes.
  act(() => { result.current.put(page(1, [1, 2], 2, 1)); });
  expect(result.current.items.map(({ id }) => id)).toEqual([1, 2]);
  expect(result.current.meta).toMatchObject({ current_page: 1, total: 2, has_more: false });
});
