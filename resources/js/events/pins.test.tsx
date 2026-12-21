import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { toast } from 'sonner';

import { EventsPage } from '@/events/page';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(), put: jest.fn(), delete: jest.fn() } }));
jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));
jest.mock('sonner', () => ({ Toaster: () => null, toast: { success: jest.fn(), error: jest.fn() } }));
jest.mock('@/media/MediaPlayer', () => ({ MediaPlayer: () => <div data-testid="player" /> }));
jest.mock('@/events/sharedFiles', () => ({ registerShareTarget: jest.fn() }));

const event = { ulid: 'event-one', name: 'Wedding', description: null, visibility: 'everyone', timezone: 'UTC', starts_at: null, ends_at: null, can_manage: true, member_ids: [] };
const sam = { id: 7, display_name: 'Sam' };
const base = { character_id: null, type: 'photo', purpose: 'event', mime_type: 'image/jpeg', size_bytes: 5, audience: 'specific', discoverable: false, upload_status: 'ready', url: null, thumbnail_url: null, video: null, interests: [], character: null, created_at: null, event: { ulid: event.ulid, name: event.name }, uploader: sam, owned: false, download_url: null, favorited: false, pinned: false };
const ceremony = { ...base, id: 1, ulid: 'ceremony', title: 'Full ceremony', type: 'video', mime_type: 'video/mp4', video_duration_ms: 2_538_000 };
const dance = { ...base, id: 2, ulid: 'dance', title: 'First dance' };
const cake = { ...base, id: 3, ulid: 'cake', title: 'Cake' };
const rows = [ceremony, dance, cake];
const url = '/api/admin/events/event-one/pins';

let pinned: typeof rows;

function visit(isAdmin: boolean, search = '') {
  window.history.replaceState({}, '', `/events${search}`);
  jest.mocked(fetchWrapper.get).mockImplementation(async (path) => {
    if (path === '/api/events') return { data: [event] };
    if (path === '/api/events/attendees') return { data: [sam] };
    if (path === '/api/events/settings') return { data: { is_admin: isAdmin, viewer_id: 3, featured_curators: [] } };
    if (path === '/api/events/event-one/pins') return { data: pinned };
    if (path.startsWith('/api/events/media?')) return { data: rows.map((row) => ({ ...row, pinned: pinned.some((pin) => pin.id === row.id) })), meta: { current_page: 1, last_page: 1, per_page: 24, total: 3, has_more: false }, tags: [] };
    const item = rows.find((row) => path === `/api/events/media/${row.ulid}`);
    if (item) return { data: item };
    throw new Error(`Unexpected URL ${path}`);
  });
  return render(<EventsPage />);
}

/** A save the test settles itself, to see the page before the server answers. */
function heldSave() {
  let settle: { resolve: (value: unknown) => void; reject: (reason: unknown) => void } | undefined;
  jest.mocked(fetchWrapper.post).mockImplementation((path) => path === url
    ? new Promise((resolve, reject) => { settle = { resolve, reject }; })
    : Promise.resolve({}));
  return {
    resolve: async (items: typeof rows) => { pinned = items; await act(async () => settle!.resolve({ data: items })); },
    reject: async (reason: unknown) => { await act(async () => settle!.reject(reason)); },
  };
}

const section = () => screen.findByRole('region', { name: 'Pinned' });
const pinnedOrder = async () => within(await section()).getAllByRole('link').map((link) => link.getAttribute('aria-label'));

