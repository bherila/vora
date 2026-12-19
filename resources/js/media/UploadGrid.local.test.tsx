import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { useState } from 'react';

import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import { LocalCopies, localQueue, setLocalQueue } from '@/media/localUploadQueue';
import type { MediaUploadDestination } from '@/media/uploadDestination';
import { UploadGrid } from '@/media/UploadGrid';
import { type UploadedMedia, uploadMediaFile } from '@/media/uploadMediaFile';
import { type EntryInput, type StorageEstimateLike, UploadQueue } from '@/media/uploadQueueStore';
import { MemoryQueueBackend } from '@/media/uploadQueueTestBackend';
import { findPrivateUploadDuplicates } from '@/media/uploadRequest';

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

const SERVER_BATCH = '11111111-2222-4333-8444-555555555555';
const LOCAL_BATCH = '99999999-8888-4777-8666-555555555555';
const PLENTY: StorageEstimateLike = { quota: 10 * 1024 ** 3, usage: 0 };
const ulidOf = (id: number): string => `01HZ${String(id).padStart(22, '0')}`;

function Harness({ sharedFiles }: { sharedFiles?: File[] }) {
  const [destination, setDestination] = useState<MediaUploadDestination>({ kind: 'collection', ulid: 'fam' });
  return <UploadGrid destination={destination} onDestinationChange={setDestination} profile={{ characters: [], last_interest_ids: [] }}
    events={null} eventUploadsRequireReview collections={[{ ulid: 'fam', name: 'Family', shared: false }]}
    library={libraryTerms()} heading="Upload" back={{ href: '/library', label: 'Library' }} sharedFiles={sharedFiles} />;
}

function choose(names: string[]): void {
  const input = document.querySelector<HTMLInputElement>('input[type="file"]:not([hidden])');
  fireEvent.change(input!, { target: { files: names.map((name) => new File(['x'], name, { type: 'image/jpeg' })) } });
}

function photo(item: string, name: string): EntryInput {
  return { item, seq: item.charCodeAt(0), name, fileName: name.split('/').pop()!, mime: 'image/jpeg', lastModified: 1, size: 1, kind: 'photo', clip: null };
}

let backend: MemoryQueueBackend;
let estimate: StorageEstimateLike | null;

/** A queue from an earlier page on this device: names, kept files and reservations. */
async function earlierPage(owner: number, batch: string, entries: EntryInput[], kept: string[], reserved: Record<string, number> = {}): Promise<void> {
  const queue = new UploadQueue(backend, { estimate: async () => PLENTY, holder: 'closed-tab' });
  await queue.register(owner, batch, entries);
  for (const item of kept) {
    const reservation = await queue.reserve(owner, batch, item);
    if (!reservation.ok) throw new Error(`could not reserve ${item}`);
    const entry = entries.find((candidate) => candidate.item === item)!;
    await queue.store(owner, batch, item, reservation.token, new File(['x'], entry.fileName, { type: 'image/jpeg', lastModified: 1 }), null);
  }
  for (const [item, mediaId] of Object.entries(reserved)) await queue.noteReservation(owner, batch, item, { mediaId, mediaUlid: ulidOf(mediaId), hash: null });
}

function liveEntries(owner = 7): { name: string; state: string }[] {
  return [...backend.data.get('entries')!.values()].flatMap((value) => {
    const entry = value as { owner?: number; name?: string; state?: string; removed?: boolean };
    return entry.removed || entry.owner !== owner ? [] : [{ name: entry.name!, state: entry.state! }];
  });
}

const summary = (batch: string, notSubmitted: number, pending: number) => ({
  upload_batch: batch, destination: { kind: 'collection', ulid: 'fam', name: 'Family' }, updated_at: null,
  not_submitted_count: notSubmitted, pending_count: pending, submitted_count: 0,
});
const row = (id: number, ready: boolean, name: string) => ({
  id, ulid: ulidOf(id), type: 'photo', upload_status: ready ? 'ready' : 'pending', original_filename: name, title: name, thumbnail_url: null, live: false,
});
const respond = (body: unknown, status = 200) => ({ ok: status < 300, status, headers: { get: () => null }, text: async () => JSON.stringify(body) });

let server: jest.Mock;

