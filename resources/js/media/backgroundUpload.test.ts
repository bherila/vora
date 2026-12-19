/**
 * @jest-environment node
 */
import { BACKGROUND_SYNC_TAG, BackgroundUploader, installUploadSync, readSession, type SyncEventLike, type WorkerMessage } from '@/media/backgroundUpload';
import {
  BATCH, FakeClock, FakeLocks, FakeServer, gate, hashFor, keepPrepared, opaqueRedirect, ORIGIN, workerEnv,
} from '@/media/backgroundUploadTestKit';
import { LocalCopies, setLocalQueue } from '@/media/localUploadQueue';
import { privateUploadPayload } from '@/media/privateTransfer';
import { UploadQueue } from '@/media/uploadQueueStore';
import { MemoryQueueBackend } from '@/media/uploadQueueTestBackend';

const EVENT = { kind: 'event', ulid: '01HZEVENT0000000000000000A' };

let backend: MemoryQueueBackend;
let clock: FakeClock;
let server: FakeServer;
let locks: FakeLocks;

beforeEach(() => {
  backend = new MemoryQueueBackend();
  clock = new FakeClock();
  server = new FakeServer(clock);
  locks = new FakeLocks();
});

afterEach(() => setLocalQueue(undefined));

function entryValue(item: string, owner = 1, batch = BATCH): Record<string, unknown> | undefined {
  return backend.data.get('entries')!.get(`${owner}|${batch}|${item}`) as Record<string, unknown> | undefined;
}

/** A worker the browser killed: it never runs a timer again, and its locks went with it. */
function deadWorker(): ReturnType<typeof workerEnv> {
  return workerEnv(backend, clock, server, new FakeLocks(), { after: () => () => {} });
}

/** A request that never answers, unless its signal aborts it (as fetch does). */
function hang(init: RequestInit): Promise<Response> {
  return new Promise((_resolve, reject) => {
    init.signal?.addEventListener('abort', () => reject(new DOMException('Aborted.', 'AbortError')), { once: true });
  });
}

async function run(harness = workerEnv(backend, clock, server, locks)): Promise<{ outcome: string; messages: WorkerMessage[] }> {
  const outcome = await new BackgroundUploader(harness.env).run();
  return { outcome, messages: harness.messages };
}

