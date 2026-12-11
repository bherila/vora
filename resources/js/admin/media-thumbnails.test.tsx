import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { AdminMediaThumbnailsPage, type DerivativeCandidate } from './media-thumbnails';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), postResponse: jest.fn() } }));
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

const batch = [
  candidate(1),
  candidate(2, { issues: ['object_missing'] }),
  candidate(3, { issues: ['oversized'] }),
  candidate(4, { type: 'video', mime_type: 'video/mp4', rebuildable: false, blocked_reason: 'needs_transcoder' }),
];

beforeEach(() => {
  jest.mocked(fetchWrapper.get).mockReset().mockResolvedValue({ data: batch, meta: { scanned: 50, unchecked: 0, next_cursor: 50 } });
});

test('lists the batch with reasons, owner and why a video is not rebuildable', async () => {
  render(<AdminMediaThumbnailsPage rebuild={jest.fn()} />);

  expect(await screen.findByText('Photo 1')).toBeInTheDocument();
  expect(fetchWrapper.get).toHaveBeenCalledWith('/api/admin/media/thumbnails/scan?kind=thumbnail&limit=50');
  expect(screen.getByText('Object missing')).toBeInTheDocument();
  expect(screen.getByText('Oversized')).toBeInTheDocument();
  expect(screen.getAllByText('Owner account')).toHaveLength(4);
  expect(screen.getByText('Video poster: needs the transcoder')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Rebuild all in this batch (3)' })).toBeEnabled();

  fireEvent.click(screen.getByRole('button', { name: 'Scan next batch' }));
  await waitFor(() => expect(fetchWrapper.get).toHaveBeenLastCalledWith('/api/admin/media/thumbnails/scan?kind=thumbnail&limit=50&cursor=50'));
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
  render(<AdminMediaThumbnailsPage rebuild={rebuild} />);
  fireEvent.click(await screen.findByRole('button', { name: 'Rebuild all in this batch (3)' }));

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
  render(<AdminMediaThumbnailsPage rebuild={rebuild} />);
  fireEvent.click(await screen.findByRole('button', { name: 'Rebuild all in this batch (3)' }));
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
  render(<AdminMediaThumbnailsPage rebuild={rebuild} />);
  fireEvent.click(await screen.findByRole('checkbox', { name: 'Select Photo 3' }));
  fireEvent.click(screen.getByRole('button', { name: 'Rebuild selected (1)' }));

  await waitFor(() => expect(screen.getByText('Rebuilt')).toBeInTheDocument());
  expect(rebuild).toHaveBeenCalledTimes(1);
  expect(rebuild).toHaveBeenCalledWith(3, 'thumbnail', expect.any(AbortSignal), expect.any(Function));
});
