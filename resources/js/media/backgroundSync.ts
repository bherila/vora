/**
 * The upload page's side of background uploads (#508): feature detection,
 * the one coalesced Background Sync registration, and messages with the
 * service worker. Unsupported or refused anywhere along the way means the
 * page uploads exactly as before. Foreground transfers never wait for the
 * worker, and it never asks for a permission prompt.
 */
import { BACKGROUND_SYNC_TAG, isWorkerMessage, type PageMessage, UPLOAD_SYNC_CHANNEL, UPLOAD_SYNC_PROBE, type WorkerMessage } from '@/media/backgroundUpload';
import { registerAppWorker } from '@/serviceWorkerRegistration';

interface SyncManagerLike {
  register(tag: string): Promise<void>;
}

type SyncRegistration = ServiceWorkerRegistration & { sync?: SyncManagerLike };

let ready: Promise<SyncRegistration | null> | null = null;
let refused = false;
let checked: ServiceWorker | null = null;

// Registration.sync exists even on a push-only worker or after a failed
// importScripts. Bound both first activation and the reply from an old worker.
function probe(registration: SyncRegistration): Promise<boolean> {
  if (registration.active && registration.active === checked) return Promise.resolve(true);
  return new Promise((resolve) => {
    const channel = new MessageChannel();
    let settled = false;
    const finish = (worker: ServiceWorker | null): void => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      channel.port1.close();
      channel.port2.close();
      checked = worker;
      resolve(worker !== null);
    };
    const timer = setTimeout(() => finish(null), 2000);
    const send = (): void => {
      if (settled) return;
      const worker = registration.active;
      if (!worker) return finish(null);
      channel.port1.onmessage = (event) => finish(event.data === UPLOAD_SYNC_PROBE && registration.active === worker ? worker : null);
      worker.postMessage(UPLOAD_SYNC_PROBE, [channel.port2]);
    };
    void (registration.active ? Promise.resolve() : navigator.serviceWorker.ready).then(send).catch(() => finish(null));
  });
}

/** Background Sync, a service worker and Web Locks (needed to share files safely with the page). */
export function backgroundSyncSupported(): boolean {
  return typeof window !== 'undefined' && typeof navigator !== 'undefined' && !refused
    && typeof MessageChannel === 'function' && 'serviceWorker' in navigator && 'SyncManager' in window && 'locks' in navigator && typeof BroadcastChannel === 'function';
}

/** The owner asked the browser to save data: nothing is sent in the background. */
export function saveDataRequested(): boolean {
  return (navigator as Navigator & { connection?: { saveData?: boolean } }).connection?.saveData === true;
}

/**
 * Register the app's worker and confirm it can take a sync registration.
 * Resolves false where anything is missing or refused. Never throws.
 */
export function prepareBackgroundSync(): Promise<boolean> {
  if (!backgroundSyncSupported() || saveDataRequested()) return Promise.resolve(false);
  ready ??= Promise.resolve().then(registerAppWorker).then((registration: SyncRegistration) => (registration.sync ? registration : null), () => null);
  return ready.then((registration) => registration && !refused ? probe(registration) : false).catch(() => false);
}

/**
 * Ask the browser to run the worker's upload event when it can (at once if
 * online). The browser coalesces a pending registration of the same tag.
 * False when unavailable or refused (blocked in site settings): the page
 * stays the only sender.
 */
export async function requestBackgroundSync(): Promise<boolean> {
  if (!await prepareBackgroundSync()) return false;
  const registration = await ready;
  try {
    await registration?.sync?.register(BACKGROUND_SYNC_TAG);
    return registration?.sync !== undefined;
  } catch {
    refused = true;
    return false;
  }
}

let channel: BroadcastChannel | null = null;

function openChannel(): BroadcastChannel | null {
  if (typeof BroadcastChannel !== 'function') return null;
  try {
    channel ??= new BroadcastChannel(UPLOAD_SYNC_CHANNEL);
  } catch {
    channel = null;
  }
  return channel;
}

/** Messages from the worker. Returns the unsubscribe function. */
export function onWorkerMessage(listener: (message: WorkerMessage) => void): () => void {
  const opened = openChannel();
  if (!opened) return () => {};
  const handler = (event: MessageEvent): void => {
    if (isWorkerMessage(event.data)) listener(event.data);
  };
  opened.addEventListener('message', handler);
  return () => opened.removeEventListener('message', handler);
}

/** Something changed for this batch (Stop, remove, discard, leave): the worker looks again at once. */
export function askWorkerToCheck(owner: number, batch: string): void {
  const message: PageMessage = { type: 'check', owner, batch };
  try {
    openChannel()?.postMessage(message);
  } catch { /* No worker is listening. */ }
}

/** Tests start from a clean slate. */
export function resetBackgroundSync(): void {
  ready = null;
  checked = null;
  refused = false;
  channel?.close();
  channel = null;
}
