import { type QueueUpdate, runQueue } from './rebuildQueue';

interface Deferred {
  promise: Promise<void>;
  resolve: () => void;
  reject: (error: unknown) => void;
}

function deferred(): Deferred {
  let resolve = (): void => {};
  let reject = (_error: unknown): void => {};
  const promise = new Promise<void>((res, rej) => { resolve = res; reject = rej; });
  return { promise, resolve, reject };
}

const flush = async (): Promise<void> => { for (let i = 0; i < 5; i++) await Promise.resolve(); };

const items = [1, 2, 3, 4, 5].map((id) => ({ id }));

test('runs at most the concurrency limit at once and reports each item', async () => {
  const pending = new Map<number, Deferred>();
  let inFlight = 0;
  let peak = 0;
  const updates: QueueUpdate[] = [];
  const run = runQueue(items, async (item) => {
    inFlight += 1; peak = Math.max(peak, inFlight);
    const gate = deferred(); pending.set(item.id, gate);
    try { await gate.promise; } finally { inFlight -= 1; }
  }, { concurrency: 2, signal: new AbortController().signal, onUpdate: (update) => updates.push(update) });

  await flush();
  expect([...pending.keys()]).toEqual([1, 2]);
  pending.get(1)?.resolve();
  await flush();
  expect([...pending.keys()]).toEqual([1, 2, 3]);
  pending.get(2)?.resolve(); pending.get(3)?.resolve();
  await flush();
  pending.get(4)?.resolve(); pending.get(5)?.resolve();

  await expect(run).resolves.toEqual({ done: 5, failed: 0, stopped: 0 });
  expect(peak).toBe(2);
  expect(updates.filter((update) => update.status === 'done').map((update) => update.id)).toEqual([1, 2, 3, 4, 5]);
});

test('a failed item reports its own error and the rest continue', async () => {
  const updates: QueueUpdate[] = [];
  const summary = await runQueue(items, async (item, _signal, step) => {
    step('Building');
    if (item.id === 2) throw new Error('The uploaded file is not a JPEG image.');
    if (item.id === 4) throw 'Too many requests.';
  }, { concurrency: 2, signal: new AbortController().signal, onUpdate: (update) => updates.push(update) });

  expect(summary).toEqual({ done: 3, failed: 2, stopped: 0 });
  expect(updates).toContainEqual({ id: 2, status: 'failed', error: 'The uploaded file is not a JPEG image.' });
  expect(updates).toContainEqual({ id: 4, status: 'failed', error: 'Too many requests.' });
  expect(updates).toContainEqual({ id: 1, status: 'running', step: 'Building' });
});

test('stop aborts items in flight and never starts the queued ones', async () => {
  const controller = new AbortController();
  const started: number[] = [];
  const updates: QueueUpdate[] = [];
  const run = runQueue(items, (item, signal) => {
    started.push(item.id);
    return new Promise<void>((_resolve, reject) => signal.addEventListener('abort', () => reject(new DOMException('Stopped', 'AbortError'))));
  }, { concurrency: 2, signal: controller.signal, onUpdate: (update) => updates.push(update) });

  await flush();
  controller.abort();

  await expect(run).resolves.toEqual({ done: 0, failed: 0, stopped: 5 });
  expect(started).toEqual([1, 2]);
  expect(updates.filter((update) => update.status === 'stopped').map((update) => update.id).sort((a, b) => a - b)).toEqual([1, 2, 3, 4, 5]);
  expect(updates.some((update) => update.status === 'failed')).toBe(false);
});
