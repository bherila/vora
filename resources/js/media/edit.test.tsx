import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { toast } from 'sonner';

import { fetchWrapper } from '@/fetchWrapper';
import type { EditableMedia, MediaItem } from '@/media/types';

import { MediaEditPage } from './edit';

const mockReadInitialData = jest.fn();

jest.mock('@/initialData', () => ({
  readInitialData: () => mockReadInitialData(),
}));
jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: jest.fn(() => Promise.resolve({ data: [] })),
    patch: jest.fn(),
  },
}));
jest.mock('sonner', () => ({ Toaster: () => null, toast: { success: jest.fn(), error: jest.fn() } }));

const mocked = fetchWrapper as jest.Mocked<typeof fetchWrapper>;

function mediaItem(editable: Partial<EditableMedia> = {}): MediaItem {
  return {
    id: 7,
    ulid: '01HZX5MEDIA',
    character_id: editable.character_id ?? null,
    type: 'photo',
    purpose: 'gallery',
    title: 'Gallery item',
    original_filename: 'owner-file.jpg',
    mime_type: 'image/jpeg',
    size_bytes: 100,
    audience: 'everyone',
    discoverable: true,
    upload_status: 'ready',
    under_review: false,
    url: '/media.jpg',
    thumbnail_url: null,
    video: null,
    interests: [],
    character: null,
    created_at: null,
    editable: {
      title: 'Gallery item',
      character_id: null,
      audience: 'everyone',
      audience_user_ids: [],
      discoverable: true,
      characters: [{ id: 12, display_name: 'Kira' }],
      ...editable,
    },
  };
}

function clickBack(): boolean {
  // fireEvent returns false when a handler called preventDefault.
  return fireEvent.click(screen.getByRole('link', { name: '← Back' }));
}

function unloadPrevented(): boolean {
  const event = new Event('beforeunload', { cancelable: true });
  window.dispatchEvent(event);
  return event.defaultPrevented;
}

