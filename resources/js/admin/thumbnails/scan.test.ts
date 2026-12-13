import { createScanPacer, fetchScanPage, scanLoop, type ScanPage } from './scan';

/** jsdom has no fetch Response; requestJson reads only these members. */
function response(status: number, body: unknown, retryAfter: string | null = null): Response {
  const headers = { get: (name: string) => (name === 'Retry-After' ? retryAfter : null) };
  return { ok: status >= 200 && status < 300, status, headers, text: async () => JSON.stringify(body) } as unknown as Response;
}

const page = (next: number | null): ScanPage => ({ data: [], meta: { scanned: 100, unchecked: 0, next_cursor: next } });

afterEach(() => {
  jest.useRealTimers();
  Reflect.deleteProperty(globalThis, 'fetch');
});

test('scans with the cursor and type filter, retrying a rate limit', async () => {
  const fetchMock = jest.fn()
    .mockResolvedValueOnce(response(429, { message: 'Too Many Attempts.' }, '0'))
    .mockResolvedValueOnce(response(200, page(300)));
  Object.defineProperty(globalThis, 'fetch', { configurable: true, value: fetchMock });

  await expect(fetchScanPage(200, 'photo', new AbortController().signal)).resolves.toEqual(page(300));
  expect(fetchMock).toHaveBeenCalledTimes(2);
  expect(fetchMock).toHaveBeenCalledWith(
    '/api/admin/media/thumbnails/scan?kind=thumbnail&limit=100&cursor=200&type=photo',
    expect.objectContaining({ method: 'GET', credentials: 'same-origin' }),
  );
});

test('scans for display copies when asked', async () => {
  const fetchMock = jest.fn().mockResolvedValue(response(200, page(null)));
  Object.defineProperty(globalThis, 'fetch', { configurable: true, value: fetchMock });

  await fetchScanPage(null, 'photo', new AbortController().signal, 'display');
  expect(fetchMock).toHaveBeenCalledWith('/api/admin/media/thumbnails/scan?kind=display&limit=100&type=photo', expect.anything());
});

test('a scan that keeps failing reports the server message', async () => {
  const fetchMock = jest.fn().mockResolvedValue(response(422, { message: 'The cursor field must be an integer.' }));
  Object.defineProperty(globalThis, 'fetch', { configurable: true, value: fetchMock });

  await expect(fetchScanPage(null, 'all', new AbortController().signal)).rejects.toThrow('The cursor field must be an integer.');
  expect(fetchMock).toHaveBeenCalledTimes(1);
});

test('the loop follows the cursor to the end, spacing request starts', async () => {
  jest.useFakeTimers();
  const startedAt: number[] = [];
  const pages: Record<string, ScanPage> = { null: page(100), 100: page(200), 200: page(null) };
  const fetchPage = jest.fn(async (cursor: number | null) => {
    startedAt.push(Date.now());
    return pages[String(cursor)] as ScanPage;
  });

  const run = scanLoop(fetchPage, { from: null, type: 'all', kind: 'thumbnail', signal: new AbortController().signal, pacer: createScanPacer(2500), onPage: () => true });
  await jest.advanceTimersByTimeAsync(10_000);

  await expect(run).resolves.toBeNull();
  expect(fetchPage.mock.calls.map((call) => call[0])).toEqual([null, 100, 200]);
  expect(startedAt[1]! - startedAt[0]!).toBe(2500);
  expect(startedAt[2]! - startedAt[1]!).toBe(2500);
});

test('the loop stops when told to and returns where to continue', async () => {
  const fetchPage = jest.fn(async (cursor: number | null) => page((cursor ?? 0) + 100));
  const run = scanLoop(fetchPage, { from: 400, type: 'all', kind: 'display', signal: new AbortController().signal, pacer: createScanPacer(0), onPage: () => false });

  await expect(run).resolves.toBe(500);
  expect(fetchPage).toHaveBeenCalledWith(400, 'all', expect.any(AbortSignal), 'display');
  expect(fetchPage).toHaveBeenCalledTimes(1);
});