describe('pinned Event media', () => {
  beforeEach(() => {
    jest.resetAllMocks();
    localStorage.clear();
    window.scrollTo = jest.fn();
    jest.mocked(readInitialData).mockReturnValue({});
    pinned = [ceremony, dance];
  });

  it('shows pins in order above the gallery, where they also stay', async () => {
    visit(false);
    expect(await pinnedOrder()).toEqual(['Open Full ceremony', 'Open First dance']);
    expect(within(await section()).getByText('42:18')).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'Open Full ceremony' })).toHaveLength(2);
    expect((await section()).compareDocumentPosition(screen.getByRole('link', { name: 'Open Cake' })) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
  });

  it('gives attendees no way to pin, unpin or arrange', async () => {
    visit(false, '?item=ceremony');
    expect(await screen.findByRole('dialog')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Pinned' })).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Pin to top' })).not.toBeInTheDocument();
    expect(screen.queryByText('Arrange')).not.toBeInTheDocument();
  });

  it('gives attendees no pin action for a selection', async () => {
    visit(false);
    fireEvent.click(await screen.findByRole('button', { name: 'Select' }));
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select Cake' }));
    expect(screen.queryByRole('button', { name: /^(Un)?pin/i })).not.toBeInTheDocument();
  });

  it('hides the section when nothing is pinned or a filter is on', async () => {
    pinned = [];
    const { unmount } = visit(true);
    await screen.findByRole('link', { name: 'Open Cake' });
    expect(screen.queryByRole('region', { name: 'Pinned' })).not.toBeInTheDocument();
    unmount();
    pinned = [ceremony];
    visit(true, '?source=official');
    await screen.findByRole('link', { name: 'Open Cake' });
    expect(screen.queryByRole('region', { name: 'Pinned' })).not.toBeInTheDocument();
  });

  it('toggles from the viewer at once and keeps the confirmed state', async () => {
    const save = heldSave();
    visit(true, '?item=cake');
    const button = await screen.findByRole('button', { name: 'Pin to top' });
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/events/event-one/pins'));
    await act(async () => {});
    fireEvent.click(button);
    expect(screen.getByRole('button', { name: 'Pinned' })).toHaveAttribute('aria-pressed', 'true');
    expect(fetchWrapper.post).toHaveBeenCalledWith(url, { action: 'pin', files: ['cake'] });
    // A second press waits for the first.
    fireEvent.click(screen.getByRole('button', { name: 'Pinned' }));
    expect(jest.mocked(fetchWrapper.post).mock.calls.filter(([path]) => path === url)).toHaveLength(1);
    await save.resolve([ceremony, dance, cake]);
    fireEvent.click(screen.getByRole('button', { name: 'Pinned' }));
    expect(screen.getByRole('button', { name: 'Pin to top' })).toHaveAttribute('aria-pressed', 'false');
    expect(fetchWrapper.post).toHaveBeenLastCalledWith(url, { action: 'unpin', files: ['cake'] });
    await save.resolve([ceremony, dance]);
    expect(screen.getByRole('button', { name: 'Pin to top' })).toBeInTheDocument();
  });

  it('returns to the last confirmed state and says why when the server refuses', async () => {
    const save = heldSave();
    visit(true, '?item=ceremony');
    fireEvent.click(await screen.findByRole('button', { name: 'Pinned' }));
    expect(screen.getByRole('button', { name: 'Pin to top' })).toBeInTheDocument();
    await save.reject('Only admins can pin.');
    expect(screen.getByRole('button', { name: 'Pinned' })).toBeInTheDocument();
    expect(toast.error).toHaveBeenCalledWith('Only admins can pin.');
  });

  it('pins a selection, and offers Unpin when all of it is pinned', async () => {
    const save = heldSave();
    visit(true);
    await section();
    fireEvent.click(screen.getByRole('button', { name: 'Select' }));
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select First dance' }));
    expect(screen.getByRole('button', { name: 'Unpin' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select Cake' }));
    fireEvent.click(screen.getByRole('button', { name: 'Pin to top' }));
    expect(fetchWrapper.post).toHaveBeenCalledWith(url, { action: 'pin', files: ['dance', 'cake'] });
    expect(await pinnedOrder()).toEqual(['Open Full ceremony', 'Open First dance', 'Open Cake']);
    await save.resolve([ceremony, dance, cake]);
    expect(toast.success).toHaveBeenCalledWith('Pinned to the top of Wedding.');
  });

  it('stops at six pins', async () => {
    pinned = [ceremony, dance, ...[4, 5, 6, 7].map((id) => ({ ...dance, id, ulid: `extra-${id}`, title: `Extra ${id}` }))];
    visit(true, '?item=cake');
    const button = await screen.findByRole('button', { name: 'Pin to top' });
    await waitFor(() => expect(button).toBeDisabled());
    expect(screen.getByText('This event has 6 pins. Unpin one first.')).toBeInTheDocument();
  });

  it('arranges pins at once, keeps focus on the moved card and undoes a refused order', async () => {
    const save = heldSave();
    visit(true);
    fireEvent.click(within(await section()).getByRole('button', { name: 'Arrange' }));
    expect(screen.getByRole('button', { name: 'Move Full ceremony earlier' })).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: 'Move Full ceremony later' }));
    expect(await pinnedOrder()).toEqual(['Open First dance', 'Open Full ceremony']);
    expect(screen.getByRole('button', { name: 'Move Full ceremony earlier' })).toHaveFocus();
    expect(fetchWrapper.post).toHaveBeenCalledWith(url, { action: 'reorder', files: ['dance', 'ceremony'] });
    await save.reject('The pins changed. Check for updates and try again.');
    expect(await pinnedOrder()).toEqual(['Open Full ceremony', 'Open First dance']);
    fireEvent.click(screen.getByRole('button', { name: 'Unpin First dance' }));
    expect(await pinnedOrder()).toEqual(['Open Full ceremony']);
    await save.resolve([ceremony]);
    expect(await pinnedOrder()).toEqual(['Open Full ceremony']);
  });
});
