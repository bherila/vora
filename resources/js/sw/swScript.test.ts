/**
 * @jest-environment node
 */
import { BACKGROUND_SYNC_TAG } from '@/media/backgroundUpload';
import { startUploadSync, type UploadSyncGlobal } from '@/sw/uploadSyncWorker';

// Node's own modules, typed here: the project's TypeScript config has no Node types.
const { readFileSync } = jest.requireActual<{ readFileSync: (path: string, encoding: 'utf8') => string }>('fs');
const { runInNewContext } = jest.requireActual<{ runInNewContext: (code: string, context: object, options: { filename: string }) => unknown }>('vm');

/** public/sw.js is a classic script; these run it in a fake service worker global. Jest runs from the repository root. */
const SOURCE = readFileSync('public/sw.js', 'utf8');
const ORIGIN = 'https://vora.example';

type Listener = (event: Record<string, unknown>) => void;

interface FakeWorker {
  listeners: Map<string, Listener[]>;
  scope: Record<string, unknown>;
  showNotification: jest.Mock;
  matchAll: jest.Mock;
  openWindow: jest.Mock;
  imported: string[];
  stored: unknown[];
  dispatch: (type: string, event: Record<string, unknown>) => Promise<unknown>;
}

function load(importScripts: (scope: Record<string, unknown>, url: string) => void): FakeWorker {
  const listeners = new Map<string, Listener[]>();
  const showNotification = jest.fn(async () => undefined);
  const matchAll = jest.fn(async (): Promise<unknown[]> => []);
  const openWindow = jest.fn(async () => null);
  const imported: string[] = [];
  const stored: unknown[] = [];
  const clients = { matchAll, openWindow, claim: jest.fn(async () => undefined) };
  // The share target's database: one store, one put.
  const indexedDB = {
    open: () => {
      const request: Record<string, unknown> = {};
      const db = {
        createObjectStore: jest.fn(),
        close: jest.fn(),
        transaction: () => {
          const transaction: Record<string, unknown> = {};
          transaction.objectStore = () => ({ put: (value: unknown) => { stored.push(value); setTimeout(() => (transaction.oncomplete as () => void)()); } });
          return transaction;
        },
      };
      request.result = db;
      setTimeout(() => (request.onsuccess as () => void)());
      return request;
    },
  };
  const scope: Record<string, unknown> = {
    location: { origin: ORIGIN },
    registration: { showNotification },
    clients,
    skipWaiting: jest.fn(),
    navigator: { onLine: true },
    addEventListener: (type: string, listener: Listener) => listeners.set(type, [...(listeners.get(type) ?? []), listener]),
  };
  const context = {
    self: scope,
    clients,
    indexedDB,
    URL,
    File,
    Response: { redirect: (url: string, status: number) => ({ redirect: url, status }) },
    importScripts: (url: string) => {
      imported.push(url);
      importScripts(scope, url);
    },
  };
  runInNewContext(SOURCE, context, { filename: 'public/sw.js' });
  const dispatch = async (type: string, event: Record<string, unknown>): Promise<unknown> => {
    let waited: unknown;
    const full = { ...event, waitUntil: (promise: unknown) => { waited = promise; }, respondWith: (promise: unknown) => { waited = promise; } };
    (listeners.get(type) ?? []).forEach((listener) => listener(full));
    return waited;
  };
  return { listeners, scope, showNotification, matchAll, openWindow, imported, stored, dispatch };
}

const missingBundle = (): void => {
  throw new Error('NetworkError: Failed to load /build/sw-upload-sync.js');
};

function pushEvent(payload: unknown): Record<string, unknown> {
  return { data: { json: () => payload, text: () => JSON.stringify(payload) } };
}

function shareEvent(files: File[]): Record<string, unknown> {
  return {
    request: {
      url: `${ORIGIN}/events/share`, method: 'POST',
      formData: async () => ({ getAll: (name: string) => (name === 'media' ? files : []) }),
    },
  };
}

describe('public/sw.js', () => {
  it('still shows push notifications, opens their links and takes shared files when the upload bundle is missing', async () => {
    const worker = load(missingBundle);
    expect(worker.imported).toEqual(['/build/sw-upload-sync.js']);
    expect(worker.listeners.has('sync')).toBe(false);

    await worker.dispatch('push', pushEvent({ title: 'New comment', body: 'Hi', data: { url: '/posts/1' } }));
    expect(worker.showNotification).toHaveBeenCalledWith('New comment', expect.objectContaining({ body: 'Hi', data: { url: '/posts/1' } }));

    const close = jest.fn();
    await worker.dispatch('notificationclick', { notification: { close, data: { url: '/posts/1' } } });
    expect(close).toHaveBeenCalled();
    expect(worker.openWindow).toHaveBeenCalledWith(`${ORIGIN}/posts/1`);

    const focus = jest.fn(async () => undefined);
    worker.matchAll.mockResolvedValueOnce([{ url: `${ORIGIN}/posts/1`, focus }]);
    await worker.dispatch('notificationclick', { notification: { close, data: { url: '/posts/1' } } });
    expect(focus).toHaveBeenCalled();
    expect(worker.openWindow).toHaveBeenCalledTimes(1);

    const photo = new File([new Uint8Array(3)], 'shared.jpg', { type: 'image/jpeg' });
    const response = await worker.dispatch('fetch', shareEvent([photo, new File([], 'empty.jpg')]));
    expect(response).toEqual({ redirect: '/upload?to=event&shared=1', status: 303 });
    expect(worker.stored).toEqual([[photo]]);
  });

  it('adds the sync handler from the upload bundle without changing push, clicks or sharing', async () => {
    const worker = load((scope, url) => {
      expect(url).toBe('/build/sw-upload-sync.js');
      startUploadSync(scope as unknown as UploadSyncGlobal);
    });
    expect(worker.listeners.get('sync')).toHaveLength(1);
    expect(worker.listeners.get('push')).toHaveLength(1);
    expect(worker.listeners.get('notificationclick')).toHaveLength(1);
    expect(worker.listeners.get('fetch')).toHaveLength(1);

    await worker.dispatch('push', pushEvent({ title: 'Vora' }));
    expect(worker.showNotification).toHaveBeenCalledTimes(1);
    const response = await worker.dispatch('fetch', shareEvent([new File([new Uint8Array(1)], 'a.jpg')]));
    expect(response).toEqual({ redirect: '/upload?to=event&shared=1', status: 303 });

    // Without the device queue (no IndexedDB here) a sync event ends quietly: nothing to send.
    await expect(worker.dispatch('sync', { tag: BACKGROUND_SYNC_TAG, lastChance: false })).resolves.toBeUndefined();
    // Other tags are not ours.
    expect(await worker.dispatch('sync', { tag: 'someone-else' })).toBeUndefined();
  });
});
