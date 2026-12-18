/**
 * The service worker side of background uploads (#508): wires the sync
 * handler in backgroundUpload.ts to the worker's own fetch, Web Locks,
 * IndexedDB queue and a BroadcastChannel to open pages. Built on its own
 * (`vite build --mode sw`, see vite.config.ts) into a classic script that
 * public/sw.js loads with importScripts. Push, notification clicks and the
 * share target stay in public/sw.js and never depend on this.
 */
import { type BackgroundEnv, type ChannelLike, installUploadSync, type LockManagerLike, type RunOutcome, type SyncScope, UPLOAD_SYNC_CHANNEL } from '@/media/backgroundUpload';
import { openIndexedDbBackend, UploadQueue } from '@/media/uploadQueueStore';

/** What this needs from the service worker global (typed here: the project's DOM lib types the page). */
export interface UploadSyncGlobal extends SyncScope {
  location: { origin: string };
  navigator: { onLine?: boolean; locks?: LockManagerLike; connection?: { saveData?: boolean } };
  fetch: (input: string, init: RequestInit) => Promise<Response>;
  indexedDB?: IDBFactory;
  BroadcastChannel?: new (name: string) => ChannelLike;
}

function sleep(ms: number, signal: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    if (signal.aborted) { reject(signal.reason); return; }
    const stop = (): void => { clearTimeout(timer); reject(signal.reason); };
    const timer = setTimeout(() => { signal.removeEventListener('abort', stop); resolve(); }, ms);
    signal.addEventListener('abort', stop, { once: true });
  });
}

function after(ms: number, fn: () => void): () => void {
  const timer = setTimeout(fn, ms);
  return () => clearTimeout(timer);
}

/** Install the sync handler on a worker global. Returns the current run, for tests. */
export function startUploadSync(scope: UploadSyncGlobal): { running: () => Promise<RunOutcome> | null } {
  let queue: Promise<UploadQueue | null> | null = null;
  const openQueue = (): Promise<UploadQueue | null> => {
    queue ??= openIndexedDbBackend(scope.indexedDB).then((backend) => (backend ? new UploadQueue(backend) : null), () => null).then((opened) => {
      // Try again next event if storage was unavailable this time.
      if (!opened) queue = null;
      return opened;
    });
    return queue;
  };
  let channel: ChannelLike | null = null;
  try {
    channel = scope.BroadcastChannel ? new scope.BroadcastChannel(UPLOAD_SYNC_CHANNEL) : null;
  } catch {
    channel = null;
  }
  return installUploadSync(scope, channel, async (post): Promise<BackgroundEnv | null> => {
    const opened = await openQueue();
    if (!opened) return null;
    return {
      queue: opened,
      fetch: (input, init) => scope.fetch(input, init),
      locks: scope.navigator.locks ?? null,
      origin: scope.location.origin,
      now: () => Date.now(),
      sleep,
      after,
      post,
      online: () => scope.navigator.onLine !== false,
      saveData: () => scope.navigator.connection?.saveData === true,
    };
  });
}