describe('sending prepared photos', () => {
  it('reserves with the page’s payload and destination, sends every part, completes privately and tells the page', async () => {
    const { record } = await keepPrepared(backend, clock, 'p1', { destination: EVENT, clip: 400 });
    const { outcome, messages } = await run();

    expect(outcome).toBe('done');
    const reserve = server.calls.find((call) => call.url === `${ORIGIN}/api/uploads`)!;
    expect(reserve.headers?.['X-CSRF-TOKEN']).toBe('csrf-one');
    expect(reserve.body).toEqual({
      ...privateUploadPayload({
        type: 'photo', filename: 'p1.jpg', contentType: 'image/jpeg', size: 1000, title: 'p1', thumbnailSize: 10, displaySize: 20,
        perceptualHash: 'ffff0000ffff0000', fileHash: hashFor('p1'),
        photo: { width: 4000, height: 3000, metadata: { has_gps: false, has_capture_time: true, has_camera: true } },
        capturedAt: '2026-12-01T10:00:00', uploadBatch: BATCH, destination: { kind: 'event', ulid: EVENT.ulid }, sourcePath: null,
        liveClip: { filename: 'p1.mov', size: 400, contentId: 'live-id' },
      }),
      upload_request_id: record.requestId,
    });
    const [media] = [...server.media.values()];
    // Both halves of the Live Photo and both derivatives, before completion.
    expect(media!.puts).toEqual({ original: 1, live: 1, display: 1, thumbnail: 1 });
    expect(media!.completions).toBe(1);
    expect(server.calls.findIndex((call) => call.url.endsWith('/complete'))).toBeGreaterThan(server.calls.findIndex((call) => call.url.includes('/live?')));
    // No cookie or credential goes to storage.
    expect(server.calls.filter((call) => call.method === 'PUT').every((call) => !call.headers?.['X-CSRF-TOKEN'] && !call.headers?.['Content-Length'])).toBe(true);
    // Finished: the bytes are gone, and the page can see what happened.
    expect(entryValue('p1')).toMatchObject({ removed: true, done: { mediaId: media!.id, mediaUlid: media!.ulid } });
    expect(backend.data.get('blobs')!.size).toBe(0);
    expect(messages).toEqual(expect.arrayContaining([
      { type: 'sending', owner: 1, batch: BATCH, item: 'p1' },
      { type: 'uploaded', owner: 1, batch: BATCH, item: 'p1', mediaId: media!.id, mediaUlid: media!.ulid },
      { type: 'ended', owner: 1, sent: 1 },
    ]));
    // It never submits, shares or deletes anything.
    expect(server.calls.some((call) => /commit|unsubmitted|destination/.test(call.url))).toBe(false);
  });

  it('sends furthest-back files first and stops at the per-event file and byte budgets', async () => {
    for (let index = 0; index < 4; index++) await keepPrepared(backend, clock, `f${index}`, { destination: null, seq: index, size: 1000 });
    const { outcome } = await run(workerEnv(backend, clock, server, locks, { limits: { files: 2 } }));
    expect(outcome).toBe('more');
    expect([...server.media.values()].map((media) => JSON.parse(media.body).filename)).toEqual(['f3.jpg', 'f2.jpg']);

    const bytes = await run(workerEnv(backend, clock, server, locks, { limits: { bytes: 1100 } }));
    expect(bytes.outcome).toBe('more');
    expect(server.completions()).toBe(3);
  });

  it('leaves files that were not prepared, or have no recorded destination, to the page', async () => {
    await keepPrepared(backend, clock, 'kept', { destination: null, prepare: false });
    await keepPrepared(backend, clock, 'other', { batch: '6a1f9c2d-3b4e-4f5a-8b6c-7d8e9f0a1b2c' });
    expect((await run()).outcome).toBe('nothing');
    expect(server.reserves()).toBe(0);
    expect(entryValue('kept')).toMatchObject({ state: 'stored' });
  });

  it('never sends a HEIC photo without its required preview', async () => {
    await keepPrepared(backend, clock, 'h1', { destination: null, heif: true, display: false });
    const { outcome, messages } = await run();
    expect(outcome).toBe('done');
    expect(server.reserves()).toBe(0);
    expect(messages).toContainEqual({ type: 'deferred', owner: 1, batch: BATCH, item: 'h1' });
    // The page sends it, preparing it itself.
    expect(entryValue('h1')).toMatchObject({ state: 'stored', prepared: null });
  });

  it('never completes half a Live Photo', async () => {
    await keepPrepared(backend, clock, 'l1', { destination: null, clip: 300 });
    server.hooks.push((url) => (url.includes('/live?') ? new Response('', { status: 500 }) : undefined));
    expect((await run()).outcome).toBe('retry');
    expect(server.completions()).toBe(0);
    expect(entryValue('l1')).toMatchObject({ state: 'stored' });
  });
});

