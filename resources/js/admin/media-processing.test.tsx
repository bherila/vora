import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { toast } from 'sonner';

import { MediaProcessingPage, STATUS_POLL_MS } from './media-processing';
import { mergePhotos, type PhotoToConvert } from './processing/photoList';
import { FOUND_CAP, PhotosTab } from './processing/PhotosTab';
import type { PhotosStatus, QueuedVideo, ReadyVideo, VideosStatus } from './processing/types';
import { FIRST_ROWS, VideosTab } from './processing/VideosTab';
import type { DerivativeCandidate, ScanPage } from './thumbnails/scan';

jest.mock('sonner', () => ({ toast: { error: jest.fn(), success: jest.fn(), info: jest.fn() }, Toaster: () => null }));

const NOW = Date.parse('2026-12-28T12:00:00Z');
const before = (seconds: number): string => new Date(NOW - seconds * 1000).toISOString();

function video(id: number, overrides: Partial<QueuedVideo> = {}): QueuedVideo {
  return {
    id, clip: false, private: false, name: `Video ${id}`, url: `/m/video-${id}`, uploader: 'Priya', event: 'Reunion', thumbnail_url: null,
    extension: 'mov', size_bytes: 1024 * 1024, duration_ms: 61_000, width: 3840, height: 2160, fps: 59.94, uploaded_at: before(600),
    state: 'waiting', since: null, failure: null, ...overrides,
  };
}

const failed = (id: number, overrides: Partial<NonNullable<QueuedVideo['failure']>> = {}): QueuedVideo => video(id, {
  state: 'failed',
  failure: { reason: 'incomplete', error: 'moov atom not found', attempts: 3, failed_at: before(1200), version: 'v12', ...overrides },
});

function videos(overrides: Partial<VideosStatus> = {}): VideosStatus {
  const none = { total: 0, items: [] };
  return {
    configured: true, read_at: before(5), read_failed: false, worker: { state: 'working', seen_at: before(40) }, max_attempts: 3,
    usual_wait_seconds: 180, needs_you: 0, attention: none, encoding: none, waiting: none, ready: none, ...overrides,
  };
}

function photos(overrides: Partial<PhotosStatus> = {}): PhotosStatus {
  return { needs_you: 0, missing: 0, checked_at: null, duplicates: null, ...overrides };
}

function photo(id: number, overrides: Partial<PhotoToConvert> = {}): PhotoToConvert {
  return { id, private: false, name: `Photo ${id}`, url: `/m/photo-${id}`, uploader: 'Marco', event: null, thumbnail_url: null, heic: false, size_bytes: 18 * 1024 * 1024, missing: ['thumbnail'], ...overrides };
}

function answer(status: number, body: unknown): Response {
  return { ok: status < 400, status, headers: new Headers(), text: async () => JSON.stringify(body) } as Response;
}

const fetchMock = jest.fn<Promise<Response>, [string, RequestInit?]>();
beforeEach(() => { fetchMock.mockReset(); global.fetch = fetchMock as unknown as typeof fetch; window.history.replaceState(null, '', '/admin/media/processing'); });
afterEach(() => { jest.useRealTimers(); });

