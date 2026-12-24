import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { AdminMediaThumbnailsPage, type DerivativeCandidate, FIX_ROWS, SCAN_FOUND_CAP } from './media-thumbnails';
import type { ScanPage } from './thumbnails/scan';

jest.mock('sonner', () => ({ toast: { error: jest.fn(), success: jest.fn() }, Toaster: () => null }));

function candidate(id: number, overrides: Partial<DerivativeCandidate> = {}): DerivativeCandidate {
  return {
    id,
    ulid: `01MEDIA${id}`,
    type: 'photo',
    purpose: 'gallery',
    mime_type: 'image/jpeg',
    title: `Photo ${id}`,
    original_filename: `photo-${id}.jpg`,
    moderation_status: 'approved',
    created_at: null,
    issues: ['missing'],
    rebuildable: true,
    blocked_reason: null,
    user: { id: 9, name: 'Owner account', email: 'owner@example.test' },
    character_id: null,
    ...overrides,
  };
}

function page(data: DerivativeCandidate[], nextCursor: number | null, scanned = 100, unchecked = 0): ScanPage {
  return { data, meta: { scanned, unchecked, next_cursor: nextCursor } };
}

const video = (id: number, reason = 'needs_transcoder'): DerivativeCandidate =>
  candidate(id, { type: 'video', mime_type: 'video/mp4', rebuildable: false, blocked_reason: reason });

const range = (from: number, length: number): DerivativeCandidate[] => Array.from({ length }, (_, index) => candidate(from + index));

/** Answers each scan by its cursor; an unknown cursor fails the test loudly. */
function scanner(pages: Record<string, ScanPage>): jest.Mock<Promise<ScanPage>, [number | null, string, AbortSignal, string]> {
  return jest.fn(async (cursor: number | null, _type: string, _signal: AbortSignal, _kind: string) => {
    const found = pages[String(cursor)];
    if (found === undefined) throw new Error(`Unexpected scan from ${String(cursor)}`);
    return found;
  });
}

const batch = [
  candidate(1),
  candidate(2, { issues: ['object_missing'] }),
  candidate(3, { issues: ['oversized'] }),
  video(4),
];

afterEach(() => {
  jest.useRealTimers();
});

