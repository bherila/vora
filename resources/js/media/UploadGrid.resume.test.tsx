import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { useState } from 'react';

import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import type { MediaUploadDestination } from '@/media/uploadDestination';
import { UploadGrid } from '@/media/UploadGrid';
import { UploadAttemptError, type UploadedMedia, uploadMediaFile } from '@/media/uploadMediaFile';
import { findPrivateUploadDuplicates } from '@/media/uploadRequest';
import { isPaused } from '@/media/uploadWatch';

jest.mock('@/initialData', () => ({ readInitialData: () => ({ upload: { ownerId: 7 }, navbar: { activeIdentityId: null, identities: [] } }) }));
jest.mock('@/restrictions', () => ({ activeRestriction: () => null }));
jest.mock('@/events/links', () => ({ ...jest.requireActual('@/events/links'), openPage: jest.fn() }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(async () => ({})), delete: jest.fn() } }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));
jest.mock('@/media/imageProcessing', () => ({
  computeFileHash: jest.fn(async (file: File) => Array.from(file.name, (c) => c.charCodeAt(0).toString(16)).join('').padEnd(64, '0').slice(0, 64)),
}));
jest.mock('@/media/uploadRequest', () => ({ ...jest.requireActual('@/media/uploadRequest'), findPrivateUploadDuplicates: jest.fn() }));
jest.mock('@/media/uploadMediaFile', () => ({ ...jest.requireActual('@/media/uploadMediaFile'), uploadMediaFile: jest.fn() }));

const ulidOf = (id: number): string => `01HZ${String(id).padStart(22, '0')}`;

function Harness() {
  const [destination, setDestination] = useState<MediaUploadDestination>({ kind: 'collection', ulid: 'fam' });
  return <UploadGrid destination={destination} onDestinationChange={setDestination} profile={{ characters: [], last_interest_ids: [] }}
    events={null} eventUploadsRequireReview collections={[{ ulid: 'fam', name: 'Family', shared: false }]}
    library={libraryTerms()} heading="Upload" back={{ href: '/library', label: 'Library' }} />;
}

function choose(names: string[]): void {
  const input = document.querySelector<HTMLInputElement>('input[type="file"]:not([hidden])');
  fireEvent.change(input!, { target: { files: names.map((name) => new File(['x'], name, { type: 'image/jpeg' })) } });
}

async function tick(ms = 0): Promise<void> {
  await act(async () => { await jest.advanceTimersByTimeAsync(ms); });
}

/** Unlock the phone: the page is visible again, and often online fires too. */
function returnToPage(...events: ('visible' | 'online' | 'pageshow')[]): void {
  act(() => {
    for (const event of events.length ? events : ['visible' as const]) {
      if (event === 'visible') document.dispatchEvent(new Event('visibilitychange'));
      else window.dispatchEvent(new Event(event));
    }
  });
}

interface Row { id: number; ready: boolean }
interface FakeResponse { ok: boolean; status: number; type?: string; headers: { get: () => null }; text: () => Promise<string> }
const respond = (body: unknown, status = 200): FakeResponse => ({ ok: status < 300, status, headers: { get: () => null }, text: async () => typeof body === 'string' ? body : JSON.stringify(body) });
const batchPage = (rows: Row[], submitted = 0): FakeResponse => respond({
  success: true,
  batch: { upload_batch: 'b', destination: { kind: 'collection', ulid: 'fam', name: 'Family' }, updated_at: null, not_submitted_count: rows.length, pending_count: rows.filter((row) => !row.ready).length, submitted_count: submitted },
  data: rows.map((row) => ({ id: row.id, ulid: ulidOf(row.id), upload_status: row.ready ? 'ready' : 'pending' })),
  meta: { last_page: 1, total: rows.length },
});

let server: jest.Mock<Promise<FakeResponse>, [url: string, init?: RequestInit | undefined]>;
const batchReads = (): number => server.mock.calls.filter(([url]) => url.startsWith('/api/uploads/batches/')).length;
const transient = (reservation: { mediaId: number; sessionKey: string | null; mediaUlid?: string } | null = null): UploadAttemptError =>
  new UploadAttemptError('Upload failed: network error.', false, reservation, false, null, 0);

