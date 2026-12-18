import { fireEvent, render, screen } from '@testing-library/react';

import { preloadImage } from '@/media/prefetch';
import type { MediaItem } from '@/media/types';

import { MediaViewPage } from './view';

const mockReadInitialData = jest.fn();

jest.mock('@/initialData', () => ({ readInitialData: () => mockReadInitialData() }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(() => Promise.resolve({ data: [] })) } }));
jest.mock('@/media/prefetch', () => ({
  ...jest.requireActual<typeof import('@/media/prefetch')>('@/media/prefetch'),
  preloadImage: jest.fn(() => Promise.resolve()),
}));
jest.mock('@/media/MediaPlayer', () => ({
  MediaPlayer: ({ onImageSettled }: { onImageSettled?: (() => void) | undefined }) => (
    <button type="button" onClick={onImageSettled} disabled={onImageSettled === undefined}>Finish loading</button>
  ),
}));
jest.mock('@/components/favorite-button', () => ({ FavoriteButton: () => null }));
jest.mock('@/components/report-button', () => ({ ReportButton: () => null }));
jest.mock('sonner', () => ({ Toaster: () => null, toast: { success: jest.fn(), error: jest.fn() } }));

const preload = jest.mocked(preloadImage);

const photo: MediaItem = {
  id: 7, ulid: 'CURRENT', character_id: null, type: 'photo', purpose: 'gallery', title: 'Shown photo',
  mime_type: 'image/jpeg', size_bytes: 100, audience: 'everyone', discoverable: true, upload_status: 'ready',
  url: '/api/media/by-ulid/CURRENT/asset/original', thumbnail_url: null, video: null, interests: [], character: null, created_at: null,
};

const neighbours = {
  previous: { ulid: 'NEWER', href: '/m/NEWER', type: 'photo', image_url: '/api/media/by-ulid/NEWER/asset/original' },
  next: { ulid: 'OLDER', href: '/m/OLDER', type: 'photo', image_url: '/api/media/by-ulid/OLDER/asset/original' },
};

describe('MediaViewPage neighbours', () => {
  beforeEach(() => {
    jest.clearAllMocks();
  });

  it('links to the neighbours and warms their photos once the shown photo has loaded', () => {
    mockReadInitialData.mockReturnValue({ mediaView: { ...photo, neighbours } });
    render(<MediaViewPage />);

    expect(screen.getByRole('link', { name: 'Previous photo' })).toHaveAttribute('href', '/m/NEWER');
    expect(screen.getByRole('link', { name: 'Next photo' })).toHaveAttribute('href', '/m/OLDER');
    expect(preload).not.toHaveBeenCalled();

    fireEvent.click(screen.getByRole('button', { name: 'Finish loading' }));
    expect(preload.mock.calls.map(([src]) => src)).toEqual([
      '/api/media/by-ulid/OLDER/asset/original',
      '/api/media/by-ulid/NEWER/asset/original',
    ]);
  });

  it('warms at once when the shown item is not a photo', () => {
    mockReadInitialData.mockReturnValue({ mediaView: { ...photo, type: 'video', url: null, neighbours } });
    render(<MediaViewPage />);

    expect(preload).toHaveBeenCalledTimes(2);
  });

  it('shows no navigation without a list context', () => {
    mockReadInitialData.mockReturnValue({ mediaView: { ...photo, neighbours: null } });
    render(<MediaViewPage />);

    expect(screen.queryByRole('navigation', { name: 'Gallery' })).toBeNull();
    expect(screen.queryByRole('link', { name: /Previous|Next/ })).toBeNull();
  });

  it('opened from Explore, steps through Explore and goes Back to the same filtered view', () => {
    const from = '/explore?type=photo&interests=3';
    mockReadInitialData.mockReturnValue({ mediaView: { ...photo, neighbours, back_href: from } });
    render(<MediaViewPage />);

    expect(screen.getByRole('navigation', { name: 'Explore' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Back to Explore' })).toHaveAttribute('href', from);
  });

  it('never follows a Back link that is not app-relative', () => {
    mockReadInitialData.mockReturnValue({ mediaView: { ...photo, neighbours, back_href: '//evil.example/explore' } });
    render(<MediaViewPage />);

    expect(screen.getByRole('link', { name: 'Back to Explore' })).toHaveAttribute('href', '/explore');
    expect(screen.getByRole('navigation', { name: 'Gallery' })).toBeInTheDocument();
  });
});
