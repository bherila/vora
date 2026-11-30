import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';
import type { MediaItem } from '@/media/types';

import { MediaViewPage } from './view';

const mockReadInitialData = jest.fn();

jest.mock('@/initialData', () => ({
  readInitialData: () => mockReadInitialData(),
}));
jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    patch: jest.fn(),
    delete: jest.fn(),
    put: jest.fn(),
    get: jest.fn((url: string) => Promise.resolve(url.includes('/moments')
      ? { data: [] }
      : { data: { analysed: false, suggestions: [] } })),
  },
}));
jest.mock('@/media/MediaPlayer', () => {
  const { useEffect } = jest.requireActual<typeof import('react')>('react');
  const { VideoPlayback } = jest.requireActual<typeof import('@/media/videoPlayback')>('@/media/videoPlayback');
  const { createFakeVideo } = jest.requireActual<typeof import('@/media/videoPlaybackTestUtils')>('@/media/videoPlaybackTestUtils');

  function MockMediaPlayer({ item, onPlayback }: { item: MediaItem; onPlayback?: ((playback: InstanceType<typeof VideoPlayback> | null) => void) | undefined }) {
    useEffect(() => {
      if (onPlayback === undefined) {
        return undefined;
      }
      onPlayback(new VideoPlayback(createFakeVideo().video));
      return () => onPlayback(null);
    }, [onPlayback]);
    return <div>Player for {item.title}</div>;
  }

  return { MediaPlayer: MockMediaPlayer };
});
jest.mock('@/components/favorite-button', () => ({ FavoriteButton: () => null }));
jest.mock('@/components/report-button', () => ({ ReportButton: () => null }));
jest.mock('sonner', () => ({
  Toaster: () => null,
  toast: {
    success: jest.fn(),
    error: jest.fn(),
  },
}));

function mediaItem(editable: boolean): MediaItem {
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
    under_review: false,
    url: '/media.jpg',
    thumbnail_url: null,
    video: null,
    interests: [],
    character: null,
    created_at: null,
    owner: {
      id: editable ? 3 : 8,
      display_name: editable ? 'Owner' : 'Uploader',
      avatar_url: null,
      href: editable ? '/me' : '/users/8',
      is_self: editable,
    },
    can_report: !editable,
  };

  if (editable) {
    item.original_filename = 'owner-file.jpg';
    item.editable = {
      title: 'Gallery item',
      character_id: null,
      audience: 'everyone',
      audience_user_ids: [],
      discoverable: true,
      characters: [{ id: 12, display_name: 'Kira' }],
    };
  }

  return item;
}

beforeEach(() => {
  jest.clearAllMocks();
});

it('does not render owner controls when the visitor payload omits editable data', () => {
  mockReadInitialData.mockReturnValue({ mediaView: mediaItem(false) });

  render(<MediaViewPage />);

  expect(screen.queryByRole('button', { name: 'Edit' })).toBeNull();
  expect(screen.queryByRole('button', { name: 'Delete' })).toBeNull();
});

it('does not render an untrusted owner profile URL as a link', () => {
  const item = mediaItem(false);
  item.owner = { ...item.owner!, href: 'javascript:alert(1)' };
  mockReadInitialData.mockReturnValue({ mediaView: item });

  render(<MediaViewPage />);

  expect(screen.getByText('Uploader')).toBeInTheDocument();
  expect(screen.queryByRole('link', { name: /Uploader|View profile/ })).not.toBeInTheDocument();
});

it('offers the owner the complete single-item edit form and saves through the existing endpoint', async () => {
  const item = mediaItem(true);
  mockReadInitialData.mockReturnValue({ mediaView: item });
  jest.mocked(fetchWrapper.patch).mockResolvedValue({
    success: true,
    data: { ...item, title: 'Updated title' },
  });

  render(<MediaViewPage />);

  fireEvent.click(screen.getByRole('button', { name: 'Edit' }));
  const dialog = screen.getByRole('dialog', { name: 'Edit media' });
  expect(within(dialog).getByLabelText('Title')).toHaveValue('Gallery item');
  expect(within(dialog).getByLabelText('Character')).toHaveValue('');
  expect(within(dialog).getByLabelText('Who can see this?')).toHaveValue('everyone');
  expect(within(dialog).getByRole('checkbox', { name: /List in discovery/ })).toBeChecked();

  fireEvent.change(within(dialog).getByLabelText('Title'), { target: { value: 'Updated title' } });
  fireEvent.click(within(dialog).getByRole('button', { name: 'Save changes' }));

  await waitFor(() => expect(fetchWrapper.patch).toHaveBeenCalledWith('/api/media/7', {
    title: 'Updated title',
    audience: 'everyone',
    audience_user_ids: [],
    discoverable: true,
  }));
  expect(await screen.findByRole('heading', { name: 'Updated title' })).toBeInTheDocument();
});

it('uses an alert dialog with the existing recovery wording before deleting', async () => {
  mockReadInitialData.mockReturnValue({ mediaView: mediaItem(true) });
  jest.mocked(fetchWrapper.delete).mockResolvedValue({ success: true });

  render(<MediaViewPage />);

  fireEvent.click(screen.getByRole('button', { name: 'Delete' }));
  const alert = screen.getByRole('alertdialog', { name: 'Delete this item?' });
  expect(within(alert).getByText('It will be hidden from your profile and retained for admin recovery.')).toBeInTheDocument();
  fireEvent.click(within(alert).getByRole('button', { name: 'Delete' }));

  await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/media/7'));
  expect(await screen.findByText('Media deleted.')).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Return to your profile' })).toHaveAttribute('href', '/me');
});

