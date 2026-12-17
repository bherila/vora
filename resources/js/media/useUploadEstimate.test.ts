import { act, renderHook } from '@testing-library/react';

import { useUploadEstimate } from '@/media/useUploadEstimate';
import type { GridTile } from '@/media/useUploadGrid';

const file = new File([new Uint8Array(100 * 1024)], 'photo.jpg');
function tile(id: number, progress: number, changes: Partial<GridTile> = {}): GridTile {
  return {
    id, file, name: file.name, type: 'photo', status: 'uploading', progress,
    liveClip: null, error: null, hash: null, reservation: null, media: null, skip: null,
    thumbnailUrl: null, durationMs: null, live: false, processing: false, ...changes,
  };
}

function advance(seconds: number): void {
  act(() => { jest.advanceTimersByTime(seconds * 1000); });
}

function job(tiles: GridTile[]) {
  const { result, rerender } = renderHook((props) => useUploadEstimate(props.tiles, props.online), {
    initialProps: { tiles, online: true },
  });
  return { result, update: (next: GridTile[], online = true) => rerender({ tiles: next, online }) };
}

beforeEach(() => { jest.useFakeTimers(); });
afterEach(() => { jest.useRealTimers(); });

it('weights concurrent transfers and Live clips by bytes, counting queued work and elapsed gaps', () => {
  const batch = (progress: number) => [
    tile(1, progress, { liveClip: { file, contentId: null } }),
    tile(2, progress * 2),
    tile(3, 100, { status: 'preparing' }), // Hashing isn't sending.
    tile(4, 0, { status: 'waiting' }),
    tile(5, 0, { status: 'skipped' }),
    tile(6, 0, { status: 'failed' }),
    tile(7, 100, { status: 'uploaded', file: null }),
  ];
  const { result, update } = job(batch(0));
  update(batch(10));
  advance(3);
  expect(result.current).toBeNull();
  update(batch(20));
  advance(1);
  expect(result.current).toBe('20.0 KB/s · ~21 sec left');
  advance(4);
  expect(result.current).toBe('10.0 KB/s · ~42 sec left');
  advance(3);
  expect(result.current).toBeNull();
  update(batch(25));
  advance(1);
  expect(result.current).toBeNull();
});

it('keeps completed files in the rate across preparation and hides it when all bytes are sent', () => {
  const next = tile(2, 0, { status: 'waiting' });
  const { result, update } = job([tile(1, 0), next]);
  update([tile(1, 50), next]);
  advance(2);
  update([tile(1, 100, { status: 'uploaded' }), tile(2, 95, { status: 'preparing' })]);
  advance(2);
  expect(result.current).toBe('25.0 KB/s · ~4 sec left');
  update([tile(1, 100, { status: 'uploaded' }), tile(2, 100)]);
  advance(1);
  expect(result.current).toBeNull();
});

it('requires multiple advances, drops history offline and waits for fresh evidence after reconnecting', () => {
  const { result, update } = job([tile(1, 0)]);
  update([tile(1, 5)]);
  advance(5);
  expect(result.current).toBeNull();
  update([tile(1, 10)]);
  advance(1);
  expect(result.current).not.toBeNull();
  update([tile(1, 10)], false);
  expect(result.current).toBeNull();
  advance(60);
  update([tile(1, 50)]);
  advance(4);
  expect(result.current).toBeNull();
  update([tile(1, 52)]);
  advance(1);
  update([tile(1, 56)]);
  advance(1);
  expect(result.current).toBe('1.0 KB/s · ~44 sec left');
});

it('starts fresh when a failed file returns to a running queue', () => {
  const failed = tile(2, 0, { status: 'failed' });
  const { result, update } = job([tile(1, 0), failed]);
  update([tile(1, 1), failed]);
  advance(2);
  update([tile(1, 2), failed]);
  advance(2);
  expect(result.current).toBe('512 B/s · ~3 min left');
  update([tile(1, 2), tile(2, 0, { status: 'waiting' })]);
  expect(result.current).toBeNull();
});

it.each([
  ['a queued file', [tile(1, 10), tile(2, 10), tile(3, 0, { status: 'checking' })]],
  ['a replacement batch', [tile(3, 10), tile(4, 10)]],
  ['a retry masked by another transfer', [tile(1, 0), tile(2, 40)]],
  ['an idle queue', [tile(1, 100, { status: 'uploaded' }), tile(2, 100, { status: 'uploaded' })]],
] as const)('resets immediately for %s', (_, changed) => {
  const { result, update } = job([tile(1, 0), tile(2, 0)]);
  update([tile(1, 5), tile(2, 5)]);
  advance(2);
  update([tile(1, 10), tile(2, 10)]);
  advance(2);
  expect(result.current).toBe('5.0 KB/s · ~36 sec left');
  update([...changed]);
  expect(result.current).toBeNull();
  advance(2);
  expect(result.current).toBeNull();
});