beforeEach(() => {
  jest.useFakeTimers();
  jest.clearAllMocks();
  localStorage.clear();
  document.head.innerHTML = '<meta name="csrf-token" content="old">';
  Object.defineProperty(navigator, 'onLine', { value: true, configurable: true });
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [] });
  jest.mocked(fetchWrapper.post).mockImplementation(async (_url: string, body: { media_ulids: string[] }) => ({
    success: true, data: { results: body.media_ulids.map((ulid) => ({ ulid, status: 'submitted' })) },
  }));
  jest.mocked(findPrivateUploadDuplicates).mockResolvedValue({ duplicates: new Set(), matches: new Map() });
  server = jest.fn(async (_url: string, _init?: RequestInit) => batchPage([]));
  globalThis.fetch = server as unknown as typeof fetch;
});

afterEach(() => {
  jest.useRealTimers();
  Reflect.deleteProperty(navigator, 'locks');
});

it('finds a file the server finished when the response was lost, without sending it again', async () => {
  jest.mocked(uploadMediaFile).mockRejectedValueOnce(transient({ mediaId: 9, sessionKey: null, mediaUlid: ulidOf(9) }));
  server.mockResolvedValue(batchPage([{ id: 9, ready: true }]));
  render(<Harness />);
  choose(['a.jpg']);
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });

  returnToPage();
  await tick();
  expect(screen.getByText('Checking uploads…')).toBeVisible();
  await tick(3_000);
  await screen.findByRole('button', { name: 'a.jpg, uploaded' });
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);
  expect(batchReads()).toBe(1);
  fireEvent.click(screen.getByRole('button', { name: 'Add 1 file to Family' }));
  await tick();
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/uploads/commit', expect.objectContaining({ media_ulids: [ulidOf(9)] }));
});

it.each([0, 1])('does not recreate a reservation discarded or submitted in another tab (%i submitted)', async (submitted) => {
  jest.mocked(uploadMediaFile)
    .mockRejectedValueOnce(transient({ mediaId: 9, sessionKey: 'k' }))
    .mockResolvedValue({ id: 10, ulid: ulidOf(10) });
  server.mockResolvedValue(batchPage([{ id: 10, ready: true }], submitted));
  render(<Harness />);
  choose(['a.jpg', 'b.jpg']);
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });

  returnToPage();
  await tick(3_000);
  expect(screen.queryByRole('button', { name: /^a\.jpg,/ })).toBeNull();
  expect(screen.getByRole('button', { name: 'Add 1 file to Family' })).toBeEnabled();
  if (submitted) expect(screen.getByText(/1 file already submitted/)).toBeVisible();
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
  expect(fetchWrapper.post).not.toHaveBeenCalled();
});

it('requires a pending row before resuming when the batch changed during the read', async () => {
  jest.mocked(uploadMediaFile)
    .mockRejectedValueOnce(transient({ mediaId: 9, sessionKey: 'k' }))
    .mockResolvedValue({ id: 9, ulid: ulidOf(9) });
  server.mockResolvedValue(respond({ data: [], batch: { not_submitted_count: 1 }, meta: { last_page: 1, total: 0 } }));
  render(<Harness />);
  choose(['a.jpg']);
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });

  returnToPage();
  await tick(3_000);
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);
  server.mockResolvedValue(batchPage([{ id: 9, ready: false }]));
  returnToPage();
  await tick(3_000);
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
});