describe('Videos', () => {
  const show = (status: VideosStatus, onChanged = jest.fn()) => ({ onChanged, ...render(<VideosTab videos={status} now={NOW} onChanged={onChanged} />) });

  test('says when the transcoder last checked in and what is where', () => {
    show(videos({
      encoding: { total: 2, items: [video(1, { state: 'encoding', since: before(192) }), video(2, { state: 'cloud', since: before(5400) })] },
      waiting: { total: 3, items: [video(3), video(4, { state: 'copying' }), video(5, { state: 'retrying', failure: { reason: 'unknown', error: '', attempts: 1, failed_at: before(60), version: 'v12' } })] },
    }));

    expect(screen.getByText('The transcoder is working')).toBeInTheDocument();
    expect(screen.getByText('It last checked in 40 seconds ago. The usual wait today is 3 minutes.')).toBeInTheDocument();
    const encoding = within(screen.getByRole('list', { name: /^Encoding now/ }));
    expect(encoding.getByText('On the server')).toBeInTheDocument();
    expect(encoding.getByText('3 min so far')).toBeInTheDocument();
    expect(encoding.getByText('The server takes over if this fails')).toBeInTheDocument();
    expect(encoding.getByText('1 hr 30 min so far')).toBeInTheDocument();
    const waiting = within(screen.getByRole('list', { name: /^Waiting/ }));
    expect(waiting.getByText('The transcoder can’t see it yet')).toBeInTheDocument();
    expect(waiting.getByText(/^Failed once at .*, trying again on its own$/)).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: /Needs you/ })).not.toBeInTheDocument();
  });

  test('explains a failure, shows the transcoder’s own words, and tries again', async () => {
    fetchMock.mockResolvedValue(answer(200, { success: true }));
    const { onChanged } = show(videos({ needs_you: 1, attention: { total: 1, items: [failed(7)] } }));

    expect(screen.getByText('Stopped after 3 tries')).toBeInTheDocument();
    expect(screen.getByText('The file is incomplete. The upload probably cut off, so ask Priya to upload it again.')).toBeInTheDocument();
    expect(screen.getByText('moov atom not found')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Open item' })).toHaveAttribute('href', '/m/video-7');

    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    expect(await screen.findByText('Back in line')).toBeInTheDocument();
    expect(fetchMock).toHaveBeenCalledWith('/api/admin/media/7/transcode-retry', expect.objectContaining({ method: 'POST' }));
    expect(onChanged).toHaveBeenCalledTimes(1);
  });

  test('a refused Try again says why and can be pressed again', async () => {
    fetchMock.mockResolvedValue(answer(409, { success: false, message: 'This video isn’t waiting any more. Refresh the list.' }));
    show(videos({ attention: { total: 1, items: [failed(7)] } }));
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('This video isn’t waiting any more. Refresh the list.'));
    expect(screen.getByRole('button', { name: 'Try again' })).toBeEnabled();
  });

  test('a stopped transcoder is an alert, and videos wait for it', () => {
    show(videos({ worker: { state: 'stopped', seen_at: before(3 * 3600) }, waiting: { total: 1, items: [video(1)] } }));

    expect(within(screen.getByRole('alert')).getByText('The transcoder hasn’t checked in for 3 hours')).toBeInTheDocument();
    expect(screen.getByText('Waiting for the transcoder')).toBeInTheDocument();
    expect(screen.queryByText('Every video is ready')).not.toBeInTheDocument();
  });

  test('without a status file it says that it can’t tell', () => {
    show(videos({ worker: { state: 'unknown', seen_at: null } }));
    expect(screen.getByText('This page can’t tell whether the transcoder is running')).toBeInTheDocument();
    expect(screen.queryByText('The transcoder is working')).not.toBeInTheDocument();
  });

  test('files that can’t be read, and a site without a transcoder', () => {
    const { unmount } = show(videos({ read_failed: true, read_at: before(120) }));
    expect(screen.getByRole('alert')).toHaveTextContent('What this shows of it is from 2 minutes ago.');
    unmount();
    show(videos({ configured: false }));
    expect(screen.getByText('Video encoding isn’t set up on this site')).toBeInTheDocument();
  });

  test('ready videos show the first rows, then all', () => {
    const items: ReadyVideo[] = Array.from({ length: FIRST_ROWS + 2 }, (_, index) => ({ ...video(index + 1), ready_at: before(300) }));
    show(videos({ ready: { total: items.length, items } }));

    expect(screen.getByText('Every video is ready')).toBeInTheDocument();
    const list = within(screen.getByRole('list', { name: /^Ready in the last/ }));
    expect(list.getAllByRole('listitem')).toHaveLength(FIRST_ROWS);
    expect(list.getAllByText('1:01 · 4K · 59.94 fps · 1.00 MB')[0]).toBeInTheDocument();
    expect(list.getAllByText('5 min')[0]).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: `Show all ${items.length}` }));
    expect(list.getAllByRole('listitem')).toHaveLength(items.length);
  });

  test('a video from a private chat has no name and no link', () => {
    show(videos({ waiting: { total: 1, items: [video(1, { private: true, name: null, url: null, event: null })] } }));
    expect(screen.getByText('Video in a private chat')).toBeInTheDocument();
    expect(screen.queryByRole('link')).not.toBeInTheDocument();
  });
});

