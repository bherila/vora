import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';

import { LibraryItemPage } from './item-page';
import { LibraryItemView } from './LibraryItemView';
import { libraryItemHref, libraryReturnPath } from './links';
import type { LibraryCollection, LibraryItem } from './types';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(), put: jest.fn(), delete: jest.fn() } }));
jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));
jest.mock('@/components/protected-image', () => ({ ProtectedImage: () => <span>Image preview</span> }));
jest.mock('@/media/MediaPlayer', () => ({ MediaPlayer: () => <span>Media player</span> }));
jest.mock('sonner', () => ({ Toaster: () => null, toast: { success: jest.fn(), error: jest.fn() } }));

const get = jest.mocked(fetchWrapper.get);
const remove = jest.mocked(fetchWrapper.delete);
const bootstrap = jest.mocked(readInitialData);

const note: LibraryItem = {
  ulid: 'my-note', title: 'Received note', body: 'Private text received elsewhere.', source: 'note',
  owned: true, available: true, downloadable: false, member_ids: [], collection_ulids: ['my-collection'], media: null, created_at: null,
};
const collection: LibraryCollection = {
  ulid: 'my-collection', name: 'Received from Lyra', description: null, owned: true, member_ids: [],
  related_persona: null, related_persona_unavailable: false,
};
const savedVideo = (downloadable: boolean, size: number): LibraryItem => ({ ...note, source: 'saved', body: null, downloadable, media: {
  id: 11, ulid: 'video-one', character_id: null, type: 'video', purpose: 'event', title: 'Saved video',
  mime_type: 'video/mp4', size_bytes: size, audience: 'specific', discoverable: false,
  upload_status: 'ready', url: null, thumbnail_url: null, video: null, interests: [], character: null, created_at: null,
} });