test('lists the batch with reasons, owner and why a video is not rebuildable', async () => {
  const scanPage = scanner({ null: page(batch, 50), 50: page([], 100) });
  render(<AdminMediaThumbnailsPage rebuild={jest.fn()} scanPage={scanPage} scanIntervalMs={0} />);

  expect(await screen.findByText('Photo 1')).toBeInTheDocument();
  expect(scanPage).toHaveBeenCalledWith(null, 'all', expect.any(AbortSignal), 'thumbnail');
  expect(screen.getByText('Object missing')).toBeInTheDocument();
  expect(screen.getByText('Oversized')).toBeInTheDocument();
  expect(screen.getAllByText('Owner account')).toHaveLength(4);
  expect(screen.getByText('Video poster: needs the transcoder')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Rebuild all listed (3)' })).toBeEnabled();

  fireEvent.click(screen.getByRole('button', { name: 'Scan next batch' }));
  await waitFor(() => expect(scanPage).toHaveBeenLastCalledWith(50, 'all', expect.any(AbortSignal), 'thumbnail'));
  expect(await screen.findByText('Nothing listed. Scan on.')).toBeInTheDocument();
});

test('rebuilds the batch two at a time and shows each item\'s own error', async () => {
  let inFlight = 0;
  let peak = 0;
  const rebuild = jest.fn(async (mediaId: number) => {
    inFlight += 1; peak = Math.max(peak, inFlight);
    await new Promise((resolve) => setTimeout(resolve, 5));
    inFlight -= 1;
    if (mediaId === 2) throw new Error('The uploaded file is not a JPEG image.');
  });
  render(<AdminMediaThumbnailsPage rebuild={rebuild} scanPage={scanner({ null: page(batch, 50) })} scanIntervalMs={0} />);
  fireEvent.click(await screen.findByRole('button', { name: 'Rebuild all listed (3)' }));

  expect(await screen.findByText('Failed: The uploaded file is not a JPEG image.')).toBeInTheDocument();
  await waitFor(() => expect(screen.getAllByText('Rebuilt')).toHaveLength(2));
  expect(rebuild.mock.calls.map((call) => call[0])).toEqual([1, 2, 3]);
  expect(rebuild).not.toHaveBeenCalledWith(4, expect.anything(), expect.anything(), expect.anything());
  expect(peak).toBe(2);
});

test('stop halts the queue: in-flight items are aborted and the rest never start', async () => {
  const rebuild = jest.fn((_mediaId: number, _kind: string, signal: AbortSignal) => new Promise<void>((_resolve, reject) => {
    signal.addEventListener('abort', () => reject(new DOMException('Stopped', 'AbortError')));
  }));
  render(<AdminMediaThumbnailsPage rebuild={rebuild} scanPage={scanner({ null: page(batch, 50) })} scanIntervalMs={0} />);
  fireEvent.click(await screen.findByRole('button', { name: 'Rebuild all listed (3)' }));
  expect(await screen.findByRole('progressbar', { name: 'Rebuild progress' })).toBeInTheDocument();

  await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Stop' })); });

  await waitFor(() => expect(screen.getAllByText('Stopped')).toHaveLength(3));
  expect(rebuild).toHaveBeenCalledTimes(2);
  expect(screen.queryByRole('button', { name: 'Stop' })).not.toBeInTheDocument();
});

test('rebuilds only the selected items', async () => {
  // Base UI forwards checkbox clicks as PointerEvent, which jsdom lacks.
  Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent });
  const rebuild = jest.fn(async () => {});
  render(<AdminMediaThumbnailsPage rebuild={rebuild} scanPage={scanner({ null: page(batch, 50) })} scanIntervalMs={0} />);
  fireEvent.click(await screen.findByRole('checkbox', { name: 'Select Photo 3' }));
  fireEvent.click(screen.getByRole('button', { name: 'Rebuild selected (1)' }));

  await waitFor(() => expect(screen.getByText('Rebuilt')).toBeInTheDocument());
  expect(rebuild).toHaveBeenCalledTimes(1);
  expect(rebuild).toHaveBeenCalledWith(3, 'thumbnail', expect.any(AbortSignal), expect.any(Function));
});