describe('Photos', () => {
  const show = (props: Partial<Parameters<typeof PhotosTab>[0]> = {}) => {
    const onChanged = jest.fn();
    return { onChanged, ...render(<PhotosTab photos={photos()} now={NOW} onChanged={onChanged} scanIntervalMs={0} {...props} />) };
  };
  const found = (id: number, overrides: Partial<DerivativeCandidate> = {}): DerivativeCandidate => ({
    id, ulid: `ULID${id}`, type: 'photo', purpose: 'library', mime_type: 'image/jpeg', title: `Found ${id}`, original_filename: 'a.jpg', moderation_status: 'approved',
    created_at: null, issues: ['object_missing'], rebuildable: true, blocked_reason: null, user: { id: 1, name: 'Marco', email: null }, character_id: null, ...overrides,
  });
  const scanned = (data: DerivativeCandidate[], next: number | null = null, unchecked = 0): ScanPage => ({ data, meta: { scanned: 10, unchecked, next_cursor: next } });

  test('converts every missing copy, page after page, and keeps the failures', async () => {
    const fetchPage = jest.fn(async (cursor: number | null) => cursor === null
      ? { items: [photo(1, { heic: true, missing: ['display', 'thumbnail'] }), photo(2)], next: 2 }
      : { items: [photo(3, { missing: ['display'] })], next: null });
    const rebuild = jest.fn(async (id: number) => { if (id === 2) throw new Error('Could not read the original.'); });
    const { onChanged } = show({ photos: photos({ missing: 3 }), fetchPage, rebuild });

    expect(await screen.findByText('Nobody can view this photo')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Convert all 3 in this browser' }));

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('2 photos converted. Couldn’t convert 1 photo.'));
    expect(rebuild.mock.calls.map((call) => (call as unknown[]).slice(0, 2))).toEqual(expect.arrayContaining([[1, 'display'], [1, 'thumbnail'], [2, 'thumbnail'], [3, 'display']]));
    expect(screen.queryByText('Photo 1')).not.toBeInTheDocument();
    expect(screen.getByText('Couldn’t convert')).toBeInTheDocument();
    expect(screen.getByText('Could not read the original.')).toBeInTheDocument();
    expect(onChanged).toHaveBeenCalledTimes(1);
  });

  test('a failure early in a long run is still listed at the end', async () => {
    const pages = 6;
    const fetchPage = jest.fn(async (cursor: number | null) => {
      const start = cursor ?? 0;
      return { items: Array.from({ length: 50 }, (_, index) => photo(start + index + 1)), next: start + 50 < pages * 50 ? start + 50 : null };
    });
    const rebuild = jest.fn(async (id: number) => { if (id === 1) throw new Error('Could not read the original.'); });
    show({ photos: photos({ missing: pages * 50 }), fetchPage, rebuild });
    fireEvent.click(await screen.findByRole('button', { name: 'Convert all 300 in this browser' }));

    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('299 photos converted. Couldn’t convert 1 photo.'));
    expect(screen.getByText('Photo 1')).toBeInTheDocument();
    expect(screen.queryByText('Every photo has its copies')).not.toBeInTheDocument();
  });

  test('Stop ends the run and leaves the rest on the list', async () => {
    const rebuild = jest.fn((_id: number, _kind: string, signal: AbortSignal) => new Promise<void>((_resolve, reject) => {
      signal.addEventListener('abort', () => reject(new DOMException('Stopped', 'AbortError')));
    }));
    show({ photos: photos({ missing: 3 }), fetchPage: async () => ({ items: [photo(1), photo(2), photo(3)], next: null }), rebuild });
    fireEvent.click(await screen.findByRole('button', { name: 'Convert all 3 in this browser' }));
    expect(screen.getByRole('progressbar', { name: 'Photos converted' })).toHaveAttribute('max', '3');

    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Stop' })); });
    await waitFor(() => expect(screen.queryByRole('progressbar')).not.toBeInTheDocument());
    expect(rebuild).toHaveBeenCalledTimes(2);
    expect(screen.getAllByText('Not converted yet')).toHaveLength(3);
  });

  test('checking storage looks at both copies and adds what it finds', async () => {
    const scanPage = jest.fn(async (cursor: number | null, _type: string, _signal: AbortSignal, kind: string) => {
      if (kind === 'display') return scanned([found(5, { issues: ['oversized'] }), found(6, { rebuildable: false, blocked_reason: 'not_needed', issues: [] })]);
      return cursor === null ? scanned([found(4)], 50) : scanned([found(8, { rebuildable: false, blocked_reason: 'review_snapshot' })]);
    });
    show({ fetchPage: async () => ({ items: [], next: null }), scanPage });
    expect(await screen.findByText('Every photo has its copies')).toBeInTheDocument();
    expect(screen.getByText(/Storage hasn’t been checked yet\./)).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Check all photos' }));
    await waitFor(() => expect(toast.info).toHaveBeenCalledWith('Found 3 photos whose copies are lost or damaged.'));
    expect(scanPage.mock.calls.map(([cursor, type, , kind]) => [cursor, type, kind])).toEqual([[null, 'photo', 'thumbnail'], [50, 'photo', 'thumbnail'], [null, 'photo', 'display']]);
    expect(screen.getByText('It’s bigger than it should be, so it loads slowly')).toBeInTheDocument();
    expect(screen.queryByText('Found 6')).not.toBeInTheDocument();
    // The one waiting for a review can't be converted.
    expect(screen.getByText('Review this photo first')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Convert all 2 in this browser' })).toBeEnabled();
  });

  test('a storage check stops when it has found enough, and says when storage didn’t answer', async () => {
    const many = Array.from({ length: FOUND_CAP }, (_, index) => found(index + 1));
    const scanPage = jest.fn(async () => scanned(many, 500));
    const { unmount } = show({ fetchPage: async () => ({ items: [], next: null }), scanPage });
    fireEvent.click(await screen.findByRole('button', { name: 'Check all photos' }));
    await waitFor(() => expect(toast.info).toHaveBeenCalledWith('Convert these photos first, then check again for the rest.'));
    expect(scanPage).toHaveBeenCalledTimes(1);
    unmount();

    show({ fetchPage: async () => ({ items: [], next: null }), scanPage: async () => scanned([], null, 2) });
    fireEvent.click(await screen.findByRole('button', { name: 'Check all photos' }));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Storage didn’t answer for 4 copies. Check again later.'));
  });

  test('shows the duplicate check, and when it has stopped', async () => {
    const duplicates = { waiting: 9, oldest_at: before(240), worker: { state: 'working' as const, seen_at: before(5) } };
    const fetchPage = async () => ({ items: [], next: null });
    const { unmount } = show({ photos: photos({ duplicates }), fetchPage });
    expect(await screen.findByText('Checking 9 new photos for duplicates')).toBeInTheDocument();
    expect(screen.getByText(/The longest wait is 4 minutes\./)).toBeInTheDocument();
    unmount();
    show({ photos: photos({ duplicates: { ...duplicates, worker: { state: 'stopped', seen_at: before(7200) } } }), fetchPage });
    expect(await screen.findByText('The duplicate check hasn’t run for 2 hours')).toBeInTheDocument();
  });

  test('a photo in both lists keeps one row with both copies', () => {
    expect(mergePhotos([photo(1)], [photo(1, { missing: ['display'], extra: true, size_bytes: null }), photo(2)]))
      .toMatchObject([{ id: 1, missing: ['display', 'thumbnail'], extra: false, size_bytes: 18 * 1024 * 1024 }, { id: 2 }]);
  });
});

