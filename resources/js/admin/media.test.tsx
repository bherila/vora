import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';
import { type AdminMediaItem } from '@/media/types';

import { AdminMediaPage, PROCESSING_POLL_MS, PROCESSING_STATE_BATCH } from './media';

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: jest.fn(),
    post: jest.fn(),
    put: jest.fn(),
  },
}));

it('warns when duplicate summaries come from a truncated scan', async () => {
  jest.mocked(fetchWrapper.get).mockResolvedValue({
    success: true,
    data: [],
    meta: {
      current_page: 1,
      last_page: 1,
      per_page: 24,
      total: 0,
      has_more: false,
    },
    duplicate_scan: {
      truncated: true,
      scanned_media_count: 500,
      scan_limit: 500,
    },
  });

  render(<AdminMediaPage />);

  expect(await screen.findByRole('alert')).toHaveTextContent(
    'Duplicate signals cover only the newest 500 eligible photos',
  );
});

it('turns on processing videos before review', async () => {
  // Base UI forwards checkbox clicks as PointerEvent, which jsdom lacks.
  Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent });
  jest.mocked(fetchWrapper.get).mockResolvedValue({
    success: true,
    data: [],
    meta: { current_page: 1, last_page: 1, per_page: 24, total: 0, has_more: false },
    settings: { pre_review_video_processing: false },
  });
  jest.mocked(fetchWrapper.put).mockResolvedValue({ success: true, data: { pre_review_video_processing: true } });

  render(<AdminMediaPage />);
  const toggle = await screen.findByRole('checkbox', { name: 'Process videos before review' });
  await waitFor(() => expect(toggle).toBeEnabled());
  expect(toggle).not.toBeChecked();

  fireEvent.click(toggle);

  await waitFor(() => expect(screen.getByRole('checkbox', { name: 'Process videos before review' })).toBeChecked());
  expect(fetchWrapper.put).toHaveBeenCalledWith('/api/admin/media-settings', { pre_review_video_processing: true });
});

