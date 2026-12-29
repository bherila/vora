import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { CuratorEditor, EventMediaDialog } from '@/events/EventDialogs';
import type { EventMediaItem, EventProfile } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { preloadImage } from '@/media/prefetch';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(), put: jest.fn(), delete: jest.fn() } }));
jest.mock('@/media/MediaPlayer', () => ({ MediaPlayer: ({ item, onImageSettled }: { item: { type: string }; onImageSettled?: () => void }) => item.type === 'video' ? <video controls aria-label="Playback controls" /> : <div>Media player{onImageSettled && <button type="button" onClick={onImageSettled}>Finish loading image</button>}</div> }));
jest.mock('@/media/prefetch', () => ({ preloadImage: jest.fn() }));
jest.mock('@/components/favorite-button', () => ({ FavoriteButton: () => <button>Favorite</button>, useFavoriteToggle: () => ({ favorited: false, busy: false, toggle: jest.fn() }) }));

const attendees = [{ id: 3, display_name: 'Alex' }, { id: 7, display_name: 'Sam' }];
const event: EventProfile = { ulid: 'event-one', name: 'Welcome', description: 'Gathering', timezone: 'UTC', starts_at: '2026-12-01T14:00:00+00:00', ends_at: null, visibility: 'specific', can_manage: true, can_edit: true, original_downloads: 'everyone', member_ids: [3] };
const item: EventMediaItem = { id: 12, ulid: 'media-one', character_id: null, type: 'photo', purpose: 'gallery', title: 'Gathering photo', mime_type: 'image/png', size_bytes: 5, audience: 'specific', discoverable: false, upload_status: 'ready', url: '/asset', thumbnail_url: null, video: null, interests: [], character: null, created_at: null, event: { ulid: event.ulid, name: event.name }, uploader: attendees[0]!, owned: true, download_url: '/api/events/media/media-one/download', favorited: false };

