import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { toast } from 'sonner';

import { EVENT_REFRESH_LIMIT, eventRefreshDelay } from '@/events/media-status';
import { EventsPage } from '@/events/page';
import { registerShareTarget } from '@/events/sharedFiles';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(), put: jest.fn(), delete: jest.fn() } }));
jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));
jest.mock('sonner', () => ({ Toaster: () => null, toast: { success: jest.fn(), error: jest.fn() } }));
jest.mock('@/components/favorite-button', () => ({ FavoriteButton: ({ id }: { id: number }) => <button data-media-id={id}>Favorite</button>, useFavoriteToggle: () => ({ favorited: false, busy: false, toggle: jest.fn() }) }));
jest.mock('@/library/SaveToggle', () => ({ SaveToggle: ({ mediaUlid }: { mediaUlid: string }) => <button data-media-ulid={mediaUlid}>Save to Library</button>, useSaveToggle: () => ({ shown: false, busy: false, toggle: jest.fn(), dialogs: null }) }));
jest.mock('@/media/MediaPlayer', () => ({ MediaPlayer: ({ item, onImageSettled }: { item: { video: { master_url: string } }; onImageSettled?: () => void }) => <div data-testid="player">{item.video?.master_url}{onImageSettled && <button type="button" onClick={onImageSettled}>Finish loading image</button>}</div> }));
jest.mock('@/media/heifPhoto', () => ({ ...jest.requireActual<typeof import('@/media/heifPhoto')>('@/media/heifPhoto'), prepareHeifPreview: async () => new Blob(['jpeg']) }));
jest.mock('@/events/sharedFiles', () => ({ registerShareTarget: jest.fn() }));

const event = { ulid: 'event-one', name: 'Welcome', description: 'Welcome gathering', visibility: 'everyone', timezone: 'UTC', starts_at: null, ends_at: null, can_manage: true, can_edit: true, member_ids: [] };
// A second Event keeps the picker; a viewer with only one sees it named instead.
const dinner = { ...event, ulid: 'event-two', name: 'Dinner', description: null };
const attendees = [{ id: 3, display_name: 'Alex' }, { id: 7, display_name: 'Sam' }];
const settings = { is_admin: true, can_review: true, viewer_id: 3, featured_curators: [attendees[1]] };
const media = { id: 11, ulid: 'media-one', character_id: null, type: 'video', purpose: 'gallery', title: 'Welcome video', mime_type: 'video/mp4', size_bytes: 5, audience: 'specific', discoverable: false, upload_status: 'ready', url: null, thumbnail_url: null, video: null, interests: [], character: null, created_at: null, event: { ulid: event.ulid, name: event.name }, uploader: attendees[1], owned: false, download_url: null, favorited: false };
const meta = { current_page: 1, last_page: 2, per_page: 24, total: 25, has_more: true };

const tags = [{ id: 1, slug: 'official', name: 'Official', promoted: true }, { id: 2, slug: 'ceremony', name: 'Ceremony', promoted: true }];

function mockRequests(rows: unknown[] = [media], tagged = false) {
  jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
    if (url === '/api/admin/media-tags') return { data: tags };
    if (url === '/api/events') return { data: [event, dinner] };
    if (url === '/api/events/attendees') return { data: attendees };
    if (url === '/api/events/settings') return { data: settings };
    if (url.endsWith('/pins')) return { data: [] };
    if (url.startsWith('/api/events/media?')) return { data: rows, meta: tagged && url.includes('page=2') ? { ...meta, current_page: 2, has_more: false } : meta, tags: tagged ? tags : [] };
    if (url === '/api/events/media/media-one') return { data: { ...media, video: { status: 'ready', master_url: '/api/events/hls/master.m3u8' }, download_url: '/api/events/media/media-one/download', can_save_to_library: true } };
    throw new Error(`Unexpected URL ${url}`);
  });
}

/** Records the images the page preloads; jsdom never loads them. */
class FakeImage {
  static sources: string[] = [];
  static created: FakeImage[] = [];
  decode = jest.fn().mockResolvedValue(undefined);
  onload: (() => void) | null = null;
  onerror: (() => void) | null = null;
  decoding = '';
  removeAttribute = jest.fn();
  set src(value: string) { FakeImage.created.push(this); FakeImage.sources.push(value); }
}