beforeEach(() => {
  jest.clearAllMocks();
  localStorage.clear();
  document.head.innerHTML = '<meta name="csrf-token" content="t">';
  backend = new MemoryQueueBackend();
  estimate = PLENTY;
  setLocalQueue(new UploadQueue(backend, { estimate: async () => estimate, holder: 'this-tab' }));
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [] });
  jest.mocked(fetchWrapper.post).mockImplementation(async (_url: string, body: { media_ulids: string[] }) => ({
    success: true, data: { results: body.media_ulids.map((ulid) => ({ ulid, status: 'submitted' })) },
  }));
  jest.mocked(findPrivateUploadDuplicates).mockResolvedValue({ duplicates: new Set(), matches: new Map() });
  server = jest.fn(async () => respond({ message: 'Not found.' }, 404));
  globalThis.fetch = server as unknown as typeof fetch;
});

afterEach(() => {
  setLocalQueue(undefined);
});

/** Uploads that finish only when the test says so. */
function heldUploads(): Map<string, () => void> {
  const held = new Map<string, () => void>();
  let next = 100;
  jest.mocked(uploadMediaFile).mockImplementation(({ file, onReserved }) => new Promise<UploadedMedia>((resolve) => {
    const id = next++;
    void onReserved?.({ mediaId: id, mediaUlid: ulidOf(id), hash: null });
    held.set(file.name, () => resolve({ id, ulid: ulidOf(id) }));
  }));
  return held;
}

async function finish(held: Map<string, () => void>, name: string): Promise<void> {
  await waitFor(() => expect(held.has(name)).toBe(true));
  await act(async () => { held.get(name)!(); });
}

it('keeps the files furthest back while uploading, says so honestly, and deletes each copy once uploaded', async () => {
  const held = heldUploads();
  render(<Harness />);
  choose(['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg']);
  await waitFor(() => expect(document.body.textContent).toContain('2 files saved for recovery on this device. Keep Vora open for the rest.'));
  expect(liveEntries().filter((entry) => entry.state === 'stored').map((entry) => entry.name).sort()).toEqual(['c.jpg', 'd.jpg']);
  expect(liveEntries()).toHaveLength(4);
  expect(screen.getAllByRole('button', { name: 'Clear local copies' }).length).toBeGreaterThan(0);

  await finish(held, 'a.jpg');
  await finish(held, 'b.jpg');
  await finish(held, 'c.jpg');
  await finish(held, 'd.jpg');
  await screen.findByRole('button', { name: 'Add 4 files to Family' });
  await waitFor(() => expect(liveEntries()).toEqual([]));
  expect(backend.data.get('blobs')!.size).toBe(0);
  expect(document.body.textContent).not.toContain('saved for recovery');
});

it('clears local copies on request while the uploads carry on', async () => {
  const held = heldUploads();
  render(<Harness />);
  choose(['a.jpg', 'b.jpg', 'c.jpg']);
  await waitFor(() => expect(document.body.textContent).toContain('1 file saved for recovery on this device.'));
  fireEvent.click(screen.getAllByRole('button', { name: 'Clear local copies' })[0]!);
  await waitFor(() => expect(backend.data.get('blobs')!.size).toBe(0));
  expect(document.body.textContent).not.toContain('saved for recovery');
  for (const name of ['a.jpg', 'b.jpg', 'c.jpg']) await finish(held, name);
  await screen.findByRole('button', { name: 'Add 3 files to Family' });
  // The batch is not refilled after clearing.
  expect(liveEntries().filter((entry) => entry.state === 'stored')).toEqual([]);
});

it('uploads as before when storage estimates are unavailable', async () => {
  estimate = null;
  const held = heldUploads();
  render(<Harness />);
  choose(['a.jpg', 'b.jpg', 'c.jpg']);
  for (const name of ['a.jpg', 'b.jpg', 'c.jpg']) await finish(held, name);
  await screen.findByRole('button', { name: 'Add 3 files to Family' });
  expect(backend.data.get('blobs')!.size).toBe(0);
  expect(document.body.textContent).not.toContain('saved for recovery');
});

it('starts a foreground transfer even if opening IndexedDB never settles', async () => {
  const previous = Object.getOwnPropertyDescriptor(globalThis, 'indexedDB');
  const storage = Object.getOwnPropertyDescriptor(navigator, 'storage');
  const open = jest.fn(() => ({}));
  Object.defineProperty(globalThis, 'indexedDB', { configurable: true, value: { open } });
  Object.defineProperty(navigator, 'storage', { configurable: true, value: { estimate: async () => PLENTY } });
  setLocalQueue(undefined);
  try {
    const held = heldUploads();
    render(<Harness />);
    choose(['a.jpg']);
    await finish(held, 'a.jpg');
    expect(open).toHaveBeenCalled();
  } finally {
    if (previous) Object.defineProperty(globalThis, 'indexedDB', previous);
    else Reflect.deleteProperty(globalThis, 'indexedDB');
    if (storage) Object.defineProperty(navigator, 'storage', storage);
    else Reflect.deleteProperty(navigator, 'storage');
  }
});