test('switching to display copies rescans for them and rebuilds that kind', async () => {
  const rebuild = jest.fn(async () => {});
  const scanPage = scanner({ null: page([candidate(5, { issues: ['missing'] }), candidate(6, { rebuildable: false, blocked_reason: 'not_needed', issues: [] })], null) });
  render(<AdminMediaThumbnailsPage rebuild={rebuild} scanPage={scanPage} scanIntervalMs={0} />);
  await screen.findByText('Photo 5');

  fireEvent.click(screen.getByRole('button', { name: 'Display copies' }));
  await waitFor(() => expect(scanPage).toHaveBeenLastCalledWith(null, 'all', expect.any(AbortSignal), 'display'));
  expect(await screen.findByText('Small enough to show as is')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Rebuild all listed (1)' }));

  await waitFor(() => expect(screen.getByText('Rebuilt')).toBeInTheDocument());
  expect(rebuild).toHaveBeenCalledWith(5, 'display', expect.any(AbortSignal), expect.any(Function));
  expect(screen.getByRole('img', { name: 'Rebuilt display copy' })).toHaveAttribute('src', expect.stringContaining('/asset/display'));
});

describe('Scan to the end', () => {
  test('accumulates problems across batches, pausing between scans, until the end', async () => {
    jest.useFakeTimers();
    const pages = scanner({
      null: page([candidate(1)], 100),
      100: page([candidate(2), video(3), candidate(1)], 200, 100, 4),
      200: page([candidate(5)], null, 37),
    });
    const startedAt: number[] = [];
    const scanPage = jest.fn((cursor: number | null, type: string, signal: AbortSignal, kind: string) => {
      startedAt.push(Date.now());
      return pages(cursor, type, signal, kind);
    });
    // Inside act so the first scan starts before any fake time passes.
    await act(async () => { render(<AdminMediaThumbnailsPage rebuild={jest.fn()} scanPage={scanPage} />); });
    expect(await screen.findByText('Photo 1')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Scan to the end' }));
    // The first load was moments ago: the next scan waits out the interval.
    await act(async () => { await jest.advanceTimersByTimeAsync(0); });
    expect(scanPage).toHaveBeenCalledTimes(1);
    await act(async () => { await jest.advanceTimersByTimeAsync(10_000); });
    expect(scanPage.mock.calls.map((call) => call[0])).toEqual([null, 100, 200]);
    expect(startedAt[1]! - startedAt[0]!).toBeGreaterThanOrEqual(2500);
    expect(startedAt[2]! - startedAt[1]!).toBeGreaterThanOrEqual(2500);

    expect(await screen.findByText('Scanned 237 items (all); 4 listed need attention. 4 could not be checked.')).toBeInTheDocument();
    expect(screen.getAllByTestId(/^candidate-/).map((row) => row.dataset.testid)).toEqual(['candidate-1', 'candidate-2', 'candidate-3', 'candidate-5']);
    expect(screen.getByRole('button', { name: 'Scan to the end' })).toBeDisabled();
    await act(async () => { await jest.advanceTimersByTimeAsync(60_000); });
    expect(scanPage).toHaveBeenCalledTimes(3);
  });

  test(`stops once ${SCAN_FOUND_CAP} items need attention`, async () => {
    const scanPage = scanner({
      null: page(range(1, 100), 100),
      100: page(range(101, 100), 200),
      200: page(range(201, 100), 300),
    });
    render(<AdminMediaThumbnailsPage rebuild={jest.fn()} scanPage={scanPage} scanIntervalMs={0} />);
    expect(await screen.findByText('Photo 100')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Scan to the end' }));

    expect(await screen.findByText('Photo 200')).toBeInTheDocument();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Scan to the end' })).toBeDisabled());
    expect(scanPage).toHaveBeenCalledTimes(2);
    expect(screen.getAllByTestId(/^candidate-/)).toHaveLength(SCAN_FOUND_CAP);
    expect(screen.getByRole('button', { name: `Rebuild all listed (${SCAN_FOUND_CAP})` })).toBeEnabled();
  });

  test('Stop during the pause cancels the scan and requests nothing more', async () => {
    jest.useFakeTimers();
    const scanPage = scanner({ null: page([candidate(1)], 100), 100: page([candidate(2)], 200) });
    render(<AdminMediaThumbnailsPage rebuild={jest.fn()} scanPage={scanPage} />);
    expect(await screen.findByText('Photo 1')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Scan to the end' }));
    await act(async () => { await jest.advanceTimersByTimeAsync(1000); });
    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Stop' })); });
    await act(async () => { await jest.advanceTimersByTimeAsync(60_000); });

    expect(scanPage).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole('button', { name: 'Stop' })).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Scan to the end' })).toBeEnabled();
  });

  test('Stop during a scan request drops its answer and requests nothing more', async () => {
    const scanPage = jest.fn((cursor: number | null, _type: string, signal: AbortSignal) => cursor === null
      ? Promise.resolve(page([candidate(1)], 100))
      : new Promise<ScanPage>((_resolve, reject) => signal.addEventListener('abort', () => reject(new DOMException('Stopped', 'AbortError')))));
    render(<AdminMediaThumbnailsPage rebuild={jest.fn()} scanPage={scanPage} scanIntervalMs={0} />);
    expect(await screen.findByText('Photo 1')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Scan to the end' }));
    await waitFor(() => expect(scanPage).toHaveBeenCalledTimes(2));
    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Stop' })); });

    await waitFor(() => expect(screen.queryByRole('button', { name: 'Stop' })).not.toBeInTheDocument());
    expect(scanPage).toHaveBeenCalledTimes(2);
    expect(scanPage.mock.calls[1]?.[2].aborted).toBe(true);
  });
});

describe('Fix all', () => {
  test('rebuilds what each batch finds, to the end, and keeps totals', async () => {
    const scanPage = scanner({
      null: page([candidate(1), video(2)], 100),
      100: page([candidate(3), video(4), video(5, 'chosen_poster')], 200, 100, 2),
      200: page([candidate(6)], null, 40),
    });
    const rebuild = jest.fn(async (mediaId: number) => {
      if (mediaId === 3) throw new Error('The uploaded file is not a JPEG image.');
    });
    render(<AdminMediaThumbnailsPage rebuild={rebuild} scanPage={scanPage} scanIntervalMs={0} />);
    expect(await screen.findByText('Photo 1')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Fix all' }));

    await waitFor(() => expect(screen.getByRole('status', { name: 'Fix all progress' })).toHaveTextContent(
      'Scanned 140 · rebuilt 2 · failed 1 · 1 needs the transcoder · 1 skipped · 2 could not be checked. Done.',
    ));
    expect(rebuild.mock.calls.map((call) => call[0])).toEqual([1, 3, 6]);
    expect(scanPage.mock.calls.map((call) => call[0])).toEqual([null, 100, 200]);
    expect(screen.getByText('Failed: The uploaded file is not a JPEG image.')).toBeInTheDocument();
    expect(screen.getAllByTestId(/^candidate-/).map((row) => row.dataset.testid)).toEqual(['candidate-1', 'candidate-3', 'candidate-6']);
  });

  test(`lists only the last ${FIX_ROWS} rows while the totals count every item`, async () => {
    const scanPage = scanner({
      null: page([], 100),
      100: page(range(1, 100), 200),
      200: page(range(101, 100), 300),
      300: page(range(201, 100), null),
    });
    const rebuild = jest.fn(async () => {});
    render(<AdminMediaThumbnailsPage rebuild={rebuild} scanPage={scanPage} scanIntervalMs={0} />);
    expect(await screen.findByText('Nothing listed. Scan on.')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Fix all' }));

    await waitFor(() => expect(screen.getByRole('status', { name: 'Fix all progress' })).toHaveTextContent('Scanned 300 · rebuilt 300 · failed 0. Done.'));
    expect(rebuild).toHaveBeenCalledTimes(300);
    const rows = screen.getAllByTestId(/^candidate-/);
    expect(rows).toHaveLength(FIX_ROWS);
    expect(rows[0]?.dataset.testid).toBe('candidate-101');
    expect(screen.queryByTestId('candidate-100')).not.toBeInTheDocument();
  });

  test('Stop halts the run: the item in flight is stopped and nothing more is scanned', async () => {
    const scanPage = scanner({ null: page([candidate(1), candidate(2), candidate(3)], 100), 100: page([candidate(4)], null) });
    const rebuild = jest.fn((_mediaId: number, _kind: string, signal: AbortSignal) => new Promise<void>((_resolve, reject) => {
      signal.addEventListener('abort', () => reject(new DOMException('Stopped', 'AbortError')));
    }));
    render(<AdminMediaThumbnailsPage rebuild={rebuild} scanPage={scanPage} scanIntervalMs={0} />);
    expect(await screen.findByText('Photo 1')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Fix all' }));
    await waitFor(() => expect(rebuild).toHaveBeenCalledTimes(2));

    await act(async () => { fireEvent.click(screen.getByRole('button', { name: 'Stop' })); });

    await waitFor(() => expect(screen.getAllByText('Stopped')).toHaveLength(3));
    expect(screen.getByRole('status', { name: 'Fix all progress' })).toHaveTextContent('Scanned 0 · rebuilt 0 · failed 0 · 3 stopped.');
    expect(rebuild).toHaveBeenCalledTimes(2);
    expect(scanPage).toHaveBeenCalledTimes(1);
    expect(screen.queryByRole('button', { name: 'Stop' })).not.toBeInTheDocument();
  });
});