describe('moderating in place', () => {
  const row = (id: number, overrides: Partial<AdminMediaItem> = {}): AdminMediaItem => ({
    id, ulid: `row-${id}`, type: 'photo', purpose: 'gallery', title: `Row ${id}`,
    mime_type: 'image/jpeg', original_filename: `row-${id}.jpg`, size_bytes: 15,
    upload_status: 'ready', audience: 'everyone', discoverable: true,
    url: `https://storage.test/${id}.jpg`, thumbnail_url: null, video: null,
    created_at: '2026-12-01T00:00:00Z', character_id: null, character: null, interests: [],
    moderation_status: 'pending', moderation_notes: null, moderated_at: null, moderated_by_user_id: null,
    file_hash: null, duplicate_of_media_id: null, download_url: null, review_version: `v${id}`,
    user: { id: 7, name: 'Uploader', email: 'uploader@example.test' },
    ...overrides,
  } as AdminMediaItem);

  const page = (rows: AdminMediaItem[], hasMore = false, refreshing: number[] = []) => ({
    success: true,
    data: rows,
    meta: { current_page: 1, last_page: hasMore ? 2 : 1, per_page: 2, total: rows.length, has_more: hasMore },
    refreshing,
  });

  const listCalls = () => jest.mocked(fetchWrapper.get).mock.calls.map(([url]) => String(url)).filter((url) => url.startsWith('/api/admin/media?'));

  beforeEach(() => {
    jest.mocked(fetchWrapper.get).mockReset();
    jest.mocked(fetchWrapper.post).mockReset();
  });

  it('removes an approved row from the pending list without reloading the queue', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([row(1), row(2)]));
    jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true, data: { ...row(1), moderation_status: 'approved' } });

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0]!);

    await waitFor(() => expect(screen.queryByText('Row 1')).not.toBeInTheDocument());
    expect(screen.getByText('Row 2')).toBeInTheDocument();
    expect(listCalls()).toHaveLength(1);
  });

  it('updates the row in place under the all filter', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue(page([row(1), row(2)]));
    jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true, data: { ...row(1), moderation_status: 'rejected' } });

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getByRole('button', { name: 'all' }));
    await waitFor(() => expect(listCalls()).toHaveLength(2));
    await screen.findByText('Row 1');
    fireEvent.click(screen.getAllByRole('button', { name: 'Reject' })[0]!);

    await screen.findByText('rejected');
    expect(screen.getByText('Row 1')).toBeInTheDocument();
    expect(listCalls()).toHaveLength(2);
  });

  it('keeps the row when the action fails', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([row(1)]));
    jest.mocked(fetchWrapper.post).mockRejectedValueOnce('This media changed after you opened it.');

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getByRole('button', { name: 'Approve' }));

    await waitFor(() => expect(screen.getByRole('button', { name: 'Approve' })).toBeEnabled());
    expect(screen.getByText('Row 1')).toBeInTheDocument();
  });

  it('drops a list response that arrives after the filter changed', async () => {
    let resolveFirst: (value: unknown) => void = () => {};
    jest.mocked(fetchWrapper.get)
      .mockImplementationOnce(() => new Promise((resolve) => { resolveFirst = resolve; }))
      .mockResolvedValueOnce(page([row(9, { moderation_status: 'approved', title: 'Approved row' })]));

    render(<AdminMediaPage />);
    fireEvent.click(screen.getByRole('button', { name: 'approved' }));
    await screen.findByText('Approved row');
    resolveFirst(page([row(1, { title: 'Stale pending row' })]));

    await waitFor(() => expect(screen.getByText('Approved row')).toBeInTheDocument());
    expect(screen.queryByText('Stale pending row')).not.toBeInTheDocument();
  });

  it('loads more by the number of rows still held after moderation', async () => {
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce(page([row(1), row(2)], true))
      .mockResolvedValueOnce(page([row(3)]));
    jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true, data: { ...row(1), moderation_status: 'approved' } });

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0]!);
    await waitFor(() => expect(screen.queryByText('Row 1')).not.toBeInTheDocument());
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));

    await screen.findByText('Row 3');
    expect(listCalls()[1]).toContain('offset=1');
  });

  it('polls rows refreshing in the background and merges only their state', async () => {
    jest.useFakeTimers();
    try {
      const video = row(5, { type: 'video', mime_type: 'video/mp4', title: 'Pending video', video: { status: 'processing', master_url: null } });
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce(page([video, row(6)], false, [5]))
        .mockResolvedValueOnce({ success: true, data: [{ id: 5, pending: false, video: { status: 'ready', master_url: '/api/media/5/hls/master.m3u8' }, duplicate_of_media_id: 6 }] });

      render(<AdminMediaPage />);
      await screen.findByText('Pending video');
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);

      expect(jest.mocked(fetchWrapper.get).mock.calls[1]?.[0]).toBe('/api/admin/media/processing-state?ids%5B%5D=5');
      await screen.findByText('of media #6');
      expect(listCalls()).toHaveLength(1);
      // Ready now: one re-read of the other row's flag, then nothing left to poll.
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS * 2);
      expect(jest.mocked(fetchWrapper.get).mock.calls[2]?.[0]).toBe('/api/admin/media/processing-state?ids%5B%5D=6');
      expect(fetchWrapper.get).toHaveBeenCalledTimes(3);
    } finally {
      jest.useRealTimers();
    }
  });

  it('keeps polling a photo until its hash lookup is done', async () => {
    jest.useFakeTimers();
    try {
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce(page([row(7, { title: 'Pending photo' }), row(8)], false, [7]))
        .mockResolvedValueOnce({ success: true, data: [{ id: 7, pending: true, video: null, duplicate_of_media_id: null }] })
        .mockResolvedValueOnce({ success: true, data: [{ id: 7, pending: false, video: null, duplicate_of_media_id: 8 }] });

      render(<AdminMediaPage />);
      await screen.findByText('Pending photo');
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);

      await screen.findByText('of media #8');
      // One re-read of row 8's own flag once the lookup finished, then no more polls.
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS * 2);
      expect(fetchWrapper.get).toHaveBeenCalledTimes(4);
    } finally {
      jest.useRealTimers();
    }
  });

  it('re-reads the flags of other shown rows once a lookup finishes', async () => {
    jest.useFakeTimers();
    try {
      // Hashing the older photo flags the newer, already hashed one.
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce(page([row(12, { title: 'Newer photo' }), row(11, { title: 'Older photo' })], false, [11]))
        .mockResolvedValueOnce({ success: true, data: [{ id: 11, pending: false, video: null, duplicate_of_media_id: null }] })
        .mockResolvedValueOnce({ success: true, data: [{ id: 12, pending: false, video: null, duplicate_of_media_id: 11 }] });

      render(<AdminMediaPage />);
      await screen.findByText('Newer photo');
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);

      await screen.findByText('of media #11');
      const calls = jest.mocked(fetchWrapper.get).mock.calls.map(([url]) => String(url));
      expect(calls[2]).toBe('/api/admin/media/processing-state?ids%5B%5D=12');
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS * 2);
      expect(fetchWrapper.get).toHaveBeenCalledTimes(3);
    } finally {
      jest.useRealTimers();
    }
  });

  it('does not skip a row when loading more while a moderation is in flight', async () => {
    let finishModeration: (value: unknown) => void = () => {};
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce(page([row(1), row(2)], true))
      .mockResolvedValueOnce(page([row(2), row(3)]));
    jest.mocked(fetchWrapper.post).mockImplementationOnce(() => new Promise((resolve) => { finishModeration = resolve; }));

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0]!);
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));

    // Row 1 may leave the list before the server reads it: ask from 1, not 2.
    await screen.findByText('Row 3');
    expect(listCalls()[1]).toContain('offset=1');
    finishModeration({ success: true, data: { ...row(1), moderation_status: 'approved' } });
    await waitFor(() => expect(screen.queryByText('Row 1')).not.toBeInTheDocument());
    expect(screen.getAllByText('Row 2')).toHaveLength(1);
  });

  it('asks again when a moderation starts while load more is in flight', async () => {
    let firstMore: (value: unknown) => void = () => {};
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce(page([row(1), row(2)], true))
      .mockImplementationOnce(() => new Promise((resolve) => { firstMore = resolve; }))
      .mockResolvedValueOnce(page([row(3), row(4)]));
    jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true, data: { ...row(1), moderation_status: 'approved' } });

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0]!);
    await waitFor(() => expect(screen.queryByText('Row 1')).not.toBeInTheDocument());
    // The server read the list after row 1 left it and skipped row 3.
    firstMore(page([row(4)]));

    await screen.findByText('Row 3');
    expect(listCalls()).toHaveLength(3);
    expect(listCalls()[2]).toContain('offset=1');
    expect(screen.getByText('Row 4')).toBeInTheDocument();
  });

  it('loads more after the row it moved under the all filter without skipping one', async () => {
    // Pending rows come first under "all": approving row 1 moves it behind the
    // rows not loaded yet (server order 2, 3, 4, 1).
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce(page([row(1), row(2)], true))
      .mockResolvedValueOnce(page([row(1), row(2)], true))
      .mockResolvedValueOnce(page([row(3), row(4)], true));
    jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true, data: { ...row(1), moderation_status: 'approved' } });

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getByRole('button', { name: 'all' }));
    await waitFor(() => expect(listCalls()).toHaveLength(2));
    await screen.findByText('Row 1');
    fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0]!);
    await screen.findByText('approved');
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));

    await screen.findByText('Row 3');
    expect(listCalls()[2]).toContain('offset=1');
  });

  it('does not keep refilling an emptied page after the refill fails', async () => {
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce(page([row(1)], true))
      .mockRejectedValueOnce('Server error');
    jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true, data: { ...row(1), moderation_status: 'approved' } });

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getByRole('button', { name: 'Approve' }));

    await screen.findByText('The review queue could not be loaded.');
    await new Promise((resolve) => setTimeout(resolve, 50));
    expect(listCalls()).toHaveLength(2);

    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([row(2)]));
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    await screen.findByText('Row 2');
  });

  it('shows a cross-account match found once a photo is hashed', async () => {
    jest.useFakeTimers();
    try {
      const crossAccount = {
        other_account_count: 1, match_count: 1,
        matches: [{ media_id: 40, media_href: '/m/x', account_id: 9, account_name: 'Other', account_email: null, account_href: '/admin/users#user-9', distance: 1 }],
      };
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce(page([row(21, { title: 'Hashing photo' })], false, [21]))
        .mockResolvedValueOnce({ success: true, data: [{ id: 21, pending: false, video: null, duplicate_of_media_id: null, cross_account_duplicates: crossAccount }] });

      render(<AdminMediaPage />);
      await screen.findByText('Hashing photo');
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);

      await screen.findByText(/other account uploaded near-identical media/);
    } finally {
      jest.useRealTimers();
    }
  });

  it('polls more rows than the endpoint accepts in bounded batches', async () => {
    jest.useFakeTimers();
    try {
      const rows = Array.from({ length: PROCESSING_STATE_BATCH + 5 }, (_, index) => row(100 + index));
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce(page(rows, false, rows.map((item) => item.id)))
        .mockResolvedValue({ success: true, data: [] });

      render(<AdminMediaPage />);
      await screen.findByText('Row 100');
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);

      const polls = jest.mocked(fetchWrapper.get).mock.calls.map(([url]) => String(url)).filter((url) => url.includes('processing-state'));
      expect(polls).toHaveLength(2);
      expect(polls.map((url) => new URLSearchParams(url.split('?')[1]).getAll('ids[]').length)).toEqual([PROCESSING_STATE_BATCH, 5]);
    } finally {
      jest.useRealTimers();
    }
  });
});
