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

const event = { ulid: 'event-one', name: 'Wedding', description: null, visibility: 'everyone', timezone: 'UTC', starts_at: null, ends_at: null, can_manage: true, can_edit: true, member_ids: [] };
const sam = { id: 7, display_name: 'Sam' };
const base = { character_id: null, type: 'photo', purpose: 'event', mime_type: 'image/jpeg', size_bytes: 5, audience: 'specific', discoverable: false, upload_status: 'ready', url: null, thumbnail_url: null, video: null, interests: [], character: null, created_at: null, event: { ulid: event.ulid, name: event.name }, uploader: sam, owned: false, download_url: null, favorited: false, pinned: false };
const ceremony = { ...base, id: 1, ulid: 'ceremony', title: 'Full ceremony', type: 'video', mime_type: 'video/mp4', video_duration_ms: 2_538_000 };
const dance = { ...base, id: 2, ulid: 'dance', title: 'First dance' };
const cake = { ...base, id: 3, ulid: 'cake', title: 'Cake' };
const rows = [ceremony, dance, cake];
const url = '/api/events/event-one/pins';

const reception = { ...event, ulid: 'event-two', name: 'Reception' };
const speech = { ...base, id: 9, ulid: 'speech', title: 'Best speech', event: { ulid: reception.ulid, name: reception.name } };

let pinned: typeof rows;
let events: Array<typeof event>;
/** Replaces how the pins of the first Event load, to hold a listing back. */
let listPins: (() => Promise<{ data: typeof rows }>) | undefined;

function visit(manages: boolean, search = '', isAdmin = manages) {
  window.history.replaceState({}, '', `/events${search}`);
  jest.mocked(fetchWrapper.get).mockImplementation(async (path) => {
    if (path === '/api/events') return { data: events.map((entry) => ({ ...entry, can_manage: manages, can_edit: isAdmin })) };
    if (path === '/api/events/attendees') return { data: [sam] };
    if (path === '/api/events/settings') return { data: { is_admin: isAdmin, can_review: manages, viewer_id: 3, featured_curators: [] } };
    if (path === '/api/events/event-one/pins') return listPins ? listPins() : { data: pinned };
    if (path === '/api/events/event-two/pins') return { data: [speech] };
    if (path.startsWith('/api/events/media?')) return { data: rows.map((row) => ({ ...row, pinned: pinned.some((pin) => pin.id === row.id) })), meta: { current_page: 1, last_page: 1, per_page: 24, total: 3, has_more: false }, tags: [] };
    const item = rows.find((row) => path === `/api/events/media/${row.ulid}`);
    if (item) return { data: item };
    throw new Error(`Unexpected URL ${path}`);
  });
  return render(<EventsPage />);
}

/** A promise the test settles itself. */
function held<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((done) => { resolve = done; });
  return { promise, resolve: async (value: T) => { await act(async () => resolve(value)); } };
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

const sent = () => jest.mocked(fetchWrapper.post).mock.calls.filter(([path]) => path === url).map(([, body]) => body);
const listings = () => jest.mocked(fetchWrapper.get).mock.calls.filter(([path]) => path === '/api/events/event-one/pins').length;
const arrange = async () => fireEvent.click(within(await section()).getByRole('button', { name: 'Arrange' }));
const press = (name: string) => fireEvent.click(screen.getByRole('button', { name }));
const section = () => screen.findByRole('region', { name: 'Pinned' });
const pinnedOrder = async () => within(await section()).getAllByRole('link').map((link) => link.getAttribute('aria-label'));

