import { setLocalQueue } from '@/media/localUploadQueue';
import { debugQueueLimits } from '@/media/uploadDebug';
import { type QueueLimits, UploadQueue } from '@/media/uploadQueueStore';
import { MemoryQueueBackend } from '@/media/uploadQueueTestBackend';

import { recoverAfterInterruption, simulateUploads } from './queueBenchmark';

const OWNER = 7;
const BATCH = '11111111-2222-4333-8444-555555555555';
const PLENTY = { quota: 10 * 1024 ** 3, usage: 0 };
const SIZE = 1_000;

function selection(count: number): File[] {
  return Array.from({ length: count }, (_, index) => new File([new Uint8Array(SIZE).fill(index % 251)], `f${index}.jpg`, { type: 'image/jpeg', lastModified: 1 }));
}

function queueFor(backend: MemoryQueueBackend, limits: Partial<QueueLimits>): UploadQueue {
  return new UploadQueue(backend, { estimate: async () => PLENTY, limits });
}

const fast = { bytesPerSecond: 1_000_000, sleep: () => new Promise<void>((resolve) => { setTimeout(resolve, 0); }) };

afterEach(() => setLocalQueue(undefined));

it('keeps no more than the budget across a whole run, and nothing once every file is confirmed', async () => {
  const backend = new MemoryQueueBackend();
  const files = selection(30);
  const { result, copies } = await simulateUploads(queueFor(backend, { originBytes: 5 * SIZE, batchAttemptBytes: 5 * SIZE }), {
    owner: OWNER, batch: BATCH, files, stopAfter: null, ...fast,
  });
  await copies.idle();
  expect(result.confirmed).toHaveLength(30);
  expect(result.stats!.attemptedBytes).toBeLessThanOrEqual(5 * SIZE);
  expect(result.stats!.attemptedBytes).toBeGreaterThan(0);
  expect(result.peakKeptBytes).toBeLessThanOrEqual(5 * SIZE);
  expect(result.firstStoredMs).not.toBeNull();
  expect(result.lastStoredMs!).toBeGreaterThanOrEqual(result.firstStoredMs!);
  expect(result.lastStoredMs!).toBeLessThan(result.elapsedMs);
  expect(result.firstUploadStartMs).not.toBeNull();
  expect(backend.data.get('blobs')!.size).toBe(0);
});

it('counts the furthest-back kept files as recoverable after an interruption, and the rest for reselection', async () => {
  const backend = new MemoryQueueBackend();
  const files = selection(30);
  const { result, copies } = await simulateUploads(queueFor(backend, { originBytes: 5 * SIZE, batchAttemptBytes: 5 * SIZE }), {
    owner: OWNER, batch: BATCH, files, stopAfter: 15, ...fast,
  });
  await copies.idle();
  expect(result.confirmed).toHaveLength(15);

  // A reopened page: a new queue on the same storage.
  const recovery = await recoverAfterInterruption(queueFor(backend, {}), { owner: OWNER, batch: BATCH, files, confirmed: result.confirmed });
  expect(recovery.found).toBe(true);
  expect(recovery.recoverable).toBe(5);
  expect(recovery.recoverableBytes).toBe(5 * SIZE);
  expect(recovery.reselect).toBe(10);
  expect(recovery.reselectBytes).toBe(10 * SIZE);
});

it('recovers nothing with local copies off, the baseline', async () => {
  const files = selection(12);
  const { result } = await simulateUploads(null, { owner: OWNER, batch: BATCH, files, stopAfter: 6, ...fast });
  expect(result.stats).toBeNull();
  expect(result.peakKeptBytes).toBe(0);
  const recovery = await recoverAfterInterruption(null, { owner: OWNER, batch: BATCH, files, confirmed: result.confirmed });
  expect(recovery).toMatchObject({ found: false, recoverable: 0, reselect: 6, reselectBytes: 6 * SIZE });
});

it('stages fewer files under a smaller experiment budget', async () => {
  const MIB = 1024 * 1024;
  const big = Array.from({ length: 40 }, (_, index) => new File([new Uint8Array(MIB + index)], `b${index}.jpg`, { type: 'image/jpeg', lastModified: 1 }));
  const runs = [];
  for (const budgetMiB of [25, 50] as const) {
    const backend = new MemoryQueueBackend();
    const limits = debugQueueLimits({ persistence: 'on', budgetMiB })!;
    const { result, copies } = await simulateUploads(queueFor(backend, limits), { owner: OWNER, batch: BATCH, files: big, stopAfter: 1, ...fast, bytesPerSecond: 50 * MIB });
    await copies.idle();
    expect(result.stats!.attemptedBytes).toBeLessThanOrEqual(budgetMiB * MIB);
    runs.push(result.stats!.attemptedBytes);
  }
  expect(runs[0]!).toBeLessThan(runs[1]!);
});