describe('LibraryItemPage', () => {
  let collections: LibraryCollection[];
  let currentNote: LibraryItem;

  beforeEach(() => {
    jest.clearAllMocks();
    Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent });
    window.history.replaceState({}, '', '/library/items/my-note');
    collections = [collection];
    currentNote = note;
    bootstrap.mockImplementation(() => ({ libraryItem: { enabled: true, item: currentNote } }));
    get.mockImplementation(async (url) => {
      if (url === '/api/library/collections') return { data: collections };
      if (url === '/api/library/items/my-note') return { data: currentNote };
      return { data: [] };
    });
    remove.mockResolvedValue({ success: true });
  });

  it('renders the item from bootstrap data as a page with a link back to the originating collection', async () => {
    window.history.replaceState({}, '', `/library/items/my-note?from=${encodeURIComponent('/library?collection=my-collection')}`);
    render(<LibraryItemPage />);
    expect(screen.getByRole('heading', { level: 1, name: 'Received note' })).toBeInTheDocument();
    expect(screen.getByText('Private text received elsewhere.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Back to Library' })).toHaveAttribute('href', '/library?collection=my-collection');
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(await screen.findByText('Received from Lyra')).toBeInTheDocument();
    expect(get).not.toHaveBeenCalledWith('/api/library/items/my-note');
  });

  it('distinguishes removing collection membership from removing the Library item', async () => {
    remove.mockImplementation(async () => { currentNote = { ...note, collection_ulids: [] }; return { success: true }; });
    render(<LibraryItemPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Remove from Received from Lyra' }));
    await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/library/items/my-note/collections/my-collection'));
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Remove from Received from Lyra' })).toBeNull());
    expect(screen.getByText('Private text received elsewhere.')).toBeInTheDocument();
    expect(remove).toHaveBeenCalledTimes(1);
  });

  it('keeps saved items private while allowing organization into shared collections', async () => {
    currentNote = { ...note, source: 'saved' };
    collections = [{ ...collection, member_ids: [8] }];
    render(<LibraryItemPage />);
    expect(screen.getByText(/Saved items are visible only to you, including in shared collections/)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Share' })).toBeNull();
    expect(await screen.findByRole('button', { name: 'Remove from Received from Lyra' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Edit' })).toBeInTheDocument();
  });

  it('offers an individual original download for a retained video even when new storage is disabled', () => {
    currentNote = savedVideo(true, 3 * 1024 ** 3);
    bootstrap.mockImplementation(() => ({ libraryItem: { enabled: false, item: currentNote } }));
    render(<LibraryItemPage />);
    expect(screen.getByRole('link', { name: 'Download' })).toHaveAttribute('href', '/api/library/items/my-note/download');
    expect(screen.queryByRole('button', { name: 'Edit' })).toBeNull();
  });

  it('keeps a saved item whose uploader stopped downloads viewable without a download link', () => {
    currentNote = savedVideo(false, 1024);
    render(<LibraryItemPage />);
    expect(screen.getByText('Media player')).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: 'Download' })).toBeNull();
  });

  it('shares the item from the page with a link to the item page', async () => {
    render(<LibraryItemPage />);
    fireEvent.click(screen.getByRole('button', { name: 'Share' }));
    const dialog = await screen.findByRole('dialog');
    expect(within(dialog).getByLabelText('Link for recipients')).toHaveValue(`${window.location.origin}/library/items/my-note`);
  });

  it('links to the neighbouring items in the Library view it came from', () => {
    const from = encodeURIComponent('/library?collection=my-collection');
    bootstrap.mockImplementation(() => ({ libraryItem: { enabled: true, item: currentNote, neighbours: {
      previous: { ulid: 'newer-note', href: `/library/items/newer-note?from=${from}`, type: 'note', image_url: null },
      next: null,
    } } }));
    render(<LibraryItemPage />);

    expect(screen.getByRole('navigation', { name: 'Library' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Previous note' })).toHaveAttribute('href', `/library/items/newer-note?from=${from}`);
    expect(screen.queryByRole('link', { name: /^Next/ })).toBeNull();
  });

  it('shows no item navigation without neighbours', () => {
    render(<LibraryItemPage />);
    expect(screen.queryByRole('navigation', { name: 'Library' })).toBeNull();
  });

  it('shows an unavailable message without bootstrap data', () => {
    bootstrap.mockImplementation(() => ({}));
    render(<LibraryItemPage />);
    expect(screen.getByText('This item is unavailable.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Back to Library' })).toHaveAttribute('href', '/library');
  });
});

describe('LibraryItemView', () => {
  const props = { collections: [collection], enabled: true, onItemChanged: jest.fn(), onShare: jest.fn(), onRemoved: jest.fn() };

  beforeEach(() => {
    jest.clearAllMocks();
    Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent });
    remove.mockResolvedValue({ success: true });
  });

  it('guards unsaved title and note edits against leaving the page', () => {
    render(<LibraryItemView item={note} {...props} />);
    const unload = (): Event => {
      const event = new Event('beforeunload', { cancelable: true });
      window.dispatchEvent(event);
      return event;
    };
    expect(unload().defaultPrevented).toBe(false);
    fireEvent.click(screen.getByRole('button', { name: 'Edit' }));
    expect(unload().defaultPrevented).toBe(false);
    fireEvent.change(screen.getByLabelText('Note'), { target: { value: 'Changed text' } });
    expect(unload().defaultPrevented).toBe(true);
    fireEvent.click(screen.getByRole('button', { name: 'Cancel editing' }));
    expect(unload().defaultPrevented).toBe(false);
  });

  it('confirms removal and then leaves the page', async () => {
    render(<LibraryItemView item={note} {...props} />);
    fireEvent.click(screen.getByRole('button', { name: 'Remove from Library' }));
    const dialog = screen.getByRole('alertdialog');
    expect(props.onRemoved).not.toHaveBeenCalled();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Remove from Library' }));
    await waitFor(() => expect(remove).toHaveBeenCalledWith('/api/library/items/my-note'));
    await waitFor(() => expect(props.onRemoved).toHaveBeenCalledTimes(1));
  });
});

describe('Library item links', () => {
  const origin = 'https://vora.example';

  it('returns only to the Library page itself', () => {
    expect(libraryReturnPath('/library?section=saved', '', origin)).toBe('/library?section=saved');
    expect(libraryReturnPath(null, `${origin}/library?collection=abc`, origin)).toBe('/library?collection=abc');
    expect(libraryReturnPath(null, 'https://elsewhere.example/library?collection=abc', origin)).toBe('/library');
    expect(libraryReturnPath('https://elsewhere.example/library', '', origin)).toBe('/library');
    expect(libraryReturnPath('//elsewhere.example/library', '', origin)).toBe('/library');
    expect(libraryReturnPath('/library/items/OTHER', '', origin)).toBe('/library');
    expect(libraryReturnPath('/libraryx', '', origin)).toBe('/library');
    expect(libraryReturnPath('/feed', `${origin}/library?section=notes`, origin)).toBe('/library');
    expect(libraryReturnPath(null, 'not a url', origin)).toBe('/library');
  });

  it('builds item page links with an optional return path', () => {
    expect(libraryItemHref('01ABC')).toBe('/library/items/01ABC');
    expect(libraryItemHref('01ABC', '/library?section=saved')).toBe('/library/items/01ABC?from=%2Flibrary%3Fsection%3Dsaved');
  });
});
