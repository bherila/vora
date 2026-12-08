import { render, screen } from '@testing-library/react';

import { LibraryItemPreview } from '@/library/LibraryItemDialog';
import type { LibraryItem } from '@/library/types';
import type { MediaItem } from '@/media/types';

const photo: MediaItem = {
  id: 3, ulid: 'item', character_id: null, type: 'photo', purpose: 'library', title: 'Scan', mime_type: 'image/jpeg',
  size_bytes: 5, audience: 'specific', discoverable: false, upload_status: 'ready', url: '/original.jpg',
  thumbnail_url: '/thumb.jpg', video: null, interests: [], character: null, created_at: null,
};

const item = (media: MediaItem): LibraryItem => ({
  ulid: 'item', title: 'Scan', body: null, source: 'upload', owned: true, available: true, downloadable: true,
  member_ids: [], collection_ulids: [], media, created_at: null,
});

it('fills the preview with the picture inside a solid border', () => {
  const { container, rerender } = render(<LibraryItemPreview item={item({ ...photo, display_crop: { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 } })} />);

  const tile = screen.getByTestId('cropped-image');
  expect(tile).toHaveClass('h-full', 'w-full');
  expect(tile.querySelector('img')).toHaveAttribute('src', '/thumb.jpg');

  rerender(<LibraryItemPreview item={item(photo)} />);
  expect(screen.queryByTestId('cropped-image')).toBeNull();
  expect(container.querySelector('img')).toHaveClass('object-cover');
});
