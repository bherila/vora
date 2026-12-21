import { prepareHeifPhoto } from '@/media/heifPhoto';
import { generatePhotoDisplay, generatePhotoThumbnail, isAnimatedImage } from '@/media/imageProcessing';

import { browserRebuildDeps, type RebuildDeps, rebuildOne } from './rebuildOne';

jest.mock('@/media/heifPhoto', () => ({ prepareHeifPhoto: jest.fn() }));
jest.mock('@/media/imageProcessing', () => ({ generatePhotoThumbnail: jest.fn(), generatePhotoDisplay: jest.fn(), isAnimatedImage: jest.fn(async () => false) }));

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
    retry: { baseMs: 1, random: () => 0 },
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
  expect(injected.post).toHaveBeenCalledWith('/api/admin/media/derivative-rebuilds/01REBUILD/upload', { size: 4 }, expect.any(AbortSignal));
  expect(injected.fetch).toHaveBeenCalledWith('/api/admin/media/derivative-rebuilds/01REBUILD/source', expect.objectContaining({ credentials: 'same-origin', cache: 'no-store' }));
  expect(injected.derive).toHaveBeenCalledWith('photo_thumbnail', expect.any(File), expect.any(AbortSignal));
  expect(steps).toEqual(['Reading original', 'Building', 'Uploading', 'Verifying']);
});

type Answer = { ok: boolean; status: number; data: unknown; headers?: { get: (name: string) => string | null } } | Error;

/** Answers each step from its own list in turn, then as the happy path does. */
function scripted(script: { start?: Answer[]; upload?: Answer[]; complete?: Answer[] }): RebuildDeps['post'] {
  const happy = deps().post;
  return jest.fn(async (url: string, body: unknown, signal?: AbortSignal) => {
    const step = url.endsWith('/derivative-rebuilds') ? 'start' : url.endsWith('/upload') ? 'upload' : 'complete';
    const next = script[step]?.shift();
    if (next instanceof Error) throw next;
    return next ?? happy(url, body, signal);
  });
}

const refused = (status: number, code: string, message: string): Answer => ({ ok: false, status, data: { success: false, code, message } });

test('the server refusal is the item error, and a 409 or 422 is never retried', async () => {
  const stale = deps({ post: scripted({ complete: [refused(409, 'stale', 'The media changed since this rebuild started.')] }) });
  await expect(rebuildOne(7, 'thumbnail', new AbortController().signal, () => {}, stale)).rejects.toThrow('The media changed since this rebuild started.');
  expect(jest.mocked(stale.post).mock.calls.filter(([url]) => url.endsWith('/complete'))).toHaveLength(1);

  const blocked = deps({ post: scripted({ start: [refused(422, 'needs_transcoder', 'Video posters cannot be rebuilt in the browser; they need the transcoder.')] }) });
  await expect(rebuildOne(7, 'thumbnail', new AbortController().signal, () => {}, blocked)).rejects.toThrow('they need the transcoder');
  expect(blocked.post).toHaveBeenCalledTimes(1);
});

test('a rate-limited or unavailable step is retried and the rebuild carries on', async () => {
  const limited = { ok: false, status: 429, data: { message: 'Too Many Attempts.' }, headers: { get: () => '0' } };
  const injected = deps({ post: scripted({ start: [limited, { ok: false, status: 502, data: '<html>Bad gateway</html>' }], complete: [{ ok: false, status: 503, data: null }] }) });
  await rebuildOne(7, 'thumbnail', new AbortController().signal, () => {}, injected);

  const urls = jest.mocked(injected.post).mock.calls.map(([url]) => url.split('/').pop());
  expect(urls).toEqual(['derivative-rebuilds', 'derivative-rebuilds', 'derivative-rebuilds', 'upload', 'complete', 'complete']);
});

test('a step still unavailable after three retries fails with a message', async () => {
  const down = { ok: false, status: 503, data: { message: 'Down for maintenance.' } };
  const injected = deps({ post: scripted({ start: [down, down, down, down, down] }) });
  await expect(rebuildOne(7, 'thumbnail', new AbortController().signal, () => {}, injected)).rejects.toThrow('Down for maintenance.');
  expect(injected.post).toHaveBeenCalledTimes(4);
});