describe('delayed events and transfer limits', () => {
  it('skips a photo that will never fit and still uploads a smaller one', async () => {
    await keepPrepared(backend, clock, 'small', { destination: null, seq: 1 });
    await keepPrepared(backend, clock, 'large', { destination: null, seq: 2, size: 2000 });
    expect((await run(workerEnv(backend, clock, server, locks, { limits: { bytes: 1100 } }))).outcome).toBe('done');
    expect(entryValue('small')).toMatchObject({ removed: true });
    expect(entryValue('large')).toMatchObject({ state: 'stored' });
  });

  it('counts failed PUTs against the byte limit even when the request is retryable', async () => {
    await keepPrepared(backend, clock, 'photo', { destination: null });
    server.hooks.push((url) => url.includes('/original?') ? new Response('', { status: 503 }) : undefined);
    expect((await run(workerEnv(backend, clock, server, locks, { limits: { bytes: 1100 } }))).outcome).toBe('retry');
    expect(server.puts()).toBe(1);
    expect(server.completions()).toBe(0);
  });

  it('counts failed derivative writes against the cumulative batch limit', async () => {
    const { record } = await keepPrepared(backend, clock, 'photo', { prepare: false });
    const page = new UploadQueue(backend, {
      now: () => clock.now, estimate: async () => ({ quota: 1e9, usage: 0 }), limits: { batchAttemptBytes: 1030 },
    });
    const blobs = { thumbnail: new Blob([new Uint8Array(10)]), display: new Blob([new Uint8Array(20)]) };
    backend.failBlobWrites = () => new Error('Storage failed');
    expect(await page.prepare(1, BATCH, 'photo', record, blobs)).toBe('failed');
    backend.failBlobWrites = null;
    expect(await page.prepare(1, BATCH, 'photo', record, blobs)).toBe('batch');
  });

  it('never completes a Live Photo with a missing clip target', async () => {
    await keepPrepared(backend, clock, 'live', { destination: null, clip: 10 });
    server.hooks.push((url, init) => url === `${ORIGIN}/api/uploads`
      ? server.respond(url, init).json().then((body) => Response.json({ ...body, live_upload_url: null })) : undefined);
    await run();
    expect(server.completions()).toBe(0);
    expect(entryValue('live')).toMatchObject({ state: 'stored' });
  });

  it('does not revive expired local files on a late sync', async () => {
    await keepPrepared(backend, clock, 'photo', { destination: null });
    clock.advance(8 * 86_400_000);
    expect((await run()).outcome).toBe('nothing');
    expect(server.reserves()).toBe(0);
  });

  it.each([404, 200, 503])('checks the batch before reserving an unsent photo after another tab discarded it (%i)', async (status) => {
    await keepPrepared(backend, clock, 'photo', { destination: null });
    await keepPrepared(backend, clock, 'prior', { prepare: false });
    await new UploadQueue(backend, { now: () => clock.now }).noteReservation(1, BATCH, 'prior', { mediaId: 1, mediaUlid: null, hash: null });
    server.hooks.push((url) => url.includes('/batches/') ? Response.json({
      data: [], batch: { not_submitted_count: 0 }, meta: { total: 0, last_page: 1 },
    }, { status }) : undefined);
    expect((await run()).outcome).toBe(status === 503 ? 'retry' : 'done');
    expect(server.reserves()).toBe(0);
  });

  it('defers an empty batch to the page and keeps its unreserved original', async () => {
    await keepPrepared(backend, clock, 'photo', { destination: null });
    server.hooks.push((url) => url.includes('/batches/') ? Response.json({
      data: [], batch: { not_submitted_count: 0, discarded: false }, meta: { total: 0, last_page: 1 },
    }) : undefined);
    expect((await run()).outcome).toBe('done');
    expect(server.reserves()).toBe(0);
    expect(entryValue('photo')).toMatchObject({ state: 'stored', prepared: null });
    const queue = new UploadQueue(backend, { now: () => clock.now });
    const [entry] = await queue.entries(1, BATCH);
    expect((await queue.open(entry!))?.file.name).toBe('photo.jpg');
  });

  it('does not start another transfer during a multi-request discard', async () => {
    await keepPrepared(backend, clock, 'photo', { destination: null });
    server.hooks.push((url) => url.includes('/batches/') ? Response.json({
      data: [{ id: 1, upload_status: 'pending' }], batch: { not_submitted_count: 1, discarded: true }, meta: { total: 1, last_page: 1 },
    }) : undefined);
    expect((await run()).outcome).toBe('done');
    expect(server.reserves()).toBe(0);
  });

  it('cancels a reservation that returns after a removal, before any PUT', async () => {
    await keepPrepared(backend, clock, 'photo', { destination: null });
    const harness = workerEnv(backend, clock, server, locks);
    const uploader = new BackgroundUploader(harness.env);
    server.hooks.push((url, init) => {
      if (url !== `${ORIGIN}/api/uploads`) return undefined;
      return harness.queue.forget(1, BATCH, ['photo']).then(() => {
        uploader.interrupt(1, BATCH);
        init.signal?.throwIfAborted();
        return server.respond(url, init);
      });
    });
    expect(await uploader.run()).toBe('done');
    expect(server.puts()).toBe(0);
    expect(server.media.get(500)?.deleted).toBe(true);
  });
});

