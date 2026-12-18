import { backgroundSyncSupported, prepareBackgroundSync, requestBackgroundSync, resetBackgroundSync } from '@/media/backgroundSync';
import { BACKGROUND_SYNC_TAG } from '@/media/backgroundUpload';

interface Installed {
  register: jest.Mock;
  sync: { register: jest.Mock } | undefined;
}

const original = {
  serviceWorker: Object.getOwnPropertyDescriptor(navigator, 'serviceWorker'),
  locks: Object.getOwnPropertyDescriptor(navigator, 'locks'),
  connection: Object.getOwnPropertyDescriptor(navigator, 'connection'),
  broadcast: globalThis.BroadcastChannel,
  channel: globalThis.MessageChannel,
};

function install({ syncManager = true, sync = true, locks = true, saveData = false, responds = true } = {}): Installed {
  globalThis.MessageChannel = class {
    port1 = { onmessage: (_: unknown) => {}, close: () => {} };
    port2 = { postMessage: (data: unknown) => this.port1.onmessage({ data }), close: () => {} };
  } as unknown as typeof MessageChannel;
  const active = { postMessage(data: unknown, [port]: MessagePort[]) { if (responds) port?.postMessage(data); } };
  const registration = { active, sync: sync ? { register: jest.fn(async () => undefined) } : undefined };
  const register = jest.fn(async () => registration);
  Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: { register } });
  if (locks) Object.defineProperty(navigator, 'locks', { configurable: true, value: { request: jest.fn() } });
  Object.defineProperty(navigator, 'connection', { configurable: true, value: { saveData } });
  if (syncManager) Object.defineProperty(window, 'SyncManager', { configurable: true, value: function SyncManager() {} });
  globalThis.BroadcastChannel = class {
    postMessage(): void {}
    addEventListener(): void {}
    removeEventListener(): void {}
    close(): void {}
  } as unknown as typeof BroadcastChannel;
  return { register, sync: registration.sync };
}

afterEach(() => {
  resetBackgroundSync();
  for (const [name, descriptor] of [['serviceWorker', original.serviceWorker], ['locks', original.locks], ['connection', original.connection]] as const) {
    if (descriptor) Object.defineProperty(navigator, name, descriptor);
    else delete (navigator as unknown as Record<string, unknown>)[name];
  }
  delete (window as unknown as Record<string, unknown>).SyncManager;
  globalThis.BroadcastChannel = original.broadcast;
  globalThis.MessageChannel = original.channel;
  jest.useRealTimers();
});

describe('background sync on the upload page', () => {
  it('is off without Background Sync, and registers nothing', async () => {
    const { register } = install({ syncManager: false });
    expect(backgroundSyncSupported()).toBe(false);
    expect(await requestBackgroundSync()).toBe(false);
    expect(register).not.toHaveBeenCalled();
  });

  it('is off without Web Locks, which keep the page and the worker apart', async () => {
    const { register } = install({ locks: false });
    expect(backgroundSyncSupported()).toBe(false);
    expect(await prepareBackgroundSync()).toBe(false);
    expect(register).not.toHaveBeenCalled();
  });

  it('is off when the owner asked to save data', async () => {
    const { register } = install({ saveData: true });
    expect(await prepareBackgroundSync()).toBe(false);
    expect(await requestBackgroundSync()).toBe(false);
    expect(register).not.toHaveBeenCalled();
  });

  it('is off when the registration has no sync manager', async () => {
    install({ sync: false });
    expect(await prepareBackgroundSync()).toBe(false);
    expect(await requestBackgroundSync()).toBe(false);
  });

  it('leaves uploads to the page if the active worker failed to import the bundle', async () => {
    jest.useFakeTimers();
    const { sync } = install({ responds: false });
    const requested = requestBackgroundSync();
    await jest.advanceTimersByTimeAsync(2100);
    expect(await requested).toBe(false);
    expect(sync!.register).not.toHaveBeenCalled();
  });

  it('registers the app worker once, fresh from the network, and one tag each time', async () => {
    const { register, sync } = install();
    expect(await prepareBackgroundSync()).toBe(true);
    expect(await requestBackgroundSync()).toBe(true);
    expect(await requestBackgroundSync()).toBe(true);
    expect(register).toHaveBeenCalledTimes(1);
    expect(register).toHaveBeenCalledWith('/sw.js', { updateViaCache: 'none' });
    // The browser coalesces a pending registration of the same tag.
    expect(sync!.register.mock.calls).toEqual([[BACKGROUND_SYNC_TAG], [BACKGROUND_SYNC_TAG]]);
  });

  it('stays off for this page once the browser refuses a registration', async () => {
    const { sync } = install();
    sync!.register.mockRejectedValueOnce(new DOMException('Background Sync is disabled.', 'NotAllowedError'));
    expect(await requestBackgroundSync()).toBe(false);
    expect(backgroundSyncSupported()).toBe(false);
    expect(await requestBackgroundSync()).toBe(false);
    expect(sync!.register).toHaveBeenCalledTimes(1);
  });

  it('is off when the worker cannot be registered', async () => {
    const { register } = install();
    register.mockRejectedValueOnce(new Error('The operation is insecure.'));
    expect(await prepareBackgroundSync()).toBe(false);
    expect(await requestBackgroundSync()).toBe(false);
  });
});