it('waits for a slow sender across repeated renewals before taking a claim', async () => {
  await earlierPage(7, LOCAL_BATCH, [photo('a', 'a.jpg')], ['a']);
  const copies = new LocalCopies(7, () => null, () => {});
  copies.bind(LOCAL_BATCH);
  await copies.restore(null);
  const queue = (await localQueue())!;
  const claim = jest.spyOn(queue, 'claim');
  jest.useFakeTimers();
  try {
    for (let i = 0; i < 4; i++) claim.mockResolvedValueOnce({ until: Date.now() + 1_000 });
    const started = copies.claim('a', new AbortController().signal);
    await jest.advanceTimersByTimeAsync(5_000);
    const held = await started;
    expect(held.token).toEqual(expect.any(String));
    expect(claim).toHaveBeenCalledTimes(5);
    held.release();
  } finally {
    jest.useRealTimers();
  }
});

it('uploads as before without IndexedDB', async () => {
  setLocalQueue(null);
  const held = heldUploads();
  render(<Harness />);
  choose(['a.jpg', 'b.jpg', 'c.jpg']);
  for (const name of ['a.jpg', 'b.jpg', 'c.jpg']) await finish(held, name);
  await screen.findByRole('button', { name: 'Add 3 files to Family' });
  expect(backend.data.get('entries')!.size).toBe(0);
});

it('on reopen rebuilds ready tiles from the server, resumes kept files and names only what must be chosen again', async () => {
  await earlierPage(7, SERVER_BATCH, [photo('a', 'a.jpg'), photo('b', 'b.jpg'), photo('c', 'c.jpg'), photo('d', 'Trip/d.jpg'), photo('e', 'e.jpg')],
    ['a', 'b', 'c'], { a: 1, b: 2, e: 3 });
  localStorage.setItem('vora:uploads:7', JSON.stringify({ batch: SERVER_BATCH, selected: 5, recorded: true, savedAt: Date.now() }));
  const batch = summary(SERVER_BATCH, 3, 2);
  jest.mocked(fetchWrapper.get).mockImplementation(async (url: string) => url === '/api/uploads/batches' ? { data: [batch] } : {
    batch, data: [row(1, true, 'a.jpg'), row(2, false, 'b.jpg'), row(3, false, 'e.jpg')], meta: { last_page: 1, total: 3 },
  });
  jest.mocked(uploadMediaFile).mockImplementation(async ({ file, reservation }) => ({ id: reservation?.mediaId ?? 10, ulid: ulidOf(reservation?.mediaId ?? 10) }));
  render(<Harness />);

  const offer = await screen.findByRole('region', { name: 'Not submitted' });
  expect(within(offer).getByText('3 files saved on this device continue without choosing them again.')).toBeVisible();
  fireEvent.click(within(offer).getByRole('button', { name: 'Continue' }));

  await screen.findByRole('button', { name: 'c.jpg, uploaded' });
  await screen.findByRole('button', { name: 'b.jpg, uploaded' });
  const sent = jest.mocked(uploadMediaFile).mock.calls.map(([options]) => options);
  // The finished file is not sent again; the unfinished row resumes its own reservation.
  expect(sent.map((options) => options.file.name).sort()).toEqual(['b.jpg', 'c.jpg']);
  expect(sent.find((options) => options.file.name === 'b.jpg')).toMatchObject({ reservation: { mediaId: 2, sessionKey: null } });
  expect(sent.find((options) => options.file.name === 'c.jpg')).toMatchObject({ reservation: null, destination: { uploadBatch: SERVER_BATCH } });

  const notKept = await screen.findByText('1 file not saved on this device');
  expect(within(notKept.closest('details')!).getByText('Trip/d.jpg')).toBeInTheDocument();
  const unfinished = screen.getByText('1 unfinished transfer').closest('details')!;
  expect(within(unfinished).getByText('e.jpg')).toBeInTheDocument();
  expect(screen.queryByText('c.jpg', { selector: 'li' })).toBeNull();
  await waitFor(() => expect(liveEntries()).toEqual([]));
  expect(backend.data.get('blobs')!.size).toBe(0);
});