describe('EventsPage', () => {
  beforeEach(() => { jest.resetAllMocks(); Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent }); window.scrollTo = jest.fn(); jest.mocked(readInitialData).mockReturnValue({}); window.history.replaceState({}, '', '/events'); localStorage.clear(); mockRequests(); });

  it('combines a tag shortcut with source and uploader filters and resets pagination', async () => {
    mockRequests([{ ...media, tags }], true);
    window.history.replaceState({}, '', '/events?page=2');
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Official' }));
    fireEvent.click(screen.getByRole('button', { name: 'Filter media' }));
    fireEvent.change(screen.getByLabelText('Uploaded by'), { target: { value: '7' } });
    fireEvent.click(await screen.findByRole('button', { name: 'Ceremony' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&source=official&tag=ceremony&attendee_id=7'));
    fireEvent.click(await screen.findByRole('button', { name: 'Community' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&source=community&tag=ceremony&attendee_id=7'));
  });

  it('lets an admin review photos from different uploaders and choose a cover', async () => {
    const first = { ...media, type: 'photo', mime_type: 'image/jpeg', title: 'Portrait', url: '/portrait.jpg' };
    mockRequests([first, { ...first, id: 12, ulid: 'media-two', title: 'Colour', uploader: attendees[0], owned: true }]);
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Select' }));
    fireEvent.click(await screen.findByRole('checkbox', { name: 'Select all loaded items' }));
    fireEvent.click(screen.getByRole('button', { name: 'Merge into group' }));
    fireEvent.click(screen.getByRole('radio', { name: /Colour/ }));
    jest.mocked(fetchWrapper.post).mockResolvedValue({ data: { confirmation: 'review', count: 2, uploaders: 2, cards: 2 } });
    fireEvent.click(screen.getByRole('button', { name: 'Preview changes' }));
    expect(await screen.findByText('2 cards into 1 · 2 photos · 2 uploaders')).toBeInTheDocument();
    const body = { action: 'group', event: event.ulid, files: [media.ulid, 'media-two'], cover: 'media-two' };
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/events/media/organize', body);
    fireEvent.click(screen.getByRole('button', { name: 'Merge photos' }));
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/events/media/organize', { ...body, confirmation: 'review' });
    expect(await screen.findByRole('button', { name: 'Select' })).toBeInTheDocument();
  });

  it('merges whole groups, names their versions and refuses videos before any request', async () => {
    const grouped = { ...media, type: 'photo', mime_type: 'image/jpeg', title: 'Portrait', url: '/portrait.jpg', photo_versions: { visible_count: 3, preferred_ulid: media.ulid, is_preferred: true } };
    const clip = { ...media, id: 13, ulid: 'media-clip', type: 'video', mime_type: 'video/mp4', title: 'Toast', url: '/toast.mp4' };
    mockRequests([grouped, { ...grouped, id: 12, ulid: 'media-two', title: 'Colour', photo_versions: null }, clip]);
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Select' }));
    fireEvent.click(await screen.findByRole('checkbox', { name: 'Select all loaded items' }));
    fireEvent.click(screen.getByRole('button', { name: 'Merge into group' }));
    expect(screen.getByRole('alert')).toHaveTextContent('Videos, GIF and AVIF images cannot be merged. Deselect it to continue.');
    expect(screen.getByRole('button', { name: 'Preview changes' })).toBeDisabled();
    expect(fetchWrapper.post).not.toHaveBeenCalled();
  });

  it('previews a folder move with the destination audience before any confirmation', async () => {
    mockRequests([{ ...media, type: 'photo', mime_type: 'image/jpeg', owned: true, url: '/a.jpg' }]);
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Select' }));
    fireEvent.click(await screen.findByRole('checkbox', { name: 'Select all loaded items' }));
    fireEvent.click(screen.getByRole('button', { name: 'Move to Event' }));
    fireEvent.change(screen.getByLabelText('Move from Welcome to'), { target: { value: dinner.ulid } });
    fireEvent.click(screen.getByLabelText('Move my entire upload folder instead'));
    fireEvent.change(screen.getByPlaceholderText('Reception'), { target: { value: 'Reception/' } });
    jest.mocked(fetchWrapper.post).mockResolvedValue({ data: { confirmation: 'review', count: 604, uploaders: 1, source: event, destination: { ...dinner, visibility: 'specific' } } });
    fireEvent.click(screen.getByRole('button', { name: 'Preview changes' }));
    expect(await screen.findByText(/To Dinner · Selected attendees/)).toBeInTheDocument();
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/events/media/organize', { action: 'move', event: event.ulid, destination: dinner.ulid, folder: 'Reception' });
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(fetchWrapper.post).toHaveBeenCalledTimes(1);
  });

  it('reviews the selected uploads before tagging and reloads the gallery', async () => {
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Select' }));
    fireEvent.click(await screen.findByRole('checkbox', { name: 'Select all loaded items' }));
    fireEvent.click(screen.getByRole('button', { name: 'Tag selected' }));
    await screen.findByRole('option', { name: 'Official' });
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    jest.mocked(fetchWrapper.post).mockResolvedValue({ data: { confirmation: 'token', matched: 1, changed: 1, label: 'Official', events: 1, uploaders: 1 } });
    fireEvent.click(screen.getByRole('button', { name: 'Preview changes' }));
    expect(await screen.findByText('1 of 1 uploads will change')).toBeInTheDocument();
    const expected = { files: [media.ulid], scope: 'selected', action: 'add', label: 'official' };
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/events/media/tags', expected);
    fireEvent.click(screen.getByRole('button', { name: 'Add Official' }));
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/events/media/tags', { ...expected, confirmation: 'token' });
    expect(await screen.findByRole('button', { name: 'Select' })).toBeInTheDocument();
  });

  it('keeps MCP proposals bound to the suggested Event and uploader until reviewed', async () => {
    window.history.replaceState({}, '', '/events?event_ulid=event-one&attendee_id=7#proposal=abc&action=add&label=official');
    render(<EventsPage />);
    await screen.findByRole('option', { name: 'Official' });
    expect(screen.getByLabelText('Action')).toBeDisabled();
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    jest.mocked(fetchWrapper.post).mockRejectedValueOnce('Proposal expired');
    fireEvent.click(screen.getByRole('button', { name: 'Preview changes' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Proposal expired');
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/events/media/tags', { event_ulid: 'event-one', attendee_id: '7', scope: 'matching', proposal: 'abc', action: 'add', label: 'official' });
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(window.location.hash).toBe('');
  });

  it('loads visible events and requires an explicit event before upload', async () => {
    render(<EventsPage />);
    expect(screen.getByRole('status')).toHaveTextContent('Loading events');
    expect(await screen.findByRole('link', { name: 'Open Welcome video' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Add photos & videos' })).toHaveAttribute('href', '/upload?to=event');
    expect(screen.queryByLabelText('Uploaded by')).toBeNull();
    expect(screen.queryByLabelText('Favorites by')).toBeNull();
    fireEvent.change(screen.getByLabelText('Event'), { target: { value: 'event-one' } });
    expect(await screen.findByRole('link', { name: 'Add photos & videos' })).toHaveAttribute('href', '/upload?event=event-one&from=%2Fevents%3Fevent_ulid%3Devent-one');
    // The default audience needs no badge; only a restricted Event says so.
    expect(screen.queryByText('All attendees', { selector: '[data-slot=badge]' })).toBeNull();
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&event_ulid=event-one'));
  });

  it('registers the share target on a gallery visit', async () => {
    render(<EventsPage />);
    await screen.findByRole('link', { name: 'Add photos & videos' });
    expect(registerShareTarget).toHaveBeenCalled();
  });

  it('shares the eager image budget across capture days', async () => {
    const photos = Array.from({ length: 8 }, (_, index) => ({
      ...media, id: index + 1, ulid: `photo-${index}`, type: 'photo', mime_type: 'image/jpeg',
      gallery_at: `2026-10-0${8 - index}T08:00:00Z`, thumbnail_url: `/photos/${index}.jpg`,
    }));
    mockRequests(photos);
    const { container } = render(<EventsPage />);
    await waitFor(() => expect(container.querySelectorAll('section img[loading]')).toHaveLength(8));
    expect(container.querySelectorAll('section img[loading="eager"]')).toHaveLength(6);
    expect(container.querySelectorAll('section img[loading="lazy"]')).toHaveLength(2);
  });

  it('defaults to the caption-free gallery and remembers the Details view', async () => {
    const { unmount } = render(<EventsPage />);
    expect(await screen.findByRole('link', { name: 'Open Welcome video' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Gallery view' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.queryByText('Welcome video')).toBeNull();
    expect(screen.queryByText(/Sam · Welcome/)).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Details view' }));
    expect(screen.getByText('Welcome video')).toBeInTheDocument();
    expect(screen.getByText(/Sam · Welcome/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Select' })).toBeNull();
    unmount();

    render(<EventsPage />);
    expect(await screen.findByText('Welcome video')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Details view' })).toHaveAttribute('aria-pressed', 'true');
  });

  it('lists by time taken and keeps Recently uploaded in the URL', async () => {
    render(<EventsPage />);
    expect(await screen.findByRole('link', { name: 'Open Welcome video' })).toBeInTheDocument();
    expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1');
    expect(screen.getByRole('combobox', { name: 'Sort media' })).toHaveValue('taken');
    fireEvent.change(screen.getByRole('combobox', { name: 'Sort media' }), { target: { value: 'recent' } });
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&sort=recent'));
    expect(window.location.search).toBe('?sort=recent');
    fireEvent.change(screen.getByLabelText('Event'), { target: { value: 'event-one' } });
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&event_ulid=event-one&sort=recent'));
  });

  it('opens in the site default order and names Time taken when chosen instead', async () => {
    jest.mocked(readInitialData).mockReturnValue({ instance: { preferences: { gallery_sort: 'recent', library_name: 'my_collection' } } });
    render(<EventsPage />);
    expect(await screen.findByRole('link', { name: 'Open Welcome video' })).toBeInTheDocument();
    expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1');
    expect(screen.getByRole('combobox', { name: 'Sort media' })).toHaveValue('recent');
    expect(screen.getByRole('link', { name: 'My collection' })).toHaveAttribute('href', '/library');
    fireEvent.change(screen.getByRole('combobox', { name: 'Sort media' }), { target: { value: 'taken' } });
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&sort=taken'));
    expect(window.location.search).toBe('?sort=taken');
    fireEvent.change(screen.getByRole('combobox', { name: 'Sort media' }), { target: { value: 'recent' } });
    await waitFor(() => expect(window.location.search).toBe(''));
  });

  it('marks restricted Events and keeps Event actions as named icons', async () => {
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/events' ? { data: [{ ...event, visibility: 'specific' }, dinner] } : implementation(url));
    window.history.replaceState({}, '', '/events?event_ulid=event-one');
    render(<EventsPage />);
    expect(await screen.findByText('Selected attendees only', { selector: '[data-slot=badge]' })).toBeInTheDocument();
    expect(screen.getByLabelText('Event')).toHaveValue('event-one');
    expect(screen.getByRole('button', { name: 'Copy joining link' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Edit event' })).toHaveAttribute('href', `/events/event-one/edit?from=${encodeURIComponent('/events?event_ulid=event-one')}`);
    expect(await screen.findByText('25 items')).toBeInTheDocument();
  });

  it('keeps organizer actions ahead of the gallery and event cards on the Events tab', async () => {
    render(<EventsPage />);
    const photo = await screen.findByRole('link', { name: 'Open Welcome video' });
    const manage = within(screen.getByRole('banner')).getByRole('button', { name: 'Manage events' });
    expect(manage.compareDocumentPosition(photo) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(screen.queryByRole('region', { name: 'Available events' })).toBeNull();
    fireEvent.click(manage);
    const menu = await screen.findByRole('dialog', { name: 'Manage events' });
    expect(within(menu).getByRole('link', { name: 'Manage attendees' })).toHaveAttribute('href', '/events/organizer');
    expect(within(menu).getByRole('button', { name: 'Manage featured curators' })).toBeVisible();
    fireEvent.click(manage);
    fireEvent.click(screen.getByRole('link', { name: 'Events' }));
    expect(await screen.findByRole('link', { name: 'Welcome' })).toHaveAttribute('href', '/events?event_ulid=event-one');
    expect(screen.queryByRole('combobox', { name: 'Event' })).toBeNull();
  });

  it('opens the event form as its own page instead of drawing it here', async () => {
    window.history.replaceState({}, '', '/events?section=events');
    render(<EventsPage />);
    const edit = await screen.findByRole('link', { name: 'Edit Welcome' });
    expect(edit).toHaveAttribute('href', `/events/event-one/edit?from=${encodeURIComponent('/events?section=events')}`);
    fireEvent.click(screen.getByRole('button', { name: 'Manage events' }));
    const create = await screen.findByRole('link', { name: 'Create event' });
    expect(create).toHaveAttribute('href', `/events/new?from=${encodeURIComponent('/events?section=events')}`);
    // The gallery follows its own views in place; the form and organizer pages load normally.
    const followed: boolean[] = [];
    const record = (click: Event): void => { followed.push(!click.defaultPrevented); click.preventDefault(); };
    document.addEventListener('click', record);
    try {
      fireEvent.click(create);
      fireEvent.click(screen.getByRole('link', { name: 'Manage attendees' }));
      fireEvent.click(edit);
      fireEvent.click(screen.getByRole('link', { name: 'All media' }));
    } finally {
      document.removeEventListener('click', record);
    }
    expect(followed).toEqual([true, true, true, false]);
    expect(window.location.search).toBe('');
    expect(await screen.findByRole('link', { name: 'Open Welcome video' })).toBeInTheDocument();
  });

  it('approves from a tile and rejects only the selected pending uploads in Details', async () => {
    const photo = (id: number) => ({ ...media, id, ulid: `photo-${id}`, purpose: 'event', type: 'photo', title: `Photo ${id}`, under_review: true,
      review: { pending: true, review_url: `/api/admin/media/${id}/moderate`, rejects_copies: true, batch_original_url: `/original/${id}`, review_version: `v${id}`, requires_original_check: false } });
    mockRequests([photo(1), photo(2), media]);
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true });
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Approve Photo 1' }));
    expect(window.location.search).toBe('');
    expect(screen.getByRole('button', { name: 'Approve 0 photos' })).toBeDisabled();
    fireEvent.load(screen.getByAltText('Original Photo 1'));
    fireEvent.click(screen.getByRole('button', { name: 'Approve 1 photo' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/media/1/moderate', { action: 'approve', pending_event_photo: true, review_version: 'v1' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    fireEvent.click(screen.getByRole('button', { name: 'Details view' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Reject Photo 2' }));
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select all loaded items' }));
    fireEvent.click(screen.getByRole('button', { name: 'Reject selected (2)' }));
    expect(screen.getByRole('alertdialog')).toHaveTextContent('same verified original');
    fireEvent.change(screen.getByLabelText(/Reason for rejection/), { target: { value: ' Blurry ' } });
    fireEvent.click(screen.getByRole('button', { name: 'Confirm rejection' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledTimes(3));
    for (const id of [1, 2]) expect(fetchWrapper.post).toHaveBeenCalledWith(`/api/admin/media/${id}/moderate`, {
      action: 'reject', notes: 'Blurry', pending_event_review: true, review_version: `v${id}`,
    });
    await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
  });

  it('checks selected HEIC originals automatically and leaves failed checks pending', async () => {
    const photo = (id: number) => ({ ...media, id, ulid: `heic-${id}`, purpose: 'event', type: 'photo', title: `HEIC ${id}`, mime_type: 'image/heic', under_review: true,
      review: { pending: true, review_url: `/api/admin/media/${id}/moderate`, rejects_copies: true, display_url: `/display/${id}`, original_url: `https://storage.test/${id}`, original_filename: 'image.heic', original_size_bytes: 3, review_version: `v${id}`, requires_original_check: true } });
    mockRequests([photo(1), photo(2), photo(3)]);
    window.history.replaceState({}, '', '/events?review=1');
    const original = global.fetch;
    const create = URL.createObjectURL;
    const revoke = URL.revokeObjectURL;
    global.fetch = jest.fn().mockResolvedValueOnce({ ok: true, body: null, headers: new Headers(), blob: async () => new Blob(['abc']) }).mockResolvedValue({ ok: false });
    URL.createObjectURL = jest.fn(() => `blob:${window.location.origin}/decoded`);
    URL.revokeObjectURL = jest.fn();
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true });
    try {
      render(<EventsPage />);
      fireEvent.click(await screen.findByRole('button', { name: 'Select' }));
      for (const id of [1, 2]) fireEvent.click(screen.getByRole('checkbox', { name: `Select HEIC ${id}` }));
      expect(global.fetch).not.toHaveBeenCalled();
      fireEvent.click(screen.getByRole('button', { name: 'Approve selected (2)' }));
      const decoded = await screen.findByAltText('Original HEIC 1');
      expect(decoded).toHaveAttribute('src', `blob:${window.location.origin}/decoded`);
      await screen.findByText('Preview unavailable');
      expect(global.fetch).toHaveBeenCalledTimes(2);
      fireEvent.load(screen.getByAltText('Display HEIC 1'));
      const confirm = screen.getByRole('checkbox', { name: /I checked/ });
      expect(confirm).toHaveAttribute('aria-disabled', 'true');
      fireEvent.load(decoded);
      fireEvent.click(confirm);
      fireEvent.click(screen.getByRole('button', { name: 'Approve 1 photo' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      expect(fetchWrapper.post).toHaveBeenCalledTimes(1);
      expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/media/1/moderate', {
        action: 'approve', pending_event_review: true, notes: null, review_version: 'v1',
      });
      expect(URL.revokeObjectURL).toHaveBeenCalled();
    } finally {
      global.fetch = original;
      URL.createObjectURL = create;
      URL.revokeObjectURL = revoke;
    }
  });

  it('gives organizers a review queue that advances after each decision', async () => {
    const queue = [
      { ...media, id: 21, ulid: 'p1', title: 'First pending', under_review: true, review: { pending: true, review_url: '/api/admin/media/21/moderate', rejects_copies: true, review_version: 'v1', requires_original_check: false, original_url: null, original_size_bytes: 5, original_filename: 'a.jpg' } },
      { ...media, id: 22, ulid: 'p2', title: 'Second pending', under_review: true, review: { pending: true, review_url: '/api/admin/media/22/moderate', rejects_copies: true, review_version: 'v1', requires_original_check: false, original_url: null, original_size_bytes: 5, original_filename: 'b.jpg' } },
    ];
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url === '/api/events/settings') return { data: { ...settings, pending_review_count: 2 } };
      if (url.startsWith('/api/events/media?') && url.includes('review=1')) return { data: queue, meta: { ...meta, total: 2, last_page: 1, has_more: false } };
      const pendingItem = queue.find((entry) => url === `/api/events/media/${entry.ulid}`);
      return pendingItem ? { data: pendingItem } : implementation(url);
    });
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true });
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('link', { name: 'Awaiting review (2)' }));
    expect(await screen.findByRole('heading', { name: 'Awaiting review' })).toBeInTheDocument();
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&review=1'));
    // Selection in the review queue is for moderation only.
    expect(await screen.findByRole('link', { name: 'Open First pending' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Select' })).toBeEnabled();
    fireEvent.click(screen.getByRole('button', { name: 'Details view' }));
    expect(screen.getByRole('checkbox', { name: 'Select all loaded items' })).toBeEnabled();
    expect(screen.getByRole('checkbox', { name: 'Select First pending' })).toBeEnabled();
    fireEvent.click(screen.getByRole('button', { name: 'Gallery view' }));
    fireEvent.click(await screen.findByRole('link', { name: 'Open First pending' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Approve' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/media/21/moderate', { action: 'approve', notes: null, review_version: 'v1' }));
    expect(await screen.findByRole('dialog', { name: 'Second pending' })).toBeInTheDocument();
    expect(window.location.search).toContain('item=p2');
  });


  it.each([false, true])('keeps the frozen review through a failed poll (submitting %s)', async (submitting) => {
    jest.useFakeTimers();
    window.history.replaceState({}, '', '/events?review=1');
    const item = {
      ...media, purpose: 'event', type: 'photo', title: 'Frozen', thumbnail_url: null, under_review: true,
      review: { pending: true, review_url: '/api/admin/media/1/moderate', rejects_copies: true, batch_original_url: '/original', review_version: 'v1', requires_original_check: false },
    };
    const get = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    let reads = 0;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (!url.startsWith('/api/events/media?')) return get(url);
      if (++reads === 2) throw new Error('Offline');
      return { data: reads === 1 ? [item] : [], meta };
    });
    let finish!: () => void;
    jest.mocked(fetchWrapper.post).mockImplementationOnce(() => new Promise((resolve) => { finish = () => resolve({ success: true }); }));
    const { unmount } = render(<EventsPage />);
    try {
      await act(async () => {});
      fireEvent.click(screen.getByRole('button', { name: 'Review photos in bulk' }));
      fireEvent.load(screen.getByAltText('Original Frozen'));
      fireEvent.click(screen.getByRole('checkbox', { name: /I checked/ }));
      const submit = () => fireEvent.click(screen.getByRole('button', { name: 'Approve 1 photo' }));
      if (submitting) submit();
      await act(async () => { jest.advanceTimersByTime(5_000); });
      expect(reads).toBe(2);
      expect(screen.getByRole('dialog', { name: 'Approve photos' })).toBeInTheDocument();
      if (!submitting) submit();
      expect(fetchWrapper.post).toHaveBeenCalledTimes(1);
      await act(async () => { finish(); });
      expect(reads).toBe(3);
    } finally {
      unmount();
      jest.useRealTimers();
    }
  });

  it('approves only chosen, loaded stills from the review page and refreshes after a partial failure', async () => {
    window.history.replaceState({}, '', '/events?review=1');
    const photo = (id: number) => ({
      ...media, id, ulid: `photo-${id}`, title: `Still ${id}`, purpose: 'event', type: 'photo', mime_type: 'image/jpeg',
      thumbnail_url: `/thumb/${id}`, under_review: true,
      review: { pending: true, review_url: `/api/admin/media/${id}/moderate`, rejects_copies: true, batch_original_url: `/original/${id}`, display_url: `/display/${id}`, review_version: `v${id}`, requires_original_check: false },
    });
    const queue = [photo(1), photo(2), photo(3), photo(4), { ...photo(5), type: 'video' },
      { ...photo(6), review: { ...photo(6).review, requires_original_check: true } },
      { ...photo(7), live: { status: 'ready' } }, { ...photo(8), review: null }];
    const original = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    let reads = 0;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url === '/api/events/media?page=1&review=1') {
        reads += 1;
        return { data: reads === 1 ? queue : [photo(3)], meta: { ...meta, last_page: 1, has_more: false } };
      }
      return original(url);
    });
    jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true }).mockRejectedValueOnce(new Error('Changed'));
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Review photos in bulk' }));
    expect(await screen.findByRole('dialog', { name: 'Approve photos' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    fireEvent.click(await screen.findByRole('button', { name: 'Review photos in bulk' }));
    expect(await screen.findByRole('button', { name: 'Approve 0 photos' })).toBeDisabled();
    for (const id of [1, 2, 3, 4]) fireEvent.load(screen.getByAltText(`Thumbnail Still ${id}`));
    expect(screen.getByRole('button', { name: 'Approve 0 photos' })).toBeDisabled();
    for (const id of [1, 2, 3, 4]) {
      const originalImage = screen.getByAltText(`Original Still ${id}`);
      expect(originalImage).toHaveAttribute('src', `/original/${id}`);
      fireEvent.load(originalImage);
    }
    expect(screen.getByRole('button', { name: 'Approve 0 photos' })).toBeDisabled();
    for (const id of [1, 2, 3]) fireEvent.load(screen.getByAltText(`Display Still ${id}`));
    fireEvent.error(screen.getByAltText('Display Still 4'));
    expect(screen.queryByAltText('Original Still 5')).toBeNull();
    expect(screen.queryByAltText('Original Still 6')).toBeNull();
    expect(screen.queryByAltText('Original Still 7')).toBeNull();
    expect(screen.queryByAltText('Original Still 8')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Still 2' }));
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Approve 2 photos' })).toBeDisabled();
    fireEvent.click(screen.getByRole('checkbox', { name: /I checked/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Approve 2 photos' }));
    await waitFor(() => expect(reads).toBe(2));
    expect(fetchWrapper.post).toHaveBeenCalledTimes(2);
    for (const id of [1, 3]) expect(fetchWrapper.post).toHaveBeenCalledWith(`/api/admin/media/${id}/moderate`, {
      action: 'approve', pending_event_photo: true, review_version: `v${id}`,
    });
    expect(toast.error).toHaveBeenCalledWith('Approved 1 of 2 photos. Review the remaining items again.');
  });

  it('filters by video quality, and the navigation tabs drop the video filter', async () => {
    window.history.replaceState({}, '', '/events?video=4k');
    render(<EventsPage />);
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&video=4k'));
    expect(screen.getByRole('link', { name: '4K' })).toHaveAttribute('aria-pressed', 'true');
    for (const name of ['All media', 'Events']) {
      expect(new URL(screen.getByRole('link', { name }).getAttribute('href')!, 'https://example.test').searchParams.has('video')).toBe(false);
    }
  });
  it('steps back to the last page that still has items when a later page empties', async () => {
    window.history.replaceState({}, '', '/events?page=2');
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/events/media?page=2' ? { data: [], meta: { ...meta, current_page: 2, last_page: 1, total: 24, has_more: false } } : implementation(url));
    render(<EventsPage />);
    expect(await screen.findByRole('link', { name: 'Open Welcome video' })).toBeInTheDocument();
    expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1');
    expect(window.location.search).toBe('');
    expect(screen.queryByText('Be the first to share a moment.')).toBeNull();
  });

  it('names a selected event once and drops it from each card’s byline', async () => {
    localStorage.setItem('vora:events:view', 'details');
    window.history.replaceState({}, '', '/events?event_ulid=event-one');
    render(<EventsPage />);
    expect(await screen.findByRole('link', { name: 'Open Welcome video, No preview' })).toBeInTheDocument();
    expect(screen.getAllByRole('heading', { name: 'Welcome' })).toHaveLength(1);
    expect(screen.getByText(/^Sam · [^·]+$/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Filter media' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Check for updates' })).toBeInTheDocument();
  });

  it('selects current-page ready media, saves it privately and resets selection on filters', async () => {
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url.startsWith('/api/events/media?') ? {
      data: [{ ...media, can_save_to_library: true }, { ...media, id: 12, ulid: 'pending-one', title: 'Pending upload', upload_status: 'pending' }], meta,
    } : implementation(url));
    jest.mocked(fetchWrapper.post).mockRejectedValueOnce('Storage limit reached.');
    render(<EventsPage />);
    expect(await screen.findByRole('link', { name: 'Open Welcome video' })).toBeInTheDocument();
    expect(screen.queryByRole('checkbox', { name: 'Select all loaded items' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Select' }));
    expect(screen.queryByRole('link', { name: 'Open Welcome video' })).toBeNull();
    fireEvent.click(await screen.findByRole('checkbox', { name: 'Select all loaded items' }));
    expect(screen.getByText('1 selected')).toBeInTheDocument();
    expect(screen.queryByRole('checkbox', { name: 'Select Pending upload' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Save selected to Library' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Storage limit reached');
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/events/media/bulk-save', { ulids: ['media-one'] });
    fireEvent.change(screen.getByLabelText('Event'), { target: { value: 'event-one' } });
    await waitFor(() => expect(screen.queryByLabelText('Save or download selected items')).toBeNull());
    expect(await screen.findByRole('checkbox', { name: 'Select Welcome video' })).not.toBeChecked();
  });

  it('appends once per intersection, warms thumbnails only, and keeps later rows and scroll on Back', async () => {
    const OriginalObserver = window.IntersectionObserver;
    const OriginalImage = window.Image;
    let intersect = (): void => {};
    window.IntersectionObserver = jest.fn((callback) => {
      intersect = () => callback([{ isIntersecting: true }]);
      return { observe: jest.fn(), disconnect: jest.fn() };
    }) as unknown as typeof IntersectionObserver;
    FakeImage.sources = [];
    window.Image = FakeImage as unknown as typeof Image;
    const second = { ...media, id: 12, ulid: 'later', type: 'photo', title: 'Later', thumbnail_url: '/later-small', url: '/later-full' };
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url === '/api/events/media?page=2') return { data: [media, second], meta: { ...meta, current_page: 2, has_more: false } };
      if (url === '/api/events/media/later') return { data: second };
      return implementation(url);
    });
    try {
      render(<EventsPage />);
      await screen.findByRole('button', { name: 'Load more' });
      act(() => { intersect(); intersect(); });
      const tile = await screen.findByRole('link', { name: 'Open Later' });
      expect(screen.getAllByRole('link', { name: 'Open Welcome video' })).toHaveLength(1);
      expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();
      expect(jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url === '/api/events/media?page=2')).toHaveLength(1);
      expect(FakeImage.sources).toEqual(['/later-small']);
      expect(window.location.search).toBe('');
      Object.defineProperty(window, 'scrollY', { configurable: true, value: 1200 });
      fireEvent.scroll(window);
      expect(screen.getByRole('button', { name: 'Back to top' })).toBeVisible();
      fireEvent.click(tile);
      await screen.findByRole('dialog');
      expect(screen.queryByTitle('Back to top')).toBeNull();
      act(() => { window.history.back(); });
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
      await waitFor(() => expect(window.scrollTo).toHaveBeenCalledWith(0, 1200));
      expect(screen.getByRole('link', { name: 'Open Later' })).toBeInTheDocument();
      expect(screen.getByRole('link', { name: 'Open Welcome video' })).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Back to top' })).toBeVisible();
      fireEvent.click(screen.getByRole('button', { name: 'Select' }));
      expect(screen.queryByRole('button', { name: 'Back to top' })).toBeNull();
    } finally {
      window.IntersectionObserver = OriginalObserver;
      window.Image = OriginalImage;
    }
  });

  it('keeps existing tiles on a failed append and drops a late retry after a sort change', async () => {
    let finish = (): void => {};
    let requests = 0;
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url === '/api/events/media?page=1&sort=recent') return { data: [{ ...media, title: 'Recent video' }], meta };
      if (url !== '/api/events/media?page=2') return implementation(url);
      if (++requests === 1) throw new Error('Try later');
      return new Promise((resolve) => {
        finish = () => resolve({ data: [{ ...media, id: 99, ulid: 'stale', title: 'Stale' }], meta: { ...meta, current_page: 2, has_more: false } });
      });
    });
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Load more' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Try again' }));
    expect(screen.getByRole('link', { name: 'Open Welcome video' })).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Sort media'), { target: { value: 'recent' } });
    // Finish the stale retry only once the new ordering has rendered.
    await screen.findByRole('link', { name: 'Open Recent video' });
    await act(async () => { finish(); });
    expect(screen.queryByRole('link', { name: 'Open Stale' })).toBeNull();
    expect(screen.getByRole('button', { name: 'Load more' })).toBeEnabled();
  });

  it('keeps a filtered review on the pending queue when search is cleared', async () => {
    window.history.replaceState({}, '', '/events?event_ulid=event-one&review=1&title=Missing');
    const original = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    const photo = {
      ...media, type: 'photo', purpose: 'event', title: 'First dance', under_review: true,
      review: { pending: true, review_url: '/api/admin/media/1/moderate', rejects_copies: true, batch_original_url: '/original', review_version: 'v1', requires_original_check: false },
    };
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url === '/api/events/media?page=1&event_ulid=event-one&review=1&title=Missing') return { data: [], meta };
      if (url === '/api/events/media?page=1&event_ulid=event-one&review=1') return { data: [photo], meta };
      return original(url);
    });
    render(<EventsPage />);
    await screen.findByText('No pending uploads match these filters.');
    expect(screen.queryByRole('button', { name: 'Review photos in bulk' })).toBeNull();
    fireEvent.click(screen.getByRole('link', { name: 'Clear filters' }));
    expect(window.location.search).toBe('?event_ulid=event-one&review=1');
    expect(await screen.findByRole('button', { name: 'Review photos in bulk' })).toBeVisible();
  });

  it('searches the selected event, resets pagination, and restores search fields with history', async () => {
    window.history.replaceState({}, '', '/events?event_ulid=event-one&favorites_of=7&sort=recent&page=2');
    render(<EventsPage />);
    await screen.findByRole('link', { name: 'Open Welcome video' });
    const title = screen.getByLabelText('Title contains');
    expect(title).toHaveAttribute('maxlength', '100');
    expect(screen.getByText(/Dates include both days in UTC/)).toBeVisible();
    fireEvent.change(title, { target: { value: '  dinner & dancing  ' } });
    fireEvent.change(screen.getByLabelText('From'), { target: { value: '2026-11-01' } });
    const through = screen.getByLabelText('Through');
    expect(through).toHaveAttribute('min', '2026-11-01');
    fireEvent.change(through, { target: { value: '2026-11-02' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));
    const toggle = screen.getByRole('button', { name: 'Filter media' });
    expect(toggle).toHaveAttribute('aria-expanded', 'false');
    expect(toggle).toHaveFocus();
    const filters = 'event_ulid=event-one&favorites_of=7&sort=recent&title=dinner+%26+dancing&from=2026-11-01&to=2026-11-02';
    expect(window.location.search).toBe('?' + filters);
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&' + filters));
    expect(await screen.findByRole('link', { name: 'Open Welcome video' })).toHaveAttribute('href', '/events?' + filters + '&item=media-one');
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=2&' + filters));
    fireEvent.click(screen.getByRole('link', { name: 'Clear filters' }));
    expect(window.location.search).toBe('?event_ulid=event-one&sort=recent');
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&event_ulid=event-one&sort=recent'));
    act(() => { window.history.replaceState({}, '', '/events?' + filters); window.dispatchEvent(new PopStateEvent('popstate')); });
    fireEvent.click(toggle);
    expect(await screen.findByLabelText('Title contains')).toHaveValue('dinner & dancing');
    expect(screen.getByLabelText('From')).toHaveValue('2026-11-01');
    expect(screen.getByLabelText('Through')).toHaveValue('2026-11-02');
    fireEvent.change(screen.getByLabelText('Event'), { target: { value: '' } });
    expect(window.location.search).toBe('?favorites_of=7&sort=recent');
    await screen.findByText('Select an event to search by title or date.');
    expect(screen.queryByRole('search')).toBeNull();
  });

  it('retains event and favorite filters through pagination and browser history', async () => {
    window.history.replaceState({}, '', '/events?event_ulid=event-one&favorites_of=7');
    render(<EventsPage />);
    await screen.findByRole('link', { name: 'Open Welcome video' });
    expect(screen.getByLabelText('Favorites by')).toHaveValue('7');
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=2&event_ulid=event-one&favorites_of=7'));
    act(() => { window.history.replaceState({}, '', '/events?event_ulid=event-one&favorites_of=7'); window.dispatchEvent(new PopStateEvent('popstate')); });
    expect(window.location.search).toBe('?event_ulid=event-one&favorites_of=7');
  });

  it('offers attendee uploads and their visible favorites without exposing account email', async () => {
    window.history.replaceState({}, '', '/attendees?event_ulid=event-one');
    render(<EventsPage />);
    const link = await screen.findByRole('link', { name: 'View uploads by Sam' });
    expect(link).toHaveAttribute('href', '/attendees/7?event_ulid=event-one');
    fireEvent.click(link);
    expect(await screen.findByRole('heading', { name: 'Uploads by Sam' })).toBeInTheDocument();
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&event_ulid=event-one&attendee_id=7'));
    fireEvent.click(screen.getByRole('link', { name: 'Sam’s favorites' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&event_ulid=event-one&featured=1'));
    expect(await screen.findByRole('heading', { name: 'Sam’s favorites' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('link', { name: 'My uploads' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&event_ulid=event-one&attendee_id=3'));
    // The site's Library name (Admin → Features); "Library" unless set.
    expect(screen.getByRole('link', { name: 'Library' })).toHaveAttribute('href', '/library');
  });

  it('fetches details before playing a card and exposes download and private Save', async () => {
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('link', { name: 'Open Welcome video' }));
    expect(await screen.findByTestId('player')).toHaveTextContent('/api/events/hls/master.m3u8');
    expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media/media-one');
    const dialog = screen.getByRole('dialog');
    expect(within(dialog).getByRole('link', { name: /^Download original/ })).toHaveAttribute('href', '/api/events/media/media-one/download');
    expect(within(dialog).getByRole('button', { name: 'Save to Library' })).toBeInTheDocument();
    // Only an uploader has the menu that holds Delete.
    expect(within(dialog).queryByRole('button', { name: 'More actions' })).toBeNull();
  });

  it('marks a Live Photo on its tile next to its versions, and names its two-file download', async () => {
    const live = { status: 'ready', master_url: '/api/media/11/live/master.m3u8', duration_ms: 2000 };
    const item = { ...media, title: 'Live photo', type: 'photo', mime_type: 'image/jpeg', url: '/photo.jpg', download_url: '/api/events/media/media-one/download', live, photo_versions: { visible_count: 2, preferred_ulid: 'media-one', is_preferred: true } };
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url.startsWith('/api/events/media?')) return { data: [item], meta: { ...meta, total: 1, last_page: 1, has_more: false } };
      if (url === '/api/events/media/media-one') return { data: item };
      return implementation(url);
    });
    render(<EventsPage />);
    const tile = (await screen.findByRole('link', { name: 'Open Live photo' })).closest('li')!;
    expect(within(tile).getByText('Live Photo')).toBeInTheDocument();
    expect(within(tile).getByText('2 versions · Preferred')).toBeInTheDocument();
    fireEvent.click(within(tile).getByRole('link', { name: 'Open Live photo' }));
    const dialog = await screen.findByRole('dialog', { name: 'Live photo' });
    expect(within(dialog).getByRole('link', { name: 'Download original (photo and Live video)' })).toHaveAttribute('href', '/api/events/media/media-one/download');
  });

  it('switches photo versions without changing their concrete Save, favorite and download targets', async () => {
    const group = { visible_count: 2, preferred_ulid: 'media-one', is_preferred: true };
    const preferred = { ...media, title: 'Preferred photo', type: 'photo', mime_type: 'image/jpeg', photo_versions: group };
    let finish!: () => void;
    const pending = new Promise<void>((resolve) => { finish = resolve; });
    const original = { ...preferred, id: 12, ulid: 'heic-original', title: 'Original HEIC', mime_type: 'image/heic', photo_versions: { ...group, is_preferred: false }, can_save_to_library: true, download_url: '/api/events/media/heic-original/download' };
    const next = { ...media, id: 13, ulid: 'next-photo', title: 'Next photo' };
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url.startsWith('/api/events/media?')) return { data: [preferred, next], meta: { ...meta, total: 2, last_page: 1, has_more: false } };
      if (url === '/api/events/media/media-one') return { data: preferred };
      if (url === '/api/events/media/heic-original') { await pending; return { data: original }; }
      if (url === '/api/events/media/next-photo') return { data: next };
      if (url === '/api/events/media/media-one/variants?page=1' || url === '/api/events/media/heic-original/variants?page=1') return { data: [preferred, original], meta: { ...meta, total: 2, last_page: 1, has_more: false }, preferred_ulid: preferred.ulid };
      return implementation(url);
    });
    render(<EventsPage />);
    expect(await screen.findByText('2 versions · Preferred')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('link', { name: 'Open Preferred photo' }));
    const viewer = await screen.findByRole('dialog', { name: 'Preferred photo' });
    fireEvent.click(await screen.findByRole('button', { name: 'Show version 2 · HEIC · Sam' }));
    expect(viewer).toBeInTheDocument();
    expect(viewer).toHaveAttribute('aria-busy', 'true');
    expect(within(viewer).getByTestId('player').closest('[inert]')).not.toBeNull();
    await act(async () => { finish(); });
    const dialog = await screen.findByRole('dialog', { name: 'Original HEIC' });
    expect(dialog).toBe(viewer);
    expect(dialog).not.toHaveAttribute('aria-busy', 'true');
    expect(window.location.search).toContain('item=heic-original');
    expect(await within(dialog).findByRole('button', { name: 'Show version 2 · HEIC · Sam' })).toHaveAttribute('aria-current', 'true');
    expect(within(dialog).getByRole('button', { name: 'Favorite' })).toHaveAttribute('data-media-id', '12');
    expect(within(dialog).getByRole('button', { name: 'Save to Library' })).toHaveAttribute('data-media-ulid', 'heic-original');
    expect(within(dialog).getByRole('link', { name: 'Download' })).toHaveAttribute('href', '/api/events/media/heic-original/download');
    expect(within(dialog).getByText('Item 1 of 2')).toBeInTheDocument();
    expect(within(dialog).getByRole('button', { name: 'Previous item' })).toBeDisabled();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Next item' }));
    expect(await screen.findByRole('dialog', { name: 'Next photo' })).toBe(viewer);
  });

  it('allows closing during a photo switch and ignores a late response', async () => {
    const first = { ...media, type: 'photo', title: 'First photo', url: '/first' };
    const second = { ...first, id: 12, ulid: 'second', title: 'Second photo', url: '/second' };
    window.history.replaceState({}, '', '/events?item=media-one');
    mockRequests([first, second]);
    let finish!: () => void;
    const pending = new Promise<void>((resolve) => { finish = resolve; });
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url === '/api/events/media/media-one') return { data: first };
      if (url === '/api/events/media/second') { await pending; return { data: second }; }
      return implementation(url);
    });
    render(<EventsPage />);
    const viewer = await screen.findByRole('dialog', { name: 'First photo' });
    fireEvent.click(await within(viewer).findByRole('button', { name: 'Next item' }));
    expect(viewer).toHaveFocus();
    fireEvent.keyDown(viewer, { key: 'Escape' });
    await waitFor(() => expect(viewer).not.toBeInTheDocument());
    await act(async () => { finish(); });
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(window.location.search).toBe('');
  });

  describe('hiding from your own view', () => {
    const one = { ...media, type: 'photo', mime_type: 'image/jpeg', title: 'First photo' };
    const two = { ...one, id: 12, ulid: 'media-two', title: 'Second photo' };
    let shown: (typeof one)[];
    const lastToast = () => jest.mocked(toast.success).mock.calls.at(-1) as unknown as [string, { action: { onClick: () => void } }];

    beforeEach(() => {
      shown = [one, two];
      jest.mocked(fetchWrapper.delete).mockResolvedValue({});
      const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
      jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
        if (url.startsWith('/api/events/media?')) return { data: shown, meta: { ...meta, total: shown.length, last_page: 1, has_more: false } };
        if (url.includes('/variants')) return { data: [], meta: { ...meta, total: 0, last_page: 1, has_more: false }, preferred_ulid: null };
        const item = [one, two].find(({ ulid }) => url === `/api/events/media/${ulid}`);
        return item ? { data: { ...item, viewer_hidden: shown.some(({ id }) => id === item.id) ? null : { ulid: 'hide-one', whole_photo: true, next_ulid: null } } } : implementation(url);
      });
    });

    it('hides a photo at once, opens the next one, and Undo brings it back', async () => {
      jest.mocked(fetchWrapper.post).mockImplementation(async (url) => {
        if (url === '/api/hidden-items') { shown = [two]; return { data: { ulid: 'hide-one', whole_photo: true, next_ulid: null } }; }
        return {};
      });
      render(<EventsPage />);
      fireEvent.click(await screen.findByRole('link', { name: 'Open First photo' }));
      fireEvent.click(await screen.findByRole('button', { name: 'Hide' }));
      expect(await screen.findByRole('dialog', { name: 'Second photo' })).toBeInTheDocument();
      expect(fetchWrapper.post).toHaveBeenCalledWith('/api/hidden-items', { media: 'media-one', scope: 'photo' });
      expect(lastToast()[0]).toBe('Photo hidden from your view.');

      shown = [one, two];
      act(() => lastToast()[1].action.onClick());
      expect(await screen.findByRole('dialog', { name: 'First photo' })).toBeInTheDocument();
      expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/hidden-items/hide-one');
    });

    describe('from Select mode', () => {
      const select = async (...names: string[]): Promise<void> => {
        fireEvent.click(await screen.findByRole('button', { name: 'Select' }));
        for (const name of names) fireEvent.click(await screen.findByRole('checkbox', { name: `Select ${name}` }));
      };
      const lastDescription = () => (lastToast()[1] as unknown as { description?: string }).description;

      it('hides the selection at once, with one Undo for all of it', async () => {
        const third = { ...one, id: 13, ulid: 'media-three', title: 'Third photo' };
        shown = [one, two, third];
        jest.mocked(fetchWrapper.post).mockImplementation(async () => { shown = [third]; return { data: { hides: ['hide-one', 'hide-two'], hidden: 2 } }; });
        render(<EventsPage />);
        await select('First photo', 'Second photo');
        fireEvent.click(screen.getByRole('button', { name: 'Hide selected' }));
        // Tiles are links again once Select mode ends.
        await screen.findByRole('link', { name: 'Open Third photo' });
        await waitFor(() => expect(screen.queryByRole('link', { name: 'Open First photo' })).toBeNull());
        expect(screen.getByRole('button', { name: 'Select' })).toBeInTheDocument();
        expect(fetchWrapper.post).toHaveBeenCalledTimes(1);
        expect(fetchWrapper.post).toHaveBeenCalledWith('/api/hidden-items/bulk', { ulids: ['media-one', 'media-two'] });
        expect(toast.success).toHaveBeenCalledTimes(1);
        expect(lastToast()[0]).toBe('2 photos hidden from your view.');
        expect(lastDescription()).toBeUndefined();

        shown = [one, two, third];
        act(() => lastToast()[1].action.onClick());
        expect(await screen.findByRole('link', { name: 'Open First photo' })).toBeInTheDocument();
        expect(fetchWrapper.delete).toHaveBeenCalledTimes(1);
        expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/hidden-items/bulk', { hides: ['hide-one', 'hide-two'] });
      });

      it('takes a hidden photo out of the Pinned section too', async () => {
        window.history.replaceState({}, '', '/events?event_ulid=event-one');
        const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
        jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url.endsWith('/pins') ? { data: shown.filter(({ id }) => id === one.id) } : implementation(url));
        jest.mocked(fetchWrapper.post).mockImplementation(async () => { shown = [two]; return { data: { hides: ['hide-one'], hidden: 1 } }; });
        render(<EventsPage />);
        await waitFor(() => expect(screen.getAllByRole('link', { name: 'Open First photo' })).toHaveLength(2));
        await select('First photo');
        fireEvent.click(screen.getByRole('button', { name: 'Hide selected' }));
        await screen.findByRole('link', { name: 'Open Second photo' });
        await waitFor(() => expect(screen.queryByRole('link', { name: 'Open First photo' })).toBeNull());
      });

      it('leaves out own uploads, and says so before and after', async () => {
        const grouped = { ...one, photo_versions: { visible_count: 3, preferred_ulid: one.ulid, is_preferred: true } };
        const clip = { ...one, id: 13, ulid: 'media-clip', type: 'video', title: 'Clip' };
        const mine = { ...one, id: 14, ulid: 'media-mine', title: 'Mine', owned: true };
        shown = [grouped, clip, mine];
        // One of the two went away meanwhile.
        jest.mocked(fetchWrapper.post).mockResolvedValue({ data: { hides: ['hide-one'], hidden: 1 } });
        render(<EventsPage />);
        await select('Mine');
        expect(screen.getByText('1 selected')).toBeInTheDocument();
        expect(screen.queryByRole('button', { name: /^Hide/ })).toBeNull();
        fireEvent.click(screen.getByRole('checkbox', { name: 'Select all loaded items' }));
        expect(screen.getByText('Your own uploads stay.')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Hide selected (2)' }));
        await waitFor(() => expect(toast.success).toHaveBeenCalled());
        expect(fetchWrapper.post).toHaveBeenCalledWith('/api/hidden-items/bulk', { ulids: ['media-one', 'media-clip'] });
        expect(lastToast()[0]).toBe('1 item hidden from your view.');
        expect(lastDescription()).toBe('Photos with versions are hidden with all of them. Your own upload stays. 1 could not be hidden.');
      });

      it('keeps the selection when hiding fails', async () => {
        jest.mocked(fetchWrapper.post).mockRejectedValue('Not found.');
        render(<EventsPage />);
        await select('First photo');
        fireEvent.click(screen.getByRole('button', { name: 'Hide selected' }));
        await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Not found.'));
        expect(screen.getByRole('checkbox', { name: 'Select First photo' })).toBeChecked();
        expect(screen.getByRole('button', { name: 'Hide selected' })).toBeEnabled();
      });

      it('reads from the first shown page when an own version can take over a card there', async () => {
        const all = Array.from({ length: 4 }, (_, index) => ({ ...one, id: 20 + index, ulid: `item-${index}`, title: `Item ${index}` }));
        const grouped = { ...all[3]!, photo_versions: { visible_count: 2, preferred_ulid: 'item-3', is_preferred: true } };
        const own = { ...one, id: 30, ulid: 'item-own', title: 'Own version', owned: true };
        const before = [...all.slice(0, 3), grouped];
        // The viewer's version is older, so its card comes first.
        const after = [own, ...all.slice(0, 3)];
        let rows = before;
        const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
        jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
          if (!url.startsWith('/api/events/media?')) return implementation(url);
          const page = Number(new URLSearchParams(url.split('?')[1]).get('page'));
          return { data: rows.slice((page - 1) * 2, page * 2), meta: { current_page: page, last_page: 2, per_page: 2, total: rows.length, has_more: page < 2 } };
        });
        jest.mocked(fetchWrapper.post).mockImplementation(async () => { rows = after; return { data: { hides: ['a'], hidden: 1 } }; });
        const shownNames = () => screen.getAllByRole('link', { name: /^Open / }).map((link) => link.getAttribute('aria-label'));
        render(<EventsPage />);
        fireEvent.click(await screen.findByRole('button', { name: 'Load more' }));
        await screen.findByRole('link', { name: 'Open Item 3' });
        await select('Item 3');
        fireEvent.click(screen.getByRole('button', { name: 'Hide selected' }));
        await screen.findByRole('link', { name: 'Open Own version' });
        expect(shownNames()).toEqual(['Open Own version', 'Open Item 0', 'Open Item 1', 'Open Item 2']);

        rows = before;
        act(() => lastToast()[1].action.onClick());
        await screen.findByRole('link', { name: 'Open Item 3' });
        expect(shownNames()).toEqual(['Open Item 0', 'Open Item 1', 'Open Item 2', 'Open Item 3']);
      });

      it('reads every loaded page again from the first that changed, so none is skipped', async () => {
        const all = Array.from({ length: 6 }, (_, index) => ({ ...one, id: 20 + index, ulid: `item-${index}`, title: `Item ${index}` }));
        let hidden: string[] = [];
        const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
        const requests: string[] = [];
        jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
          if (!url.startsWith('/api/events/media?')) return implementation(url);
          requests.push(url);
          const page = Number(new URLSearchParams(url.split('?')[1]).get('page'));
          const rows = all.filter(({ ulid }) => !hidden.includes(ulid));
          const last = Math.ceil(rows.length / 2);
          return { data: rows.slice((page - 1) * 2, page * 2), meta: { current_page: page, last_page: last, per_page: 2, total: rows.length, has_more: page < last } };
        });
        jest.mocked(fetchWrapper.post).mockImplementation(async () => { hidden = ['item-2', 'item-3']; return { data: { hides: ['a', 'b'], hidden: 2 } }; });
        render(<EventsPage />);
        fireEvent.click(await screen.findByRole('button', { name: 'Load more' }));
        await screen.findByRole('link', { name: 'Open Item 3' });
        await select('Item 2', 'Item 3');
        requests.length = 0;
        fireEvent.click(screen.getByRole('button', { name: 'Hide selected' }));
        expect(await screen.findByRole('link', { name: 'Open Item 5' })).toBeInTheDocument();
        expect(requests).toEqual(['/api/events/media?page=2']);
        expect(screen.getAllByRole('link', { name: /^Open Item/ })).toHaveLength(4);

        hidden = [];
        act(() => lastToast()[1].action.onClick());
        expect(await screen.findByRole('link', { name: 'Open Item 2' })).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
        await waitFor(() => expect(screen.getAllByRole('link', { name: /^Open Item/ })).toHaveLength(6));
      });
    });

    it('covers a hidden photo opened from a link until Show once', async () => {
      shown = [two];
      window.history.replaceState({}, '', '/events?media=media-one');
      render(<EventsPage />);
      const dialog = await screen.findByRole('dialog', { name: 'First photo' });
      expect(within(dialog).getByRole('heading', { name: 'You hid this photo' })).toBeInTheDocument();
      expect(within(dialog).getByText('Hidden only for you. Others in Welcome can still see it.')).toBeInTheDocument();
      expect(within(dialog).queryByTestId('player')).toBeNull();
      expect(within(dialog).getByRole('button', { name: 'Report…' })).toBeInTheDocument();
      fireEvent.click(within(dialog).getByRole('button', { name: 'Show once' }));
      expect(within(dialog).getByTestId('player')).toBeInTheDocument();
      expect(within(dialog).queryByRole('button', { name: 'Hide' })).toBeNull();
      shown = [one, two];
      fireEvent.click(within(dialog).getByRole('button', { name: 'Unhide' }));
      await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/hidden-items/hide-one'));
      expect(await screen.findByRole('button', { name: 'Hide' })).toBeInTheDocument();
    });
  });

  it('keeps gallery navigation when a filtered card is a nonpreferred member of the chosen group', async () => {
    window.history.replaceState({}, '', '/events?favorites_of=7&item=preferred-original');
    const group = { visible_count: 3, preferred_ulid: 'preferred-original', is_preferred: false };
    const filtered = { ...media, photo_versions: group };
    const preferred = { ...media, id: 12, ulid: 'preferred-original', title: 'Preferred original', photo_versions: { ...group, is_preferred: true } };
    const next = { ...media, id: 13, ulid: 'next-photo', title: 'Next filtered photo' };
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url.startsWith('/api/events/media?')) return { data: [filtered, next], meta: { ...meta, total: 2, last_page: 1, has_more: false } };
      if (url === '/api/events/media/preferred-original') return { data: preferred };
      if (url === '/api/events/media/next-photo') return { data: next };
      return implementation(url);
    });
    render(<EventsPage />);
    const dialog = await screen.findByRole('dialog', { name: 'Preferred original' });
    expect(within(dialog).getByText('Item 1 of 2')).toBeInTheDocument();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Next item' }));
    expect(await screen.findByRole('dialog', { name: 'Next filtered photo' })).toBeInTheDocument();
    expect(window.location.search).toContain('favorites_of=7');
  });

  it('opens favorite links and clears a denied media request without starting playback', async () => {
    window.history.replaceState({}, '', '/events?media=forbidden');
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/events/media/forbidden' ? Promise.reject('You cannot view this media.') : implementation(url));
    render(<EventsPage />);
    expect(await screen.findByRole('alert')).toHaveTextContent('You cannot view this media.');
    expect(screen.queryByTestId('player')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Dismiss' }));
    await waitFor(() => expect(screen.queryByRole('alert')).toBeNull());
    expect(window.location.search).toBe('');
  });

  it('shows access errors and no controls if initialization is denied', async () => {
    jest.mocked(fetchWrapper.get).mockRejectedValue('Event access is unavailable.');
    render(<EventsPage />);
    expect(await screen.findByRole('alert')).toHaveTextContent('Event access is unavailable.');
    expect(screen.queryByRole('button', { name: 'Manage events' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Create event' })).toBeNull();
    expect(screen.queryByLabelText('Event')).toBeNull();
  });

  it('hides management controls from attendees and lists only available event choices', async () => {
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/events/settings' ? { data: { ...settings, is_admin: false, can_review: false } } : url === '/api/events' ? { data: [{ ...event, can_manage: false, can_edit: false }, { ...dinner, can_manage: false, can_edit: false }] } : implementation(url));
    render(<EventsPage />);
    await screen.findByRole('link', { name: 'Open Welcome video' });
    expect(screen.queryByRole('button', { name: 'Manage events' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Create event' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Manage featured curators' })).toBeNull();
    expect(within(screen.getByLabelText('Event')).getAllByRole('option').map((option) => option.textContent)).toEqual(['All events', 'Welcome', 'Dinner']);
  });

  it('gives a host the guest list, review and pins of their own event, and nothing site-wide', async () => {
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    const photo = (id: number, extra: object) => ({ ...media, id, ulid: `photo-${id}`, purpose: 'event', type: 'photo', title: `Photo ${id}`, owned: false, ...extra });
    const pending = photo(1, { under_review: true, review: { pending: true, review_url: '/api/events/media/photo-1/review', rejects_copies: false, review_version: 'v1', requires_original_check: false, original_filename: 'a.jpg' } });
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/events/settings' ? { data: { ...settings, is_admin: false, can_review: true, pending_review_count: 1 } }
      : url === '/api/events' ? { data: [{ ...event, can_edit: false }, { ...dinner, can_manage: false, can_edit: false }] }
        : url.startsWith('/api/events/media?') ? { data: [pending, photo(2, {}), photo(3, { event: { ulid: dinner.ulid, name: dinner.name } })], meta: { ...meta, last_page: 1, has_more: false, total: 3 } } : implementation(url));
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true });
    window.history.replaceState({}, '', '/events?event_ulid=event-one');
    render(<EventsPage />);
    expect(await screen.findByRole('link', { name: 'Guest list' })).toHaveAttribute('href', '/events/event-one/guests');
    expect(screen.getByRole('link', { name: 'Awaiting review (1)' })).toBeInTheDocument();
    for (const name of ['Manage events', 'Tag media']) expect(screen.queryByRole('button', { name })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Edit event' })).toBeNull();

    // Another person's published photo can be pinned here, but not merged, moved or tagged.
    fireEvent.click(await screen.findByRole('button', { name: 'Select' }));
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select Photo 2' }));
    expect(screen.getByRole('button', { name: 'Pin to top' })).toBeEnabled();
    expect(screen.queryByRole('button', { name: /^Move/ })).toBeNull();
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select Photo 2' }));
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select Photo 3' }));
    expect(screen.queryByRole('button', { name: 'Pin to top' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));

    fireEvent.click(screen.getByRole('button', { name: 'Reject Photo 1' }));
    expect(screen.getByRole('alertdialog')).not.toHaveTextContent('same verified original');
    fireEvent.click(screen.getByRole('button', { name: 'Confirm rejection' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/events/media/photo-1/review', { action: 'reject', notes: null, review_version: 'v1', pending_event_review: true }));
  });

  it('names the only accessible Event instead of offering a choice, without narrowing the listing', async () => {
    localStorage.setItem('vora:events:view', 'details');
    const elsewhere = { ...media, id: 12, ulid: 'media-two', title: 'Earlier upload', owned: true, uploader: attendees[0], event: { ulid: 'event-left', name: 'Rehearsal' } };
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/events/settings' ? { data: { ...settings, is_admin: false, can_review: false } }
      : url === '/api/events' ? { data: [{ ...event, can_manage: false, can_edit: false }] }
        : url.startsWith('/api/events/media?') ? { data: [media, elsewhere], meta: { ...meta, last_page: 1, has_more: false, total: 2 } } : implementation(url));
    render(<EventsPage />);
    expect(await screen.findByText('Welcome video')).toBeInTheDocument();
    // The same listing as before: the viewer's own upload from an Event they have left stays, and says where it is.
    expect(jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url.startsWith('/api/events/media?')).map(([url]) => url)).toEqual(['/api/events/media?page=1']);
    expect(screen.getByText(/Alex · Rehearsal/)).toBeInTheDocument();
    expect(screen.queryByText(/Sam · Welcome/)).toBeNull();
    // No picker, no "All events" and no Events tab: the Event is named, with its details.
    expect(screen.queryByLabelText('Event')).toBeNull();
    expect(screen.queryByRole('option', { name: 'All events' })).toBeNull();
    expect(screen.getByText('Welcome', { selector: 'p' })).toBeInTheDocument();
    expect(screen.getByText('Welcome gathering')).toBeInTheDocument();
    const tabs = screen.getByRole('navigation', { name: 'Event navigation' });
    expect(within(tabs).queryByRole('link', { name: 'Events' })).toBeNull();
    expect(within(tabs).getByRole('link', { name: 'All media' })).toHaveAttribute('aria-current', 'page');
    // Upload starts on it; the upload page still asks for Submit before anyone sees the files.
    expect(screen.getByRole('link', { name: 'Add photos & videos' })).toHaveAttribute('href', '/upload?event=event-one');
    // Searching by title or date needs no choice first, and only then names the Event.
    fireEvent.click(screen.getByRole('button', { name: 'Filter media' }));
    expect(screen.queryByText('Select an event to search by title or date.')).toBeNull();
    fireEvent.change(screen.getByLabelText('Title contains'), { target: { value: 'toast' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));
    expect(Object.fromEntries(new URLSearchParams(window.location.search))).toEqual({ title: 'toast', event_ulid: 'event-one' });
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media?page=1&event_ulid=event-one&title=toast'));
  });
  it('hides disabled Favorite and Library controls while retaining event browsing', async () => {
    localStorage.setItem('vora:events:view', 'details');
    jest.mocked(readInitialData).mockReturnValue({ instance: { modules: { favorites: false, library: false } } });
    render(<EventsPage />);
    await screen.findByRole('link', { name: 'Open Welcome video, No preview' });
    expect(screen.queryByRole('link', { name: 'Sam’s favorites' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Library' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Manage featured curators' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Favorite' })).toBeNull();
    expect(screen.queryByLabelText('Favorites by')).toBeNull();
    fireEvent.click(screen.getByRole('link', { name: 'Open Welcome video, No preview' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).queryByRole('button', { name: 'Save to Library' })).toBeNull();
    expect(within(dialog).queryByRole('button', { name: 'Favorite' })).toBeNull();
  });

  it('reveals filters on demand and clears attendee filters through URL navigation', async () => {
    render(<EventsPage />);
    await screen.findByRole('link', { name: 'Open Welcome video' });
    expect(screen.getByRole('option', { name: 'Welcome' })).toHaveValue(event.ulid);
    expect(screen.queryByLabelText('Uploaded by')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Filter media' }));
    expect(screen.getByLabelText('Uploaded by')).toBeInTheDocument();
    fireEvent.change(screen.getByLabelText('Uploaded by'), { target: { value: '7' } });
    fireEvent.click(screen.getByRole('button', { name: 'Filter media' }));
    expect(screen.queryByLabelText('Uploaded by')).not.toBeInTheDocument();
    expect(new URLSearchParams(window.location.search).get('attendee_id')).toBe('7');
    fireEvent.click(screen.getByRole('button', { name: 'Filter media' }));
    expect(screen.getByLabelText('Uploaded by')).toHaveValue('7');
    expect(await screen.findByRole('heading', { name: 'Uploads by Sam' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('link', { name: 'Clear filters' }));
    expect(window.location.search).not.toContain('attendee_id');
    expect(await screen.findByRole('heading', { name: 'All photos & videos' })).toBeInTheDocument();
  });

  it('uses one viewer history entry across items and returns to the gallery scroll position', async () => {
    const second = { ...media, id: 12, ulid: 'media-two', title: 'Second photo', type: 'photo', url: '/second' };
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url.startsWith('/api/events/media?') ? { data: [media, second], meta: { ...meta, last_page: 1, has_more: false, total: 2 } } : url === '/api/events/media/media-two' ? { data: second } : implementation(url));
    Object.defineProperty(window, 'scrollY', { configurable: true, value: 333 });
    render(<EventsPage />);
    const initialLength = window.history.length;
    fireEvent.click(await screen.findByRole('link', { name: 'Open Welcome video' }));
    await screen.findByRole('dialog');
    expect(window.history.length).toBe(initialLength + 1);
    fireEvent.click(screen.getByRole('button', { name: 'Next item' }));
    await screen.findByRole('heading', { name: 'Second photo' });
    expect(window.location.search).toContain('item=media-two');
    expect(window.history.length).toBe(initialLength + 1);
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(window.location.search).toBe('');
    await waitFor(() => expect(window.scrollTo).toHaveBeenCalledWith(0, 333));
  });

  it('returns to the tile of the last item shown when browsing moved past it', async () => {
    const second = { ...media, id: 12, ulid: 'media-two', title: 'Second photo', type: 'photo', url: '/second' };
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url.startsWith('/api/events/media?') ? { data: [media, second], meta: { ...meta, last_page: 1, has_more: false, total: 2 } } : url === '/api/events/media/media-two' ? { data: second } : implementation(url));
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('link', { name: 'Open Welcome video' }));
    await screen.findByRole('dialog');
    fireEvent.click(screen.getByRole('button', { name: 'Next item' }));
    await screen.findByRole('heading', { name: 'Second photo' });
    // Below the fold once the gallery is back where it was; the gallery may redraw its tiles on closing.
    const revealed: string[] = [];
    const rect = jest.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function (this: Element) {
      return (this.getAttribute('href')?.includes('item=media-two') ? { top: window.innerHeight + 200, bottom: window.innerHeight + 400 } : { top: 0, bottom: 0 }) as DOMRect;
    });
    Element.prototype.scrollIntoView = function (this: Element, options?: boolean | ScrollIntoViewOptions) {
      if (typeof options === 'object' && options.block === 'center') revealed.push(this.getAttribute('href') ?? '');
    };
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await waitFor(() => expect(revealed).toContain('/events?item=media-two'));
    rect.mockRestore();
    delete (Element.prototype as Partial<Element>).scrollIntoView;
  });

  it('closes a direct media link by replacing its URL without navigating away', async () => {
    window.history.replaceState({}, '', '/events?event_ulid=event-one&media=media-one');
    const back = jest.spyOn(window.history, 'back');
    render(<EventsPage />);
    await screen.findByRole('dialog');
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(window.location.search).toBe('?event_ulid=event-one');
    expect(back).not.toHaveBeenCalled();
    back.mockRestore();
  });

  it.each([
    { activation: 'pointer', detail: 1, restored: 546 },
    { activation: 'keyboard', detail: 0, restored: 224 },
  ])('restores the $activation activation position when native focus scrolls before click', async ({ detail, restored }) => {
    render(<EventsPage />);
    const link = await screen.findByRole('link', { name: 'Open Welcome video' });
    Object.defineProperty(window, 'scrollY', { configurable: true, value: 546 });
    fireEvent(link, new MouseEvent('pointerdown', { bubbles: true, button: 0 }));
    Object.defineProperty(window, 'scrollY', { configurable: true, value: 224 });
    fireEvent.click(link, { detail });
    await screen.findByRole('dialog');
    fireEvent.click(screen.getByRole('button', { name: 'Close' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    await waitFor(() => expect(window.scrollTo).toHaveBeenCalledWith(0, restored));
  });

  it('continues viewer navigation across gallery page boundaries with full detail loading', async () => {
    const second = { ...media, id: 12, ulid: 'media-two', title: 'Next page photo', type: 'photo', url: '/second' };
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url.startsWith('/api/events/media?page=2') ? { data: [second], meta: { ...meta, current_page: 2, has_more: false } } : url === '/api/events/media/media-two' ? { data: second } : implementation(url));
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('link', { name: 'Open Welcome video' }));
    await screen.findByRole('dialog');
    fireEvent.click(screen.getByRole('button', { name: 'Next item' }));
    expect(await screen.findByRole('heading', { name: 'Next page photo' })).toBeInTheDocument();
    expect(window.location.search).toContain('page=2');
    expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/media/media-two');
  });

  describe('warming the viewer\u2019s neighbours', () => {
    const RealImage = window.Image;
    const first = { ...media, type: 'photo', title: 'First photo', url: '/first-tile', video: null };
    const second = { ...media, id: 12, ulid: 'media-two', type: 'photo', title: 'Second photo', url: '/second-tile', video: null };
    const detailCalls = (ulid: string): number => jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url === `/api/events/media/${ulid}`).length;
    const listingCalls = (page: number): number => jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url.startsWith(`/api/events/media?page=${page}`)).length;
    const serve = (pages: Record<number, unknown[]>): void => {
      const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
      jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
        const page = /^\/api\/events\/media\?page=(\d+)/.exec(url)?.[1];
        if (page) return { data: pages[Number(page)] ?? [], meta: { ...meta, current_page: Number(page), last_page: Object.keys(pages).length, has_more: Number(page) < Object.keys(pages).length } };
        if (url === '/api/events/media/media-one') return { data: { ...first, url: '/first-full' } };
        if (url === '/api/events/media/media-two') return { data: { ...second, url: '/second-full' } };
        return implementation(url);
      });
    };
    beforeEach(() => {
      FakeImage.sources = [];
      FakeImage.created = [];
      Object.defineProperty(window, 'Image', { configurable: true, writable: true, value: FakeImage });
    });
    afterEach(() => {
      Object.defineProperty(window, 'Image', { configurable: true, writable: true, value: RealImage });
      Reflect.deleteProperty(navigator, 'connection');
    });

    const finishIncoming = async (): Promise<void> => {
      const [outgoing, incoming] = await waitFor(() => {
        const players = screen.getAllByTestId('player');
        expect(players).toHaveLength(2);
        return players;
      });
      expect(outgoing!.closest('.invisible')).toBeNull();
      expect(incoming!.closest('.invisible')).not.toBeNull();
      fireEvent.click(within(incoming!).getByText('Finish loading image'));
      expect(screen.getByTestId('player')).toBe(incoming);
      expect(incoming!.closest('.invisible')).toBeNull();
    };

    it('warms a hovered gallery thumbnail without downloading the grid on a passing pointer or touch', async () => {
      serve({ 1: [first, second] });
      render(<EventsPage />);
      const tile = await screen.findByRole('link', { name: 'Open First photo' });
      const other = screen.getByRole('link', { name: 'Open Second photo' });
      jest.useFakeTimers();
      const enter = (link: HTMLElement, pointerType: string) => {
        const event = new MouseEvent('pointerover', { bubbles: true });
        Object.defineProperty(event, 'pointerType', { value: pointerType });
        fireEvent(link, event);
      };
      try {
        enter(other, 'mouse');
        fireEvent.pointerOut(other);
        enter(tile, 'touch');
        await act(async () => { await jest.advanceTimersByTimeAsync(200); });
        expect(FakeImage.sources).toEqual([]);
        enter(tile, 'mouse');
        await act(async () => { await jest.advanceTimersByTimeAsync(200); });
        expect(FakeImage.sources).toEqual(['/first-full']);
        expect(detailCalls('media-two')).toBe(0);
        fireEvent.click(tile);
        await act(async () => {});
        expect(detailCalls('media-one')).toBe(1);
      } finally { jest.useRealTimers(); }
    });

    it('warms both neighbours and the visible alternates after loading, then reuses their detail and keeps the strip in place', async () => {
      const group = { visible_count: 6, preferred_ulid: first.ulid, is_preferred: true };
      const current = { ...first, photo_versions: group, url: '/current' };
      const alternate = (id: number) => ({ ...first, id, ulid: 'alternate-' + id, title: 'Alt ' + id,
        url: '/full-' + id, thumbnail_url: '/small-' + id, photo_versions: { ...group, is_preferred: false } });
      const variants = [current, ...[20, 21, 22, 23, 24].map(alternate)];
      const previous = { ...first, id: 100, ulid: 'previous', url: '/previous', title: 'Previous' };
      const shown = [previous, current, second];
      const get = jest.mocked(fetchWrapper.get).getMockImplementation()!;
      jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
        if (url.startsWith('/api/events/media?')) return { data: shown, meta: { ...meta, total: 3, has_more: false } };
        if (url === '/api/events/media/media-one/variants?page=1') return { data: variants, meta: { ...meta, total: 6 }, preferred_ulid: first.ulid };
        if (url === '/api/events/media/alternate-20/variants?page=1') return new Promise(() => {});
        const item = [...variants, ...shown].find((photo) => url === '/api/events/media/' + photo.ulid);
        return item ? { data: item } : get(url);
      });
      render(<EventsPage />);
      fireEvent.click(await screen.findByRole('link', { name: 'Open First photo' }));
      const strip = await screen.findByRole('region', { name: 'Photo versions' });
      const choice = await within(strip).findByRole('button', { name: /Show version 2/ });
      expect(FakeImage.sources).toEqual([]);
      fireEvent.click(screen.getByText('Finish loading image'));
      await waitFor(() => expect([...FakeImage.sources].sort()).toEqual(['/full-20', '/full-21', '/previous', '/second-tile']));
      const warming = FakeImage.created[FakeImage.sources.indexOf('/full-20')]!;
      fireEvent.click(choice);
      await finishIncoming();
      expect(warming.removeAttribute).not.toHaveBeenCalled();
      warming.onload?.();
      expect(warming.decode).toHaveBeenCalled();
      expect(detailCalls('alternate-20')).toBe(1);
      expect(screen.getByRole('button', { name: /Show version 2/ })).toHaveAttribute('aria-current', 'true');
    });

    it('waits for the shown photo, then uses the prefetched next detail instead of fetching it again', async () => {
      serve({ 1: [first, second] });
      render(<EventsPage />);
      fireEvent.click(await screen.findByRole('link', { name: 'Open First photo' }));
      const dialog = await screen.findByRole('dialog', { name: 'First photo' });
      expect(detailCalls('media-two')).toBe(0);

      fireEvent.click(within(dialog).getByRole('button', { name: 'Finish loading image' }));
      await waitFor(() => expect(FakeImage.sources).toEqual(['/second-full']));
      expect(detailCalls('media-two')).toBe(1);
      // The shown item is never fetched again as a neighbour.
      expect(detailCalls('media-one')).toBe(1);

      fireEvent.click(within(dialog).getByRole('button', { name: 'Next item' }));
      await finishIncoming();
      expect(await screen.findByRole('heading', { name: 'Second photo' })).toBeInTheDocument();
      expect(detailCalls('media-two')).toBe(1);
    });

    it('warms the next page at the last item and opens its first item from it', async () => {
      serve({ 1: [first], 2: [second] });
      render(<EventsPage />);
      fireEvent.click(await screen.findByRole('link', { name: 'Open First photo' }));
      fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Finish loading image' }));
      await waitFor(() => expect(FakeImage.sources).toEqual(['/second-full']));
      expect(listingCalls(2)).toBe(1);

      fireEvent.click(screen.getByRole('button', { name: 'Next item' }));
      await finishIncoming();
      expect(await screen.findByRole('heading', { name: 'Second photo' })).toBeInTheDocument();
      expect(window.location.search).toContain('page=2');
      expect(listingCalls(2)).toBe(1);
      expect(detailCalls('media-two')).toBe(1);
    });

    it('prefetches nothing when the viewer asked to save data', async () => {
      Object.defineProperty(navigator, 'connection', { configurable: true, value: { saveData: true } });
      serve({ 1: [first, second] });
      render(<EventsPage />);
      fireEvent.click(await screen.findByRole('link', { name: 'Open First photo' }));
      fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Finish loading image' }));
      await act(async () => {});
      expect(detailCalls('media-two')).toBe(0);
      expect(FakeImage.sources).toEqual([]);

      fireEvent.click(screen.getByRole('button', { name: 'Next item' }));
      await finishIncoming();
      expect(await screen.findByRole('heading', { name: 'Second photo' })).toBeInTheDocument();
      expect(detailCalls('media-two')).toBe(1);
    });

    it('drops prefetched details when the viewer closes, so reopening fetches afresh', async () => {
      serve({ 1: [first, second] });
      render(<EventsPage />);
      fireEvent.click(await screen.findByRole('link', { name: 'Open First photo' }));
      fireEvent.click(within(await screen.findByRole('dialog')).getByRole('button', { name: 'Finish loading image' }));
      await waitFor(() => expect(detailCalls('media-two')).toBe(1));
      fireEvent.click(screen.getByRole('button', { name: 'Close' }));
      await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

      fireEvent.click(await screen.findByRole('link', { name: 'Open Second photo' }));
      expect(await screen.findByRole('heading', { name: 'Second photo' })).toBeInTheDocument();
      expect(detailCalls('media-two')).toBe(2);
    });
  });

  it('silently refreshes review-pending listings and stops once shared', async () => {
    jest.useFakeTimers();
    let pending = true;
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url.startsWith('/api/events/media?') ? { data: [{ ...media, type: 'photo', url: '/photo', under_review: pending }], meta } : implementation(url));
    const { unmount } = render(<EventsPage />);
    try {
      await act(async () => {});
      expect(screen.getByText(/Awaiting review/)).toBeInTheDocument();
      pending = false;
      await act(async () => { jest.advanceTimersByTime(5_000); });
      expect(screen.queryByText('Awaiting review')).toBeNull();
      const count = jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url.startsWith('/api/events/media?')).length;
      await act(async () => { jest.advanceTimersByTime(60_000); });
      expect(jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url.startsWith('/api/events/media?'))).toHaveLength(count);
    } finally { unmount(); jest.useRealTimers(); }
  });

  it('refreshes active review/video transitions and stops on readiness or revocation', async () => {
    jest.useFakeTimers();
    window.history.replaceState({}, '', '/events?media=media-one');
    let stage = 0;
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url !== '/api/events/media/media-one') return implementation(url);
      if (stage === 3) throw new Error('Access removed.');
      return { data: { ...media, under_review: stage === 0, video: { status: stage === 2 ? 'ready' : 'processing', master_url: stage === 2 ? '/ready.m3u8' : null } } };
    });
    const { unmount } = render(<EventsPage />);
    try {
      await act(async () => {});
      expect(screen.getByText(/Sam · Welcome · Awaiting review/)).toBeInTheDocument();
      stage = 1;
      await act(async () => { jest.advanceTimersByTime(5_000); });
      expect(screen.getByText(/Sam · Welcome · Preparing video/)).toBeInTheDocument();
      stage = 2;
      await act(async () => { jest.advanceTimersByTime(5_000); });
      expect(screen.getByTestId('player')).toHaveTextContent('/ready.m3u8');
      await act(async () => { jest.advanceTimersByTime(60_000); });
      expect(jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url === '/api/events/media/media-one')).toHaveLength(3);
    } finally { unmount(); jest.useRealTimers(); }
  });

  it('bounds active polling, provides manual refresh, and cleans up when closed', async () => {
    jest.useFakeTimers();
    window.history.replaceState({}, '', '/events?media=media-one');
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/events/media/media-one' ? { data: { ...media, under_review: true } } : implementation(url));
    const { unmount } = render(<EventsPage />);
    try {
      await act(async () => {});
      for (let attempt = 0; attempt < EVENT_REFRESH_LIMIT; attempt += 1) await act(async () => { jest.advanceTimersByTime(eventRefreshDelay(attempt)); });
      expect(screen.getByText('Automatic updates have paused.')).toBeInTheDocument();
      expect(jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url === '/api/events/media/media-one')).toHaveLength(EVENT_REFRESH_LIMIT + 1);
      await act(async () => { jest.advanceTimersByTime(600_000); });
      expect(jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url === '/api/events/media/media-one')).toHaveLength(EVENT_REFRESH_LIMIT + 1);
      fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Check for updates' }));
      await act(async () => {});
      fireEvent.click(screen.getByRole('button', { name: 'Close' }));
      await act(async () => { jest.advanceTimersByTime(60_000); });
      expect(jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url === '/api/events/media/media-one')).toHaveLength(EVENT_REFRESH_LIMIT + 2);
    } finally { unmount(); jest.useRealTimers(); }
  });

  it('clears revoked detail playback and stops polling rather than retaining a stale item', async () => {
    jest.useFakeTimers();
    window.history.replaceState({}, '', '/events?media=media-one');
    let revoked = false;
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => {
      if (url !== '/api/events/media/media-one') return implementation(url);
      if (revoked) throw new Error('Access removed.');
      return { data: { ...media, under_review: true } };
    });
    const { unmount } = render(<EventsPage />);
    try {
      await act(async () => {});
      revoked = true;
      await act(async () => { jest.advanceTimersByTime(5_000); });
      expect(screen.queryByTestId('player')).toBeNull();
      expect(screen.getByRole('alert')).toHaveTextContent('Access removed.');
      await act(async () => { jest.advanceTimersByTime(60_000); });
      expect(jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url === '/api/events/media/media-one')).toHaveLength(2);
    } finally { unmount(); jest.useRealTimers(); }
  });

  it('pauses automatic requests while the tab is hidden', async () => {
    jest.useFakeTimers();
    window.history.replaceState({}, '', '/events?media=media-one');
    const implementation = jest.mocked(fetchWrapper.get).getMockImplementation()!;
    jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/events/media/media-one' ? { data: { ...media, under_review: true } } : implementation(url));
    const { unmount } = render(<EventsPage />);
    try {
      await act(async () => {});
      Object.defineProperty(document, 'hidden', { configurable: true, value: true });
      await act(async () => { jest.advanceTimersByTime(5_000); });
      expect(jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url === '/api/events/media/media-one')).toHaveLength(1);
      Object.defineProperty(document, 'hidden', { configurable: true, value: false });
      await act(async () => { jest.advanceTimersByTime(5_000); });
      expect(jest.mocked(fetchWrapper.get).mock.calls.filter(([url]) => url === '/api/events/media/media-one')).toHaveLength(2);
    } finally { unmount(); Reflect.deleteProperty(document, 'hidden'); jest.useRealTimers(); }
  });

  it('provides a selectable joining URL when clipboard access fails', async () => {
    window.history.replaceState({}, '', '/events?event_ulid=event-one');
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText: jest.fn().mockRejectedValue(new Error('Denied')) } });
    render(<EventsPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Copy joining link' }));
    expect(await screen.findByLabelText('Joining link')).toHaveValue(`${window.location.origin}/events/join/event-one`);
    expect(screen.getByLabelText('Joining link')).toHaveAttribute('readonly');
  });

});
