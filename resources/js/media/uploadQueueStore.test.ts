import { type EntryInput, openIndexedDbBackend, type QueueLimits, type StorageEstimateLike, UPLOAD_QUEUE_LIMITS, UploadQueue } from '@/media/uploadQueueStore';
import { MemoryQueueBackend } from '@/media/uploadQueueTestBackend';
import { QueueWriter } from '@/media/uploadQueueWriter';

const MiB = 1024 * 1024;
const BATCH = '0b7c4b6e-0d7e-4a4e-9a51-6f1b0f6f0a01';
const OTHER = '6a1f9c2d-3b4e-4f5a-8b6c-7d8e9f0a1b2c';
const PLENTY: StorageEstimateLike = { quota: 100 * 1024 * MiB, usage: 0 };

/** A Blob that reports a size without holding the bytes (a 1 GB selection in a test). */
function sized(size: number, name = 'photo.jpg'): File {
  const file = new File([], name, { type: 'image/jpeg', lastModified: 1 });
  Object.defineProperty(file, 'size', { value: size });
  return file;
}

let item = 0;
function input(size: number, overrides: Partial<EntryInput> = {}): EntryInput {
  item++;
  return {
    item: `item-${item}`, seq: item, name: `IMG_${item}.jpg`, fileName: `IMG_${item}.jpg`, mime: 'image/jpeg', lastModified: 1,
    size, kind: 'photo', clip: null, ...overrides,
  };
}

interface Setup {
  backend: MemoryQueueBackend;
  clock: { now: number };
  estimate: { value: StorageEstimateLike | null };
  queue: (holder?: string, limits?: Partial<QueueLimits>) => UploadQueue;
}

function setup(): Setup {
  const backend = new MemoryQueueBackend();
  const clock = { now: 1_000_000 };
  const estimate: { value: StorageEstimateLike | null } = { value: PLENTY };
  return {
    backend, clock, estimate,
    queue: (holder = 'tab-a', limits = {}) => new UploadQueue(backend, { now: () => clock.now, estimate: async () => estimate.value, holder, limits }),
  };
}

beforeEach(() => { item = 0; });