it('names files missing from the server when the count checkpoint was lost', async () => {
  await earlierPage(7, SERVER_BATCH, [photo('b', 'Trip/b.jpg')], []);
  const batch = summary(SERVER_BATCH, 1, 0);
  jest.mocked(fetchWrapper.get).mockImplementation(async (url: string) => url === '/api/uploads/batches' ? { data: [batch] } : {
    batch, data: [row(1, true, 'a.jpg')], meta: { last_page: 1, total: 1 },
  });
  render(<Harness />);
  const offer = await screen.findByRole('region', { name: 'Not submitted' });
  fireEvent.click(within(offer).getByRole('button', { name: 'Continue' }));
  const notKept = await screen.findByText('1 file not saved on this device');
  expect(within(notKept.closest('details')!).getByText('Trip/b.jpg')).toBeInTheDocument();
});

it('keeps the clear action available after a failed transaction and leaves server drafts alone', async () => {
  await earlierPage(7, SERVER_BATCH, [photo('a', 'a.jpg')], ['a'], { a: 1 });
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [summary(SERVER_BATCH, 1, 1)] });
  render(<Harness />);
  const offer = await screen.findByRole('region', { name: 'Not submitted' });
  const clear = within(offer).getByRole('button', { name: 'Clear local copies' });
  const queue = (await localQueue())!;
  jest.spyOn(queue, 'clearOwner').mockRejectedValueOnce(new Error('Transaction aborted'));
  await act(async () => { fireEvent.click(clear); });
  expect(clear).toBeVisible();
  expect(liveEntries()).toHaveLength(1);
  fireEvent.click(clear);
  await waitFor(() => expect(clear).not.toBeInTheDocument());
  expect(liveEntries()).toEqual([]);
  expect(within(offer).getByRole('button', { name: 'Continue' })).toBeVisible();
  expect(fetchWrapper.delete).not.toHaveBeenCalled();
});

it('continues a batch that closed before its first reservation from the copies on this device', async () => {
  await earlierPage(7, LOCAL_BATCH, [photo('a', 'a.jpg'), photo('b', 'b.jpg'), photo('c', 'c.jpg')], ['a', 'b']);
  jest.mocked(uploadMediaFile).mockImplementation(async ({ file }) => ({ id: file.name === 'a.jpg' ? 1 : 2, ulid: ulidOf(file.name === 'a.jpg' ? 1 : 2) }));
  render(<Harness />);

  const offer = await screen.findByRole('region', { name: 'Saved on this device' });
  expect(offer).toHaveTextContent('2 files saved on this device didn’t finish uploading');
  expect(offer).toHaveTextContent('1 other file will need to be chosen again.');
  expect(server).toHaveBeenCalledWith(`/api/uploads/batches/${LOCAL_BATCH}?page=1`, expect.anything());
  fireEvent.click(within(offer).getByRole('button', { name: 'Continue' }));

  await screen.findByRole('button', { name: 'a.jpg, uploaded' });
  await screen.findByRole('button', { name: 'b.jpg, uploaded' });
  expect(jest.mocked(uploadMediaFile).mock.calls.map(([options]) => options.destination)).toEqual([
    expect.objectContaining({ kind: 'private', uploadBatch: LOCAL_BATCH }), expect.objectContaining({ kind: 'private', uploadBatch: LOCAL_BATCH }),
  ]);
  const notKept = await screen.findByText('1 file not saved on this device');
  expect(within(notKept.closest('details')!).getByText('c.jpg')).toBeInTheDocument();
  // Never submitted on its own.
  expect(fetchWrapper.post).not.toHaveBeenCalledWith('/api/uploads/commit', expect.anything());
});

it('offers only unreserved photos after the final server draft is removed', async () => {
  await earlierPage(7, SERVER_BATCH, [photo('a', 'a.jpg'), photo('b', 'b.jpg')], ['a', 'b'], { a: 1 });
  await (await localQueue())!.forget(7, SERVER_BATCH, ['a']);
  localStorage.setItem('vora:uploads:7', JSON.stringify({ batch: SERVER_BATCH, selected: 1, recorded: true, savedAt: Date.now() }));
  const empty = { batch: { ...summary(SERVER_BATCH, 0, 0), discarded: false }, data: [], meta: { last_page: 1, total: 0 } };
  server.mockImplementation(async () => respond(empty));
  jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/uploads/batches' ? { data: [] } : empty);
  const held = heldUploads();
  render(<Harness />);
  const offer = await screen.findByRole('region', { name: 'Saved on this device' });
  expect(uploadMediaFile).not.toHaveBeenCalled();
  expect(backend.data.get('blobs')!.size).toBe(1);
  fireEvent.click(within(offer).getByRole('button', { name: 'Continue' }));
  await finish(held, 'b.jpg');
  await screen.findByRole('button', { name: 'b.jpg, uploaded' });
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);
  expect(uploadMediaFile).toHaveBeenCalledWith(expect.objectContaining({
    destination: { kind: 'private', uploadBatch: SERVER_BATCH, destination: { kind: 'collection', ulid: 'fam' } },
    reservation: null,
  }));
  expect(fetchWrapper.post).not.toHaveBeenCalled();
});

