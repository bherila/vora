// Node modules without Node's type definitions, which the app's tsconfig leaves out.
const { readFileSync } = jest.requireActual<{ readFileSync: (path: string, encoding: 'utf8') => string }>('fs');
const { runInNewContext } = jest.requireActual<{ runInNewContext: (code: string, context: object) => unknown }>('vm');

/**
 * public/sw.js notification handling: an upload reminder only brings back
 * this site's upload page, and no notification opens another origin.
 */
const ORIGIN = 'https://app.example.test';
// Jest runs from the repository root.
const source = readFileSync('public/sw.js', 'utf8');

interface FakeClient { url: string; focus: jest.Mock }
type Listener = (event: Record<string, unknown>) => void;

function worker(windows: string[]) {
  const listeners = new Map<string, Listener>();
  const clientList: FakeClient[] = windows.map((url) => ({ url, focus: jest.fn(async () => undefined) }));
  const openWindow = jest.fn(async () => null);
  const showNotification = jest.fn(async () => undefined);
  const self = {
    location: new URL(`${ORIGIN}/sw.js`),
    registration: { showNotification },
    addEventListener: (type: string, listener: Listener) => listeners.set(type, listener),
    skipWaiting: () => undefined,
    clients: { claim: async () => undefined },
  };
  runInNewContext(source, {
    self, URL, indexedDB: undefined,
    clients: { matchAll: async () => clientList, openWindow },
  });

  async function click(data: Record<string, unknown>): Promise<void> {
    let done: Promise<unknown> = Promise.resolve();
    listeners.get('notificationclick')!({ notification: { data, close: jest.fn() }, waitUntil: (promise: Promise<unknown>) => { done = promise; } });
    await done;
  }

  async function push(payload: Record<string, unknown>): Promise<void> {
    let done: Promise<unknown> = Promise.resolve();
    listeners.get('push')!({ data: { json: () => payload, text: () => JSON.stringify(payload) }, waitUntil: (promise: Promise<unknown>) => { done = promise; } });
    await done;
  }

  return { click, push, clientList, openWindow, showNotification };
}

describe('service worker notifications', () => {
  it('focuses an open upload page for an upload reminder, keeping its own state', async () => {
    const sw = worker([`${ORIGIN}/feed`, `${ORIGIN}/upload?to=event`]);
    await sw.click({ type: 'upload_reminder', url: '/upload' });
    expect(sw.clientList[1]!.focus).toHaveBeenCalledTimes(1);
    expect(sw.clientList[0]!.focus).not.toHaveBeenCalled();
    expect(sw.openWindow).not.toHaveBeenCalled();
  });

  it('opens a plain upload page when none is open, whatever the payload says', async () => {
    const sw = worker([`${ORIGIN}/feed`]);
    await sw.click({ type: 'upload_reminder', url: 'https://elsewhere.example.test/upload?batch=x' });
    expect(sw.openWindow).toHaveBeenCalledWith(`${ORIGIN}/upload`);
  });

  it('never opens another origin from any notification', async () => {
    const sw = worker([]);
    await sw.click({ type: 'chat_message', url: 'https://elsewhere.example.test/phish' });
    expect(sw.openWindow).toHaveBeenCalledWith(`${ORIGIN}/`);
    await sw.click({ type: 'chat_message', url: '/messages/01HZY' });
    expect(sw.openWindow).toHaveBeenLastCalledWith(`${ORIGIN}/messages/01HZY`);
  });

  it('shows the reminder with its tag so a later one replaces it', async () => {
    const sw = worker([]);
    await sw.push({ title: 'Vora', body: 'Open Vora to continue your upload.', tag: 'upload-reminder', data: { url: '/upload', type: 'upload_reminder' } });
    expect(sw.showNotification).toHaveBeenCalledWith('Vora', expect.objectContaining({ body: 'Open Vora to continue your upload.', tag: 'upload-reminder' }));
  });
});