describe('byte budgets', () => {
  it('allows exactly 100 MiB across the origin and refuses one byte more', async () => {
    const { queue } = setup();
    const tab = queue();
    const big = input(UPLOAD_QUEUE_LIMITS.originBytes - 1);
    const one = input(1);
    const more = input(1);
    await tab.register(1, BATCH, [big]);
    await tab.register(1, OTHER, [one, more]);
    expect(await tab.reserve(1, BATCH, big.item)).toMatchObject({ ok: true, bytes: 104_857_599 });
    expect(await tab.reserve(1, OTHER, one.item)).toMatchObject({ ok: true, bytes: 1 });
    expect(await tab.reserve(1, OTHER, more.item)).toMatchObject({ ok: false, reason: 'origin' });
    expect(tab.stats().attemptedBytes).toBe(104_857_600);
  });

  it('charges each batch at most 100 MiB of attempted writes, even after space frees', async () => {
    const { queue } = setup();
    const tab = queue();
    const first = input(60 * MiB);
    const second = input(40 * MiB);
    const third = input(1);
    await tab.register(1, BATCH, [first, second, third]);
    expect(await tab.reserve(1, BATCH, first.item)).toMatchObject({ ok: true });
    await tab.forget(1, BATCH, [first.item]);
    expect(await tab.reserve(1, BATCH, second.item)).toMatchObject({ ok: true });
    await tab.forget(1, BATCH, [second.item]);
    // The origin is empty again; the batch is spent.
    expect(await tab.reserve(1, BATCH, third.item)).toMatchObject({ ok: false, reason: 'batch' });
  });

  it('skips a single file larger than the budget and keeps staging smaller ones', async () => {
    const { queue } = setup();
    const tab = queue();
    const huge = input(UPLOAD_QUEUE_LIMITS.originBytes + 1);
    const small = input(2 * MiB);
    await tab.register(1, BATCH, [huge, small]);
    expect(await tab.reserve(1, BATCH, huge.item)).toMatchObject({ ok: false, reason: 'too-large' });
    expect(await tab.reserve(1, BATCH, small.item)).toMatchObject({ ok: true, bytes: 2 * MiB });
  });

  it('counts both halves of a Live Photo, and never stages a video', async () => {
    const { queue } = setup();
    const tab = queue('tab', { originBytes: 1_000, batchAttemptBytes: 1_000 });
    const live = input(600, { clip: { fileName: 'IMG.MOV', mime: 'video/quicktime', lastModified: 1, size: 300, contentId: 'c' } });
    const tooMuch = input(101);
    const video = input(10, { kind: 'video', mime: 'video/mp4' });
    await tab.register(1, BATCH, [live, tooMuch, video]);
    expect(await tab.reserve(1, BATCH, live.item)).toMatchObject({ ok: true, bytes: 900 });
    expect(await tab.reserve(1, BATCH, tooMuch.item)).toMatchObject({ ok: false, reason: 'too-large' });
    expect(await tab.reserve(1, BATCH, video.item)).toMatchObject({ ok: false, reason: 'gone' });
  });

  it('keeps the queue within 10% of the space the estimate says is free, counting pending writes', async () => {
    const { queue, estimate } = setup();
    const tab = queue();
    const a = input(4 * MiB);
    const b = input(4 * MiB);
    const c = input(2 * MiB);
    await tab.register(1, BATCH, [a, b, c]);
    estimate.value = { quota: 100 * MiB, usage: 0 };
    expect(await tab.reserve(1, BATCH, a.item)).toMatchObject({ ok: true });
    // 10% of 100 MiB free: 4 + 4 + 2 MiB fills it exactly, pending writes included.
    expect(await tab.reserve(1, BATCH, b.item)).toMatchObject({ ok: true });
    expect(await tab.reserve(1, BATCH, c.item)).toMatchObject({ ok: true });
    const d = input(1);
    await tab.register(1, BATCH, [d]);
    expect(await tab.reserve(1, BATCH, d.item)).toMatchObject({ ok: false, reason: 'quota' });
  });

  it('stops reserving when the estimate shrinks mid-write, and the write in flight still lands', async () => {
    const { queue, estimate } = setup();
    const tab = queue();
    const files = [input(MiB), input(MiB), input(MiB)];
    await tab.register(1, BATCH, files);
    estimate.value = { quota: 1024 * MiB, usage: 0 };
    const first = await tab.reserve(1, BATCH, files[0]!.item);
    if (!first.ok) throw new Error('expected a reservation');
    // Another app fills the disk while the first write is still running.
    estimate.value = { quota: 1024 * MiB, usage: 1024 * MiB - 15 * MiB };
    expect(await tab.store(1, BATCH, files[0]!.item, first.token, sized(MiB), null)).toBe('stored');
    expect(await tab.reserve(1, BATCH, files[1]!.item)).toMatchObject({ ok: false, reason: 'quota' });
    estimate.value = { quota: 1024 * MiB, usage: 1024 * MiB - 2 * MiB };
    expect(await tab.reserve(1, BATCH, files[2]!.item)).toMatchObject({ ok: false, reason: 'too-large' });
  });

  it('falls back when no estimate is available', async () => {
    const { queue, estimate } = setup();
    const tab = queue();
    const file = input(1);
    await tab.register(1, BATCH, [file]);
    estimate.value = null;
    expect(await tab.reserve(1, BATCH, file.item)).toMatchObject({ ok: false, reason: 'unavailable' });
    estimate.value = { quota: 0, usage: 0 };
    expect(await tab.reserve(1, BATCH, file.item)).toMatchObject({ ok: false, reason: 'unavailable' });
  });

  it('gives the last space to exactly one of two tabs and a worker', async () => {
    const { queue } = setup();
    const limits = { originBytes: 1_000 };
    const tabA = queue('tab-a', limits);
    const tabB = queue('tab-b', limits);
    const worker = queue('worker', limits);
    const filler = input(900);
    await tabA.register(1, BATCH, [filler]);
    expect(await tabA.reserve(1, BATCH, filler.item)).toMatchObject({ ok: true });
    const contenders = [input(100), input(100), input(100)];
    await tabA.register(1, OTHER, contenders);
    const results = await Promise.all([
      tabA.reserve(1, OTHER, contenders[0]!.item), tabB.reserve(1, OTHER, contenders[1]!.item), worker.reserve(1, OTHER, contenders[2]!.item),
    ]);
    expect(results.filter((result) => result.ok)).toHaveLength(1);
    expect(results.flatMap((result) => result.ok ? [] : [result.reason])).toEqual(['origin', 'origin']);
  });

  it('does not refill a partly used batch after a reopen, or charge its bytes twice', async () => {
    const { backend, queue, clock } = setup();
    const before = queue('closed-tab', { originBytes: 1_000, batchAttemptBytes: 1_000 });
    const files = [input(300), input(300), input(300), input(300)];
    await before.register(1, BATCH, files);
    for (const file of files.slice(0, 2)) {
      const reservation = await before.reserve(1, BATCH, file.item);
      if (!reservation.ok) throw new Error('expected a reservation');
      await before.store(1, BATCH, file.item, reservation.token, sized(300), null);
    }
    // A third write was reserved when the tab closed.
    expect(await before.reserve(1, BATCH, files[2]!.item)).toMatchObject({ ok: true });

    clock.now += UPLOAD_QUEUE_LIMITS.leaseMs + 1;
    const after = queue('new-tab', { originBytes: 1_000, batchAttemptBytes: 1_000 });
    await after.sweep(1);
    expect(backend.data.get('meta')!.get('origin')).toMatchObject({ stagedBytes: 600, pendingBytes: 0 });
    const [summary] = await after.summary(1);
    expect(summary).toMatchObject({ stored: 2, storedBytes: 600 });
    // 900 of 1,000 attempted already: the abandoned write still counts.
    expect(await after.reserve(1, BATCH, files[3]!.item)).toMatchObject({ ok: false, reason: 'too-large' });
    await after.forget(1, BATCH, [files[0]!.item, files[1]!.item]);
    expect(await after.reserve(1, BATCH, files[3]!.item)).toMatchObject({ ok: false, reason: 'too-large' });
  });
});