describe('when it does nothing', () => {
  it('does nothing without Web Locks, or when the owner asked to save data', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    expect((await run(workerEnv(backend, clock, server, null))).outcome).toBe('unavailable');
    expect((await run(workerEnv(backend, clock, server, locks, { saveData: () => true }))).outcome).toBe('unavailable');
    expect(server.calls).toEqual([]);
  });

  it('waits offline without a request, then sends once back online', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    let online = false;
    const harness = workerEnv(backend, clock, server, locks, { online: () => online });
    expect((await run(harness)).outcome).toBe('retry');
    expect(server.calls).toEqual([]);
    online = true;
    expect((await run(harness)).outcome).toBe('done');
    expect(server.completions()).toBe(1);
  });

  it('never follows a sign-in redirect and sends nothing when signed out', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.signedIn = false;
    const { outcome, messages } = await run();
    expect(outcome).toBe('signed-out');
    expect(server.calls.map((call) => call.url)).toEqual([`${ORIGIN}/upload`]);
    expect(entryValue('p1')).toMatchObject({ state: 'stored' });
    expect(messages).toEqual([]);
  });

  it('never sends one account’s files for another account signed in on this browser', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.owner = 2;
    expect((await run()).outcome).toBe('nothing');
    expect(server.reserves()).toBe(0);
    expect(entryValue('p1')).toMatchObject({ state: 'stored', owner: 1 });
  });

  it('finds nothing in a sync that arrives after sign-out cleared the device', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    await new UploadQueue(backend).clearAll();
    expect((await run()).outcome).toBe('nothing');
    server.signedIn = false;
    expect((await run()).outcome).toBe('signed-out');
    expect(server.reserves()).toBe(0);
  });

  it('stops for the page when the session expires mid-run', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.hooks.push((url) => (url === `${ORIGIN}/api/uploads` ? opaqueRedirect() : undefined));
    expect((await run()).outcome).toBe('signed-out');
    expect(server.media.size).toBe(0);
  });

  it('reads the session with the browser’s cookies, without following redirects or caching', async () => {
    const session = await readSession({ fetch: server.fetch, origin: ORIGIN }, new AbortController().signal);
    expect(session).toEqual({ ownerId: 1, token: 'csrf-one' });
    expect(server.calls[0]).toMatchObject({ method: 'GET', url: `${ORIGIN}/upload` });
    const fetch = jest.fn(async () => new Response('<html>Sign in</html>', { status: 200 }));
    expect(await readSession({ fetch, origin: ORIGIN }, new AbortController().signal)).toBeNull();
    expect(fetch).toHaveBeenCalledWith(`${ORIGIN}/upload`, expect.objectContaining({ redirect: 'manual', credentials: 'same-origin', cache: 'no-store' }));
  });
});