describe('Edit media page', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    window.confirm = jest.fn(() => false);
  });

  it('renders the editor prefilled from the bootstrap data with a link back to the item', () => {
    mockReadInitialData.mockReturnValue({ mediaEdit: mediaItem() });
    render(<MediaEditPage navigate={jest.fn()} />);

    expect(screen.getByRole('heading', { level: 1, name: 'Edit media' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: '← Back' })).toHaveAttribute('href', '/m/01HZX5MEDIA');
    expect(screen.getByRole('link', { name: 'Cancel' })).toHaveAttribute('href', '/m/01HZX5MEDIA');
    expect(screen.getByRole('img', { name: 'Gallery item' })).toHaveAttribute('src', '/media.jpg');
    expect(screen.getByLabelText('Title')).toHaveValue('Gallery item');
    expect(screen.getByLabelText('Character')).toHaveValue('');
    expect(screen.getByLabelText('Who can see this?')).toHaveValue('everyone');
    expect(screen.getByRole('checkbox', { name: /List in discovery/ })).toBeChecked();
    expect(screen.queryByRole('dialog')).toBeNull();
  });

  it('shows an error instead of the form when the item could not be loaded', () => {
    mockReadInitialData.mockReturnValue({});
    render(<MediaEditPage navigate={jest.fn()} />);

    expect(screen.getByRole('alert')).toHaveTextContent('This media could not be loaded.');
    expect(screen.queryByLabelText('Title')).toBeNull();
  });

  it('leaves without asking when nothing changed', () => {
    mockReadInitialData.mockReturnValue({ mediaEdit: mediaItem() });
    render(<MediaEditPage navigate={jest.fn()} />);

    expect(clickBack()).toBe(true);
    expect(unloadPrevented()).toBe(false);
    expect(window.confirm).not.toHaveBeenCalled();
  });

  it('guards unsaved changes on unload and on the in-page links', () => {
    mockReadInitialData.mockReturnValue({ mediaEdit: mediaItem() });
    render(<MediaEditPage navigate={jest.fn()} />);

    fireEvent.change(screen.getByLabelText('Title'), { target: { value: 'Renamed' } });
    expect(unloadPrevented()).toBe(true);
    expect(clickBack()).toBe(false);
    expect(window.confirm).toHaveBeenCalledWith('Discard your unsaved changes to this media?');

    // Typing the original value back is no longer a change.
    fireEvent.change(screen.getByLabelText('Title'), { target: { value: 'Gallery item' } });
    expect(unloadPrevented()).toBe(false);

    fireEvent.click(screen.getByRole('checkbox', { name: /List in discovery/ }));
    (window.confirm as jest.Mock).mockReturnValue(true);
    expect(fireEvent.click(screen.getByRole('link', { name: 'Cancel' }))).toBe(true);
    // Once leaving is confirmed, the browser does not ask again.
    expect(unloadPrevented()).toBe(false);
  });

  it('shows and saves "Only me" for specific people with nobody picked', () => {
    mockReadInitialData.mockReturnValue({ mediaEdit: mediaItem({ audience: 'specific', audience_user_ids: [] }) });
    mocked.patch.mockImplementationOnce(() => new Promise(() => undefined));
    render(<MediaEditPage navigate={jest.fn()} />);

    const audience = screen.getByLabelText('Who can see this?');
    expect(audience).toHaveDisplayValue('Only me');
    fireEvent.change(audience, { target: { value: 'followers' } });
    fireEvent.change(audience, { target: { value: 'only-me' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save changes' }));

    expect(mocked.patch).toHaveBeenCalledWith('/api/media/7', expect.objectContaining({ audience: 'specific', audience_user_ids: [] }));
  });

  it('saves through the media endpoint and returns to the item', async () => {
    mockReadInitialData.mockReturnValue({ mediaEdit: mediaItem() });
    const navigate = jest.fn();
    let finish: (value: unknown) => void = () => undefined;
    mocked.patch.mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }));
    render(<MediaEditPage navigate={navigate} />);

    fireEvent.change(screen.getByLabelText('Title'), { target: { value: '  Updated title  ' } });
    fireEvent.change(screen.getByLabelText('Who can see this?'), { target: { value: 'followers' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save changes' }));

    expect(mocked.patch).toHaveBeenCalledWith('/api/media/7', {
      title: 'Updated title',
      audience: 'followers',
      audience_user_ids: [],
      discoverable: true,
    });
    expect(screen.getByRole('button', { name: 'Saving…' })).toBeDisabled();
    // A save in flight still counts as unsaved.
    (window.confirm as jest.Mock).mockClear();
    expect(clickBack()).toBe(false);
    expect(window.confirm).toHaveBeenCalled();

    await act(async () => { finish({ success: true, data: { ...mediaItem(), title: 'Updated title' } }); });

    expect(navigate).toHaveBeenCalledWith('/m/01HZX5MEDIA');
    expect(unloadPrevented()).toBe(false);
  });

  it('keeps the changes and reports the error when the save fails', async () => {
    mockReadInitialData.mockReturnValue({ mediaEdit: mediaItem() });
    const navigate = jest.fn();
    mocked.patch.mockRejectedValueOnce(new Error('The title field must not be greater than 255 characters.'));
    render(<MediaEditPage navigate={navigate} />);

    fireEvent.change(screen.getByLabelText('Title'), { target: { value: 'Renamed' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('The title field must not be greater than 255 characters.'));
    expect(navigate).not.toHaveBeenCalled();
    expect(screen.getByRole('button', { name: 'Save changes' })).toBeEnabled();
    expect(screen.getByLabelText('Title')).toHaveValue('Renamed');
    expect(unloadPrevented()).toBe(true);
  });

  it('lets privacy follow a selected character', async () => {
    mockReadInitialData.mockReturnValue({ mediaEdit: mediaItem() });
    mocked.patch.mockResolvedValueOnce({ success: true, data: mediaItem({ character_id: 12 }) });
    render(<MediaEditPage navigate={jest.fn()} />);

    fireEvent.change(screen.getByLabelText('Character'), { target: { value: '12' } });
    expect(screen.getByText('Privacy follows the selected character.')).toBeInTheDocument();
    expect(screen.queryByLabelText('Who can see this?')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() => expect(mocked.patch).toHaveBeenCalledWith('/api/media/7', { title: 'Gallery item', character_id: 12 }));
  });

  it('detaches an attached character before its own privacy can be set', async () => {
    mockReadInitialData.mockReturnValue({ mediaEdit: mediaItem({ character_id: 12 }) });
    mocked.patch.mockResolvedValueOnce({ success: true, data: mediaItem() });
    render(<MediaEditPage navigate={jest.fn()} />);

    expect(screen.getByLabelText('Character')).toHaveValue('12');
    fireEvent.change(screen.getByLabelText('Character'), { target: { value: '' } });
    expect(screen.getByText(/Detaching the character/)).toBeInTheDocument();
    expect(screen.queryByLabelText('Who can see this?')).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Save changes' }));

    await waitFor(() => expect(mocked.patch).toHaveBeenCalledWith('/api/media/7', { title: 'Gallery item', character_id: null }));
  });
});