describe('Event administration and media actions', () => {
  beforeEach(() => { jest.resetAllMocks(); localStorage.clear(); });

  it('keeps a single working admin Activity panel while the image and discussion load, then resets it for the next photo', async () => {
    const originalFetch = global.fetch;
    global.fetch = jest.fn().mockResolvedValue({ ok: true, headers: new Headers(), json: () => ({ data: [] }) });
    try {
      let finish!: () => void;
      const pending = new Promise<void>((resolve) => { finish = resolve; });
      jest.mocked(fetchWrapper.get).mockImplementation(async () => {
        await pending;
        return { data: [], meta: { has_more: false } };
      });
      const props = { item: { ...item, discussion_count: 0 }, isAdmin: true, onClose: jest.fn(), onDeleted: jest.fn() };
      const { rerender } = render(<EventMediaDialog {...props} />);
      const activity = () => screen.getByRole('button', { name: 'Activity Admins only' });
      const toggle = activity();
      fireEvent.click(toggle);
      expect(screen.getByText('Loading…')).toBeInTheDocument();
      fireEvent.click(screen.getByText('Finish loading image'));
      expect(activity()).toBe(toggle);
      expect(toggle).toHaveAttribute('aria-expanded', 'true');
      fireEvent.click(toggle);
      expect(toggle).toHaveAttribute('aria-expanded', 'false');
      fireEvent.click(toggle);
      await act(async () => { finish(); });
      expect(await screen.findByText('Nobody yet.')).toBeInTheDocument();
      expect(screen.queryByText('Loading…')).toBeNull();

      rerender(<EventMediaDialog {...props} item={{ ...props.item, ulid: 'media-two', url: '/second' }} />);
      fireEvent.click(screen.getAllByText('Finish loading image')[1]!);
      expect(activity()).toHaveAttribute('aria-expanded', 'false');
      expect(screen.queryByText('Nobody yet.')).toBeNull();
      fireEvent.click(activity());
      await screen.findByText('Nobody yet.');
      expect(fetchWrapper.get).toHaveBeenLastCalledWith('/api/admin/media/media-two/access?page=1');
    } finally {
      global.fetch = originalFetch;
    }
  });

  it('loads a shared discussion and posts using the selected version', async () => {
    const originalFetch = global.fetch;
    global.fetch = jest.fn().mockResolvedValue({ ok: true, headers: new Headers(), json: () => ({ data: [] }) });
    try {
      jest.mocked(fetchWrapper.post).mockResolvedValue({ data: { id: 1, body: 'Lovely', parent_id: null, created_at: null } });
      render(<EventMediaDialog item={{ ...item, discussion_count: 0 }} onClose={jest.fn()} onDeleted={jest.fn()} />);
      await screen.findByPlaceholderText('Be the first to comment…');
      expect(global.fetch).toHaveBeenCalledWith('/api/events/media/media-one/comments', expect.anything());
      fireEvent.change(screen.getByPlaceholderText(/^(Be the first to comment|Add a comment)…$/), { target: { value: 'Lovely' } });
      fireEvent.click(screen.getByRole('button', { name: 'Post comment' }));
      await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/events/media/media-one/comments', { body: 'Lovely', parent_id: null }));
    } finally {
      global.fetch = originalFetch;
    }
  });

  it('lets the uploader choose who downloads the original in the Sharing section, and shows nothing to others', async () => {
    jest.mocked(fetchWrapper.put).mockResolvedValue({ success: true });
    const refresh = jest.fn();
    const owned: EventMediaItem = { ...item, original_download: 'inherit', event: { ulid: event.ulid, name: event.name, original_downloads: 'owners_and_organizers' } };
    const { unmount } = render(<EventMediaDialog item={owned} onClose={jest.fn()} onDeleted={jest.fn()} onRefresh={refresh} />);
    const toggle = screen.getByRole('button', { name: /^Sharing/ });
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
    expect(toggle).toHaveTextContent('Follows the Event: only you and the organizers can download');
    fireEvent.click(toggle);
    expect(screen.getByRole('radio', { name: /^Follow the Event/ })).toBeChecked();
    expect(screen.getByText('Right now: only you and the organizers')).toBeInTheDocument();
    expect(screen.getByText(/everyone with access to Welcome/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('radio', { name: /^Everyone who can see it/ }));
    expect(screen.getByRole('radio', { name: /^Everyone who can see it/ })).toBeChecked();
    await waitFor(() => expect(fetchWrapper.put).toHaveBeenCalledWith('/api/events/media/media-one/original-download', { mode: 'allow' }));
    await waitFor(() => expect(refresh).toHaveBeenCalledTimes(1));
    unmount();

    jest.mocked(fetchWrapper.put).mockRejectedValue('Could not save.');
    render(<EventMediaDialog item={owned} onClose={jest.fn()} onDeleted={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: /^Sharing/ }));
    fireEvent.click(screen.getByRole('radio', { name: /^Only me and the organizers/ }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Could not save.');
    expect(screen.getByRole('radio', { name: /^Follow the Event/ })).toBeChecked();
  });

  it('hides the download link and the uploader\u2019s settings from other attendees when downloads are off', () => {
    render(<EventMediaDialog item={{ ...item, owned: false, original_download: null, download_url: null }} onClose={jest.fn()} onDeleted={jest.fn()} />);
    expect(screen.queryByRole('link', { name: 'Download' })).toBeNull();
    expect(screen.queryByRole('radio')).toBeNull();
    expect(screen.getByRole('region', { name: 'Sharing' })).toHaveTextContent('Link works for people in Welcome');
    expect(screen.getByRole('button', { name: 'Copy link' })).toBeInTheDocument();
  });

  it('asks which versions to hide, and never offers Hide for your own upload', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, total: 0, has_more: false } });
    jest.mocked(fetchWrapper.post).mockResolvedValue({ data: { ulid: 'hide-one', whole_photo: false, next_ulid: 'media-two' } });
    const hidden = jest.fn();
    const grouped: EventMediaItem = { ...item, owned: false, photo_versions: { visible_count: 3, preferred_ulid: item.ulid, is_preferred: true }, hidden_version_count: 1 };
    const { unmount } = render(<EventMediaDialog item={grouped} onClose={jest.fn()} onDeleted={jest.fn()} onHidden={hidden} />);
    expect(screen.getByRole('link', { name: 'Hidden items' })).toHaveAttribute('href', '/me/hidden');
    fireEvent.click(screen.getByRole('button', { name: 'Hide…' }));
    expect(await screen.findByRole('menuitem', { name: /^Hide all 3 versions/ })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('menuitem', { name: /^Hide this version/ }));
    await waitFor(() => expect(hidden).toHaveBeenCalledWith({ ulid: 'hide-one', whole_photo: false, next_ulid: 'media-two' }, 'version'));
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/hidden-items', { media: 'media-one', scope: 'version' });
    unmount();

    render(<EventMediaDialog item={item} onClose={jest.fn()} onDeleted={jest.fn()} onHidden={hidden} />);
    expect(screen.queryByRole('button', { name: /^Hide/ })).toBeNull();
  });

  it('updates featured curators without hardcoded identities', async () => {
    jest.mocked(fetchWrapper.put).mockResolvedValue({ success: true });
    const saved = jest.fn();
    render(<CuratorEditor settings={{ featured_curators: [attendees[0]!], viewer_id: 3, is_admin: true, can_review: true }} attendees={attendees} onSaved={saved} onClose={jest.fn()} />);
    fireEvent.click(screen.getByRole('checkbox', { name: 'Alex' }));
    fireEvent.click(screen.getByRole('checkbox', { name: 'Sam' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save curators' }));
    await waitFor(() => expect(fetchWrapper.put).toHaveBeenCalledWith('/api/admin/events/settings', { featured_curator_ids: [7] }));
    expect(saved).toHaveBeenCalledTimes(1);
  });

  it('shows a video original\'s 4K and frame-rate badges and says what the download is', () => {
    const video: EventMediaItem = { ...item, type: 'video', mime_type: 'video/quicktime', size_bytes: 1.2 * 1024 ** 3, url: null, video: null, video_quality: { width: 3840, height: 2160, fps: 60, uhd: true, high_frame_rate: true } };
    render(<EventMediaDialog item={video} onClose={jest.fn()} onDeleted={jest.fn()} />);
    expect(screen.getByText('Original: 4K, 60 fps')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Download original (4K · 60 fps · 1.20 GB)' })).toHaveAttribute('href', '/api/events/media/media-one/download');
  });

  it('requires explicit confirmation before deleting an owned upload', async () => {
    jest.mocked(fetchWrapper.delete).mockResolvedValue({ success: true });
    const deleted = jest.fn();
    const close = jest.fn();
    render(<EventMediaDialog item={item} onClose={close} onDeleted={deleted} />);
    // Delete is a quiet link at the bottom of the sidebar, and asks first.
    expect(screen.queryByRole('button', { name: 'More actions' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Delete…' }));
    expect(await screen.findByRole('heading', { name: 'Delete this upload?' })).toBeInTheDocument();
    expect(screen.getByTestId('event-media-surface').closest('[data-immersive-media]')).toBeNull();
    expect(fetchWrapper.delete).not.toHaveBeenCalled();
    expect(screen.getByText(/Anyone who already saved it keeps their private copy/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Delete upload' }));
    await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/media/12'));
    expect(deleted).toHaveBeenCalledTimes(1);
    expect(close).toHaveBeenCalledTimes(1);
  });

  it('keeps delete failures visible and does not expose unsafe download URLs', async () => {
    jest.mocked(fetchWrapper.delete).mockRejectedValue('Unable to delete.');
    render(<EventMediaDialog item={{ ...item, download_url: 'https://outside.example/file' }} onClose={jest.fn()} onDeleted={jest.fn()} />);
    expect(screen.queryByRole('link', { name: 'Download' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Delete…' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Delete upload' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Unable to delete.');
    expect(screen.getByRole('button', { name: 'Delete upload' })).toBeEnabled();
  });
  it('fills the screen and lets a tap on the photo bring back the header on a phone held sideways', () => {
    render(<EventMediaDialog item={item} onClose={jest.fn()} onDeleted={jest.fn()} />);
    const dialog = screen.getByRole('dialog');
    expect(dialog.className).toContain('h-[100dvh]');
    expect(screen.getByTestId('event-media-surface').closest('[data-immersive-media]')).not.toBeNull();
    const header = dialog.querySelector('header');
    expect(header).toHaveAttribute('data-revealed', 'false');
    // The class applies only on a phone held sideways; elsewhere the header always shows.
    expect(header?.className).toContain('phone-landscape:hidden');
    fireEvent.click(screen.getByTestId('event-media-surface'));
    expect(header).toHaveAttribute('data-revealed', 'true');
    expect(header?.className).not.toContain('phone-landscape:hidden');
    // Using the header's controls leaves it shown.
    fireEvent.click(screen.getByRole('button', { name: 'Photo details' }));
    expect(header).toHaveAttribute('data-revealed', 'true');
    fireEvent.click(screen.getByTestId('event-media-surface'));
    expect(header).toHaveAttribute('data-revealed', 'false');
  });

  it('keeps the sidebar per browser and moves navigation into the top bar when it is hidden', () => {
    const props = { item: { ...item, can_save_to_library: true }, onClose: jest.fn(), onDeleted: jest.fn(), onNavigate: jest.fn(), hasPrevious: true, hasNext: true, position: 'Item 2 of 3' };
    const { unmount } = render(<EventMediaDialog {...props} />);
    const sidebar = screen.getByRole('complementary', { name: 'Photo details' });
    expect(sidebar).toHaveTextContent('Item 2 of 3');
    expect(sidebar).toContainElement(screen.getByRole('button', { name: 'Next item' }));
    expect(sidebar).toContainElement(screen.getByRole('button', { name: 'Save' }));
    const toggle = screen.getByRole('button', { name: 'Photo details' });
    expect(toggle).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(toggle);
    expect(screen.queryByRole('complementary', { name: 'Photo details' })).toBeNull();
    expect(screen.getByRole('banner')).toContainElement(screen.getByRole('button', { name: 'Next item' }));
    expect(screen.getByRole('banner')).toContainElement(screen.getByRole('button', { name: 'Save' }));
    expect(localStorage.getItem('vora.eventViewer.sidebar')).toBe('hidden');
    unmount();
    // The next photo opens the way this browser left it; I brings the sidebar back.
    render(<EventMediaDialog {...props} />);
    expect(screen.queryByRole('complementary', { name: 'Photo details' })).toBeNull();
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'i' });
    expect(screen.getByRole('complementary', { name: 'Photo details' })).toBeInTheDocument();
    expect(localStorage.getItem('vora.eventViewer.sidebar')).toBe('shown');
  });

  it('puts Favorite and a details toggle in one row on a phone, with the rest in details', () => {
    const { matchMedia } = window;
    Object.defineProperty(window, 'matchMedia', { configurable: true, value: jest.fn(() => ({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() })) });
    try {
      render(<EventMediaDialog item={{ ...item, can_save_to_library: true }} onClose={jest.fn()} onDeleted={jest.fn()} />);
      expect(screen.queryByRole('complementary')).toBeNull();
      const toggle = screen.getByRole('button', { name: 'Photo details' });
      expect(toggle).toHaveAttribute('aria-expanded', 'false');
      expect(screen.getByRole('group', { name: 'Photo actions' })).toContainElement(screen.getByRole('button', { name: 'Favorite' }));
      expect(screen.queryByRole('button', { name: 'Save' })).toBeNull();
      expect(screen.queryByRole('button', { name: 'Delete…' })).toBeNull();
      fireEvent.click(toggle);
      const details = screen.getByRole('region', { name: 'Photo details' });
      expect(details).toContainElement(screen.getByRole('button', { name: 'Save' }));
      expect(details).toContainElement(screen.getByRole('link', { name: 'Download' }));
      expect(details).toContainElement(screen.getByRole('button', { name: 'Delete…' }));
      expect(localStorage.getItem('vora.eventViewer.details')).toBe('shown');
      // The phone's choice is its own: the wide sidebar keeps its default.
      expect(localStorage.getItem('vora.eventViewer.sidebar')).toBeNull();
    } finally {
      Object.defineProperty(window, 'matchMedia', { configurable: true, value: matchMedia });
    }
  });

  it('offers Report for someone else\u2019s upload and Delete only for your own', () => {
    render(<EventMediaDialog item={{ ...item, owned: false, original_download: null }} onClose={jest.fn()} onDeleted={jest.fn()} />);
    expect(screen.getByRole('button', { name: 'Report…' })).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Delete…' })).toBeNull();
  });

  it('navigates with buttons, arrow keys and horizontal photo swipes, preserving vertical gestures', () => {
    const navigate = jest.fn();
    render(<EventMediaDialog item={item} onClose={jest.fn()} onDeleted={jest.fn()} onNavigate={navigate} hasPrevious hasNext position="Item 2 of 3" />);
    fireEvent.click(screen.getByRole('button', { name: 'Next item' }));
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'ArrowLeft' });
    const surface = screen.getByTestId('event-media-surface');
    fireEvent.touchStart(surface, { touches: [{ clientX: 150, clientY: 20 }] });
    fireEvent.touchEnd(surface, { changedTouches: [{ clientX: 40, clientY: 30 }] });
    fireEvent.touchStart(surface, { touches: [{ clientX: 50, clientY: 20 }] });
    fireEvent.touchEnd(surface, { changedTouches: [{ clientX: 45, clientY: 170 }] });
    expect(navigate.mock.calls.map(([direction]) => direction)).toEqual([1, -1, 1]);
    expect(screen.getByText('Item 2 of 3')).toBeInTheDocument();
  });

  it('leaves interactive video keys and gestures alone and respects viewer boundaries', () => {
    const navigate = jest.fn();
    render(<EventMediaDialog item={{ ...item, type: 'video' }} onClose={jest.fn()} onDeleted={jest.fn()} onNavigate={navigate} hasNext />);
    const video = screen.getByLabelText('Playback controls');
    // A full-bleed video owns every tap, so the close button must stay reachable.
    expect(video.closest('[data-immersive-media]')).toBeNull();
    fireEvent.keyDown(video, { key: 'ArrowRight' });
    fireEvent.touchStart(video, { touches: [{ clientX: 150, clientY: 20 }] });
    fireEvent.touchEnd(video, { changedTouches: [{ clientX: 20, clientY: 20 }] });
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'ArrowLeft' });
    fireEvent.keyDown(screen.getByRole('dialog'), { key: 'ArrowRight', altKey: true });
    expect(navigate).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Previous item' })).toBeDisabled();
  });

  it('leaves arrow keys in the versions chooser alone instead of navigating the gallery', async () => {
    const navigate = jest.fn();
    jest.mocked(fetchWrapper.get).mockResolvedValue({
      data: [item, { ...item, ulid: 'copy' }], preferred_ulid: item.ulid,
      meta: { total: 2, current_page: 1, last_page: 1, per_page: 24, has_more: false },
    });
    render(<EventMediaDialog item={{ ...item, photo_versions: { visible_count: 2, preferred_ulid: item.ulid, is_preferred: true } }} onClose={jest.fn()} onDeleted={jest.fn()} onNavigate={navigate} onChooseVersion={jest.fn()} hasNext />);
    const thumbnail = await screen.findByRole('button', { name: 'Show version 2 · PNG · Alex' });
    expect(thumbnail).toHaveTextContent('PNG');
    fireEvent.keyDown(thumbnail, { key: 'ArrowRight' });
    fireEvent.touchStart(thumbnail, { touches: [{ clientX: 150, clientY: 20 }] });
    fireEvent.touchEnd(thumbnail, { changedTouches: [{ clientX: 40, clientY: 30 }] });
    expect(navigate).not.toHaveBeenCalled();
  });


  it('switches the pin and position only when the next image is visible', () => {
    const pin = { pinned: false, full: false, eventName: 'Welcome', toggle: jest.fn() };
    const props = { item, pin, position: 'First', onNavigate: jest.fn(), onClose: jest.fn(), onDeleted: jest.fn() };
    const { rerender } = render(<EventMediaDialog {...props} />);
    fireEvent.click(screen.getByText('Finish loading image'));
    const shown = { ...props, pin: { ...pin, pinned: true } };
    rerender(<EventMediaDialog {...shown} />);
    rerender(<EventMediaDialog {...shown} switching position="Second" />);
    expect(screen.getByText('First')).toBeInTheDocument();
    rerender(<EventMediaDialog {...props} item={{ ...item, ulid: 'next', url: '/next' }} position="Second" />);
    expect(screen.getByText('Pinned').closest('.invisible')).toBeNull();
    expect(screen.getByText('First').closest('.invisible')).toBeNull();
    fireEvent.click(screen.getAllByText('Finish loading image')[1]!);
    expect(screen.queryByText('Pinned')).toBeNull();
    expect(screen.getByText('Pin to top').closest('.invisible')).toBeNull();
    expect(screen.getByText('Second').closest('.invisible')).toBeNull();
  });

  it('keeps a late Library collection lookup from opening a removal prompt over the next photo', async () => {
    const props = { item: { ...item, library_item_ulid: 'saved' }, onClose: jest.fn(), onDeleted: jest.fn() };
    let finish = (): void => {};
    jest.mocked(fetchWrapper.get).mockReturnValueOnce(new Promise((resolve) => {
      finish = () => resolve({ data: { collection_ulids: ['private'] } });
    }));
    const { rerender } = render(<EventMediaDialog {...props} />);
    fireEvent.click(screen.getByRole('button', { name: 'Saved' }));
    expect(fetchWrapper.get).toHaveBeenCalledWith('/api/library/items/saved');
    rerender(<EventMediaDialog {...props} switching />);
    await act(async () => { finish(); });
    expect(screen.queryByRole('button', { name: 'Remove' })).toBeNull();
    expect(screen.getAllByRole('dialog')).toHaveLength(1);
  });

  describe('versions and Ungroup', () => {
    const grouped: EventMediaItem = { ...item, photo_versions: { visible_count: 3, preferred_ulid: item.ulid, is_preferred: true } };
    const versions = { data: [item, { ...item, ulid: 'copy', owned: false, uploader: attendees[1]! }, { ...item, ulid: 'mine' }], preferred_ulid: item.ulid,
      meta: { total: 3, current_page: 1, last_page: 1, per_page: 24, has_more: false } };
    const five = { ...versions, data: [...versions.data, { ...item, ulid: 'four' }, { ...item, ulid: 'five' }], meta: { ...versions.meta, total: 5 } };
    const phone = (): (() => void) => {
      const { matchMedia } = window;
      Object.defineProperty(window, 'matchMedia', { configurable: true, value: jest.fn(() => ({ matches: false, addEventListener: jest.fn(), removeEventListener: jest.fn() })) });
      return () => Object.defineProperty(window, 'matchMedia', { configurable: true, value: matchMedia });
    };

    it('remembers the current photo loading during Ungroup when the owner cancels', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValue(versions);
      const settled = jest.fn();
      render(<EventMediaDialog item={{ ...grouped, thumbnail_url: '/small.jpg' }} onClose={jest.fn()} onDeleted={jest.fn()}
        onChooseVersion={jest.fn()} onSeparate={jest.fn()} canSeparate={() => true} onSettled={settled} />);
      const stage = screen.getByTestId('event-media-surface');
      expect(stage.querySelector('img')).toBeInTheDocument();
      fireEvent.click(await screen.findByRole('button', { name: 'Ungroup…' }));
      fireEvent.click(within(stage).getByRole('button', { name: 'Finish loading image' }));
      fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
      expect(stage.querySelector('img')).toBeNull();
      expect(settled).toHaveBeenCalledWith(item.ulid);
    });

    it('ungroups in the sidebar with everything else inert, then refreshes and keeps the photo open', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValue(versions);
      jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ data: { confirmation: 'review', count: 1, uploaders: 1 } }).mockResolvedValueOnce({ data: { count: 1, uploaders: 1 } });
      const close = jest.fn();
      const separated = jest.fn();
      const refresh = jest.fn();
      const navigate = jest.fn();
      render(<EventMediaDialog item={grouped} onClose={close} onDeleted={jest.fn()} onNavigate={navigate} hasNext position="Item 1 of 3"
        onChooseVersion={jest.fn()} onSeparate={separated} canSeparate={(version) => version.owned} onRefresh={refresh} />);
      expect(screen.getByRole('banner')).toContainElement(await screen.findByRole('region', { name: 'Photo versions' }));
      const sidebar = screen.getByRole('complementary', { name: 'Photo details' });
      expect(await within(sidebar).findByText('3 versions · Preferred')).toBeInTheDocument();
      fireEvent.click(within(sidebar).getByRole('button', { name: 'Ungroup…' }));

      const panel = within(sidebar).getByRole('region', { name: 'Ungroup' });
      expect(within(sidebar).queryByRole('button', { name: 'Next item' })).toBeNull();
      expect(screen.queryByRole('button', { name: 'Close' })).toBeNull();
      expect(screen.queryByRole('region', { name: 'Photo versions' })).toBeNull();
      expect(screen.queryByRole('button', { name: 'Photo details' })).toBeNull();
      fireEvent.keyDown(screen.getByRole('dialog'), { key: 'ArrowRight' });
      expect(navigate).not.toHaveBeenCalled();
      expect(within(panel).getByRole('button', { name: 'Version 2 · Sam: Admins only' })).toBeInTheDocument();
      fireEvent.click(within(panel).getByRole('button', { name: 'Version 3 · Alex: Stays' }));
      fireEvent.click(within(panel).getByRole('button', { name: 'Ungroup 1 version' }));
      await waitFor(() => expect(separated).toHaveBeenCalled());
      expect(fetchWrapper.post).toHaveBeenLastCalledWith('/api/events/media/organize', { action: 'separate', event: event.ulid, files: ['mine'], confirmation: 'review' });
      expect(refresh).toHaveBeenCalled();
      expect(close).not.toHaveBeenCalled();
      expect(screen.getByRole('button', { name: 'Next item' })).toBeInTheDocument();
      await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledTimes(2));
    });

    it('opens a hidden sidebar for Ungroup from the picker, and Esc cancels it and hides it again', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValue(five);
      localStorage.setItem('vora.eventViewer.sidebar', 'hidden');
      const close = jest.fn();
      render(<EventMediaDialog item={{ ...grouped, photo_versions: { ...grouped.photo_versions!, visible_count: 5 } }} onClose={close} onDeleted={jest.fn()}
        onChooseVersion={jest.fn()} onSeparate={jest.fn()} canSeparate={(version) => version.owned} />);
      expect(screen.queryByRole('complementary')).toBeNull();
      // The strip stays in the top bar with the sidebar hidden.
      fireEvent.click(await within(screen.getByRole('banner')).findByRole('button', { name: 'Choose from all 5 versions' }));
      fireEvent.click(within(await screen.findByRole('dialog', { name: '5 versions' })).getByRole('button', { name: 'Ungroup…' }));
      await waitFor(() => expect(screen.queryByRole('dialog', { name: '5 versions' })).toBeNull());
      expect(screen.getByRole('complementary', { name: 'Photo details' })).toContainElement(screen.getByRole('region', { name: 'Ungroup' }));
      fireEvent.keyDown(screen.getByRole('button', { name: 'Cancel' }), { key: 'Escape' });
      await waitFor(() => expect(screen.queryByRole('region', { name: 'Ungroup' })).toBeNull());
      expect(close).not.toHaveBeenCalled();
      expect(screen.queryByRole('complementary')).toBeNull();
      expect(localStorage.getItem('vora.eventViewer.sidebar')).toBe('hidden');
    });

    it('closes the viewer when the photo on screen leaves the group', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValue({ ...versions, data: [{ ...item, ulid: 'cover' }, item], preferred_ulid: 'cover', meta: { ...versions.meta, total: 2 } });
      jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ data: { confirmation: 'review', count: 1, uploaders: 1 } }).mockResolvedValueOnce({ data: { count: 1, uploaders: 1 } });
      const close = jest.fn();
      const separated = jest.fn();
      render(<EventMediaDialog item={{ ...grouped, photo_versions: { visible_count: 2, preferred_ulid: 'cover', is_preferred: false } }} onClose={close} onDeleted={jest.fn()}
        onChooseVersion={jest.fn()} onSeparate={separated} canSeparate={() => true} />);
      fireEvent.click(await screen.findByRole('button', { name: 'Ungroup…' }));
      fireEvent.click(screen.getByRole('button', { name: 'Version 2: Stays' }));
      fireEvent.click(screen.getByRole('button', { name: 'Ungroup 1 version' }));
      await waitFor(() => expect(close).toHaveBeenCalled());
      expect(separated).toHaveBeenCalled();
    });

    it('puts the strip at the left of the phone row and runs Ungroup in the details region', async () => {
      const restore = phone();
      try {
        jest.mocked(fetchWrapper.get).mockResolvedValue(versions);
        render(<EventMediaDialog item={grouped} onClose={jest.fn()} onDeleted={jest.fn()} onChooseVersion={jest.fn()} onSeparate={jest.fn()} canSeparate={(version) => version.owned} />);
        const row = screen.getByRole('group', { name: 'Photo actions' });
        const strip = await within(row).findByRole('region', { name: 'Photo versions' });
        expect(row.firstElementChild).toBe(strip);
        expect(row).toContainElement(screen.getByRole('button', { name: 'Favorite' }));
        fireEvent.click(screen.getByRole('button', { name: 'Photo details' }));
        fireEvent.click(await screen.findByRole('button', { name: 'Ungroup…' }));
        // The row steps aside; the details region becomes the panel.
        expect(screen.queryByRole('group', { name: 'Photo actions' })).toBeNull();
        expect(screen.queryByRole('region', { name: 'Photo details' })).toBeNull();
        expect(screen.getByRole('region', { name: 'Ungroup versions' })).toContainElement(screen.getByRole('region', { name: 'Ungroup' }));
        expect(within(screen.getByRole('list', { name: 'Versions to take out' })).getAllByRole('button')).toHaveLength(3);
        fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
        expect(screen.getByRole('group', { name: 'Photo actions' })).toBeInTheDocument();
        expect(screen.getByRole('region', { name: 'Photo details' })).toBeInTheDocument();
      } finally { restore(); }
    });
  });

  describe('telling the page when what it shows has loaded', () => {
    const video: EventMediaItem = { ...item, type: 'video', mime_type: 'video/mp4', url: null, thumbnail_url: '/poster.jpg', video: { status: 'ready', master_url: '/master.m3u8' } };

    it('waits for a photo\u2019s image', () => {
      const settled = jest.fn();
      render(<EventMediaDialog item={{ ...item, thumbnail_url: '/small.jpg' }} onClose={jest.fn()} onDeleted={jest.fn()} onSettled={settled} />);
      const preview = screen.getByTestId('event-media-surface').querySelector('img');
      expect(preview).toHaveAttribute('src', '/small.jpg');
      expect(settled).not.toHaveBeenCalled();
      fireEvent.click(screen.getByRole('button', { name: 'Finish loading image' }));
      expect(settled).toHaveBeenCalledWith('media-one');
      expect(preview).not.toBeInTheDocument();
    });

    it('waits for a video\u2019s poster, and settles even when it fails, but never after closing', async () => {
      let fail: (error: Error) => void = () => undefined;
      jest.mocked(preloadImage).mockImplementation(() => new Promise((_resolve, reject) => { fail = reject; }));
      const settled = jest.fn();
      const { unmount } = render(<EventMediaDialog item={video} onClose={jest.fn()} onDeleted={jest.fn()} onSettled={settled} />);
      expect(preloadImage).toHaveBeenCalledWith('/poster.jpg', expect.objectContaining({ signal: expect.any(AbortSignal) }));
      expect(settled).not.toHaveBeenCalled();
      fail(new Error('Could not preload'));
      await waitFor(() => expect(settled).toHaveBeenCalledWith('media-one'));
      unmount();

      settled.mockClear();
      jest.mocked(preloadImage).mockImplementation((_src, options) => new Promise((_resolve, reject) => { options?.signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError'))); }));
      const second = render(<EventMediaDialog item={video} onClose={jest.fn()} onDeleted={jest.fn()} onSettled={settled} />);
      second.unmount();
      await Promise.resolve();
      expect(settled).not.toHaveBeenCalled();
    });

    it('settles at once when there is no image to wait for', () => {
      const settled = jest.fn();
      render(<EventMediaDialog item={{ ...video, thumbnail_url: null }} onClose={jest.fn()} onDeleted={jest.fn()} onSettled={settled} />);
      expect(settled).toHaveBeenCalledWith('media-one');
      expect(preloadImage).not.toHaveBeenCalled();
    });
  });
});