it('coalesces rapid hide and show, online and pageshow into one check and one attempt per file', async () => {
  let calls = 0;
  jest.mocked(uploadMediaFile).mockImplementation(async ({ file }) => {
    calls++;
    if (file.name === 'b.jpg' && calls <= 2) throw transient({ mediaId: 20, sessionKey: 'k', mediaUlid: ulidOf(20) });
    return { id: calls, ulid: ulidOf(calls) };
  });
  server.mockResolvedValue(batchPage([{ id: 1, ready: true }, { id: 20, ready: false }]));
  render(<Harness />);
  choose(['a.jpg', 'b.jpg']);
  await screen.findByRole('button', { name: 'b.jpg, failed. Retry' });
  const before = jest.mocked(uploadMediaFile).mock.calls.length;

  returnToPage('visible', 'online', 'visible', 'pageshow', 'visible');
  await tick(1_000);
  returnToPage('visible', 'online');
  await tick(3_000);
  await screen.findByRole('button', { name: 'b.jpg, uploaded' });
  returnToPage('visible');
  await tick(3_000);

  expect(batchReads()).toBe(2);
  const resumed = jest.mocked(uploadMediaFile).mock.calls.slice(before);
  expect(resumed).toHaveLength(1);
  // The pending reservation is resumed, not replaced.
  expect(resumed[0]![0]).toMatchObject({ reservation: { mediaId: 20, sessionKey: 'k' } });
});

it('retries a failed check and then recovers, without resuming in between', async () => {
  jest.mocked(uploadMediaFile).mockRejectedValueOnce(transient({ mediaId: 5, sessionKey: 'k' })).mockResolvedValue({ id: 5, ulid: ulidOf(5) });
  server.mockResolvedValue(respond({ message: 'Unavailable' }, 503));
  render(<Harness />);
  choose(['a.jpg']);
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });

  returnToPage();
  await tick(3_000);
  await tick(60_000);
  expect(await screen.findByText(/Couldn’t check your uploads/)).toBeVisible();
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);

  server.mockResolvedValue(batchPage([{ id: 5, ready: false }]));
  await tick(30_000);
  await tick(3_000);
  await screen.findByRole('button', { name: 'a.jpg, uploaded' });
  expect(screen.queryByText(/Couldn’t check your uploads/)).toBeNull();
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
});

it.each([429, 503])('honors the final HTTP %i Retry-After across repeated returns', async (status) => {
  jest.mocked(uploadMediaFile)
    .mockRejectedValueOnce(new UploadAttemptError('Please wait.', false, null, false, null, status, 30_000))
    .mockResolvedValue({ id: 9, ulid: ulidOf(9) });
  render(<Harness />);
  choose(['a.jpg']);
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });

  for (let i = 0; i < 3; i++) {
    returnToPage();
    await tick(8_000);
  }
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);
  await tick(10_000);
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
});

it('resumes a transient failure at most three times however often the page returns', async () => {
  jest.mocked(uploadMediaFile).mockRejectedValue(transient());
  render(<Harness />);
  choose(['a.jpg']);
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });
  for (let round = 0; round < 6; round++) {
    returnToPage();
    await tick(4_000);
  }
  expect(uploadMediaFile).toHaveBeenCalledTimes(4);
  // Nothing was reserved, so nothing needed reading.
  expect(batchReads()).toBe(0);
});

it('never restarts a file the owner stopped or one that failed for good', async () => {
  jest.mocked(uploadMediaFile)
    .mockRejectedValueOnce(new UploadAttemptError('Canceled.', true, null))
    .mockRejectedValueOnce(new UploadAttemptError('Not allowed.', false, null, false, null, 403));
  render(<Harness />);
  choose(['a.jpg', 'b.jpg']);
  await screen.findByRole('button', { name: 'b.jpg, failed. Retry' });
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });
  returnToPage('visible', 'online');
  await tick(4_000);
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
});