describe('writes', () => {
  it('stops staging on a quota error without retrying, and every tab backs off', async () => {
    const { backend, queue, clock } = setup();
    const tab = queue();
    const other = queue('tab-b');
    const files = [input(10), input(10), input(10)];
    await tab.register(1, BATCH, files);
    backend.failBlobWrites = () => new DOMException('Full', 'QuotaExceededError');
    const writer = new QueueWriter({
      queue: tab, owner: 1, batch: BATCH,
      next: (tried) => files.find((file) => !tried.has(file.item)) ? { item: files.find((file) => !tried.has(file.item))!.item, file: sized(10), clip: null } : null,
    });
    writer.kick();
    await writer.idle();
    expect(writer.done).toBe(true);
    expect(tab.stats()).toMatchObject({ attemptedBytes: 10, quotaErrors: 1 });
    expect(backend.data.get('meta')!.get('origin')).toMatchObject({ stagedBytes: 0, pendingBytes: 0 });
    backend.failBlobWrites = null;
    expect(await other.reserve(1, BATCH, files[1]!.item)).toMatchObject({ ok: false, reason: 'backoff' });
    clock.now += UPLOAD_QUEUE_LIMITS.quotaBackoffMs + 1;
    expect(await other.reserve(1, BATCH, files[1]!.item)).toMatchObject({ ok: true });
    // The failed attempt stays charged to the batch.
    const [entry] = await tab.entries(1, BATCH);
    expect(entry).toMatchObject({ state: 'failed', bytes: 10 });
  });

  it('never lets a late write bring back a removed file', async () => {
    const { backend, queue } = setup();
    const tab = queue();
    const file = input(10);
    await tab.register(1, BATCH, [file]);
    const reservation = await tab.reserve(1, BATCH, file.item);
    if (!reservation.ok) throw new Error('expected a reservation');
    await tab.forget(1, BATCH, [file.item]);
    expect(await tab.store(1, BATCH, file.item, reservation.token, sized(10), null)).toBe('gone');
    expect(backend.data.get('blobs')!.size).toBe(0);
    expect(await tab.register(1, BATCH, [file])).toEqual([]);
    expect(await tab.reserve(1, BATCH, file.item)).toMatchObject({ ok: false, reason: 'gone' });
    expect(await tab.entries(1, BATCH)).toEqual([]);
  });

  it('refuses writes into a discarded batch and never names its files again', async () => {
    const { backend, queue } = setup();
    const tab = queue();
    const [a, b] = [input(10), input(10)];
    await tab.register(1, BATCH, [a, b]);
    const reservation = await tab.reserve(1, BATCH, a.item);
    if (!reservation.ok) throw new Error('expected a reservation');
    await tab.closeBatch(1, BATCH);
    expect(await tab.store(1, BATCH, a.item, reservation.token, sized(10), null)).toBe('gone');
    expect(await tab.reserve(1, BATCH, b.item)).toMatchObject({ ok: false, reason: 'closed' });
    expect(await tab.register(1, BATCH, [input(10)])).toEqual([]);
    expect(await tab.summary(1)).toEqual([]);
    expect(backend.data.get('meta')!.get('origin')).toMatchObject({ stagedBytes: 0 });
  });

  it('a simulated 1 GB selection uploads in full while attempting at most 100 MiB of writes', async () => {
    const { queue } = setup();
    const tab = queue();
    const size = 1_666_667;
    const files = Array.from({ length: 600 }, () => input(size));
    await tab.register(1, BATCH, files.slice(0, 300));
    await tab.register(1, BATCH, files.slice(300));
    const sent = new Set<string>();
    let peakRetained = 0;
    const retained = new Map<string, number>();
    const writer = new QueueWriter({
      queue: tab, owner: 1, batch: BATCH,
      // The furthest unsent files first, as the grid does.
      next: (tried) => {
        for (let index = files.length - 1; index >= 0; index--) {
          const file = files[index]!;
          if (!sent.has(file.item) && !tried.has(file.item)) return { item: file.item, file: sized(size), clip: null };
        }
        return null;
      },
      onStored: (stored, bytes) => {
        retained.set(stored, bytes);
        peakRetained = Math.max(peakRetained, [...retained.values()].reduce((sum, value) => sum + value, 0));
      },
    });
    for (let start = 0; start < files.length; start += 20) {
      writer.kick();
      await writer.idle();
      // Twenty more files finish uploading; their local copies go.
      const done = files.slice(start, start + 20).map((file) => file.item);
      done.forEach((finished) => { sent.add(finished); retained.delete(finished); writer.skip(finished); });
      await tab.forget(1, BATCH, done);
    }
    expect(sent.size).toBe(600);
    const stats = tab.stats();
    expect(stats.attemptedBytes).toBeLessThanOrEqual(UPLOAD_QUEUE_LIMITS.batchAttemptBytes);
    expect(stats.attemptedBytes).toBe(62 * size);
    expect(stats.peakStagedBytes).toBeLessThanOrEqual(UPLOAD_QUEUE_LIMITS.originBytes);
    expect(peakRetained).toBe(62 * size);
    // Files that can no longer fit are skipped without a transaction each.
    expect(stats.refused['too-large'] ?? 0).toBeLessThanOrEqual(1);
    expect(await tab.summary(1)).toEqual([]);
  });
});

