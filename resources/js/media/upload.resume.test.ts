import { readMultipartSession, saveMultipartSession, uploadMultipartFile, withRetries } from '@/media/upload';
import { uploadMediaFile } from '@/media/uploadMediaFile';
import { postUpload } from '@/media/uploadRequest';
import { expediteStalledRequests, pauseReason } from '@/media/uploadWatch';

jest.mock('@/media/imageProcessing', () => ({
  supportsClientDerivatives: jest.fn(() => false), computeFileHash: jest.fn().mockResolvedValue('a'.repeat(64)),
  generatePhotoDerivatives: jest.fn(), generatePhotoThumbnail: jest.fn(), generateVideoPoster: jest.fn(),
}));
jest.mock('@/media/videoMetadata', () => ({ readVideoCaptureTime: jest.fn().mockResolvedValue(null) }));
jest.mock('@/media/photoMetadata', () => ({ readPhotoMetadata: jest.fn().mockResolvedValue(null) }));

class FakeXhr {
  static requests: FakeXhr[] = [];
  status = 200;
  upload: { onprogress: ((event: { lengthComputable: boolean; loaded: number; total: number }) => void) | null } = { onprogress: null };
  onload: (() => void) | null = null;
  onerror: (() => void) | null = null;
  onabort: (() => void) | null = null;
  onloadend: (() => void) | null = null;
  url = '';
  constructor() { FakeXhr.requests.push(this); }
  open(_method: string, url: string): void { this.url = url; }
  setRequestHeader(): void { /* Signed headers are not under test here. */ }
  getResponseHeader(): string { return '"etag"'; }
  send(): void { /* Tests control when requests finish. */ }
  abort(): void { this.onabort?.(); this.onloadend?.(); }
  progress(loaded: number, total: number): void { this.upload.onprogress?.({ lengthComputable: true, loaded, total }); }
  finish(status: number): void { this.status = status; this.onload?.(); this.onloadend?.(); }
}

interface FakeResponse { ok: boolean; status: number; headers: { get: () => null }; text: () => Promise<string> }
const json = (body: unknown, status = 200): FakeResponse => ({ ok: status < 300, status, headers: { get: () => null }, text: async () => JSON.stringify(body) });

/** Sleep with the page frozen: the wall clock moves, its timers do not. */
function sleep(ms: number): void {
  jest.setSystemTime(Date.now() + ms);
}

const batch = '0b0c8a4e-3c55-4b7e-9d0f-6a4b7f0e2c11';

beforeEach(() => {
  jest.useFakeTimers();
  FakeXhr.requests = [];
  jest.spyOn(globalThis, 'XMLHttpRequest').mockImplementation(() => new FakeXhr() as unknown as XMLHttpRequest);
  window.localStorage.clear();
  Object.defineProperty(navigator, 'onLine', { value: true, configurable: true });
});

afterEach(() => {
  jest.useRealTimers();
  jest.restoreAllMocks();
  Object.defineProperty(navigator, 'onLine', { value: true, configurable: true });
});

it('after a sleep past the stall timeout and URL lifetime, with no offline event, renews the same reservation and finishes once', async () => {
  let reserves = 0;
  const fetchMock = jest.fn(async (url: string, init?: RequestInit): Promise<FakeResponse> => {
    if (url === '/api/uploads') {
      reserves++;
      return json({
        data: { id: 44, ulid: 'U44' }, upload_url: `https://storage.test/put-${reserves}`, upload_url_ttl_seconds: 300, upload_headers: {},
        thumbnail_upload_url: null, thumbnail_upload_headers: null, multipart: { enabled: false, threshold_bytes: 1, part_size_bytes: 4 },
        request: JSON.parse(init?.body as string) as unknown,
      });
    }
    return json({ success: true });
  });
  globalThis.fetch = fetchMock as unknown as typeof fetch;
  const controller = new AbortController();
  const result = uploadMediaFile({
    file: new File(['photo'], 'IMG_1.jpg', { type: 'image/jpeg' }), title: 'IMG_1',
    destination: { kind: 'private', uploadBatch: batch, destination: null }, signal: controller.signal, onProgress: jest.fn(),
  });
  await jest.advanceTimersByTimeAsync(0);
  expect(FakeXhr.requests).toHaveLength(1);
  FakeXhr.requests[0]!.progress(2, 5);

  // Ten minutes locked: the PUT never errors and its watchdog never ran.
  sleep(10 * 60_000);
  const returnedAt = Date.now();
  await jest.advanceTimersByTimeAsync(3_000);
  expect(expediteStalledRequests({ signals: new Set([controller.signal]), since: returnedAt, quietMs: 15_000 })).toBe(1);
  await jest.advanceTimersByTimeAsync(1_000);

  const reserveBodies = fetchMock.mock.calls.filter(([url]) => url === '/api/uploads').map(([, init]) => JSON.parse(init?.body as string) as { upload_request_id: string });
  expect(reserveBodies).toHaveLength(2);
  expect(reserveBodies[1]!.upload_request_id).toBe(reserveBodies[0]!.upload_request_id);
  expect(FakeXhr.requests).toHaveLength(2);
  expect(FakeXhr.requests[1]!.url).toBe('https://storage.test/put-2');
  FakeXhr.requests[1]!.finish(200);
  await expect(result).resolves.toEqual({ id: 44, ulid: 'U44' });
  expect(fetchMock.mock.calls.filter(([url]) => url === '/api/media/44/complete')).toHaveLength(1);
  expect(fetchMock.mock.calls.some(([url]) => url.endsWith('/cancel-upload'))).toBe(false);
});