describe('the owner’s choices win', () => {
  it('leaves a revoked or refused file to the page without retrying it', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: EVENT });
    server.hooks.push((url) => (url === `${ORIGIN}/api/uploads` ? new Response(JSON.stringify({ message: 'Forbidden.' }), { status: 403 }) : undefined));
    const { outcome, messages } = await run();
    expect(outcome).toBe('done');
    expect(server.reserves()).toBe(1);
    expect(server.puts()).toBe(0);
    expect(messages).toContainEqual({ type: 'deferred', owner: 1, batch: BATCH, item: 'p1' });
    expect((await run()).outcome).toBe('nothing');
  });

  it('sends nothing more from a batch whose destination the site turned off, and leaves it to the page', async () => {
    const other = '8a1f9c2d-3b4e-4f5a-8b6c-7d8e9f0a1b2c';
    await keepPrepared(backend, clock, 'p1', { destination: EVENT });
    await keepPrepared(backend, clock, 'p2', { destination: EVENT });
    await keepPrepared(backend, clock, 'elsewhere', { destination: null, batch: other });
    let refused = 0;
    server.hooks.push((url, init) => {
      if (url !== `${ORIGIN}/api/uploads`) return undefined;
      const body = (typeof init.body === 'string' ? JSON.parse(init.body) : {}) as { upload_batch?: string };
      if (body.upload_batch !== BATCH) return undefined;
      refused++;
      return new Response(JSON.stringify({ success: false, code: 'destination_unavailable', feature: 'events', message: 'Events are turned off on this site.' }), { status: 403 });
    });
    const { outcome, messages } = await run();
    expect(outcome).toBe('done');
    // One refusal pauses the whole batch; the other batch still uploads.
    expect(refused).toBe(1);
    expect(messages).toContainEqual({ type: 'deferred', owner: 1, batch: BATCH, item: 'p1' });
    expect(messages).not.toContainEqual(expect.objectContaining({ type: 'uploaded', batch: BATCH }));
    expect(messages).toContainEqual(expect.objectContaining({ type: 'uploaded', batch: other, item: 'elsewhere' }));
    // Held for the page until the owner retries or picks another destination.
    expect((await run()).outcome).toBe('nothing');
    expect(refused).toBe(1);
    await new UploadQueue(backend, { now: () => clock.now }).hold(1, BATCH, false);
    await run();
    expect(refused).toBe(2);
  });

  it('skips a removed file, a discarded batch and a batch the owner left', async () => {
    await keepPrepared(backend, clock, 'gone', { destination: null });
    await keepPrepared(backend, clock, 'left', { destination: null, batch: '6a1f9c2d-3b4e-4f5a-8b6c-7d8e9f0a1b2c' });
    await keepPrepared(backend, clock, 'closed', { destination: null, batch: '7a1f9c2d-3b4e-4f5a-8b6c-7d8e9f0a1b2c' });
    const page = new UploadQueue(backend, { now: () => clock.now });
    await page.forget(1, BATCH, ['gone']);
    await page.hold(1, '6a1f9c2d-3b4e-4f5a-8b6c-7d8e9f0a1b2c', true);
    await page.closeBatch(1, '7a1f9c2d-3b4e-4f5a-8b6c-7d8e9f0a1b2c');
    expect((await run()).outcome).toBe('nothing');
    expect(server.reserves()).toBe(0);
  });

  it('releases its own reservation when the file is removed mid-transfer, and never completes it', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.hooks.push((url, init) => (url.includes('/original?') ? hang(init) : undefined));
    const harness = workerEnv(backend, clock, server, locks);
    const uploader = new BackgroundUploader(harness.env);
    const running = uploader.run();
    await waitFor(() => server.puts() === 1);
    // The page removes it, then nudges the worker over the channel.
    await new UploadQueue(backend, { now: () => clock.now }).forget(1, BATCH, ['p1']);
    uploader.interrupt(1, BATCH);
    expect(await running).toBe('done');
    expect(server.calls.some((call) => call.url.endsWith('/cancel-upload'))).toBe(true);
    expect(server.completions()).toBe(0);
    expect([...server.media.values()][0]!.deleted).toBe(true);
  });

  it('records which media completed when the file was removed as it completed, for the page to delete', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.hooks.push((url, init) => {
      if (!url.endsWith('/complete')) return undefined;
      return new UploadQueue(backend, { now: () => clock.now }).forget(1, BATCH, ['p1']).then(() => server.respond(url, init));
    });
    const { outcome, messages } = await run();
    expect(outcome).toBe('done');
    expect(server.completions()).toBe(1);
    expect(entryValue('p1')).toMatchObject({ removed: true, done: { mediaId: 500 } });
    expect(messages).toContainEqual(expect.objectContaining({ type: 'uploaded', item: 'p1', mediaId: 500 }));
  });

  it('stops before completing when the batch is discarded during the transfer', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null, thumbnail: false, display: false });
    server.hooks.push((url, init) => {
      if (!url.includes('/original?')) return undefined;
      return new UploadQueue(backend, { now: () => clock.now }).closeBatch(1, BATCH).then(() => server.respond(url, init));
    });
    expect((await run()).outcome).toBe('done');
    expect(server.completions()).toBe(0);
    expect(server.calls.some((call) => call.url.endsWith('/cancel-upload'))).toBe(true);
  });
});