it('shows the video toolbar once a video stream is attached, and not for photos', async () => {
  mockReadInitialData.mockReturnValue({
    mediaView: { ...mediaItem(false), type: 'video', video: { status: 'ready', master_url: '/api/media/7/hls/master.m3u8' } },
  });
  const { unmount } = render(<MediaViewPage />);

  expect(await screen.findByRole('toolbar', { name: 'Video controls' })).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Next frame' })).toBeInTheDocument();
  unmount();

  mockReadInitialData.mockReturnValue({ mediaView: mediaItem(false) });
  render(<MediaViewPage />);
  expect(screen.queryByRole('toolbar', { name: 'Video controls' })).toBeNull();
});

it('shows chapters beside the video and lets the uploader edit them', async () => {
  const chapters = [{ start_ms: 0, title: 'Christmas' }, { start_ms: 60_000, title: 'Birthday' }];
  mockReadInitialData.mockReturnValue({
    mediaView: {
      ...mediaItem(true),
      type: 'video',
      video: { status: 'ready', master_url: '/api/media/7/hls/master.m3u8' },
      chapters,
      can_edit_chapters: true,
      chapters_vtt_url: '/api/media/by-ulid/01HZX5MEDIA/chapters.vtt',
      video_duration_ms: 600_000,
    },
  });
  jest.mocked(fetchWrapper.put).mockResolvedValue({ data: [{ start_ms: 0, title: 'Christmas' }] });
  render(<MediaViewPage />);

  const nav = await screen.findByRole('navigation', { name: 'Chapters' });
  expect(within(nav).getAllByRole('button')).toHaveLength(2);
  fireEvent.click(screen.getByRole('button', { name: /Edit chapters/ }));
  fireEvent.click(screen.getByRole('button', { name: 'Delete chapter 2' }));
  fireEvent.click(screen.getByRole('button', { name: 'Save chapters' }));

  await waitFor(() => expect(within(screen.getByRole('navigation', { name: 'Chapters' })).getAllByRole('button')).toHaveLength(1));
  expect(screen.queryByRole('heading', { name: 'Edit chapters' })).toBeNull();
});

it('offers visitors no chapter editing', async () => {
  mockReadInitialData.mockReturnValue({
    mediaView: { ...mediaItem(false), type: 'video', video: { status: 'ready', master_url: '/x.m3u8' }, chapters: [], can_edit_chapters: false },
  });
  render(<MediaViewPage />);

  await screen.findByRole('toolbar', { name: 'Video controls' });
  expect(screen.queryByRole('button', { name: /chapters/i })).toBeNull();
  expect(screen.queryByRole('navigation', { name: 'Chapters' })).toBeNull();
});

function videoWithMoments(canEditChapters: boolean) {
  return {
    ...mediaItem(canEditChapters),
    type: 'video' as const,
    video: { status: 'ready' as const, master_url: '/x.m3u8' },
    chapters: [],
    can_edit_chapters: canEditChapters,
    video_duration_ms: 600_000,
  };
}

function pendingMoment(overrides: Record<string, unknown> = {}) {
  return {
    ulid: '01MOMENT', time_ms: 61_068, caption: null, visibility: 'shared', frame_status: 'pending',
    is_mine: false, can_edit: false, can_delete: false, can_use_as_cover: false, can_report: true,
    author: { id: 9, display_name: 'Aunt May', avatar_url: null }, image: null, created_at: null,
    ...overrides,
  };
}

it('keeps polling for pending frames after a failed request', async () => {
  jest.useFakeTimers();
  try {
    mockReadInitialData.mockReturnValue({ mediaView: videoWithMoments(false) });
    const get = jest.mocked(fetchWrapper.get);
    const ready = { ...pendingMoment(), frame_status: 'ready', image: { full_url: '/full', thumb_url: '/thumb', provisional: false } };
    get.mockReset();
    get.mockResolvedValueOnce({ data: [pendingMoment()] })
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValueOnce({ data: [ready] });
    render(<MediaViewPage />);
    expect(await screen.findByText('Frame being prepared')).toBeInTheDocument();

    await act(async () => { await jest.advanceTimersByTimeAsync(10_000); });
    expect(get).toHaveBeenCalledTimes(2);
    await act(async () => { await jest.advanceTimersByTimeAsync(10_000); });
    expect(get).toHaveBeenCalledTimes(3);
    expect(screen.queryByText('Frame being prepared')).toBeNull();
  } finally {
    jest.useRealTimers();
  }
});

it('does not offer to start a chapter from a moment while the chapter editor is open', async () => {
  mockReadInitialData.mockReturnValue({ mediaView: videoWithMoments(true) });
  jest.mocked(fetchWrapper.get).mockImplementation((url: string) => Promise.resolve(url.includes('/moments')
    ? { data: [pendingMoment({ frame_status: 'ready', image: { full_url: '/full', thumb_url: '/thumb', provisional: false } })] }
    : { data: { analysed: false, suggestions: [] } }));
  render(<MediaViewPage />);

  fireEvent.click(await screen.findByRole('button', { name: 'Open the moment at 1:01' }));
  expect(within(screen.getByRole('dialog')).getByRole('button', { name: 'Start a chapter here' })).toBeInTheDocument();
  fireEvent.keyDown(screen.getByRole('dialog'), { key: 'Escape' });
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

  fireEvent.click(screen.getByRole('button', { name: /Add chapters/ }));
  fireEvent.click(screen.getByRole('button', { name: 'Open the moment at 1:01' }));
  expect(within(screen.getByRole('dialog')).queryByRole('button', { name: 'Start a chapter here' })).toBeNull();
});