it('leaves a live slow transfer alone', async () => {
  const controller = new AbortController();
  const signals = new Set([controller.signal]);
  const result = uploadMultipartFile(new File(['abcdefgh'], 'clip.mp4'), {
    sessionKey: 'slow', session: { mediaId: 7, uploadId: 'u', partSizeBytes: 8, completedParts: [], createdAt: '2026-12-18' },
    presignParts: async () => [{ part_number: 1, url: '/part', headers: {} }],
    complete: async () => {}, abort: async () => {}, onProgress: jest.fn(), signal: controller.signal,
  });
  await jest.advanceTimersByTimeAsync(0);
  const xhr = FakeXhr.requests[0]!;
  xhr.progress(1, 8);
  sleep(40_000);
  const returnedAt = Date.now();
  // A few bytes arrive after returning: it is alive, however slow.
  xhr.progress(2, 8);
  await jest.advanceTimersByTimeAsync(3_000);
  expect(expediteStalledRequests({ signals, since: returnedAt, quietMs: 15_000 })).toBe(0);
  // A brief switch away is not a stall either.
  xhr.progress(3, 8);
  sleep(5_000);
  expect(expediteStalledRequests({ signals, since: Date.now(), quietMs: 15_000 })).toBe(0);
  expect(FakeXhr.requests).toHaveLength(1);
  xhr.finish(200);
  await result;
});

it('only trips requests made for the given uploads', async () => {
  const mine = new AbortController();
  const theirs = new AbortController();
  const put = (signal: AbortSignal): Promise<void> => uploadMultipartFile(new File(['ab'], 'a.mp4'), {
    sessionKey: `k-${String(signal === mine.signal)}`, session: { mediaId: 1, uploadId: 'u', partSizeBytes: 2, completedParts: [], createdAt: '2026-12-18' },
    presignParts: async () => [{ part_number: 1, url: '/part', headers: {} }], complete: async () => {}, abort: async () => {}, onProgress: jest.fn(), signal,
  });
  const first = put(mine.signal);
  const second = put(theirs.signal);
  void second.catch(() => {});
  await jest.advanceTimersByTimeAsync(0);
  sleep(60_000);
  expect(expediteStalledRequests({ signals: new Set([mine.signal]), since: Date.now(), quietMs: 15_000 })).toBe(1);
  await jest.advanceTimersByTimeAsync(1_000);
  FakeXhr.requests[2]!.finish(200);
  await first;
  theirs.abort();
});

it('re-signs only the part a suspension left silent and keeps confirmed parts', async () => {
  let signed = 0;
  const presignParts = jest.fn(async (parts: { partNumber: number }[]): Promise<{ part_number: number; url: string; headers: Record<string, string> }[]> => {
    signed++;
    return parts.map((part) => ({ part_number: part.partNumber, url: `/part-${part.partNumber}-${signed}`, headers: {} }));
  });
  const complete = jest.fn(async () => {});
  const abort = jest.fn(async () => {});
  const controller = new AbortController();
  const result = uploadMultipartFile(new File(['abcdefgh'], 'clip.mp4'), {
    sessionKey: 'resume', session: { mediaId: 7, uploadId: 'u', partSizeBytes: 4, completedParts: [], createdAt: '2026-12-18' },
    presignParts, complete, abort, onProgress: jest.fn(), signal: controller.signal,
  });
  await jest.advanceTimersByTimeAsync(0);
  FakeXhr.requests[0]!.finish(200);
  await jest.advanceTimersByTimeAsync(0);
  expect(readMultipartSession('resume')?.completedParts).toEqual([{ part_number: 1, etag: '"etag"' }]);

  sleep(30 * 60_000);
  expect(expediteStalledRequests({ signals: new Set([controller.signal]), since: Date.now(), quietMs: 15_000 })).toBe(1);
  await jest.advanceTimersByTimeAsync(1_000);
  expect(presignParts.mock.calls.map(([parts]) => parts.map((part) => part.partNumber))).toEqual([[1], [2], [2]]);
  expect(FakeXhr.requests[2]!.url).toBe('/part-2-3');
  FakeXhr.requests[2]!.finish(200);
  await result;
  expect(complete).toHaveBeenCalledTimes(1);
  expect(complete).toHaveBeenCalledWith([{ part_number: 1, etag: '"etag"' }, { part_number: 2, etag: '"etag"' }]);
  expect(abort).not.toHaveBeenCalled();
});