describe('records', () => {
  it('drops damaged records and refuses blobs that do not match or cannot be read', async () => {
    const { backend, queue } = setup();
    const tab = queue();
    const good = input(3);
    const wrongSize = input(3);
    const unreadable = input(3);
    await tab.register(1, BATCH, [good, wrongSize, unreadable]);
    for (const [file, blob] of [[good, new File(['abc'], 'a.jpg')], [wrongSize, sized(3)], [unreadable, new File(['abc'], 'c.jpg')]] as const) {
      const reservation = await tab.reserve(1, BATCH, file.item);
      if (!reservation.ok) throw new Error('expected a reservation');
      expect(await tab.store(1, BATCH, file.item, reservation.token, blob, null)).toBe('stored');
    }
    // Damage: a blob swapped for another size, one whose bytes were evicted, and garbage.
    backend.data.get('blobs')!.set(`1|${BATCH}|${wrongSize.item}`, { key: `1|${BATCH}|${wrongSize.item}`, file: new File(['abcdef'], 'b.jpg'), clip: null });
    const evicted = new File(['abc'], 'c.jpg');
    Object.defineProperty(evicted, 'slice', { value: () => ({ arrayBuffer: () => Promise.reject(new DOMException('Gone', 'NotReadableError')) }) });
    backend.data.get('blobs')!.set(`1|${BATCH}|${unreadable.item}`, { key: `1|${BATCH}|${unreadable.item}`, file: evicted, clip: null });
    backend.data.get('entries')!.set(`1|${BATCH}|junk`, { key: `1|${BATCH}|junk`, name: 42 });
    backend.data.get('blobs')!.set(`1|${BATCH}|orphan`, { key: `1|${BATCH}|orphan`, file: new File(['x'], 'x'), clip: null });

    await tab.sweep(1);
    const entries = await tab.entries(1, BATCH);
    expect(entries.map((entry) => entry.item)).toEqual([good.item, wrongSize.item, unreadable.item]);
    expect(backend.data.get('entries')!.has(`1|${BATCH}|junk`)).toBe(false);
    expect(backend.data.get('blobs')!.has(`1|${BATCH}|orphan`)).toBe(false);
    expect(await tab.open(entries[0]!)).toMatchObject({ file: expect.any(File), clip: null });
    expect(await tab.open(entries[1]!)).toBeNull();
    expect(await tab.open(entries[2]!)).toBeNull();
  });

  it('keeps a Live Photo whole: both halves come back, or neither does', async () => {
    const { backend, queue } = setup();
    const tab = queue();
    const clip = { fileName: 'IMG_1.MOV', mime: 'video/quicktime', lastModified: 1, size: 2, contentId: 'pair' };
    const live = input(3, { clip });
    await tab.register(1, BATCH, [live]);
    const reservation = await tab.reserve(1, BATCH, live.item);
    if (!reservation.ok) throw new Error('expected a reservation');
    expect(await tab.store(1, BATCH, live.item, reservation.token, new File(['abc'], 'IMG_1.HEIC'), null)).toBe('gone');
    const again = await tab.register(1, BATCH, [input(3, { clip })]);
    const retry = await tab.reserve(1, BATCH, again[0]!);
    if (!retry.ok) throw new Error('expected a reservation');
    expect(await tab.store(1, BATCH, again[0]!, retry.token, new File(['abc'], 'IMG_1.HEIC'), new File(['mv'], 'IMG_1.MOV'))).toBe('stored');
    const stored = (await tab.entries(1, BATCH)).find((entry) => entry.state === 'stored')!;
    expect(await tab.open(stored)).toMatchObject({ file: expect.any(File), clip: expect.any(File) });
    // The clip is lost: the still is not offered alone.
    backend.data.get('blobs')!.set(stored.key, { key: stored.key, file: new File(['abc'], 'IMG_1.HEIC'), clip: null });
    expect(await tab.open(stored)).toBeNull();
  });

  it('deletes copies, names and budgets past retention at the next startup', async () => {
    const { backend, queue, clock } = setup();
    const tab = queue();
    const file = input(10);
    await tab.register(1, BATCH, [file]);
    const reservation = await tab.reserve(1, BATCH, file.item);
    if (!reservation.ok) throw new Error('expected a reservation');
    await tab.store(1, BATCH, file.item, reservation.token, sized(10), null);
    clock.now += UPLOAD_QUEUE_LIMITS.retentionMs - 1;
    await tab.sweep(1);
    expect(await tab.summary(1)).toHaveLength(1);
    clock.now += 2;
    await tab.sweep(1);
    expect(await tab.summary(1)).toEqual([]);
    expect(backend.data.get('blobs')!.size).toBe(0);
    expect(backend.data.get('batches')!.size).toBe(0);
    expect(backend.data.get('meta')!.get('origin')).toMatchObject({ stagedBytes: 0 });
  });

  it('keeps the budget and recent files of a batch older than retention', async () => {
    const { queue, clock } = setup();
    const tab = queue('page', { batchAttemptBytes: 15 });
    const old = input(10);
    await tab.register(1, BATCH, [old]);
    await tab.reserve(1, BATCH, old.item);
    clock.now += UPLOAD_QUEUE_LIMITS.retentionMs - 1;
    const [recent, extra] = [input(5), input(1)];
    await tab.register(1, BATCH, [recent, extra]);
    const reservation = await tab.reserve(1, BATCH, recent.item);
    if (!reservation.ok) throw new Error('expected a reservation');
    await tab.store(1, BATCH, recent.item, reservation.token, sized(5), null);
    clock.now += 2;
    await tab.sweep(1);
    expect(await tab.usage(1)).toEqual({ files: 1, bytes: 5 });
    expect(await tab.reserve(1, BATCH, extra.item)).toMatchObject({ ok: false, reason: 'batch' });
  });

  it('keeps two accounts on one device apart, even with the same batch id', async () => {
    const { backend, queue } = setup();
    const tab = queue();
    const mine = input(10, { name: 'mine.jpg' });
    const theirs = input(10, { name: 'theirs.jpg' });
    await tab.register(1, BATCH, [mine]);
    await tab.register(2, BATCH, [theirs]);
    const reservation = await tab.reserve(2, BATCH, theirs.item);
    if (!reservation.ok) throw new Error('expected a reservation');
    await tab.store(2, BATCH, theirs.item, reservation.token, sized(10), null);
    expect((await tab.entries(1, BATCH)).map((entry) => entry.name)).toEqual(['mine.jpg']);
    expect(await tab.reserve(1, BATCH, theirs.item)).toMatchObject({ ok: false, reason: 'gone' });
    // Account 1 opens the page: account 2's copies and names are deleted.
    await tab.sweep(1);
    expect([...backend.data.get('entries')!.keys()].every((key) => key.startsWith('1|'))).toBe(true);
    expect(backend.data.get('blobs')!.size).toBe(0);
    expect(await tab.entries(2, BATCH)).toEqual([]);
    expect(await tab.register(2, BATCH, [input(10)])).toEqual([]);
  });

  it('clears an account without refilling its batch budgets, and clears everyone at sign-out', async () => {
    const { backend, queue } = setup();
    const tab = queue();
    const [a, b] = [input(10), input(10)];
    await tab.register(1, BATCH, [a, b]);
    const reservation = await tab.reserve(1, BATCH, a.item);
    if (!reservation.ok) throw new Error('expected a reservation');
    await tab.store(1, BATCH, a.item, reservation.token, sized(10), null);
    await tab.register(2, OTHER, [input(10)]);
    await tab.clearOwner(1);
    expect(await tab.entries(1, BATCH)).toEqual([]);
    // A large selection is registered in chunks. Neither a later chunk
    // nor an in-flight write may bring back cleared names or originals.
    expect(await tab.register(1, BATCH, [b])).toEqual([]);
    expect(await tab.reserve(1, BATCH, b.item)).toMatchObject({ ok: false, reason: 'closed' });
    await tab.clearAll();
    expect(await tab.register(2, OTHER, [input(10)])).toEqual([]);
    expect(backend.data.get('entries')!.size).toBe(0);
    expect(backend.data.get('blobs')!.size).toBe(0);
  });
});