describe('interruptions and failures', () => {
  it('a worker that dies before its PUT leaves a reservation the next one resumes, never a second one', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    // The first worker never hears back from storage, then is killed (its locks go with it).
    server.hooks.push((url) => (url.includes('/original?') && server.puts('original') === 1 ? new Promise<Response>(() => {}) : undefined));
    void run(deadWorker());
    await waitFor(() => server.puts('original') === 1);
    expect(entryValue('p1')).toMatchObject({ mediaId: 500 });

    // A restarted worker waits out the dead one's claim...
    const early = await run(workerEnv(backend, clock, server, locks));
    expect(early.outcome).toBe('done');
    expect(server.reserves()).toBe(1);
    // ...then takes it over, replaying the same request for the same reservation.
    clock.advance(61_000);
    expect((await run(workerEnv(backend, clock, server, locks))).outcome).toBe('done');
    expect(server.media.size).toBe(1);
    expect(server.reserves()).toBe(2);
    expect(server.completions()).toBe(1);
    expect(entryValue('p1')).toMatchObject({ removed: true, done: { mediaId: 500 } });
  });

  it('a worker that dies after its PUT does not send the confirmed bytes again', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.hooks.push((url) => (url.includes('/display?') && server.puts('display') === 1 ? new Promise<Response>(() => {}) : undefined));
    void run(deadWorker());
    await waitFor(() => server.puts('display') === 1);
    expect(entryValue('p1')).toMatchObject({ sent: { mediaId: 500, steps: ['original'] } });

    clock.advance(61_000);
    expect((await run(workerEnv(backend, clock, server, locks))).outcome).toBe('done');
    const media = server.media.get(500)!;
    expect(media.puts.original).toBe(1);
    expect(media.completions).toBe(1);
    expect(server.media.size).toBe(1);
  });

  it('a lost completion response is confirmed from the server, not repeated', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    let lost = false;
    server.hooks.push((url, init) => {
      if (!url.endsWith('/complete') || lost) return undefined;
      lost = true;
      // The server completes it, and the answer never arrives.
      server.respond(url, init);
      return Promise.reject(new TypeError('Network connection lost.'));
    });
    const { outcome, messages } = await run();
    expect(outcome).toBe('done');
    expect(server.completions()).toBe(1);
    expect(messages).toContainEqual(expect.objectContaining({ type: 'uploaded', item: 'p1', mediaId: 500 }));
    expect(entryValue('p1')).toMatchObject({ removed: true, done: { mediaId: 500 } });
  });

  it('a lost reservation response is replayed for the same reservation', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    let lost = false;
    server.hooks.push((url, init) => {
      if (url !== `${ORIGIN}/api/uploads` || lost) return undefined;
      lost = true;
      server.respond(url, init);
      return Promise.reject(new TypeError('Failed to fetch'));
    });
    expect((await run()).outcome).toBe('done');
    expect(server.media.size).toBe(1);
    expect(server.completions()).toBe(1);
  });

  it('a 429 with a long Retry-After ends the event for the browser to retry, without a second request', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.hooks.push((url) => (url === `${ORIGIN}/api/uploads` && server.reserves() === 1
      ? new Response(JSON.stringify({ message: 'Too many.' }), { status: 429, headers: { 'Retry-After': '120' } }) : undefined));
    expect((await run()).outcome).toBe('retry');
    expect(server.reserves()).toBe(1);
    expect(entryValue('p1')).toMatchObject({ state: 'stored', lease: null });
    expect((await run()).outcome).toBe('done');
    expect(server.completions()).toBe(1);
  });

  it('a short Retry-After is honored within the event', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    const start = clock.now;
    server.hooks.push((url) => (url === `${ORIGIN}/api/uploads` && server.reserves() === 1
      ? new Response('{}', { status: 429, headers: { 'Retry-After': '2' } }) : undefined));
    expect((await run()).outcome).toBe('done');
    expect(clock.now - start).toBeGreaterThanOrEqual(3_000);
    expect(server.media.size).toBe(1);
  });

  it('503 on completion retries a bounded number of times, then the next event finishes the same upload', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    let unavailable = true;
    server.hooks.push((url) => (url.endsWith('/complete') && unavailable ? new Response('<html>busy</html>', { status: 503 }) : undefined));
    expect((await run()).outcome).toBe('retry');
    expect(server.calls.filter((call) => call.url.endsWith('/complete'))).toHaveLength(3);
    unavailable = false;
    expect((await run()).outcome).toBe('done');
    expect(server.media.size).toBe(1);
    expect(server.media.get(500)!.puts.original).toBe(1);
  });

  it('renews an expired signed URL under the same reservation', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.ttlSeconds = 60;
    // The original takes longer than its URLs last: the derivatives need fresh ones.
    let advanced = false;
    backend.beforeRun = () => {
      if (advanced || server.puts('original') !== 1) return;
      advanced = true;
      clock.advance(61_000);
    };
    expect((await run()).outcome).toBe('done');
    expect(server.reserves()).toBe(2);
    expect(server.media.size).toBe(1);
    expect(server.media.get(500)).toMatchObject({ puts: { original: 1, display: 1, thumbnail: 1 }, completions: 1 });
  });

  it('pauses the transfer in flight at the event deadline and keeps its reservation', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.hooks.push((url, init) => (url.includes('/original?') ? hang(init) : undefined));
    const running = run();
    await waitFor(() => server.puts('original') === 1);
    clock.advance(120_000);
    expect((await running).outcome).toBe('retry');
    expect(server.calls.some((call) => call.url.endsWith('/cancel-upload'))).toBe(false);
    expect(entryValue('p1')).toMatchObject({ state: 'stored', mediaId: 500, lease: null });
  });

  it('finds an earlier attempt already finished on the server without sending again', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    let lost = true;
    server.hooks.push((url, init) => {
      if (!url.endsWith('/complete') || !lost) return undefined;
      lost = false;
      server.respond(url, init);
      return new Promise<Response>(() => {});
    });
    void run(deadWorker());
    await waitFor(() => server.completions() === 1);
    clock.advance(61_000);
    const calls = server.calls.length;
    expect((await run()).outcome).toBe('done');
    expect(server.calls.slice(calls).map((call) => `${call.method} ${call.url.replace(ORIGIN, '')}`)).toEqual([
      'GET /upload', `GET /api/uploads/batches/${BATCH}?page=1`,
    ]);
    expect(entryValue('p1')).toMatchObject({ removed: true, done: { mediaId: 500 } });
  });
});

