import { act, render, screen } from '@testing-library/react';

import { EventMediaDialog } from '@/events/EventDialogs';
import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(), put: jest.fn(), delete: jest.fn() } }));
jest.mock('@/media/MediaPlayer', () => ({ MediaPlayer: () => <div>Media player</div> }));
jest.mock('@/media/prefetch', () => ({ preloadImage: jest.fn() }));

const item: EventMediaItem = {
  id: 12, ulid: 'media-one', character_id: null, type: 'photo', purpose: 'event', title: 'Gathering photo', mime_type: 'image/png', size_bytes: 5,
  audience: 'specific', discoverable: false, upload_status: 'ready', url: '/asset', thumbnail_url: null, video: null, interests: [], character: null,
  created_at: null, event: { ulid: 'event-one', name: 'Welcome' }, uploader: { id: 3, display_name: 'Alex' }, owned: false,
  download_url: null, favorited: false, stats: { views: 1, downloads: 2 },
};

describe('the viewer counts views', () => {
  beforeEach(() => {
    jest.resetAllMocks();
    jest.useFakeTimers();
  });
  afterEach(() => { jest.useRealTimers(); });

  it('shows the counts and records a view once the item has been on screen for a moment', async () => {
    jest.mocked(fetchWrapper.post).mockResolvedValue({ data: { views: 2, downloads: 2 } });
    render(<EventMediaDialog item={item} onClose={jest.fn()} onDeleted={jest.fn()} />);
    expect(screen.getByText('1 view · 2 downloads')).toBeInTheDocument();
    act(() => { jest.advanceTimersByTime(1000); });
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    await act(async () => { jest.advanceTimersByTime(600); });
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/events/media/media-one/view', {});
    expect(screen.getByText('2 views · 2 downloads')).toBeInTheDocument();
  });

  it('does not count an item paged past quickly', () => {
    const { rerender } = render(<EventMediaDialog key="one" item={item} onClose={jest.fn()} onDeleted={jest.fn()} />);
    act(() => { jest.advanceTimersByTime(500); });
    rerender(<EventMediaDialog key="two" item={{ ...item, ulid: 'media-two', id: 13 }} onClose={jest.fn()} onDeleted={jest.fn()} />);
    act(() => { jest.advanceTimersByTime(500); });
    expect(fetchWrapper.post).not.toHaveBeenCalled();
  });
});