it('Stop wins over a check still waiting for the server', async () => {
  const pending: { resolve: (media: UploadedMedia) => void }[] = [];
  jest.mocked(uploadMediaFile)
    .mockRejectedValueOnce(transient({ mediaId: 3, sessionKey: 'k' }))
    .mockImplementation(({ signal }) => new Promise((resolve, reject) => {
      pending.push({ resolve });
      signal.addEventListener('abort', () => reject(new UploadAttemptError('Canceled.', true, null)));
    }));
  let answer!: (response: FakeResponse) => void;
  server.mockImplementation(() => new Promise((resolve) => { answer = resolve; }));
  jest.mocked(fetchWrapper.delete).mockResolvedValue({ success: true, deleted_count: 1, remaining: 0 });
  render(<Harness />);
  choose(['a.jpg', 'b.jpg']);
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });
  await tick();
  expect(pending).toHaveLength(1);

  returnToPage();
  await tick(3_000);
  expect(batchReads()).toBe(1);
  fireEvent.click(screen.getByRole('button', { name: 'Stop uploading' }));
  fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Stop and discard' }));
  await tick();
  answer(batchPage([{ id: 3, ready: false }]));
  await tick(5_000);
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
  expect(screen.queryByRole('button', { name: /a\.jpg/ })).toBeNull();
});

it('stops when this browser is signed in to another account, keeping work private', async () => {
  const signals: AbortSignal[] = [];
  jest.mocked(uploadMediaFile)
    .mockRejectedValueOnce(transient({ mediaId: 3, sessionKey: 'k' }))
    .mockImplementation(({ signal }) => new Promise((_, reject) => {
      signals.push(signal);
      signal.addEventListener('abort', () => reject(new DOMException('Upload paused.', 'AbortError')));
    }));
  server.mockResolvedValue(respond({ message: 'Not found.' }, 404));
  render(<Harness />);
  choose(['a.jpg', 'b.jpg']);
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });
  await tick();

  returnToPage();
  await tick(3_000);
  expect(await screen.findByText(/signed in to a different account/)).toBeVisible();
  // The live transfer is paused, never canceled: its reservation is kept.
  expect(isPaused(signals[0])).toBe(true);
  await screen.findByRole('button', { name: 'b.jpg, failed. Retry' });
  returnToPage('visible', 'online');
  await tick(4_000);
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
  expect(screen.queryByRole('button', { name: /^Retry/ })).toBeNull();
  expect(fetchWrapper.post).not.toHaveBeenCalled();
});

it('pauses on an expired sign-in and continues after the same owner signs back in', async () => {
  jest.mocked(uploadMediaFile)
    .mockRejectedValueOnce(new UploadAttemptError('Please sign in again.', false, { mediaId: 3, sessionKey: 'k' }, false, null, 401))
    .mockResolvedValue({ id: 3, ulid: ulidOf(3) });
  render(<Harness />);
  choose(['a.jpg']);
  expect(await screen.findByText(/Your sign-in expired/)).toBeVisible();
  expect(screen.getByRole('link', { name: 'Sign in' })).toHaveAttribute('target', '_blank');

  // Still signed out: the page and its files wait.
  server.mockImplementation(async (url) => url === window.location.href ? { ...respond(''), ok: false, status: 0, type: 'opaqueredirect' } : batchPage([]));
  returnToPage();
  await tick(4_000);
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);

  server.mockImplementation(async (url) => url === window.location.href
    ? respond('<html><head><meta name="csrf-token" content="fresh"></head><body><script type="application/json" id="initial-data">{"upload":{"ownerId":7}}</script></body></html>')
    : batchPage([{ id: 3, ready: false }]));
  returnToPage();
  await tick(4_000);
  await screen.findByRole('button', { name: 'a.jpg, uploaded' });
  expect(document.querySelector('meta[name="csrf-token"]')).toHaveAttribute('content', 'fresh');
  expect(jest.mocked(uploadMediaFile).mock.calls[1]![0]).toMatchObject({ reservation: { mediaId: 3, sessionKey: 'k' } });
  expect(screen.queryByText(/Your sign-in expired/)).toBeNull();
});

it('does not adopt a sign-in to a different account', async () => {
  jest.mocked(uploadMediaFile).mockRejectedValueOnce(new UploadAttemptError('CSRF token mismatch.', false, null, false, null, 419));
  server.mockImplementation(async () => respond('<html><head><meta name="csrf-token" content="theirs"></head><body><script type="application/json" id="initial-data">{"upload":{"ownerId":8}}</script></body></html>'));
  render(<Harness />);
  choose(['a.jpg']);
  await screen.findByText(/Your sign-in expired/);
  returnToPage();
  await tick(4_000);
  expect(await screen.findByText(/signed in to a different account/)).toBeVisible();
  expect(document.querySelector('meta[name="csrf-token"]')).toHaveAttribute('content', 'old');
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);
});