describe('The page', () => {
  const body = { success: true, data: { now: new Date(NOW).toISOString(), videos: videos({ needs_you: 2 }), photos: photos({ needs_you: 1 }) } };
  const statusCalls = (): number => fetchMock.mock.calls.filter(([url]) => url === '/api/admin/media/processing').length;

  test('polls, counts what needs you on each tab, and keeps the tab in the address', async () => {
    jest.useFakeTimers();
    fetchMock.mockImplementation(async (url) => url === '/api/admin/media/processing' ? answer(200, body) : answer(200, { success: true, data: [], meta: { next_cursor: null } }));
    await act(async () => { render(<MediaProcessingPage />); });

    expect(screen.getByRole('tab', { name: 'Videos (2)' })).toHaveAttribute('aria-selected', 'true');
    expect(screen.getByText('The transcoder is working')).toBeVisible();
    expect(statusCalls()).toBe(1);
    // Photos load only once their tab is opened.
    expect(fetchMock).toHaveBeenCalledTimes(1);
    await act(async () => { await jest.advanceTimersByTimeAsync(STATUS_POLL_MS * 1.2); });
    expect(statusCalls()).toBe(2);

    await act(async () => { fireEvent.click(screen.getByRole('tab', { name: 'Photos (1)' })); });
    expect(window.location.search).toBe('?tab=photos');
    expect(screen.getByRole('tabpanel', { name: 'Photos (1)' })).toBeVisible();
    expect(screen.getByText('Every photo has its copies')).toBeInTheDocument();
    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Refresh' })); });
    expect(statusCalls()).toBe(3);
  });

  test('keeps what it has when an update fails', async () => {
    fetchMock.mockResolvedValueOnce(answer(200, body)).mockResolvedValue(answer(500, { message: 'Server Error' }));
    render(<MediaProcessingPage />);
    await screen.findByText('The transcoder is working');
    fireEvent.click(screen.getByRole('button', { name: 'Refresh' }));

    expect(await screen.findByText('Server Error This page keeps trying.')).toBeInTheDocument();
    expect(screen.getByText('The transcoder is working')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Refresh' })).toBeEnabled();
  });
});
