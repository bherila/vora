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
    post: jest.fn(),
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

  expect(screen.queryByRole('link', { name: 'Edit' })).toBeNull();
  expect(screen.queryByRole('button', { name: 'Delete' })).toBeNull();
});

it('does not render an untrusted owner profile URL as a link', () => {
  const item = mediaItem(false);
  item.owner = { ...item.owner!, href: 'javascript:alert(1)' };
  mockReadInitialData.mockReturnValue({ mediaView: item });

  render(<MediaViewPage />);

  expect(screen.getByText('by Uploader')).toBeInTheDocument();
  expect(screen.queryByRole('link', { name: /Uploader|View profile/ })).not.toBeInTheDocument();
});

it('tells the owner an upload is not submitted, instead of the review notice', () => {
  mockReadInitialData.mockReturnValue({ mediaView: { ...mediaItem(true), submitted: false, under_review: true } });

  render(<MediaViewPage />);

  expect(screen.getByText('Not submitted yet. Only you can see this until you submit it.')).toBeInTheDocument();
  expect(screen.queryByText(/awaiting review/)).toBeNull();
});

it('links the owner to the edit page instead of opening a dialog', () => {
  mockReadInitialData.mockReturnValue({ mediaView: mediaItem(true) });

  render(<MediaViewPage />);

  expect(screen.getByRole('link', { name: 'Edit' })).toHaveAttribute('href', '/m/01HZX5MEDIA/edit');
  expect(screen.queryByRole('button', { name: 'Edit' })).toBeNull();
  expect(screen.queryByRole('dialog')).toBeNull();
});

it('uses an alert dialog with the existing recovery wording before deleting', async () => {
  mockReadInitialData.mockReturnValue({ mediaView: mediaItem(true) });
  jest.mocked(fetchWrapper.delete).mockResolvedValue({ success: true });

  render(<MediaViewPage />);

  // Delete is in the header's More actions menu, never a button beside Edit.
  expect(screen.queryByRole('button', { name: 'Delete' })).toBeNull();
  fireEvent.click(screen.getByRole('button', { name: 'More actions' }));
  fireEvent.click(await screen.findByRole('menuitem', { name: /Delete/ }));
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
    is_mine: false, from_copy: false, can_edit: false, can_delete: false, can_use_as_cover: false, can_report: true,
    author: { id: 9, display_name: 'Aunt May', avatar_url: null }, image: null, created_at: null,
    ...overrides,
  };
}

it('keeps captions from another copy out of chapters and drops the moment on access revocation', async () => {
  mockReadInitialData.mockReturnValue({ mediaView: videoWithMoments(true) });
  const get = jest.mocked(fetchWrapper.get);
  get.mockResolvedValueOnce({ data: [pendingMoment({
    frame_status: 'ready', from_copy: true, caption: 'Borrowed caption',
    image: { full_url: '/full', thumb_url: '/thumb', provisional: false },
  })] }).mockResolvedValueOnce({ data: [] });
  render(<MediaViewPage />);

  fireEvent.click(await screen.findByRole('button', { name: 'Open the moment at 1:01' }));
  expect(within(screen.getByRole('dialog')).getByText('Borrowed caption')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Start a chapter here' })).toBeNull();
  fireEvent.focus(window);
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
  expect(screen.queryByText('Borrowed caption')).toBeNull();
  expect(screen.queryByRole('button', { name: 'Open the moment at 1:01' })).toBeNull();
});

it('keeps polling for pending frames after a failed request', async () => {
  jest.useFakeTimers();
  const jitter = jest.spyOn(Math, 'random').mockReturnValue(0.5);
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
    // The shared poller doubles the interval on failure.
    await act(async () => { await jest.advanceTimersByTimeAsync(10_000); });
    expect(get).toHaveBeenCalledTimes(2);
    await act(async () => { await jest.advanceTimersByTimeAsync(10_000); });
    expect(get).toHaveBeenCalledTimes(3);
    expect(screen.queryByText('Frame being prepared')).toBeNull();
  } finally {
    jitter.mockRestore();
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

it('keeps deletion and a way back to Your media when profiles are disabled', async () => {
  mockReadInitialData.mockReturnValue({ mediaView: mediaItem(true), instance: { modules: { galleries: false } } });
  render(<MediaViewPage />);
  expect(screen.getByRole('link', { name: 'Back to Your media' })).toHaveAttribute('href', '/me/media');
  fireEvent.click(screen.getByRole('button', { name: 'More actions' }));
  expect(await screen.findByRole('menuitem', { name: /Delete/ })).toBeInTheDocument();
  expect(screen.queryByRole('link', { name: 'Edit' })).toBeNull();
});

it('keeps page navigation available when a video occupies the stage', () => {
  mockReadInitialData.mockReturnValue({ mediaView: videoWithMoments(false) });
  const { container } = render(<MediaViewPage />);
  expect(container.querySelector('[data-immersive-media]')).toBeNull();
});

it('marks itself immersive and lets a tap on the media bring back the header on a phone held sideways', () => {
  mockReadInitialData.mockReturnValue({ mediaView: mediaItem(true) });
  const { container } = render(<MediaViewPage />);
  expect(container.querySelector('[data-immersive-media]')).not.toBeNull();
  const header = container.querySelector('header');
  expect(header).toHaveAttribute('data-revealed', 'false');
  fireEvent.click(container.querySelector('[data-test="media-stage"]') as HTMLElement);
  expect(header).toHaveAttribute('data-revealed', 'true');
});

it('hides an item from the menu, covers it in place, and shows it once without unhiding', async () => {
  jest.mocked(fetchWrapper.post).mockResolvedValue({ data: { ulid: 'hide-one', whole_photo: true, next_ulid: null } });
  jest.mocked(fetchWrapper.delete).mockResolvedValue({});
  mockReadInitialData.mockReturnValue({ mediaView: { ...mediaItem(false), can_hide: true, favorited: false, viewer_hidden: null } });
  const { container } = render(<MediaViewPage />);
  fireEvent.click(screen.getByRole('button', { name: /favorite/i }));
  await waitFor(() => expect(screen.getByRole('button', { name: /favorite/i })).toHaveAttribute('aria-pressed', 'true'));
  fireEvent.click(screen.getByRole('button', { name: 'More actions' }));
  fireEvent.click(await screen.findByRole('menuitem', { name: 'Hide' }));
  expect(await screen.findByRole('heading', { name: 'You hid this photo' })).toBeInTheDocument();
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/hidden-items', { media: '01HZX5MEDIA', scope: 'photo' });
  expect(container.querySelector('[data-test="media-stage"]')).toBeNull();

  fireEvent.click(screen.getByRole('button', { name: 'Show once' }));
  expect(container.querySelector('[data-test="media-stage"]')).not.toBeNull();
  expect(screen.getByRole('button', { name: /favorite/i })).toHaveAttribute('aria-pressed', 'true');
  expect(fetchWrapper.delete).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'More actions' }));
  fireEvent.click(await screen.findByRole('menuitem', { name: 'Unhide' }));
  await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/hidden-items/hide-one'));
});