describe('claims', () => {
  it('allows one renewable claim per transfer, takes over an abandoned one, and rejects stale facts', async () => {
    const { queue, clock } = setup();
    const page = queue('page');
    const worker = queue('worker');
    const file = input(10);
    await page.register(1, BATCH, [file]);
    const mine = await page.claim(1, BATCH, file.item);
    if (!mine || !('token' in mine)) throw new Error('expected a claim');
    expect(await page.claim(1, BATCH, file.item)).toHaveProperty('until');
    expect(await worker.claim(1, BATCH, file.item)).toEqual({ until: clock.now + UPLOAD_QUEUE_LIMITS.leaseMs });
    clock.now += UPLOAD_QUEUE_LIMITS.leaseMs - 1;
    expect(await page.renew(1, BATCH, file.item, mine.token)).toBe(true);
    clock.now += UPLOAD_QUEUE_LIMITS.leaseMs - 1;
    expect(await worker.claim(1, BATCH, file.item)).toHaveProperty('until');
    // The page stopped renewing (closed): the worker takes over.
    clock.now += 2;
    const taken = await worker.claim(1, BATCH, file.item);
    if (!taken || !('token' in taken)) throw new Error('expected a takeover');
    expect(await page.renew(1, BATCH, file.item, mine.token)).toBe(false);
    expect(await page.noteReservation(1, BATCH, file.item, { mediaId: 9, mediaUlid: null, hash: 'h' }, mine.token)).toBe(false);
    expect(await worker.noteReservation(1, BATCH, file.item, { mediaId: 10, mediaUlid: null, hash: 'h' }, taken.token)).toBe(true);
    await page.unclaim(1, BATCH, file.item, mine.token);
    expect(await page.claim(1, BATCH, file.item)).toHaveProperty('until');
    await worker.unclaim(1, BATCH, file.item, taken.token);
    expect(await page.noteReservation(1, BATCH, file.item, { mediaId: 9, mediaUlid: null, hash: 'h' }, mine.token)).toBe(false);
    expect(await page.claim(1, BATCH, file.item)).toHaveProperty('token');
    const [entry] = await page.entries(1, BATCH);
    expect(entry).toMatchObject({ mediaId: 10 });
  });
});

