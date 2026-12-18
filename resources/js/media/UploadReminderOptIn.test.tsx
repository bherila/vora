import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { UploadReminderOptIn } from '@/media/UploadReminderOptIn';
import type { GridTile, UploadNotice } from '@/media/useUploadGrid';
import { useUploadReminder } from '@/media/useUploadReminder';
import { currentBrowserPushSubscription, isWebPushSupported, subscribeBrowserToWebPush } from '@/push';

jest.mock('@/push', () => ({
  isWebPushSupported: jest.fn(),
  currentBrowserPushSubscription: jest.fn(),
  subscribeBrowserToWebPush: jest.fn(),
}));

const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/phone';
const BATCH = '11111111-1111-4111-8111-111111111111';

interface Call { method: string; url: string; body: Record<string, unknown> | null }

let calls: Call[];
let serverEnabled: boolean;
let registeredEndpoint: string | null;
let permission: NotificationPermission;
const requestPermission = jest.fn<Promise<NotificationPermission>, []>();

function tile(id: number, status: GridTile['status'], progress = 0): GridTile {
  return {
    id, name: `IMG_${id}.HEIC`, file: new File(['x'], `IMG_${id}.HEIC`), liveClip: null, type: 'photo', status, progress, error: null,
    hash: null, reservation: null, media: null, skip: null, thumbnailUrl: null, durationMs: null, live: false, processing: false,
  };
}

function Harness({ tiles, notice = null, finished = false }: { tiles: GridTile[]; notice?: UploadNotice; finished?: boolean }) {
  const reminder = useUploadReminder({ batch: BATCH, tiles, notice, finished });
  return <UploadReminderOptIn reminder={reminder} />;
}

function reports(): Call[] {
  return calls.filter((call) => call.url.endsWith('/reminder'));
}

beforeEach(() => {
  calls = [];
  serverEnabled = false;
  registeredEndpoint = null;
  permission = 'default';
  requestPermission.mockReset();
  (isWebPushSupported as jest.Mock).mockReturnValue(true);
  (subscribeBrowserToWebPush as jest.Mock).mockReset();
  (currentBrowserPushSubscription as jest.Mock).mockImplementation(async () => (registeredEndpoint ? { endpoint: registeredEndpoint } : null));
  Object.defineProperty(window, 'Notification', {
    configurable: true,
    value: { get permission() { return permission; }, requestPermission },
  });
  Object.defineProperty(navigator, 'serviceWorker', {
    configurable: true,
    value: { getRegistration: jest.fn(async () => ({ pushManager: { getSubscription: async () => (registeredEndpoint ? { endpoint: registeredEndpoint } : null) } })) },
  });
  globalThis.fetch = jest.fn(async (url: string, init?: RequestInit) => {
    const method = init?.method ?? 'GET';
    const body = typeof init?.body === 'string' ? JSON.parse(init.body) as Record<string, unknown> : null;
    calls.push({ method, url, body });
    let data: unknown = { success: true };
    if (url.startsWith('/api/uploads/reminders') && method === 'GET') {
      const asked = new URL(url, 'https://example.test').searchParams.get('endpoint');
      data = { data: { public_key: 'key', endpoint_registered: asked !== null && asked === registeredEndpoint, enabled: serverEnabled && asked === registeredEndpoint, delay_minutes: 10 } };
    } else if (url === '/api/uploads/reminders' && method === 'PUT') {
      serverEnabled = body?.enabled === true;
      data = { data: { enabled: serverEnabled } };
    } else if (url.endsWith('/reminder')) {
      data = { data: { tracking: serverEnabled } };
    }
    return { ok: true, status: 200, text: async () => JSON.stringify(data), json: async () => data };
  }) as unknown as typeof fetch;
});

