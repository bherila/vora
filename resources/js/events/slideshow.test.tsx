import { act, fireEvent, render, screen } from '@testing-library/react';

import { EventSlideshow } from '@/events/slideshow';

const event = { ulid: 'event-one', name: 'Wedding' };
const photo = (ulid: string, uploader = `Guest ${ulid}`) => ({ ulid, url: `/photo/${ulid}`, uploader });

interface Reply {
  status: number;
  data?: ReturnType<typeof photo>[];
  etag?: string;
}

let reply: Reply;
const fetchMock = jest.fn(async (_url: string, _options: RequestInit) => ({
  status: reply.status, ok: reply.status >= 200 && reply.status < 300, statusText: 'Reply',
  headers: { get: () => reply.etag ?? null }, json: async () => ({ data: reply.data }),
}));

const layer = (ulid: string): HTMLElement => document.querySelector<HTMLElement>(`img.object-contain[src="/photo/${ulid}"]`)!;
const shown = (): string[] => screen.queryAllByRole('img').map((image) => image.getAttribute('src') ?? '');
async function wait(ms: number): Promise<void> { await act(async () => { await jest.advanceTimersByTimeAsync(ms); }); }
/** Loads whichever photo is waiting to show, and says which. */
function load(): string {
  const waiting = Array.from(document.querySelectorAll<HTMLElement>('[aria-hidden="true"] img.object-contain')).at(-1)!;
  fireEvent.load(waiting);
  return waiting.getAttribute('src')!.replace('/photo/', '');
}
async function open(first: Reply): Promise<void> {
  reply = first;
  render(<EventSlideshow event={event} />);
  await wait(0);
}

beforeEach(() => {
  jest.useFakeTimers();
  localStorage.clear();
  fetchMock.mockClear();
  global.fetch = fetchMock as unknown as typeof fetch;
});
afterEach(() => { jest.useRealTimers(); });

test('waits for photos, then shows one as soon as it is approved', async () => {
  await open({ status: 200, data: [], etag: '"none"' });
  expect(screen.getByRole('status')).toHaveTextContent('Photos will appear here as soon as they are approved.');

  reply = { status: 200, data: [photo('a')], etag: '"one"' };
  await wait(11_000);
  expect(fetchMock.mock.calls.at(-1)?.[1].headers).toMatchObject({ 'If-None-Match': '"none"' });
  expect(shown()).toEqual([]);
  load();
  expect(screen.getByRole('img', { name: 'Photo by Guest a' })).toBeInTheDocument();
  expect(screen.queryByRole('status')).not.toBeInTheDocument();
});

test('a new arrival is the next photo, and an unchanged list disturbs nothing', async () => {
  await open({ status: 200, data: [photo('a'), photo('b'), photo('c')], etag: '"one"' });
  const first = load();
  reply = { status: 304 };
  await wait(7_000);
  expect(shown()).toEqual([`/photo/${first}`]);

  reply = { status: 200, data: [photo('new'), photo('a'), photo('b'), photo('c')], etag: '"two"' };
  await wait(1_500);
  const second = load();
  await wait(5_000); // The poll brings the arrival in while the second photo shows.
  expect(second).not.toBe('new');
  await wait(3_500);
  expect(load()).toBe('new');
});

test('a photo taken down leaves the screen with the next poll', async () => {
  await open({ status: 200, data: [photo('a')], etag: '"one"' });
  load();
  reply = { status: 200, data: [], etag: '"none"' };
  await wait(11_000);
  expect(document.querySelector('img')).toBeNull();
  expect(screen.getByRole('status')).toHaveTextContent('Photos will appear here');
});

test('losing access clears the screen and stops polling', async () => {
  await open({ status: 200, data: [photo('a')], etag: '"one"' });
  load();
  reply = { status: 401 };
  await wait(11_000);
  expect(document.querySelector('img')).toBeNull();
  expect(screen.getByRole('alert')).toHaveTextContent('You were signed out');
  const calls = fetchMock.mock.calls.length;
  await wait(60_000);
  expect(fetchMock.mock.calls).toHaveLength(calls);
});

test('an outage keeps the photos it has and says it is reconnecting', async () => {
  await open({ status: 200, data: [photo('a')], etag: '"one"' });
  load();
  reply = { status: 500 };
  await wait(11_000);
  expect(shown()).toEqual(['/photo/a']);
  expect(screen.getByRole('status')).toHaveTextContent('Reconnecting…');
  reply = { status: 304 };
  await wait(25_000);
  expect(screen.queryByRole('status')).not.toBeInTheDocument();
});

test('a photo that fails to load gives way to the next, and an only photo is tried again', async () => {
  await open({ status: 200, data: [photo('a')], etag: '"one"' });
  const before = layer('a');
  fireEvent.error(before);
  await wait(2_100);
  expect(layer('a')).not.toBe(before);
  load();
  expect(shown()).toEqual(['/photo/a']);
});

test('pauses, steps and hides its controls from the keyboard, and remembers the settings', async () => {
  await open({ status: 200, data: [photo('a'), photo('b')], etag: '"one"' });
  const first = load();
  const controls = screen.getByRole('group', { name: 'Slideshow controls' }).parentElement!;
  await wait(4_100);
  expect(controls).toHaveClass('opacity-0');

  fireEvent.keyDown(window, { key: ' ' });
  expect(controls).toHaveClass('opacity-100');
  reply = { status: 304 };
  await wait(30_000);
  expect(shown()).toEqual([`/photo/${first}`]);
  expect(controls).toHaveClass('opacity-100');

  fireEvent.keyDown(window, { key: 'ArrowRight' });
  expect(load()).not.toBe(first);
  fireEvent.keyDown(window, { key: 'ArrowLeft' });
  expect(load()).toBe(first);

  fireEvent.change(screen.getByLabelText('Time per photo'), { target: { value: '20' } });
  expect(screen.getByText(`Guest ${first}`)).toBeInTheDocument();
  fireEvent.click(screen.getByLabelText('Show names'));
  expect(screen.queryByText(`Guest ${first}`)).not.toBeInTheDocument();
  expect(JSON.parse(localStorage.getItem('vora:events:slideshow')!)).toEqual({ seconds: 20, names: false });
});