describe('one sender per file', () => {
  it('skips a file the page is sending', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    const page = gate();
    const holding = locks.request(`vora:upload:${hashFor('p1')}`, {}, () => page.promise);
    expect((await run()).outcome).toBe('done');
    expect(server.reserves()).toBe(0);
    page.open();
    await holding;
  });

  it('a visible page waits for the worker’s file, then finds it finished instead of sending it again', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    const pageQueue = new UploadQueue(backend, { now: () => clock.now, holder: 'page' });
    setLocalQueue(pageQueue);
    const copies = new LocalCopies(1, () => null, () => {});
    copies.bind(BATCH);
    await copies.restore(null);

    const put = gate();
    server.hooks.push((url, init) => (url.includes('/original?') ? put.promise.then(() => server.respond(url, init)) : undefined));
    const worker = run();
    await waitFor(() => server.puts('original') === 1);

    // The page reaches the same file: it waits on the file's lock.
    const signal = new AbortController().signal;
    const pageTurn = locks.request(`vora:upload:${hashFor('p1')}`, { signal }, async () => {
      const claim = await copies.claim('p1', signal);
      claim.release();
      return claim;
    });
    put.open();
    expect((await worker).outcome).toBe('done');
    const claim = await pageTurn;
    expect(claim.finished).toEqual({ mediaId: 500, mediaUlid: server.media.get(500)!.ulid });
    expect(server.puts('original')).toBe(1);
    expect(server.media.size).toBe(1);
  });

  it('a page that takes over an abandoned file is told about the worker’s reservation and prepared derivatives', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.hooks.push((url) => (url.includes('/original?') ? new Promise<Response>(() => {}) : undefined));
    void run(deadWorker());
    await waitFor(() => server.puts('original') === 1);
    clock.advance(61_000);
    setLocalQueue(new UploadQueue(backend, { now: () => clock.now, holder: 'page' }));
    const copies = new LocalCopies(1, () => null, () => {});
    copies.bind(BATCH);
    // The server still has the unfinished row, so the kept file comes back.
    await copies.restore(new Map([[500, false]]));
    const claim = await copies.claim('p1', new AbortController().signal);
    claim.release();
    expect(claim.token).not.toBeNull();
    expect(claim.reserved).toEqual({ mediaId: 500, mediaUlid: server.media.get(500)!.ulid });
    expect(claim.prepared).toMatchObject({ fileHash: hashFor('p1'), perceptualHash: 'ffff0000ffff0000', inspected: true });
    expect(claim.prepared!.display!.size).toBe(20);
  });
});