describe('UploadReminderOptIn', () => {
  it('is hidden and silent where the browser has no Web Push', async () => {
    (isWebPushSupported as jest.Mock).mockReturnValue(false);
    const { container } = render(<Harness tiles={[tile(1, 'uploading', 20)]} />);
    await act(async () => {});
    expect(container).toBeEmptyDOMElement();
    expect(calls).toEqual([]);
  });

  it('asks for permission only when checked, then reports the batch', async () => {
    render(<Harness tiles={[tile(1, 'uploading', 20), tile(2, 'waiting')]} />);
    const box = await screen.findByRole('checkbox', { name: /remind me on this device/i });
    expect(box).not.toBeChecked();
    // Loading the page or dropping files never prompts and never reports.
    expect(requestPermission).not.toHaveBeenCalled();
    expect(subscribeBrowserToWebPush).not.toHaveBeenCalled();
    expect(reports()).toEqual([]);

    (subscribeBrowserToWebPush as jest.Mock).mockImplementation(async () => { permission = 'granted'; registeredEndpoint = ENDPOINT; return 1; });
    fireEvent.click(box);
    await waitFor(() => expect(box).toBeChecked());
    expect(subscribeBrowserToWebPush).toHaveBeenCalledWith('key');
    expect(calls).toContainEqual({ method: 'PUT', url: '/api/uploads/reminders', body: { endpoint: ENDPOINT, enabled: true } });
    await waitFor(() => expect(reports()).toHaveLength(1));
    expect(reports()[0]).toEqual({
      method: 'POST', url: `/api/uploads/batches/${BATCH}/reminder`,
      body: { endpoint: ENDPOINT, seq: expect.any(Number), state: 'active', remaining: 2, progress: 20 },
    });
    expect(screen.getByText(/nothing uploads for 10 minutes/)).toBeInTheDocument();
  });

  it('keeps uploading when permission is refused, and says so', async () => {
    render(<Harness tiles={[tile(1, 'uploading', 20)]} />);
    const box = await screen.findByRole('checkbox');
    (subscribeBrowserToWebPush as jest.Mock).mockImplementation(async () => { permission = 'denied'; throw new Error('Browser push permission was not granted.'); });
    fireEvent.click(box);
    expect(await screen.findByText(/Notifications are blocked for this site.*Uploading continues\./)).toBeInTheDocument();
    expect(calls.filter((call) => call.method !== 'GET')).toEqual([]);
  });

  it('says a dismissed prompt changed nothing, and can be asked again later', async () => {
    render(<Harness tiles={[tile(1, 'uploading', 20)]} />);
    const box = await screen.findByRole('checkbox');
    (subscribeBrowserToWebPush as jest.Mock).mockRejectedValue(new Error('Browser push permission was not granted.'));
    fireEvent.click(box);
    expect(await screen.findByText('No reminder is set. Uploading continues.')).toBeInTheDocument();
    expect(box).not.toBeChecked();
    expect(box).toBeEnabled();
    expect(reports()).toEqual([]);
  });

  it('turns off for this device without touching other notifications', async () => {
    permission = 'granted';
    registeredEndpoint = ENDPOINT;
    serverEnabled = true;
    const { rerender } = render(<Harness tiles={[tile(1, 'uploading', 20)]} />);
    const box = await screen.findByRole('checkbox');
    await waitFor(() => expect(box).toBeChecked());
    await waitFor(() => expect(reports()).toHaveLength(1));

    // Finishing reports once, at once.
    rerender(<Harness tiles={[tile(1, 'uploaded', 100)]} />);
    await waitFor(() => expect(reports()).toHaveLength(2));
    expect(reports()[1]!.body).toMatchObject({ state: 'finished', remaining: 0, progress: 100 });

    fireEvent.click(box);
    await waitFor(() => expect(box).not.toBeChecked());
    expect(calls).toContainEqual({ method: 'PUT', url: '/api/uploads/reminders', body: { endpoint: ENDPOINT, enabled: false } });
    expect(subscribeBrowserToWebPush).not.toHaveBeenCalled();

    // Off: new progress is not reported.
    rerender(<Harness tiles={[tile(1, 'uploaded', 100), tile(2, 'uploading', 5)]} />);
    await act(async () => {});
    expect(reports()).toHaveLength(2);
  });

  it('reports a stop when the page is closed mid-transfer', async () => {
    permission = 'granted';
    registeredEndpoint = ENDPOINT;
    serverEnabled = true;
    render(<Harness tiles={[tile(1, 'uploading', 20)]} />);
    await waitFor(() => expect(reports()).toHaveLength(1));
    act(() => { window.dispatchEvent(new Event('pagehide')); });
    await waitFor(() => expect(reports()).toHaveLength(2));
    expect(reports()[1]!.body).toMatchObject({ state: 'stopped' });
  });
});