it('an internal pause keeps the multipart session; only Stop aborts it', async () => {
  const opts = () => ({
    sessionKey: 'resume', session: { mediaId: 7, uploadId: 'u', partSizeBytes: 4, completedParts: [], createdAt: '2026-12-18' },
    presignParts: jest.fn(async () => [{ part_number: 1, url: '/part', headers: {} }]),
    complete: jest.fn(async () => {}), abort: jest.fn(async () => {}), onProgress: jest.fn(),
  });
  const paused = opts();
  const pause = new AbortController();
  saveMultipartSession('resume', { ...paused.session, completedParts: [{ part_number: 1, etag: '"1"' }] });
  const result = uploadMultipartFile(new File(['abcdefgh'], 'clip.mp4'), {
    ...paused, session: { ...paused.session, completedParts: [{ part_number: 1, etag: '"1"' }] }, signal: pause.signal,
  });
  const settled = expect(result).rejects.toMatchObject({ name: 'AbortError' });
  await jest.advanceTimersByTimeAsync(0);
  pause.abort(pauseReason());
  await settled;
  expect(paused.abort).not.toHaveBeenCalled();
  expect(readMultipartSession('resume')?.completedParts).toEqual([{ part_number: 1, etag: '"1"' }]);

  const stopped = opts();
  const stop = new AbortController();
  const again = uploadMultipartFile(new File(['abcdefgh'], 'clip.mp4'), { ...stopped, signal: stop.signal });
  const ended = expect(again).rejects.toMatchObject({ name: 'AbortError' });
  await jest.advanceTimersByTimeAsync(0);
  stop.abort();
  await ended;
  expect(stopped.abort).toHaveBeenCalledTimes(1);
  expect(readMultipartSession('resume')).toBeNull();
});

it('reports a JSON response a suspension lost as a timeout and retries it', async () => {
  const fetchMock = jest.fn()
    .mockImplementationOnce((_url: string, init: RequestInit) => new Promise((_, reject) => {
      init.signal?.addEventListener('abort', () => reject(new DOMException('Stopped', 'AbortError')));
    }))
    .mockResolvedValueOnce(json({ ok: true }));
  globalThis.fetch = fetchMock as unknown as typeof fetch;
  const controller = new AbortController();
  const result = withRetries(() => postUpload('/api/media/9/complete', {}, controller.signal), controller.signal);
  await jest.advanceTimersByTimeAsync(0);
  sleep(5 * 60_000);
  expect(expediteStalledRequests({ signals: new Set([controller.signal]), since: Date.now(), quietMs: 15_000 })).toBe(1);
  await jest.advanceTimersByTimeAsync(1_000);
  await expect(result).resolves.toEqual({ ok: true });
  expect(fetchMock).toHaveBeenCalledTimes(2);
});

it('an offline wait resumes without the online event', async () => {
  Object.defineProperty(navigator, 'onLine', { value: false, configurable: true });
  const operation = jest.fn(async () => 'ok');
  const result = withRetries(operation);
  await jest.advanceTimersByTimeAsync(0);
  expect(operation).not.toHaveBeenCalled();
  // Restored from a frozen state: the browser is online again but never said so.
  Object.defineProperty(navigator, 'onLine', { value: true, configurable: true });
  document.dispatchEvent(new Event('visibilitychange'));
  await expect(result).resolves.toBe('ok');

  Object.defineProperty(navigator, 'onLine', { value: false, configurable: true });
  const polled = withRetries(operation);
  await jest.advanceTimersByTimeAsync(0);
  Object.defineProperty(navigator, 'onLine', { value: true, configurable: true });
  await jest.advanceTimersByTimeAsync(15_000);
  await expect(polled).resolves.toBe('ok');
  expect(jest.getTimerCount()).toBe(0);
});
