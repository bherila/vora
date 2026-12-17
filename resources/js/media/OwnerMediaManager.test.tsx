import { fireEvent, render, screen } from '@testing-library/react';

import { OwnerMediaManager } from '@/media/OwnerMediaManager';
import type { MediaItem } from '@/media/types';
import { useMediaListing } from '@/media/useMediaListing';

jest.mock('@/components/protected-image', () => ({
  ProtectedImage: ({ alt }: { alt: string }) => <img alt={alt} />,
}));
jest.mock('@/media/useMediaListing', () => ({
  useMediaListing: jest.fn(),
}));

const item: MediaItem = {
  id: 7,
  ulid: '01HZX5MEDIA',
  character_id: null,
  type: 'photo',
  purpose: 'gallery',
  title: 'Gallery item',
  mime_type: 'image/jpeg',
  size_bytes: 100,
  audience: 'everyone',
  discoverable: true,
  upload_status: 'ready',
  url: '/media.jpg',
  thumbnail_url: null,
  video: null,
  interests: [],
  character: null,
  created_at: null,
};

beforeEach(() => {
  jest.mocked(useMediaListing).mockReturnValue({
    page: 1,
    items: [item],
    loading: false,
    loadingMore: false,
    error: null,
    meta: null,
    hasMore: false,
    reload: jest.fn(),
    loadMore: jest.fn(),
    removeLocal: jest.fn(),
  });
});

it('keeps bulk management while removing single-item Edit and Delete from grid tiles', () => {
  render(
    <OwnerMediaManager
      userId={3}
      identity={null}
      characters={[]}
    />,
  );

  expect(screen.queryByRole('button', { name: 'Edit' })).toBeNull();
  expect(screen.queryByRole('button', { name: 'Delete' })).toBeNull();
  expect(screen.getByRole('link', { name: 'Open Gallery item' })).toHaveAttribute('href', '/m/01HZX5MEDIA');
  expect(screen.getByRole('link', { name: 'Upload media' })).toHaveAttribute('href', '/upload');
  expect(document.querySelector('[data-layout="media-grid"]')).toHaveClass(
    'lg:grid-cols-3',
    '2xl:grid-cols-4',
  );

  fireEvent.click(screen.getByRole('button', { name: 'Select visible' }));
  const editSelected = screen.getByRole('button', { name: 'Edit selected' });
  expect(editSelected).toBeEnabled();
  fireEvent.click(editSelected);

  expect(screen.getByRole('dialog', { name: 'Edit 1 selected' })).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Delete selected' })).toBeInTheDocument();
});

it('keeps the submission filter for both the owner listing and gallery navigation', () => {
  render(<OwnerMediaManager userId={3} identity={null} characters={[]} />);
  fireEvent.change(screen.getByRole('combobox', { name: 'Submitted' }), { target: { value: 'not_submitted' } });
  expect(useMediaListing).toHaveBeenLastCalledWith('/api/users/3/media', expect.objectContaining({ extraParams: { submitted: 'not_submitted' } }));
  expect(screen.getByRole('link', { name: 'Open Gallery item' })).toHaveAttribute('href', '/m/01HZX5MEDIA?submitted=not_submitted');
});
