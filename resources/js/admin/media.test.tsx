import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { toast } from 'sonner';

import { fetchWrapper } from '@/fetchWrapper';
import { type AdminMediaItem } from '@/media/types';

import { AdminMediaPage, BULK_CONCURRENCY, PROCESSING_POLL_MS, PROCESSING_STATE_BATCH } from './media';

let mockEventsEnabled = false;
jest.mock('@/instance', () => ({ moduleEnabled: (module: string) => module !== 'events' || mockEventsEnabled }));
jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: jest.fn(),
    post: jest.fn(),
    postResponse: jest.fn(),
    put: jest.fn(),
  },
}));

// Moderation reads the refusal's body through postResponse; most tests script
// `post` (resolved body or rejected message), so route through it.
beforeEach(() => {
  // Filters are kept in the address, so start each test from the plain page.
  window.history.replaceState(null, '', '/admin/media');
  mockEventsEnabled = false;
  jest.mocked(fetchWrapper.postResponse).mockReset().mockImplementation(async (url: string, body: unknown) => {
    try {
      return { ok: true, status: 200, data: await fetchWrapper.post(url, body) };
    } catch (message) {
      return { ok: false, status: 422, data: { success: false, message } };
    }
  });
});

describe('filter in the address', () => {
  const empty = {
    success: true,
    data: [],
    meta: { current_page: 1, last_page: 1, per_page: 24, total: 0, has_more: false },
  };

  function listRequests(): string[] {
    return jest.mocked(fetchWrapper.get).mock.calls.map(([url]) => String(url)).filter((url) => url.startsWith('/api/admin/media?'));
  }

  beforeEach(() => {
    jest.mocked(fetchWrapper.get).mockReset().mockResolvedValue(empty);
  });

  it('opens the filter a link names, and records the one chosen', async () => {
    window.history.replaceState(null, '', '/admin/media?status=requested&from=queue');
    render(<AdminMediaPage />);

    await waitFor(() => expect(listRequests().at(-1)).toContain('status=requested'));
    fireEvent.click(await screen.findByRole('button', { name: 'All' }));
    expect(window.location.search).toBe('?status=all&from=queue');
    await waitFor(() => expect(listRequests().at(-1)).not.toContain('status='));

    fireEvent.click(screen.getByRole('button', { name: 'Pending' }));
    expect(window.location.search).toBe('?from=queue');
    await waitFor(() => expect(listRequests().at(-1)).toContain('status=pending'));
  });

  it('falls back to pending for an unknown filter', async () => {
    window.history.replaceState(null, '', '/admin/media?status=bogus');
    render(<AdminMediaPage />);

    await waitFor(() => expect(listRequests().at(-1)).toContain('status=pending'));
  });

  it('leaves out the Event review queue when the work queue asks, and says so', async () => {
    mockEventsEnabled = true;
    window.history.replaceState(null, '', '/admin/media?status=pending&events=hide');
    render(<AdminMediaPage />);

    await waitFor(() => expect(listRequests().at(-1)).toContain('events=hide'));
    expect(screen.getByRole('link', { name: 'Review them in Events' })).toHaveAttribute('href', '/events?review=1');
    expect(screen.getByRole('link', { name: 'show them here' })).toHaveAttribute('href', '/admin/media');

    fireEvent.click(await screen.findByRole('button', { name: 'Approved' }));
    await waitFor(() => expect(listRequests().at(-1)).toMatch(/status=approved.*events=hide/));
    expect(window.location.search).toBe('?status=approved&events=hide');
    expect(screen.getByRole('link', { name: 'show them here' })).toHaveAttribute('href', '/admin/media?status=approved');
  });

  it('keeps one account’s uploads through a status change, and can show everyone’s again', async () => {
    mockEventsEnabled = true;
    window.history.replaceState(null, '', '/admin/media?status=all&events=hide&user_id=7');
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...empty, filtered_user: { id: 7, name: 'Ada' } });
    render(<AdminMediaPage />);

    expect(await screen.findByRole('link', { name: 'Ada' })).toHaveAttribute('href', '/admin/users#user-7');
    expect(listRequests().at(-1)).toContain('user_id=7');
    expect(screen.getByRole('link', { name: 'show them here' })).toHaveAttribute('href', '/admin/media?status=all&user_id=7');
    fireEvent.click(screen.getByRole('button', { name: 'Approved' }));
    await waitFor(() => expect(listRequests().at(-1)).toMatch(/status=approved.*user_id=7/));
    expect(window.location.search).toBe('?status=approved&events=hide&user_id=7');

    fireEvent.click(screen.getByRole('button', { name: 'Show everyone’s' }));
    await waitFor(() => expect(listRequests().at(-1)).not.toContain('user_id'));
    expect(window.location.search).toBe('?status=approved&events=hide');
    expect(screen.queryByText(/Uploads by/)).toBeNull();
  });

  it('lists every upload when Events is off, whatever the link says', async () => {
    window.history.replaceState(null, '', '/admin/media?events=hide');
    render(<AdminMediaPage />);

    await waitFor(() => expect(listRequests().at(-1)).toContain('status=pending'));
    expect(listRequests().at(-1)).not.toContain('events=');
    expect(screen.queryByText(/Event uploads awaiting review are left out/)).not.toBeInTheDocument();
  });
});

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