describe('the sync event', () => {
  interface FakeScope {
    listeners: ((event: SyncEventLike) => void)[];
    addEventListener: (type: 'sync', listener: (event: SyncEventLike) => void) => void;
  }

  function scope(): FakeScope {
    const listeners: ((event: SyncEventLike) => void)[] = [];
    return { listeners, addEventListener: (_type, listener) => listeners.push(listener) };
  }

  function dispatch(target: FakeScope, tag = BACKGROUND_SYNC_TAG, lastChance = false): Promise<unknown> {
    let waited: Promise<unknown> = Promise.resolve();
    target.listeners.forEach((listener) => listener({ tag, lastChance, waitUntil: (promise) => { waited = promise; } }));
    return waited;
  }

  it('coalesces repeated sync events into one run, and ignores other tags', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    const put = gate();
    server.hooks.push((url, init) => (url.includes('/original?') ? put.promise.then(() => server.respond(url, init)) : undefined));
    const target = scope();
    const makeEnv = jest.fn(async () => workerEnv(backend, clock, server, locks).env);
    const sync = installUploadSync(target, null, makeEnv);
    const first = dispatch(target);
    const again = dispatch(target);
    await dispatch(target, 'something-else');
    expect(sync.running()).not.toBeNull();
    await waitFor(() => server.puts('original') === 1);
    put.open();
    await expect(first).resolves.toBeUndefined();
    await expect(again).resolves.toBeUndefined();
    expect(makeEnv).toHaveBeenCalledTimes(1);
    expect(server.reserves()).toBe(1);
    expect(server.completions()).toBe(1);
  });

  it('asks the browser to retry later after a transient failure, except on the last chance', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    server.hooks.push((url) => (url === `${ORIGIN}/api/uploads` ? new Response('{}', { status: 503, headers: { 'Retry-After': '600' } }) : undefined));
    const target = scope();
    installUploadSync(target, null, async () => workerEnv(backend, clock, server, locks).env);
    await expect(dispatch(target)).rejects.toThrow('continues later');
    await expect(dispatch(target, BACKGROUND_SYNC_TAG, true)).resolves.toBeUndefined();
  });

  it('carries progress to pages and stops the file in flight when a page says so', async () => {
    await keepPrepared(backend, clock, 'p1', { destination: null });
    const listeners: ((event: { data: unknown }) => void)[] = [];
    const posted: unknown[] = [];
    const channel = { postMessage: (message: unknown) => posted.push(message), addEventListener: (_: 'message', listener: (event: { data: unknown }) => void) => listeners.push(listener) };
    server.hooks.push((url, init) => (url.includes('/original?') ? hang(init) : undefined));
    const target = scope();
    installUploadSync(target, channel, async (post) => workerEnv(backend, clock, server, locks, { post }).env);
    const done = dispatch(target);
    await waitFor(() => server.puts('original') === 1);
    await new UploadQueue(backend, { now: () => clock.now }).hold(1, BATCH, true);
    listeners.forEach((listener) => listener({ data: { type: 'check', owner: 1, batch: BATCH } }));
    await done;
    expect(posted).toContainEqual({ type: 'sending', owner: 1, batch: BATCH, item: 'p1' });
    expect(posted).toContainEqual({ type: 'ended', owner: 1, sent: 0 });
    // Held, not removed: the reservation stays for whoever continues.
    expect(server.calls.some((call) => call.url.endsWith('/cancel-upload') || call.url.endsWith('/complete'))).toBe(false);
  });
});

async function waitFor(condition: () => boolean): Promise<void> {
  for (let tries = 0; tries < 200; tries++) {
    if (condition()) return;
    await new Promise((resolve) => setTimeout(resolve, 0));
  }
  throw new Error('Timed out waiting.');
}
