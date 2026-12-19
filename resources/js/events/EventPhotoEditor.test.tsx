import { render, screen } from '@testing-library/react';

import { EventPhotoEditor, mergeable } from '@/events/EventPhotoEditor';
import type { EventMediaItem } from '@/events/types';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { post: jest.fn() } }));

function photo(ulid: string, title: string, count: number | null): EventMediaItem {
  return {
    ulid, title, type: 'photo', mime_type: 'image/jpeg', thumbnail_url: null, thumbnail_url_fallback: null,
    uploader: { display_name: 'Ben' }, event: { ulid: 'event', name: 'Shower' },
    photo_versions: count === null ? null : { visible_count: count, preferred_ulid: ulid, is_preferred: true },
  } as unknown as EventMediaItem;
}

it('explains that every version of each selected card is merged', () => {
  render(<EventPhotoEditor action="group" photos={[photo('a', 'IMG_9265', 2), photo('b', 'IMG_9267', null)]} destinations={[]} onClose={jest.fn()} />);
  expect(screen.getByRole('heading', { name: 'Merge into group' })).toBeInTheDocument();
  expect(screen.getByText(/The selected cards become one card in Shower, with every version of each/)).toBeInTheDocument();
  expect(screen.getByText('Ben · 2 versions')).toBeInTheDocument();
  expect(screen.getByText('2 cards · 3 versions you can see. Every version moves into the new group.')).toBeInTheDocument();
  expect(screen.queryByText(/Other versions stay where they are/)).toBeNull();
  expect(screen.getByRole('button', { name: 'Preview changes' })).toBeEnabled();
});

it('accepts only still photo formats that can hold versions', () => {
  expect(mergeable({ type: 'photo', mime_type: 'image/heic' })).toBe(true);
  expect(mergeable({ type: 'photo', mime_type: 'image/gif' })).toBe(false);
  expect(mergeable({ type: 'video', mime_type: 'video/mp4' })).toBe(false);
});