describe('availability', () => {
  it('has no backend without IndexedDB', async () => {
    await expect(openIndexedDbBackend(undefined)).resolves.toBeNull();
  });

  it('has no backend when the browser denies access to the indexedDB property', async () => {
    const previous = Object.getOwnPropertyDescriptor(globalThis, 'indexedDB');
    Object.defineProperty(globalThis, 'indexedDB', { configurable: true, get: () => { throw new DOMException('Denied', 'SecurityError'); } });
    try {
      await expect(openIndexedDbBackend()).resolves.toBeNull();
    } finally {
      if (previous) Object.defineProperty(globalThis, 'indexedDB', previous);
      else Reflect.deleteProperty(globalThis, 'indexedDB');
    }
  });

  it('gives up on a stalled open and closes a late connection', async () => {
    jest.useFakeTimers();
    try {
      const close = jest.fn();
      const request = { result: { close }, onsuccess: () => {} };
      const opened = openIndexedDbBackend({ open: () => request } as unknown as IDBFactory);
      await jest.advanceTimersByTimeAsync(3000);
      await expect(opened).resolves.toBeNull();
      request.onsuccess();
      expect(close).toHaveBeenCalledTimes(1);
    } finally {
      jest.useRealTimers();
    }
  });

  it('has no backend when the open is blocked by an older tab', async () => {
    const request = {} as IDBOpenDBRequest & { onblocked: (() => void) | null };
    const factory = { open: () => request } as unknown as IDBFactory;
    const opened = openIndexedDbBackend(factory);
    request.onblocked!();
    await expect(opened).resolves.toBeNull();
  });
});