it('after an interrupted Submit, leaves committed files out and waits for an explicit Submit', async () => {
  let next = 1;
  jest.mocked(uploadMediaFile).mockImplementation(async () => ({ id: next, ulid: ulidOf(next++) }));
  render(<Harness />);
  choose(Array.from({ length: 101 }, (_, index) => `p${index}.jpg`));
  const submit = await screen.findByRole('button', { name: 'Add 101 files to Family' });
  for (let round = 0; round < 50 && submit.hasAttribute('disabled'); round++) await tick(100);
  expect(submit).toBeEnabled();

  // The first 100 are committed; the second call's response never arrives.
  const commit = jest.mocked(fetchWrapper.post).getMockImplementation()!;
  jest.mocked(fetchWrapper.post).mockImplementationOnce(commit).mockRejectedValueOnce('Network error');
  server.mockResolvedValue(batchPage([{ id: 101, ready: true }], 100));
  fireEvent.click(submit);
  await tick();
  await tick();

  expect(await screen.findByText('100 files already submitted. Only the remaining files are shown.')).toBeVisible();
  expect(screen.getByRole('button', { name: 'Add 1 file to Family' })).toBeEnabled();
  expect(screen.getAllByRole('button', { name: /^p\d+\.jpg, uploaded$/ })).toHaveLength(1);
  expect(jest.mocked(fetchWrapper.post).mock.calls.filter(([url]) => url === '/api/uploads/commit')).toHaveLength(2);
  expect(batchReads()).toBe(1);

  fireEvent.click(screen.getByRole('button', { name: 'Add 1 file to Family' }));
  await tick();
  const calls = jest.mocked(fetchWrapper.post).mock.calls.filter(([url]) => url === '/api/uploads/commit');
  expect(calls).toHaveLength(3);
  expect(calls[2]![1]).toMatchObject({ media_ulids: [ulidOf(101)] });
});

it('lets one tab at a time send the same file', async () => {
  const queue: (() => void)[] = [];
  let held = false;
  Object.defineProperty(navigator, 'locks', {
    configurable: true,
    value: {
      request: (_name: string, _options: unknown, run: () => Promise<unknown>) => new Promise((resolve, reject) => {
        const start = (): void => {
          held = true;
          run().then(resolve, reject).finally(() => { held = false; queue.shift()?.(); });
        };
        if (held) queue.push(start); else start();
      }),
    },
  });
  const finish: ((media: UploadedMedia) => void)[] = [];
  jest.mocked(uploadMediaFile).mockImplementation(() => new Promise((resolve) => { finish.push(resolve); }));
  render(<><Harness /><Harness /></>);
  const inputs = document.querySelectorAll<HTMLInputElement>('input[type="file"]:not([hidden])');
  for (const input of inputs) fireEvent.change(input, { target: { files: [new File(['x'], 'same.jpg', { type: 'image/jpeg' })] } });
  await tick();
  await tick();
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);
  await act(async () => { finish[0]!({ id: 1, ulid: ulidOf(1) }); });
  await tick();
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
});

it('notices a sleep with the page left visible from a gap in its own timers', async () => {
  jest.mocked(uploadMediaFile).mockRejectedValueOnce(transient()).mockResolvedValue({ id: 1, ulid: ulidOf(1) });
  render(<Harness />);
  choose(['a.jpg']);
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });
  await tick(20_000);
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);

  // A laptop lid closed for a minute: no visibilitychange and no online event.
  jest.setSystemTime(Date.now() + 60_000);
  await tick(5_000);
  expect(screen.getByText('Checking uploads…')).toBeVisible();
  await tick(3_000);
  await screen.findByRole('button', { name: 'a.jpg, uploaded' });
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
});
