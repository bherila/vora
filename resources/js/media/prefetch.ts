/**
 * Helpers for warming what a viewer is likely to show next: whether the
 * connection can afford it, an image preloader, and a small expiring cache.
 *
 * Prefetching never widens access. Callers prefetch through the same API
 * routes and image URLs the viewer itself uses, so the server authorizes
 * every request as it would on navigation.
 */

/** The parts of the Network Information API read here; most browsers lack it. */
interface NetworkInformationLike {
  saveData?: boolean;
  effectiveType?: string;
}

interface NavigatorWithConnection {
  connection?: NetworkInformationLike | undefined;
}

/**
 * False when the viewer asked to save data or is on a 2G-class connection.
 * Where the API is missing (Safari, Firefox), prefetching is allowed.
 */
export function prefetchAllowed(nav: NavigatorWithConnection | undefined = typeof navigator === 'undefined' ? undefined : navigator as NavigatorWithConnection): boolean {
  const connection = nav?.connection;
  if (!connection) return true;
  if (connection.saveData === true) return false;
  return connection.effectiveType !== 'slow-2g' && connection.effectiveType !== '2g';
}

interface PreloadImageOptions {
  signal?: AbortSignal | undefined;
  /** Also decode it, so showing it costs no decode. Costly for large originals. */
  decode?: boolean | undefined;
}

/**
 * Loads an image into the browser's cache, as an `<img>` with the same URL
 * would. Resolves once it has loaded (and decoded, when asked) and rejects if
 * it fails or the signal aborts, which also stops the download.
 */
export function preloadImage(src: string, { signal, decode = false }: PreloadImageOptions = {}): Promise<void> {
  return new Promise((resolve, reject) => {
    if (signal?.aborted) { reject(new DOMException('Aborted', 'AbortError')); return; }
    const image = new Image();
    const finish = (): void => {
      image.onload = null;
      image.onerror = null;
      signal?.removeEventListener('abort', abort);
    };
    const abort = (): void => {
      finish();
      // An empty source cancels the request in browsers that still have it open.
      image.removeAttribute('src');
      reject(new DOMException('Aborted', 'AbortError'));
    };
    image.onload = () => {
      finish();
      if (decode && typeof image.decode === 'function') image.decode().then(resolve, resolve);
      else resolve();
    };
    image.onerror = () => {
      finish();
      reject(new Error(`Could not preload ${src}`));
    };
    signal?.addEventListener('abort', abort, { once: true });
    image.decoding = 'async';
    image.src = src;
  });
}

/**
 * A small map whose entries expire `ttlMs` after they were set and which
 * keeps at most `maxEntries`, dropping the oldest first. Short lifetimes keep
 * prefetched data from outliving changes such as moderation or revoked access.
 */
export class TtlCache<V> {
  private readonly entries = new Map<string, { value: V; expiresAt: number }>();

  constructor(
    private readonly maxEntries: number,
    private readonly ttlMs: number,
    private readonly now: () => number = Date.now,
  ) {}

  get size(): number {
    return this.entries.size;
  }

  get(key: string): V | undefined {
    const entry = this.entries.get(key);
    if (!entry) return undefined;
    if (entry.expiresAt <= this.now()) {
      this.entries.delete(key);
      return undefined;
    }
    return entry.value;
  }

  has(key: string): boolean {
    return this.get(key) !== undefined;
  }

  /** Returns a fresh entry and removes it, so it is used at most once. */
  take(key: string): V | undefined {
    const value = this.get(key);
    this.entries.delete(key);
    return value;
  }

  set(key: string, value: V): void {
    this.entries.delete(key);
    this.entries.set(key, { value, expiresAt: this.now() + this.ttlMs });
    while (this.entries.size > this.maxEntries) {
      const oldest = this.entries.keys().next().value;
      if (oldest === undefined) break;
      this.entries.delete(oldest);
    }
  }

  /** Removes the entry only while it still holds `value`. */
  deleteIf(key: string, value: V): void {
    if (this.entries.get(key)?.value === value) this.entries.delete(key);
  }

  delete(key: string): void {
    this.entries.delete(key);
  }

  clear(): void {
    this.entries.clear();
  }
}

/**
 * Memoizes in-flight and settled requests by key in `cache`, so a prefetch and
 * a later navigation share one request. A failed request leaves the cache, so
 * navigation tries again rather than reusing the failure.
 */
export function prefetchInto<V>(cache: TtlCache<Promise<V>>, key: string, load: () => Promise<V>): Promise<V> {
  const existing = cache.get(key);
  if (existing) return existing;
  const request = load();
  cache.set(key, request);
  request.catch(() => cache.deleteIf(key, request));
  return request;
}
