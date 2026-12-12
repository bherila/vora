import { prefetchAllowed, prefetchInto, preloadImage, TtlCache } from '@/media/prefetch';

/** Stands in for `Image`, which jsdom never loads, so a test can finish each load. */
class FakeImage {
  static created: FakeImage[] = [];
  onload: (() => void) | null = null;
  onerror: (() => void) | null = null;
  decoding = '';
  src = '';
  decode = jest.fn(() => Promise.resolve());
  removeAttribute = jest.fn((name: string) => { if (name === 'src') this.src = ''; });
  constructor() { FakeImage.created.push(this); }
}

describe('prefetchAllowed', () => {
  it.each([
    ['no Network Information API', {}, true],
    ['a fast connection', { connection: { effectiveType: '4g' } }, true],
    ['a 3G connection', { connection: { effectiveType: '3g' } }, true],
    ['Save-Data', { connection: { saveData: true, effectiveType: '4g' } }, false],
    ['a 2G connection', { connection: { effectiveType: '2g' } }, false],
    ['a slow 2G connection', { connection: { effectiveType: 'slow-2g' } }, false],
  ])('with %s', (_label, nav, allowed) => {
    expect(prefetchAllowed(nav)).toBe(allowed);
  });
});

describe('preloadImage', () => {
  const RealImage = window.Image;
  beforeEach(() => {
    FakeImage.created = [];
    Object.defineProperty(window, 'Image', { configurable: true, writable: true, value: FakeImage });
  });
  afterEach(() => { Object.defineProperty(window, 'Image', { configurable: true, writable: true, value: RealImage }); });

  it('loads the URL asynchronously and resolves once it has loaded', async () => {
    const loaded = preloadImage('/photo-2');
    const [image] = FakeImage.created;
    expect(image?.src).toBe('/photo-2');
    expect(image?.decoding).toBe('async');
    image?.onload?.();
    await expect(loaded).resolves.toBeUndefined();
    expect(image?.decode).not.toHaveBeenCalled();
  });

  it('rejects when the image fails', async () => {
    const loaded = preloadImage('/missing');
    FakeImage.created[0]?.onerror?.();
    await expect(loaded).rejects.toThrow('Could not preload /missing');
  });

  it('stops a stale preload when its signal aborts and ignores its late load', async () => {
    const controller = new AbortController();
    const loaded = preloadImage('/stale', { signal: controller.signal });
    const [image] = FakeImage.created;
    controller.abort();
    await expect(loaded).rejects.toMatchObject({ name: 'AbortError' });
    expect(image?.removeAttribute).toHaveBeenCalledWith('src');
    expect(image?.onload).toBeNull();
  });

  it('starts nothing once already aborted', async () => {
    const controller = new AbortController();
    controller.abort();
    await expect(preloadImage('/never', { signal: controller.signal })).rejects.toMatchObject({ name: 'AbortError' });
    expect(FakeImage.created).toHaveLength(0);
  });
});

describe('TtlCache', () => {
  it('expires entries after their lifetime', () => {
    let now = 1_000;
    const cache = new TtlCache<string>(4, 500, () => now);
    cache.set('a', 'first');
    now += 499;
    expect(cache.get('a')).toBe('first');
    now += 1;
    expect(cache.get('a')).toBeUndefined();
    expect(cache.size).toBe(0);
  });

  it('keeps at most its bound, dropping the oldest first', () => {
    const cache = new TtlCache<number>(2, 10_000);
    cache.set('a', 1);
    cache.set('b', 2);
    cache.set('a', 3);
    cache.set('c', 4);
    expect(cache.size).toBe(2);
    expect(cache.get('b')).toBeUndefined();
    expect(cache.get('a')).toBe(3);
    expect(cache.get('c')).toBe(4);
  });

  it('hands an entry out once', () => {
    const cache = new TtlCache<string>(2, 10_000);
    cache.set('a', 'detail');
    expect(cache.take('a')).toBe('detail');
    expect(cache.take('a')).toBeUndefined();
  });

  it('removes an entry only while it still holds the given value', () => {
    const cache = new TtlCache<string>(2, 10_000);
    cache.set('a', 'old');
    cache.set('a', 'new');
    cache.deleteIf('a', 'old');
    expect(cache.get('a')).toBe('new');
    cache.deleteIf('a', 'new');
    expect(cache.has('a')).toBe(false);
  });
});

describe('prefetchInto', () => {
  it('shares one request between a prefetch and a later use', async () => {
    const cache = new TtlCache<Promise<string>>(2, 10_000);
    const load = jest.fn(() => Promise.resolve('detail'));
    const first = prefetchInto(cache, 'a', load);
    const second = prefetchInto(cache, 'a', load);
    expect(second).toBe(first);
    expect(load).toHaveBeenCalledTimes(1);
    await expect(cache.take('a')).resolves.toBe('detail');
  });

  it('forgets a failed request so the next use tries again', async () => {
    const cache = new TtlCache<Promise<string>>(2, 10_000);
    await expect(prefetchInto(cache, 'a', () => Promise.reject(new Error('Denied')))).rejects.toThrow('Denied');
    expect(cache.has('a')).toBe(false);
  });

  it('does not bring back a request dropped while it was in flight', async () => {
    const cache = new TtlCache<Promise<string>>(2, 10_000);
    let finish: (value: string) => void = () => undefined;
    const request = prefetchInto(cache, 'a', () => new Promise<string>((resolve) => { finish = resolve; }));
    cache.clear();
    finish('stale');
    await request;
    expect(cache.has('a')).toBe(false);
  });
});
