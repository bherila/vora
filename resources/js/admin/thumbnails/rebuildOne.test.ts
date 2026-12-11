import { type RebuildDeps, rebuildOne } from './rebuildOne';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { postResponse: jest.fn() } }));
jest.mock('@/media/heifPhoto', () => ({ prepareHeifPhoto: jest.fn() }));
jest.mock('@/media/imageProcessing', () => ({ generatePhotoThumbnail: jest.fn() }));

/** jsdom has no fetch Response; the rebuild reads only these members. */
function response(body: string | null, status = 200): Response {
  const blob = new Blob(body === null ? [] : [body]);
  return { ok: status >= 200 && status < 300, status, headers: { get: () => null }, blob: async () => blob } as unknown as Response;
}

const started = {
  rebuild: '01REBUILD',
  kind: 'thumbnail',
  method: 'photo_thumbnail',
  max_edge: 480,
  max_bytes: 1000,
  source_url: '/api/admin/media/derivative-rebuilds/01REBUILD/source',
  upload_url: '/api/admin/media/derivative-rebuilds/01REBUILD/upload',
  complete_url: '/api/admin/media/derivative-rebuilds/01REBUILD/complete',
  media: { id: 7, mime_type: 'image/jpeg', source_max_bytes: 100 },
};

function deps(overrides: Partial<RebuildDeps> = {}): RebuildDeps & { calls: string[] } {
  const calls: string[] = [];
  return {
    calls,
    post: jest.fn(async (url: string) => {
      calls.push(`POST ${url}`);
      if (url.endsWith('/derivative-rebuilds')) return { ok: true, status: 201, data: { data: started } };
      if (url.endsWith('/upload')) return { ok: true, status: 200, data: { data: { url: 'https://storage.example/put', headers: { 'Content-Type': 'image/jpeg' } } } };
      return { ok: true, status: 200, data: { data: { status: 'completed' } } };
    }),
    fetch: jest.fn(async (url: string, init: RequestInit) => {
      calls.push(`${init.method ?? 'GET'} ${url}`);
      return response(init.method === 'PUT' ? null : 'original');
    }),
    derive: jest.fn(async () => new Blob(['jpeg'], { type: 'image/jpeg' })),
    ...overrides,
  };
}

test('starts, reads the source same-origin, builds, uploads and completes in order', async () => {
  const injected = deps();
  const steps: string[] = [];
  await rebuildOne(7, 'thumbnail', new AbortController().signal, (step) => steps.push(step), injected);

  expect(injected.calls).toEqual([
    'POST /api/admin/media/7/derivative-rebuilds',
    'GET /api/admin/media/derivative-rebuilds/01REBUILD/source',
    'POST /api/admin/media/derivative-rebuilds/01REBUILD/upload',
    'PUT https://storage.example/put',
    'POST /api/admin/media/derivative-rebuilds/01REBUILD/complete',
  ]);
  expect(injected.post).toHaveBeenCalledWith('/api/admin/media/derivative-rebuilds/01REBUILD/upload', { size: 4 });
  expect(injected.fetch).toHaveBeenCalledWith('/api/admin/media/derivative-rebuilds/01REBUILD/source', expect.objectContaining({ credentials: 'same-origin', cache: 'no-store' }));
  expect(injected.derive).toHaveBeenCalledWith('photo_thumbnail', expect.any(File), expect.any(AbortSignal));
  expect(steps).toEqual(['Reading original', 'Building', 'Uploading', 'Verifying']);
});

test('the server refusal is the item error', async () => {
  const injected = deps({
    post: jest.fn(async (url: string) => url.endsWith('/complete')
      ? { ok: false, status: 409, data: { code: 'stale', message: 'The media changed since this rebuild started.' } }
      : url.endsWith('/upload')
        ? { ok: true, status: 200, data: { data: { url: 'https://storage.example/put', headers: {} } } }
        : { ok: true, status: 201, data: { data: started } }),
  });
  await expect(rebuildOne(7, 'thumbnail', new AbortController().signal, () => {}, injected)).rejects.toThrow('The media changed since this rebuild started.');
});

test('an oversized source or a non-JPEG result never reaches storage', async () => {
  const big = deps({ fetch: jest.fn(async () => response('x'.repeat(101))) });
  await expect(rebuildOne(7, 'thumbnail', new AbortController().signal, () => {}, big)).rejects.toThrow('larger than the upload limit');

  const png = deps({ derive: jest.fn(async () => new Blob(['png'], { type: 'image/png' })) });
  await expect(rebuildOne(7, 'thumbnail', new AbortController().signal, () => {}, png)).rejects.toThrow('could not build a JPEG');
  expect(png.calls.some((call) => call.startsWith('PUT'))).toBe(false);
});

test('an aborted rebuild stops before uploading', async () => {
  const controller = new AbortController();
  const injected = deps({ derive: jest.fn(async () => { controller.abort(); return new Blob(['jpeg'], { type: 'image/jpeg' }); }) });
  await expect(rebuildOne(7, 'thumbnail', controller.signal, () => {}, injected)).rejects.toBeDefined();
  expect(injected.calls.some((call) => call.endsWith('/upload'))).toBe(false);
});