describe('pinned Event media', () => {
  beforeEach(() => {
    jest.resetAllMocks();
    localStorage.clear();
    window.scrollTo = jest.fn();
    jest.mocked(readInitialData).mockReturnValue({});
    rows.splice(0, rows.length, ceremony, dance, cake);
    pinned = [ceremony, dance];
    events = [event];
    listPins = undefined;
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

  it('lets a host who is not an admin pin from the viewer, without the names of who viewed the item', async () => {
    const save = heldSave();
    visit(true, '?item=cake', false);
    fireEvent.click(await screen.findByRole('button', { name: 'Pin to top' }));
    expect(sent()).toEqual([{ action: 'pin', files: ['cake'] }]);
    await save.resolve([...pinned, cake]);
    expect(jest.mocked(fetchWrapper.get).mock.calls.some(([path]) => path.startsWith('/api/admin/'))).toBe(false);
    expect(screen.queryByText('Who viewed this')).not.toBeInTheDocument();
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
    await screen.findByRole('button', { name: 'Pin to top' });
    await act(async () => {});
    press('Pin to top');
    expect(screen.getByRole('button', { name: 'Pinned' })).toHaveAttribute('aria-pressed', 'true');
    expect(sent()).toEqual([{ action: 'pin', files: ['cake'] }]);
    await save.resolve([ceremony, dance, cake]);
    expect(screen.getByRole('button', { name: 'Pinned' })).toBeInTheDocument();
  });

  it('sends quick presses in order, so the last one counts', async () => {
    const save = heldSave();
    visit(true, '?item=cake');
    await screen.findByRole('button', { name: 'Pin to top' });
    await act(async () => {});
    press('Pin to top');
    press('Pinned');
    expect(screen.getByRole('button', { name: 'Pin to top' })).toHaveAttribute('aria-pressed', 'false');
    expect(sent()).toEqual([{ action: 'pin', files: ['cake'] }]);
    await save.resolve([ceremony, dance, cake]);
    expect(screen.getByRole('button', { name: 'Pin to top' })).toBeInTheDocument();
    expect(sent()).toEqual([{ action: 'pin', files: ['cake'] }, { action: 'unpin', files: ['cake'] }]);
    await save.resolve([ceremony, dance]);
    expect(screen.getByRole('button', { name: 'Pin to top' })).toBeInTheDocument();
  });

  it('returns to the last confirmed state and says why when the server refuses', async () => {
    const save = heldSave();
    visit(true, '?item=ceremony');
    await screen.findByRole('button', { name: 'Pinned' });
    await act(async () => {});
    // The page undoes the change itself: the listing that follows never answers here.
    listPins = () => new Promise(() => {});
    press('Pinned');
    expect(screen.getByRole('button', { name: 'Pin to top' })).toBeInTheDocument();
    await save.reject('Only admins can pin.');
    expect(screen.getByRole('button', { name: 'Pinned' })).toBeInTheDocument();
    expect(toast.error).toHaveBeenCalledWith('Only admins can pin.');
  });

  it('ignores a listing that was requested before a change', async () => {
    const save = heldSave();
    const early = held<{ data: typeof rows }>();
    listPins = () => early.promise;
    visit(true, '?item=cake');
    await screen.findByRole('button', { name: 'Pin to top' });
    expect(listings()).toBe(1);
    listPins = () => new Promise(() => {});
    press('Pin to top');
    await save.resolve([ceremony, dance, cake]);
    await early.resolve({ data: [ceremony, dance] });
    expect(screen.getByRole('button', { name: 'Pinned' })).toBeInTheDocument();
    // Another listing replaces the one that was ignored.
    expect(listings()).toBe(2);
  });

  it('keeps a change with its Event when another one is opened before it is saved', async () => {
    events = [event, reception];
    const save = heldSave();
    visit(true, '?event_ulid=event-one');
    await arrange();
    press('Unpin First dance');
    const go = (ulid: string) => act(async () => {
      window.history.replaceState({}, '', `/events?event_ulid=${ulid}`);
      window.dispatchEvent(new PopStateEvent('popstate'));
    });
    await go('event-two');
    expect(await pinnedOrder()).toEqual(['Open Best speech']);
    await save.resolve([ceremony]);
    expect(await pinnedOrder()).toEqual(['Open Best speech']);
    listPins = () => new Promise(() => {});
    await go('event-one');
    expect(await pinnedOrder()).toEqual(['Open Full ceremony']);
  });

  it('lets an admin unpin an item that attendees cannot see, but not pin one', async () => {
    const save = heldSave();
    const hidden = { ...cake, under_review: true, pinned: true };
    rows[2] = hidden;
    visit(true, '?item=cake');
    // The section leaves it out, so the item itself says that it is pinned.
    await screen.findByRole('button', { name: 'Pinned' });
    await act(async () => {});
    press('Pinned');
    expect(sent()).toEqual([{ action: 'unpin', files: ['cake'] }]);
    await save.resolve([ceremony, dance]);
    expect(screen.queryByRole('button', { name: /^Pin/ })).not.toBeInTheDocument();
  });

  it('lets an admin unpin an item they hid from their own view', async () => {
    pinned = [dance];
    const hidden = { ...cake, pinned: true, viewer_hidden: { ulid: 'hide-one', whole_photo: true, next_ulid: null } };
    rows[2] = hidden;
    visit(true, '?item=cake');
    jest.mocked(fetchWrapper.post).mockResolvedValue({ data: [dance] });
    const dialog = await screen.findByRole('dialog', { name: 'Cake' });
    expect(within(dialog).queryByRole('button', { name: 'Pinned' })).toBeNull();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Show once' }));
    fireEvent.click(within(dialog).getByRole('button', { name: 'Pinned' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith(url, { action: 'unpin', files: ['cake'] }));
    expect(await within(dialog).findByRole('button', { name: 'Pin to top' })).toBeInTheDocument();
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
    await arrange();
    listPins = () => new Promise(() => {});
    expect(screen.getByRole('button', { name: 'Move Full ceremony earlier' })).toBeDisabled();
    screen.getByRole('button', { name: 'Move Full ceremony later' }).focus();
    press('Move Full ceremony later');
    expect(await pinnedOrder()).toEqual(['Open First dance', 'Open Full ceremony']);
    expect(screen.getByRole('button', { name: 'Move Full ceremony earlier' })).toHaveFocus();
    expect(sent()).toEqual([{ action: 'reorder', files: ['dance', 'ceremony'] }]);
    await save.reject('The pins changed. Check for updates and try again.');
    expect(await pinnedOrder()).toEqual(['Open Full ceremony', 'Open First dance']);
    expect(screen.getByRole('button', { name: 'Move Full ceremony later' })).toHaveFocus();
    expect(screen.queryByText(/is now 2 of 2/)).not.toBeInTheDocument();
  });

  it('moves a pin two places for two quick presses', async () => {
    pinned = [ceremony, dance, cake];
    const save = heldSave();
    visit(true);
    await arrange();
    press('Move Full ceremony later');
    press('Move Full ceremony later');
    expect(await pinnedOrder()).toEqual(['Open First dance', 'Open Cake', 'Open Full ceremony']);
    expect(sent()).toEqual([{ action: 'reorder', files: ['dance', 'ceremony', 'cake'] }]);
    await save.resolve([dance, ceremony, cake]);
    expect(await pinnedOrder()).toEqual(['Open First dance', 'Open Cake', 'Open Full ceremony']);
    expect(sent()[1]).toEqual({ action: 'reorder', files: ['dance', 'cake', 'ceremony'] });
    await save.resolve([dance, cake, ceremony]);
    expect(screen.getByText('Full ceremony is now 3 of 3.')).toBeInTheDocument();
  });

  it('ignores a listing that answers while later changes are waiting', async () => {
    pinned = [ceremony, dance, cake];
    const save = heldSave();
    visit(true);
    await arrange();
    const stale = held<{ data: typeof rows }>();
    listPins = () => stale.promise;
    press('Move First dance earlier');
    await save.resolve([dance, ceremony, cake]);
    press('Move Full ceremony later');
    press('Move Full ceremony earlier');
    await save.resolve([dance, cake, ceremony]);
    await stale.resolve({ data: [ceremony, dance, cake] });
    expect(await pinnedOrder()).toEqual(['Open First dance', 'Open Full ceremony', 'Open Cake']);
    expect(sent()[2]).toEqual({ action: 'reorder', files: ['dance', 'ceremony', 'cake'] });
  });

  it('unpins while arranging, says so and keeps focus in the section', async () => {
    const save = heldSave();
    visit(true);
    await arrange();
    screen.getByRole('button', { name: 'Unpin First dance' }).focus();
    press('Unpin First dance');
    expect(await pinnedOrder()).toEqual(['Open Full ceremony']);
    expect(screen.getByRole('button', { name: 'Unpin Full ceremony' })).toHaveFocus();
    await save.resolve([ceremony]);
    expect(screen.getByText('First dance is no longer pinned.')).toBeInTheDocument();
    press('Unpin Full ceremony');
    expect(screen.queryByRole('region', { name: 'Pinned' })).not.toBeInTheDocument();
    expect(screen.getByText('Nothing is pinned now.')).toHaveFocus();
    await save.resolve([]);
    expect(screen.getByText('Nothing is pinned now.')).toHaveFocus();
  });

  it('leaves focus alone when the person has moved on before a change is refused', async () => {
    const save = heldSave();
    visit(true);
    await arrange();
    press('Unpin First dance');
    const elsewhere = screen.getByRole('link', { name: 'Open Cake' });
    act(() => elsewhere.focus());
    await save.reject('No.');
    expect(await pinnedOrder()).toEqual(['Open Full ceremony', 'Open First dance']);
    expect(elsewhere).toHaveFocus();
  });

  describe('closing the viewer', () => {
    const scrolled: string[] = [];
    const rect = Element.prototype.getBoundingClientRect;
    let visible: (link: Element) => boolean;
    beforeEach(() => {
      scrolled.length = 0;
      Element.prototype.scrollIntoView = function (this: Element) { scrolled.push(this.getAttribute('aria-label') ?? ''); };
      Element.prototype.getBoundingClientRect = function (this: Element) { return new DOMRect(0, visible(this) ? 10 : 5_000, 50, 50); };
      window.requestAnimationFrame = (run) => { run(0); return 0; };
    });
    afterEach(() => {
      delete (Element.prototype as Partial<Element>).scrollIntoView;
      Element.prototype.getBoundingClientRect = rect;
    });
    const openAndClose = async () => {
      fireEvent.click(within(await section()).getByRole('link', { name: 'Open First dance' }));
      await screen.findByRole('dialog');
      await act(async () => {});
      await act(async () => { fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' }); });
      await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
      await act(async () => {});
    };

    it('stays at the pinned card it was opened from', async () => {
      visible = (link) => !!link.closest('[data-pinned-media]');
      visit(false);
      await openAndClose();
      expect(scrolled).toEqual([]);
    });

    it('goes to the tile among the days when neither is on screen', async () => {
      visible = () => false;
      visit(false);
      await openAndClose();
      expect(new Set(scrolled)).toEqual(new Set(['Open First dance']));
    });
  });
});