it('keeps a device-only batch recoverable through a second interruption before reserve', async () => {
  await earlierPage(7, LOCAL_BATCH, [photo('b', 'b.jpg')], ['b']);
  jest.mocked(uploadMediaFile).mockImplementationOnce(() => new Promise<UploadedMedia>(() => {}));
  const first = render(<Harness />);
  const offer = await screen.findByRole('region', { name: 'Saved on this device' });
  fireEvent.click(within(offer).getByRole('button', { name: 'Continue' }));
  await waitFor(() => expect(uploadMediaFile).toHaveBeenCalledTimes(1));
  expect(JSON.parse(localStorage.getItem('vora:uploads:7')!)).toMatchObject({ batch: LOCAL_BATCH, recorded: false });
  first.unmount();

  // Also tolerate a checkpoint written by an older client that marked this batch recorded too soon.
  localStorage.setItem('vora:uploads:7', JSON.stringify({ batch: LOCAL_BATCH, selected: 1, recorded: true, savedAt: Date.now() }));
  render(<Harness />);
  await screen.findByRole('region', { name: 'Saved on this device' });
  expect(fetchWrapper.get).not.toHaveBeenCalledWith('/api/uploads/batches/' + LOCAL_BATCH + '?page=1');
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);
  expect(backend.data.get('blobs')!.size).toBe(1);
});

it.each([
  { discarded: true, submitted_count: 0 },
  { discarded: false, submitted_count: 1 },
  { discarded: null, submitted_count: 0 }, // A batch created before discard tracking.
  { submitted_count: 0 }, // Older server cannot distinguish remote discard.
])('never brings back a batch that ended elsewhere (%j)', async (status) => {
  await earlierPage(7, SERVER_BATCH, [photo('a', 'a.jpg'), photo('b', 'b.jpg')], ['a', 'b'], { a: 1 });
  localStorage.setItem('vora:uploads:7', JSON.stringify({ batch: SERVER_BATCH, selected: 1, recorded: status.submitted_count > 0, savedAt: Date.now() }));
  server.mockImplementation(async () => respond({ batch: { ...summary(SERVER_BATCH, 0, 0), ...status }, data: [], meta: { last_page: 1, total: 0 } }));
  render(<Harness />);
  await waitFor(() => expect(localStorage.getItem('vora:uploads:7')).toBeNull());
  expect(liveEntries()).toEqual([]);
  expect(backend.data.get('blobs')!.size).toBe(0);
  expect(screen.queryByRole('button', { name: 'Reselect files' })).toBeNull();
  expect(screen.queryByRole('region', { name: 'Saved on this device' })).toBeNull();
  expect(screen.queryByRole('region', { name: 'Not submitted' })).toBeNull();
});

it('never shows another account’s kept files, even with the same batch id, and deletes them', async () => {
  await earlierPage(8, SERVER_BATCH, [photo('a', 'their-photo.jpg')], ['a']);
  render(<Harness />);
  await waitFor(() => expect(liveEntries(8)).toEqual([]));
  expect(backend.data.get('blobs')!.size).toBe(0);
  expect(document.body.textContent).not.toContain('their-photo.jpg');
  expect(screen.queryByRole('region', { name: 'Saved on this device' })).toBeNull();
  expect(server).not.toHaveBeenCalled();
});

it('names a shared selection once, after the share handoff gave it up', async () => {
  heldUploads();
  const shared = [new File(['x'], 'shared.jpg', { type: 'image/jpeg' })];
  const { rerender } = render(<Harness sharedFiles={shared} />);
  rerender(<Harness sharedFiles={shared} />);
  await waitFor(() => expect(liveEntries()).toHaveLength(1));
  expect(liveEntries()[0]).toMatchObject({ name: 'shared.jpg' });
});