it('says how many videos are still being prepared for review', async () => {
  jest.mocked(fetchWrapper.get).mockResolvedValue({
    success: true,
    data: [],
    meta: { current_page: 1, last_page: 1, per_page: 24, total: 0, has_more: false },
    preparing_videos: 2,
  });

  render(<AdminMediaPage />);

  expect(await screen.findByText('2 videos are being prepared for review and will appear here shortly.')).toBeInTheDocument();
  expect(screen.queryByRole('checkbox', { name: 'Process videos before review' })).not.toBeInTheDocument();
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

  it('previews a photo without its detected border', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([
      row(1, { thumbnail_url: 'https://storage.test/1-thumb.jpg', border_crop: { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 } }),
      row(2),
    ]));

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');

    expect(screen.getByText(/Solid border detected: keeps 100% × 80% of the image/)).toBeInTheDocument();
    expect(screen.getAllByTestId('cropped-image')).toHaveLength(1);
    expect(screen.getByRole('img', { name: 'Without its border: Row 1' })).toHaveAttribute('src', 'https://storage.test/1-thumb.jpg');
  });

  it('shows the display copy viewers see beside the original', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([
      row(1, { display_url: 'https://storage.test/1-display.jpg' }),
      row(2),
    ]));

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');

    expect(screen.getAllByText('Display copy (shown in viewers — review this too)')).toHaveLength(1);
    expect(screen.getByRole('img', { name: 'Display copy of Row 1' })).toHaveAttribute('src', 'https://storage.test/1-display.jpg');
  });

  it('lets an admin show a wrongly cropped photo whole, and crop it again', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([
      row(1, { thumbnail_url: 'https://storage.test/1-thumb.jpg', border_crop: { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 } }),
    ]));
    jest.mocked(fetchWrapper.put).mockReset()
      .mockResolvedValueOnce({ success: true, data: { id: 1, border_ignored: true } })
      .mockResolvedValueOnce({ success: true, data: { id: 1, border_ignored: false } });

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');

    fireEvent.click(screen.getByRole('button', { name: 'Show the whole image' }));
    await screen.findByText(/Shown whole, as chosen by an admin/);
    expect(fetchWrapper.put).toHaveBeenLastCalledWith('/api/admin/media/1/photo-border', { show_whole: true });
    expect(screen.queryByTestId('cropped-image')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Crop the border' }));
    await screen.findByRole('img', { name: 'Without its border: Row 1' });
    expect(fetchWrapper.put).toHaveBeenLastCalledWith('/api/admin/media/1/photo-border', { show_whole: false });
  });

  it('shows a photo an admin already chose to show whole', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([
      row(1, { thumbnail_url: 'https://storage.test/1-thumb.jpg', border_crop: { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 }, border_ignored: true }),
    ]));

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');

    expect(screen.getByText(/Shown whole, as chosen by an admin/)).toBeInTheDocument();
    expect(screen.queryByTestId('cropped-image')).toBeNull();
    expect(screen.getByRole('button', { name: 'Crop the border' })).toBeEnabled();
  });

  it('lists photos with a solid border, and says why none are listed while borders are off', async () => {
    const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce(page([row(1)]))
      .mockResolvedValueOnce({ ...page([row(2, { border_crop: crop })]), photo_border_mode: 'detect' })
      .mockResolvedValueOnce(page([row(1)]))
      .mockResolvedValueOnce({ ...page([]), photo_border_mode: 'off' });

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getByRole('button', { name: 'Borders' }));

    await screen.findByText('Row 2');
    expect(listCalls()[1]).toContain('status=borders');
    expect(screen.queryByText('Row 1')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'All' }));
    await screen.findByText('Row 1');
    fireEvent.click(screen.getByRole('button', { name: 'Borders' }));
    await screen.findByText('Solid photo borders are not read while MEDIA_PHOTO_BORDERS is off.');
  });

  it('shows the selected bordered photos whole, and crops them again', async () => {
    // Base UI forwards checkbox clicks as PointerEvent, which jsdom lacks.
    Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent });
    const success = jest.spyOn(toast, 'success');
    const error = jest.spyOn(toast, 'error');
    const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([
      row(1, { border_crop: crop }),
      row(2, { border_crop: crop, border_ignored: true }),
      row(3, { border_crop: crop }),
      row(4),
    ]));
    jest.mocked(fetchWrapper.put).mockReset().mockImplementation(async (url, body) => {
      const id = Number(String(url).split('/')[4]);
      if (id === 3) throw 'Media not found.';
      return { success: true, data: { id, border_ignored: (body as { show_whole: boolean }).show_whole } };
    });

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getByRole('checkbox', { name: 'Select all on page' }));
    fireEvent.click(screen.getByRole('button', { name: 'Show selected whole' }));

    // Only bordered rows not already shown whole are sent; a failure is reported.
    await waitFor(() => expect(fetchWrapper.put).toHaveBeenCalledTimes(2));
    expect(jest.mocked(fetchWrapper.put).mock.calls.map(([url]) => url).sort()).toEqual([
      '/api/admin/media/1/photo-border',
      '/api/admin/media/3/photo-border',
    ]);
    await waitFor(() => expect(error).toHaveBeenCalledWith('1 photo shown whole. 1 failed: Media not found.'));
    expect(screen.getAllByText(/Shown whole, as chosen by an admin/)).toHaveLength(2);

    jest.mocked(fetchWrapper.put).mockClear();
    fireEvent.click(screen.getByRole('button', { name: 'Crop selected borders' }));
    await waitFor(() => expect(success).toHaveBeenCalledWith('2 photos shown without their border.'));
    expect(jest.mocked(fetchWrapper.put).mock.calls.map(([, body]) => body)).toEqual([{ show_whole: false }, { show_whole: false }]);
    success.mockRestore();
    error.mockRestore();
  });

  it('sends the current review version when restoring a hidden upload', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([]))
      .mockResolvedValueOnce(page([row(1, { purpose: 'event', moderation_status: 'requested', review_version: 'checked' })]));
    jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true, data: row(1, { moderation_status: 'approved' }) });
    render(<AdminMediaPage />);
    fireEvent.click(await screen.findByRole('button', { name: 'Review requested' }));
    const restore = await screen.findByRole('button', { name: 'Restore visibility' });
    expect(screen.getByRole('button', { name: 'Keep hidden' })).toBeEnabled();
    expect(screen.queryByRole('button', { name: 'Approve' })).not.toBeInTheDocument();
    fireEvent.click(restore);
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/media/1/moderate', {
      action: 'restore', review_version: 'checked', notes: null,
    }));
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
    fireEvent.click(screen.getByRole('button', { name: 'All' }));
    await waitFor(() => expect(listCalls()).toHaveLength(2));
    await screen.findByText('Row 1');
    fireEvent.click(screen.getAllByRole('button', { name: 'Reject' })[0]!);
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    fireEvent.change(screen.getByLabelText(/Reason for rejection/), { target: { value: '  Off topic  ' } });
    fireEvent.click(screen.getByRole('button', { name: 'Confirm rejection' }));
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/media/1/moderate', expect.objectContaining({ action: 'reject', notes: 'Off topic' }));

    await screen.findByText('Rejected', { selector: 'span' });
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
    fireEvent.click(screen.getByRole('button', { name: 'Approved' }));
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

  it('shows a border read with the hash while the page was open', async () => {
    jest.useFakeTimers();
    try {
      const photo = row(5, { thumbnail_url: 'https://storage.test/5-thumb.jpg' });
      const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce(page([photo], false, [5]))
        .mockResolvedValueOnce({ success: true, data: [{ id: 5, pending: false, video: null, duplicate_of_media_id: null, border_crop: crop }] })
        .mockResolvedValue({ success: true, data: [] });

      render(<AdminMediaPage />);
      await screen.findByText('Row 5');
      expect(screen.queryByTestId('cropped-image')).not.toBeInTheDocument();

      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);

      expect(await screen.findByTestId('cropped-image')).toBeInTheDocument();
      expect(screen.getByText(/keeps 100% × 80% of the image/)).toBeInTheDocument();
    } finally {
      jest.useRealTimers();
    }
  });

  it('adds videos to the list once their review copy is made', async () => {
    jest.useFakeTimers();
    try {
      const video = row(9, { type: 'video', mime_type: 'video/mp4', title: 'Prepared video', video: { status: 'processing', master_url: null } });
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce({ ...page([row(1), row(2)]), preparing_videos: 1 })
        .mockResolvedValueOnce({ ...page([row(1), row(2)]), preparing_videos: 1 })
        .mockResolvedValueOnce({ ...page([row(1), video, row(2)], false, [9]), preparing_videos: 0 })
        .mockResolvedValue({ success: true, data: [] });

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      expect(screen.getByText(/1 video is being prepared for review/)).toBeInTheDocument();

      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);
      expect(listCalls()).toHaveLength(2);
      expect(screen.queryByText('Prepared video')).not.toBeInTheDocument();

      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);
      expect(listCalls()).toHaveLength(3);
      await waitFor(() => expect(screen.getByText('Prepared video')).toBeInTheDocument());
      expect(screen.queryAllByText(/^(Row \d+|Prepared video)$/).map((node) => node.textContent)).toEqual(['Row 1', 'Prepared video', 'Row 2']);
      expect(screen.queryByText(/being prepared for review/)).not.toBeInTheDocument();

      // Nothing left to prepare: the list is not read again.
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS * 3);
      expect(listCalls()).toHaveLength(3);
    } finally {
      jest.useRealTimers();
    }
  });

  it('offers Load more when more videos were prepared than one page shows', async () => {
    jest.useFakeTimers();
    try {
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce({ ...page([]), preparing_videos: 3 })
        .mockResolvedValueOnce({ ...page([row(1), row(2)], true), meta: { current_page: 1, last_page: 2, per_page: 2, total: 3, has_more: true }, preparing_videos: 0 })
        .mockResolvedValueOnce(page([row(3)]));

      render(<AdminMediaPage />);
      await screen.findByText(/3 videos are being prepared/);
      expect(screen.queryByRole('button', { name: 'Load more' })).not.toBeInTheDocument();

      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);
      await waitFor(() => expect(screen.getByText('Row 2')).toBeInTheDocument());
      fireEvent.click(screen.getByRole('button', { name: 'Load more' }));

      await waitFor(() => expect(screen.getByText('Row 3')).toBeInTheDocument());
      expect(listCalls()[2]).toContain('offset=2');
    } finally {
      jest.useRealTimers();
    }
  });

  it('reads past the first page so prepared videos leave no gap before Load more', async () => {
    jest.useFakeTimers();
    try {
      const meta = { current_page: 1, last_page: 2, per_page: 2, total: 5, has_more: true };
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce({ ...page([row(1), row(2)], true), meta: { ...meta, total: 3 }, preparing_videos: 2 })
        // Two videos were prepared: one sorts before row 1, one between rows 1 and 2.
        .mockResolvedValueOnce({ ...page([row(8), row(1)], true), meta, preparing_videos: 0 })
        .mockResolvedValueOnce({ ...page([row(9), row(2)], true), meta, preparing_videos: 0 })
        .mockResolvedValueOnce(page([row(3)]));

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');

      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);
      await waitFor(() => expect(screen.getByText('Row 9')).toBeInTheDocument());
      expect(listCalls().slice(1)).toEqual([expect.stringContaining('offset=0'), expect.stringContaining('offset=2')]);
      expect(screen.queryAllByText(/^Row \d+$/).map((node) => node.textContent)).toEqual(['Row 8', 'Row 1', 'Row 9', 'Row 2']);

      // "Load more" asks for the rows after the four held ones.
      fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
      await waitFor(() => expect(screen.getByText('Row 3')).toBeInTheDocument());
      expect(listCalls()[3]).toContain('offset=4');
    } finally {
      jest.useRealTimers();
    }
  });

  it('checks again when a moderation starts while it reads, even if nothing is left to prepare', async () => {
    jest.useFakeTimers();
    try {
      let finishRead: (value: unknown) => void = () => {};
      let finishModeration: (value: unknown) => void = () => {};
      const video = row(9, { title: 'Prepared video' });
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce({ ...page([row(1), row(2)]), preparing_videos: 1 })
        .mockImplementationOnce(() => new Promise((resolve) => { finishRead = resolve; }))
        .mockResolvedValueOnce({ ...page([video, row(2)]), preparing_videos: 0 })
        .mockResolvedValue({ success: true, data: [] });
      jest.mocked(fetchWrapper.post).mockImplementationOnce(() => new Promise((resolve) => { finishModeration = resolve; }));

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);
      expect(listCalls()).toHaveLength(2);

      // Row 1 is approved while the check reads; its answer is discarded.
      fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0]!);
      finishRead({ ...page([video, row(1), row(2)]), preparing_videos: 0 });
      finishModeration({ success: true, data: { ...row(1), moderation_status: 'approved' } });
      await jest.advanceTimersByTimeAsync(0);
      expect(screen.queryByText('Prepared video')).not.toBeInTheDocument();

      await jest.advanceTimersByTimeAsync(PROCESSING_POLL_MS);
      await waitFor(() => expect(screen.getByText('Prepared video')).toBeInTheDocument());
      expect(listCalls()).toHaveLength(3);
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
    fireEvent.click(screen.getByRole('button', { name: 'All' }));
    await waitFor(() => expect(listCalls()).toHaveLength(2));
    await screen.findByText('Row 1');
    fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0]!);
    await screen.findByText('Approved', { selector: 'span' });
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));

    await screen.findByText('Row 3');
    expect(listCalls()[2]).toContain('offset=1');
  });

  it('loads more after rows approved under the borders filter, which keep their place', async () => {
    // "borders" orders by the share each crop keeps, not by status: an
    // approved row stays where it was and still counts toward the offset.
    const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
    let finishModeration: (value: unknown) => void = () => {};
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce(page([row(1)]))
      .mockResolvedValueOnce(page([row(1, { border_crop: crop }), row(2, { border_crop: crop })], true))
      .mockResolvedValueOnce(page([row(3, { border_crop: crop })], true))
      .mockResolvedValueOnce(page([row(4, { border_crop: crop })]));
    jest.mocked(fetchWrapper.post)
      .mockImplementationOnce(() => new Promise((resolve) => { finishModeration = resolve; }))
      .mockResolvedValueOnce({ success: true, data: { ...row(2, { border_crop: crop }), moderation_status: 'approved' } });

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getByRole('button', { name: 'Borders' }));
    await screen.findByText('Row 2');

    fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0]!);
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    await screen.findByText('Row 3');
    expect(listCalls()[2]).toContain('offset=2');
    finishModeration({ success: true, data: { ...row(1, { border_crop: crop }), moderation_status: 'approved' } });
    await waitFor(() => expect(screen.getAllByText('Approved', { selector: 'span' })).toHaveLength(1));

    // Approved rows keep their buttons; the second one is row 2's.
    fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[1]!);
    await waitFor(() => expect(screen.getAllByText('Approved', { selector: 'span' })).toHaveLength(2));
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    await screen.findByText('Row 4');
    expect(listCalls()[3]).toContain('offset=3');
    expect(screen.getAllByText('Row 1')).toHaveLength(1);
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

  it('does not show the previous filter rows when another filter fails to load', async () => {
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce(page([row(1)]))
      .mockRejectedValueOnce('Server error');

    render(<AdminMediaPage />);
    await screen.findByText('Row 1');
    fireEvent.click(screen.getByRole('button', { name: 'Approved' }));

    await screen.findByText('The review queue could not be loaded.');
    expect(screen.queryByText('Row 1')).not.toBeInTheDocument();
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
      expect(screen.getByText(/very close match/)).toBeInTheDocument();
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

  describe('optimistic and bulk moderation', () => {
    const pending = () => {
      let settle: { resolve: (value: unknown) => void; reject: (reason: unknown) => void } = { resolve: () => {}, reject: () => {} };
      const promise = new Promise((resolve, reject) => { settle = { resolve, reject }; });
      return { promise, settle: () => settle };
    };
    const titles = () => screen.queryAllByText(/^Row \d+$/).map((node) => node.textContent);
    const select = (title: string) => fireEvent.click(screen.getByRole('checkbox', { name: `Select ${title}` }));

    beforeEach(() => {
      // Base UI forwards checkbox clicks as PointerEvent, which jsdom lacks.
      Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent });
    });

    it('removes the row before the server answers and puts it back in place if it fails', async () => {
      const request = pending();
      jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([row(1), row(2), row(3)]));
      jest.mocked(fetchWrapper.post).mockImplementationOnce(() => request.promise);

      render(<AdminMediaPage />);
      await screen.findByText('Row 2');
      fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[1]!);

      expect(titles()).toEqual(['Row 1', 'Row 3']);
      request.settle().reject('This media changed after you opened it.');

      await waitFor(() => expect(titles()).toEqual(['Row 1', 'Row 2', 'Row 3']));
      expect(listCalls()).toHaveLength(1);
    });

    it('shows the new status at once under the all filter and reverts it on failure', async () => {
      const request = pending();
      jest.mocked(fetchWrapper.get).mockResolvedValue(page([row(1)]));
      jest.mocked(fetchWrapper.post).mockImplementationOnce(() => request.promise);

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      fireEvent.click(screen.getByRole('button', { name: 'All' }));
      await waitFor(() => expect(listCalls()).toHaveLength(2));
      await screen.findByText('Row 1');
      fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
      fireEvent.click(screen.getByRole('button', { name: 'Confirm rejection' }));

      expect(screen.getByText('Rejected', { selector: 'span' })).toBeInTheDocument();
      request.settle().reject('Server error');
      await screen.findByText('Pending', { selector: 'span' });
    });

    it('shows a row whose copy changed as it is now, and approves it with the new version', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([
        row(1, { type: 'video', video: { status: 'ready', master_url: '/api/media/1/hls/master.m3u8' } as AdminMediaItem['video'] }),
        row(2),
      ]));
      const fresh = row(1, { type: 'video', review_version: 'v1-copied', video: { status: 'processing', master_url: null } as AdminMediaItem['video'] });
      jest.mocked(fetchWrapper.postResponse).mockResolvedValueOnce({
        ok: false,
        status: 409,
        data: { success: false, code: 'review_version_changed', message: 'This media changed after you opened it. Review it again before approving.', data: fresh },
      });
      jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true, data: { ...fresh, moderation_status: 'approved' } });

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0]!);

      expect(await screen.findByText(/changed after the page loaded/)).toBeInTheDocument();
      expect(titles()).toEqual(['Row 1', 'Row 2']);
      expect(screen.getByText('Video is still processing')).toBeInTheDocument();

      fireEvent.click(screen.getAllByRole('button', { name: 'Approve' })[0]!);
      await waitFor(() => expect(titles()).toEqual(['Row 2']));
      expect(jest.mocked(fetchWrapper.postResponse).mock.calls[1]![1]).toMatchObject({ action: 'approve', review_version: 'v1-copied' });
      expect(screen.queryByText(/changed after the page loaded/)).not.toBeInTheDocument();
    });

    it('brings back every changed row of a bulk approval and approves the rest', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([row(1), row(2), row(3)]));
      jest.mocked(fetchWrapper.postResponse).mockImplementation(async (url: string) => {
        const id = Number(url.split('/')[4]);
        if (id === 2) {
          return { ok: false, status: 409, data: { success: false, code: 'review_version_changed', message: 'This media changed after you opened it. Review it again before approving.', data: row(2, { review_version: 'v2-copied' }) } };
        }
        return { ok: true, status: 200, data: { success: true, data: { ...row(id), moderation_status: 'approved' } } };
      });

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      fireEvent.click(screen.getByRole('checkbox', { name: 'Select all on page' }));
      fireEvent.click(screen.getByRole('button', { name: 'Approve selected' }));

      await waitFor(() => expect(titles()).toEqual(['Row 2']));
      expect(screen.getByText(/changed after the page loaded/)).toBeInTheDocument();
      expect(screen.getByText('0 selected')).toBeInTheDocument();
    });

    it('approves the selected rows and leaves the rest', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([row(1), row(2), row(3)]));
      jest.mocked(fetchWrapper.post).mockImplementation((url: string) => {
        const id = Number(url.split('/')[4]);
        return Promise.resolve({ success: true, data: { ...row(id), moderation_status: 'approved' } });
      });

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      select('Row 1');
      select('Row 3');
      expect(screen.getByText('2 selected')).toBeInTheDocument();
      fireEvent.click(screen.getByRole('button', { name: 'Approve selected' }));

      expect(titles()).toEqual(['Row 2']);
      await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledTimes(2));
      expect(jest.mocked(fetchWrapper.post).mock.calls.map(([url]) => url)).toEqual(['/api/admin/media/1/moderate', '/api/admin/media/3/moderate']);
      expect(jest.mocked(fetchWrapper.post).mock.calls[0]![1]).toMatchObject({ action: 'approve', review_version: 'v1' });
      await waitFor(() => expect(screen.getByText('0 selected')).toBeInTheDocument());
      expect(titles()).toEqual(['Row 2']);
    });

    it('selects and unselects every row on the page', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([row(1), row(2)]));

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      const all = screen.getByRole('checkbox', { name: 'Select all on page' });
      fireEvent.click(all);
      expect(screen.getByText('2 selected')).toBeInTheDocument();
      expect(screen.getByRole('checkbox', { name: 'Select Row 2' })).toBeChecked();

      select('Row 2');
      expect(screen.getByRole('checkbox', { name: 'Select all on page' })).not.toBeChecked();
      fireEvent.click(screen.getByRole('checkbox', { name: 'Select all on page' }));
      expect(screen.getByText('2 selected')).toBeInTheDocument();
      fireEvent.click(screen.getByRole('checkbox', { name: 'Select all on page' }));
      expect(screen.getByText('0 selected')).toBeInTheDocument();
      expect(screen.getByRole('button', { name: 'Approve selected' })).toBeDisabled();
    });

    it('keeps at most a few requests open and puts back only the rows that failed', async () => {
      const rows = Array.from({ length: BULK_CONCURRENCY + 2 }, (_, index) => row(index + 1));
      const requests = new Map<number, ReturnType<typeof pending>>();
      jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page(rows));
      jest.mocked(fetchWrapper.post).mockImplementation((url: string) => {
        const request = pending();
        requests.set(Number(url.split('/')[4]), request);
        return request.promise;
      });

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      fireEvent.click(screen.getByRole('checkbox', { name: 'Select all on page' }));
      fireEvent.click(screen.getByRole('button', { name: 'Approve selected' }));

      expect(titles()).toEqual([]);
      await waitFor(() => expect(requests.size).toBe(BULK_CONCURRENCY));
      requests.get(2)!.settle().reject('Media could not be copied into reviewed storage.');
      for (const id of [1, 3, 4]) requests.get(id)!.settle().resolve({ success: true, data: { ...row(id), moderation_status: 'approved' } });
      await waitFor(() => expect(requests.size).toBe(rows.length));
      for (const id of [5, 6]) requests.get(id)!.settle().resolve({ success: true, data: { ...row(id), moderation_status: 'approved' } });

      await waitFor(() => expect(titles()).toEqual(['Row 2']));
      expect(listCalls()).toHaveLength(1);
    });

    it('asks before rejecting several rows and sends nothing if cancelled', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([row(1), row(2)]));

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      fireEvent.click(screen.getByRole('checkbox', { name: 'Select all on page' }));
      fireEvent.click(screen.getByRole('button', { name: 'Reject selected' }));

      expect(screen.getByRole('alertdialog')).toHaveTextContent('Reject 2 items?');
      fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
      expect(fetchWrapper.post).not.toHaveBeenCalled();
      expect(titles()).toEqual(['Row 1', 'Row 2']);
    });

    it('keeps individual review notes and fills only blank notes with the bulk reason', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([row(1), row(2)]));
      jest.mocked(fetchWrapper.post).mockImplementation(async (url) => ({ success: true, data: row(url.includes('/1/') ? 1 : 2, { moderation_status: 'rejected' }) }));
      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      fireEvent.click(screen.getAllByRole('button', { name: 'Add a note' })[0]!);
      fireEvent.change(screen.getByLabelText(/Note for the review record/), { target: { value: 'Specific' } });
      fireEvent.click(screen.getByRole('checkbox', { name: 'Select all on page' }));
      fireEvent.click(screen.getByRole('button', { name: 'Reject selected' }));
      fireEvent.change(screen.getByLabelText(/Reason for rejection/), { target: { value: 'General' } });
      fireEvent.click(screen.getByRole('button', { name: 'Confirm rejection' }));
      await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledTimes(2));
      expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/media/1/moderate', expect.objectContaining({ action: 'reject', notes: 'Specific' }));
      expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/media/2/moderate', expect.objectContaining({ action: 'reject', notes: 'General' }));
    });

    it('leaves an unchecked HEIC photo selected instead of approving it', async () => {
      jest.mocked(fetchWrapper.get).mockResolvedValueOnce(page([row(1), row(2, { mime_type: 'image/heic', title: 'Row 2' })]));
      jest.mocked(fetchWrapper.post).mockResolvedValueOnce({ success: true, data: { ...row(1), moderation_status: 'approved' } });

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      fireEvent.click(screen.getByRole('checkbox', { name: 'Select all on page' }));
      fireEvent.click(screen.getByRole('button', { name: 'Approve selected' }));

      await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledTimes(1));
      expect(jest.mocked(fetchWrapper.post).mock.calls[0]![0]).toBe('/api/admin/media/1/moderate');
      expect(screen.getByRole('checkbox', { name: 'Select Row 2' })).toBeChecked();
    });

    it('refills an emptied page only once the moderations have answered', async () => {
      const request = pending();
      jest.mocked(fetchWrapper.get)
        .mockResolvedValueOnce(page([row(1)], true))
        .mockResolvedValueOnce(page([row(2)]));
      jest.mocked(fetchWrapper.post).mockImplementationOnce(() => request.promise);

      render(<AdminMediaPage />);
      await screen.findByText('Row 1');
      fireEvent.click(screen.getByRole('button', { name: 'Approve' }));
      expect(titles()).toEqual([]);
      await new Promise((resolve) => setTimeout(resolve, 20));
      expect(listCalls()).toHaveLength(1);

      request.settle().resolve({ success: true, data: { ...row(1), moderation_status: 'approved' } });
      await screen.findByText('Row 2');
      expect(listCalls()).toHaveLength(2);
    });
  });
});