test('the storage PUT is sent again after a storage error', async () => {
  let puts = 0;
  const injected = deps({
    fetch: jest.fn(async (_url: string, init: RequestInit) => {
      if (init.method !== 'PUT') return response('original');
      puts += 1;
      return puts === 1 ? response(null, 500) : response(null);
    }),
  });
  await rebuildOne(7, 'thumbnail', new AbortController().signal, () => {}, injected);
  expect(puts).toBe(2);
});

test('complete is asked again after no answer: a rebuild that completed reads as rebuilt', async () => {
  const injected = deps({ post: scripted({ complete: [new TypeError('Failed to fetch')] }) });
  await expect(rebuildOne(7, 'thumbnail', new AbortController().signal, () => {}, injected)).resolves.toBeUndefined();
  expect(jest.mocked(injected.post).mock.calls.filter(([url]) => url.endsWith('/complete'))).toHaveLength(2);
});

test('complete closed meanwhile after no answer is reported as unknown, not as finished', async () => {
  const injected = deps({ post: scripted({ complete: [new TypeError('Failed to fetch'), refused(409, 'closed', 'This rebuild is already finished.')] }) });
  await expect(rebuildOne(7, 'thumbnail', new AbortController().signal, () => {}, injected)).rejects.toThrow('Scan again to see whether it was rebuilt.');
});

test('Stop while waiting to retry stops the rebuild with nothing more requested', async () => {
  const controller = new AbortController();
  const limited = { ok: false, status: 429, data: null, headers: { get: () => '30' } };
  const injected = deps({ post: scripted({ start: [limited] }) });
  const run = rebuildOne(7, 'thumbnail', controller.signal, () => {}, injected);
  await Promise.resolve();
  controller.abort();

  await expect(run).rejects.toMatchObject({ name: 'AbortError' });
  expect(injected.post).toHaveBeenCalledTimes(1);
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

test('the browser builds each method the way an upload does', async () => {
  const signal = new AbortController().signal;
  const source = new File(['original'], 'source', { type: 'image/heic' });
  const preview = new Blob(['preview'], { type: 'image/jpeg' });
  const small = new Blob(['small'], { type: 'image/jpeg' });
  const large = new Blob(['large'], { type: 'image/jpeg' });
  jest.mocked(prepareHeifPhoto).mockResolvedValue({ preview, width: 4000, height: 3000 });
  jest.mocked(generatePhotoThumbnail).mockResolvedValue(small);
  jest.mocked(generatePhotoDisplay).mockResolvedValue(large);

  await expect(browserRebuildDeps.derive('heif_preview', source, signal)).resolves.toBe(preview);
  await expect(browserRebuildDeps.derive('heif_thumbnail', source, signal)).resolves.toBe(small);
  expect(generatePhotoThumbnail).toHaveBeenLastCalledWith(preview);
  await expect(browserRebuildDeps.derive('photo_display', source, signal)).resolves.toBe(large);
  expect(generatePhotoDisplay).toHaveBeenCalledWith(source);
  await expect(browserRebuildDeps.derive('photo_thumbnail', source, signal)).resolves.toBe(small);
  expect(generatePhotoThumbnail).toHaveBeenLastCalledWith(source);
});

test('a display rebuild asks the server for the display kind', async () => {
  const injected = deps();
  await rebuildOne(7, 'display', new AbortController().signal, () => {}, injected);
  expect(injected.post).toHaveBeenCalledWith('/api/admin/media/7/derivative-rebuilds', { kind: 'display' }, expect.any(AbortSignal));
});

test('an animated photo gets no still display copy from a rebuild', async () => {
  const source = new File(['animated'], 'source', { type: 'image/webp' });
  jest.mocked(isAnimatedImage).mockResolvedValueOnce(true);
  jest.mocked(generatePhotoDisplay).mockClear();
  await expect(browserRebuildDeps.derive('photo_display', source, new AbortController().signal)).rejects.toThrow('An animated photo is shown as it is');
  expect(isAnimatedImage).toHaveBeenCalledWith(source);
  expect(generatePhotoDisplay).not.toHaveBeenCalled();
});
