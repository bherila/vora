import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { EventMediaDialog } from '@/events/EventDialogs';
import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

// Real Favorite and Save buttons: these tests are about their state.
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(), put: jest.fn(), delete: jest.fn() } }));
jest.mock('@/media/MediaPlayer', () => ({ MediaPlayer: () => <div>Media player</div> }));
jest.mock('@/media/prefetch', () => ({ preloadImage: jest.fn() }));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() } }));

const item: EventMediaItem = {
  id: 12, ulid: 'media-one', character_id: null, type: 'photo', purpose: 'event', title: 'Gathering photo', mime_type: 'image/png', size_bytes: 5,
  audience: 'specific', discoverable: false, upload_status: 'ready', url: '/asset', thumbnail_url: null, video: null, interests: [], character: null,
  created_at: null, event: { ulid: 'event-one', name: 'Welcome' }, uploader: { id: 3, display_name: 'Alex' }, owned: true,
  download_url: '/api/events/media/media-one/download', favorited: false, can_save_to_library: true,
};

function phone(): () => void {
  const { matchMedia } = window;
  Object.defineProperty(window, 'matchMedia', { configurable: true, value: jest.fn(() => ({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() })) });
  return () => Object.defineProperty(window, 'matchMedia', { configurable: true, value: matchMedia });
}

describe('the viewer keeps state when its sidebar or details are hidden', () => {
  beforeEach(() => { jest.resetAllMocks(); localStorage.clear(); });

  it.each([
    ['the sidebar is hidden', () => { localStorage.setItem('vora.eventViewer.sidebar', 'hidden'); return () => undefined; }],
    ['phone details are collapsed', phone],
  ])('confirms taking a version out of a group when %s', async (_case, setup) => {
    const restore = setup();
    try {
      jest.mocked(fetchWrapper.get).mockResolvedValue({
        data: [item, { ...item, ulid: 'mine' }], preferred_ulid: item.ulid,
        meta: { total: 2, current_page: 1, last_page: 1, per_page: 24, has_more: false },
      });
      render(<EventMediaDialog item={{ ...item, photo_versions: { visible_count: 2, preferred_ulid: item.ulid, is_preferred: true } }} onClose={jest.fn()} onDeleted={jest.fn()}
        onChooseVersion={jest.fn()} onSeparate={jest.fn()} canSeparate={() => true} />);
      fireEvent.click(await screen.findByRole('button', { name: 'Remove…' }));
      fireEvent.click(screen.getByRole('button', { name: 'Remove version 2 from the group · Alex' }));
      expect(await screen.findByRole('heading', { name: 'Show as a separate photo' })).toBeInTheDocument();
    } finally { restore(); }
  });

  it('shows the confirmed favorite and save in the top bar after hiding the sidebar, and back', async () => {
    jest.mocked(fetchWrapper.post).mockImplementation((url: string) => Promise.resolve(url === '/api/library/save' ? { data: { ulid: 'saved-item' } } : { success: true }));
    render(<EventMediaDialog item={item} onClose={jest.fn()} onDeleted={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Favorite' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/library/save', expect.anything()));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Saved' })).toBeEnabled());

    fireEvent.click(screen.getByRole('button', { name: 'Photo details' }));
    expect(screen.queryByRole('complementary', { name: 'Photo details' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Favorited' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: 'Saved' })).toHaveAttribute('aria-pressed', 'true');

    fireEvent.click(screen.getByRole('button', { name: 'Photo details' }));
    expect(screen.getByRole('button', { name: 'Favorited' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: 'Saved' })).toHaveAttribute('aria-pressed', 'true');
    // One request each: showing a button again does not send anything.
    expect(fetchWrapper.post).toHaveBeenCalledTimes(2);
  });

  it('keeps an unfinished comment when the sidebar is hidden and shown again', async () => {
    const originalFetch = global.fetch;
    global.fetch = jest.fn().mockResolvedValue({ ok: true, headers: new Headers(), json: () => ({ data: [] }) });
    try {
      render(<EventMediaDialog item={{ ...item, discussion_count: 0 }} onClose={jest.fn()} onDeleted={jest.fn()} />);
      fireEvent.change(await screen.findByRole('textbox', { name: 'Comment' }), { target: { value: 'Half a thought' } });
      fireEvent.click(screen.getByRole('button', { name: 'Photo details' }));
      fireEvent.click(screen.getByRole('button', { name: 'Photo details' }));
      expect(screen.getByRole('textbox', { name: 'Comment' })).toHaveValue('Half a thought');
      expect(global.fetch).toHaveBeenCalledTimes(1);
    } finally {
      global.fetch = originalFetch;
    }
  });
});
