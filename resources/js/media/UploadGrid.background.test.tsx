import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';

import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import { askWorkerToCheck, onWorkerMessage, prepareBackgroundSync, requestBackgroundSync } from '@/media/backgroundSync';
import type { WorkerMessage } from '@/media/backgroundUpload';
import { setLocalQueue } from '@/media/localUploadQueue';
import type { MediaUploadDestination } from '@/media/uploadDestination';
import { UploadGrid } from '@/media/UploadGrid';
import { preparePhoto, type UploadedMedia, uploadMediaFile } from '@/media/uploadMediaFile';
import { type QueueEntry, type StorageEstimateLike, UploadQueue } from '@/media/uploadQueueStore';
import { MemoryQueueBackend } from '@/media/uploadQueueTestBackend';
import { findPrivateUploadDuplicates } from '@/media/uploadRequest';

jest.mock('@/initialData', () => ({ readInitialData: () => ({ upload: { ownerId: 7 }, navbar: { activeIdentityId: null, identities: [] } }) }));
jest.mock('@/restrictions', () => ({ activeRestriction: () => null }));
jest.mock('@/events/links', () => ({ ...jest.requireActual('@/events/links'), openPage: jest.fn() }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(async () => ({})), delete: jest.fn(async () => ({})) } }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));
jest.mock('@/media/imageProcessing', () => ({
  computeFileHash: jest.fn(async (file: File) => Array.from(file.name, (c) => c.charCodeAt(0).toString(16)).join('').padEnd(64, '0').slice(0, 64)),
}));
jest.mock('@/media/uploadRequest', () => ({ ...jest.requireActual('@/media/uploadRequest'), findPrivateUploadDuplicates: jest.fn() }));
jest.mock('@/media/uploadMediaFile', () => ({ ...jest.requireActual('@/media/uploadMediaFile'), uploadMediaFile: jest.fn(), preparePhoto: jest.fn() }));
jest.mock('@/media/backgroundSync', () => ({
  prepareBackgroundSync: jest.fn(),
  requestBackgroundSync: jest.fn(async () => true),
  saveDataRequested: jest.fn(() => false),
  onWorkerMessage: jest.fn(() => () => {}),
  askWorkerToCheck: jest.fn(),
}));

const PLENTY: StorageEstimateLike = { quota: 10 * 1024 ** 3, usage: 0 };
const STATEMENT = 'This browser may finish a few small uploads in the background, and may use mobile data. A locked phone may pause them.';
const ulidOf = (id: number): string => `01HZ${String(id).padStart(22, '0')}`;

function Harness() {
  const [destination, setDestination] = useState<MediaUploadDestination>({ kind: 'collection', ulid: 'fam' });
  return <UploadGrid destination={destination} onDestinationChange={setDestination} profile={{ characters: [], last_interest_ids: [] }}
    events={null} eventUploadsRequireReview collections={[{ ulid: 'fam', name: 'Family', shared: false }]}
    library={libraryTerms()} heading="Upload" back={{ href: '/library', label: 'Library' }} />;
}

const NAMES = ['a.jpg', 'b.jpg', 'c.jpg', 'd.jpg', 'e.jpg', 'f.jpg'];

function choose(names: string[]): void {
  const input = document.querySelector<HTMLInputElement>('input[type="file"]:not([hidden])');
  fireEvent.change(input!, { target: { files: names.map((name) => new File(['x'], name, { type: 'image/jpeg' })) } });
}

let backend: MemoryQueueBackend;
let workerListener: ((message: WorkerMessage) => void) | null;

function entries(): QueueEntry[] {
  return [...backend.data.get('entries')!.values()].filter((value) => !(value as { removed?: boolean }).removed) as QueueEntry[];
}

function entryNamed(name: string): QueueEntry {
  const entry = entries().find((candidate) => candidate.name === name);
  if (!entry) throw new Error(`${name} is not in the queue`);
  return entry;
}

/** The worker finishes a kept file privately, as BackgroundUploader does. */
async function workerFinishes(name: string, mediaId: number): Promise<QueueEntry> {
  const entry = entryNamed(name);
  const worker = new UploadQueue(backend, { holder: 'worker' });
  const claim = await worker.claim(7, entry.batch, entry.item);
  if (!claim || !('token' in claim)) throw new Error('worker could not claim');
  if (!await worker.finish(7, entry.batch, entry.item, claim.token, { mediaId, mediaUlid: ulidOf(mediaId) })) throw new Error('worker could not finish');
  return entry;
}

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

function hidePage(): void {
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'hidden' });
  fireEvent(document, new Event('visibilitychange'));
  Object.defineProperty(document, 'visibilityState', { configurable: true, get: () => 'visible' });
}

beforeEach(() => {
  jest.clearAllMocks();
  localStorage.clear();
  document.head.innerHTML = '<meta name="csrf-token" content="t">';
  backend = new MemoryQueueBackend();
  setLocalQueue(new UploadQueue(backend, { estimate: async () => PLENTY, holder: 'this-tab' }));
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [] });
  jest.mocked(fetchWrapper.post).mockImplementation(async (_url: string, body: { media_ulids: string[] }) => ({
    success: true, data: { results: body.media_ulids.map((ulid) => ({ ulid, status: 'submitted' })) },
  }));
  jest.mocked(findPrivateUploadDuplicates).mockResolvedValue({ duplicates: new Set(), matches: new Map() });
  globalThis.fetch = jest.fn(async () => ({ ok: false, status: 404, headers: { get: () => null }, text: async () => '{}' })) as unknown as typeof fetch;
  workerListener = null;
  jest.mocked(onWorkerMessage).mockImplementation((listener) => {
    workerListener = listener;
    return () => { if (workerListener === listener) workerListener = null; };
  });
  jest.mocked(preparePhoto).mockImplementation(async (file, _signal, checkedHash) => ({
    fileHash: checkedHash!, thumbnail: new Blob([new Uint8Array(4)], { type: 'image/jpeg' }), display: new Blob([new Uint8Array(8)], { type: 'image/jpeg' }),
    perceptualHash: `ph-${file.name}`, width: 10, height: 10, inspected: true, metadata: null,
  }));
});

afterEach(() => {
  setLocalQueue(undefined);
});

it('uploads as before, with no background statement or sync request, where background uploads are unavailable', async () => {
  jest.mocked(prepareBackgroundSync).mockResolvedValue(false);
  const held = heldUploads();
  render(<Harness />);
  choose(NAMES);
  await waitFor(() => expect(document.body.textContent).toContain('saved for recovery on this device'));
  hidePage();
  for (const name of NAMES) await finish(held, name);
  await screen.findByRole('button', { name: 'Add 6 files to Family' });
  expect(prepareBackgroundSync).toHaveBeenCalled();
  expect(preparePhoto).not.toHaveBeenCalled();
  expect(requestBackgroundSync).not.toHaveBeenCalled();
  expect(document.body.textContent).not.toContain('in the background');
  expect(jest.mocked(uploadMediaFile).mock.calls.map(([options]) => options.prepared ?? null)).toEqual(NAMES.map(() => null));
});

it('prepares kept files furthest back for the worker, says so, and asks for a sync when hidden', async () => {
  jest.mocked(prepareBackgroundSync).mockResolvedValue(true);
  heldUploads();
  render(<Harness />);
  choose(NAMES);
  await waitFor(() => expect(entries().filter((entry) => entry.prepared).map((entry) => entry.name)).toEqual(expect.arrayContaining(['e.jpg', 'f.jpg'])));
  expect(document.body.textContent).toContain(STATEMENT);
  // The worker reserves where the page would: the destination is recorded for the batch.
  const ledger = [...backend.data.get('batches')!.values()][0] as { intent?: { destination: unknown } };
  expect(ledger.intent?.destination).toMatchObject({ kind: 'collection', ulid: 'fam' });
  // Furthest back first, and never the files the page starts next.
  const prepared = jest.mocked(preparePhoto).mock.calls.map(([file]) => file.name);
  expect(prepared.slice(0, 2)).toEqual(['f.jpg', 'e.jpg']);
  expect(prepared).not.toContain('a.jpg');
  expect(prepared).not.toContain('b.jpg');
  expect(entryNamed('f.jpg').prepared).toMatchObject({ fileHash: expect.stringMatching(/^[0-9a-f]{64}$/), filename: 'f.jpg', contentType: 'image/jpeg', heif: false, displaySize: 8 });

  hidePage();
  await waitFor(() => expect(requestBackgroundSync).toHaveBeenCalledTimes(1));
});

it('shows a file the worker finished as uploaded and never sends it again', async () => {
  jest.mocked(prepareBackgroundSync).mockResolvedValue(true);
  const held = heldUploads();
  render(<Harness />);
  choose(NAMES);
  await waitFor(() => expect(entryNamed('f.jpg').prepared).toBeTruthy());

  const entry = await workerFinishes('f.jpg', 900);
  await act(async () => { workerListener?.({ type: 'uploaded', owner: 7, batch: entry.batch, item: entry.item, mediaId: 900, mediaUlid: ulidOf(900) }); });
  await screen.findByRole('button', { name: 'f.jpg, uploaded' });
  expect(document.body.textContent).toContain('1 file finished in the background.');

  for (const name of NAMES.slice(0, 5)) await finish(held, name);
  await screen.findByRole('button', { name: 'Add 6 files to Family' });
  expect(jest.mocked(uploadMediaFile).mock.calls.map(([options]) => options.file.name)).not.toContain('f.jpg');
  // A prepared file the page sends itself reuses what it prepared.
  expect(jest.mocked(uploadMediaFile).mock.calls.find(([options]) => options.file.name === 'e.jpg')?.[0].prepared).toMatchObject({ perceptualHash: 'ph-e.jpg' });
  await waitFor(() => expect(entries()).toEqual([]));
  expect(backend.data.get('blobs')!.size).toBe(0);
});

it('a file the worker finished while the page was away is not sent again when the page reaches it', async () => {
  jest.mocked(prepareBackgroundSync).mockResolvedValue(true);
  const held = heldUploads();
  render(<Harness />);
  choose(NAMES);
  await waitFor(() => expect(entryNamed('f.jpg').prepared).toBeTruthy());
  // No message arrives (the page was frozen): the queue says it is finished.
  await workerFinishes('f.jpg', 901);
  for (const name of NAMES.slice(0, 5)) await finish(held, name);
  await screen.findByRole('button', { name: 'f.jpg, uploaded' });
  await screen.findByRole('button', { name: 'Add 6 files to Family' });
  expect(jest.mocked(uploadMediaFile).mock.calls.map(([options]) => options.file.name)).not.toContain('f.jpg');
});

it('deletes the worker’s draft of a file removed here, and tells the worker', async () => {
  jest.mocked(prepareBackgroundSync).mockResolvedValue(true);
  heldUploads();
  render(<Harness />);
  choose(NAMES);
  await waitFor(() => expect(entryNamed('f.jpg').prepared).toBeTruthy());
  const entry = await workerFinishes('f.jpg', 902);

  fireEvent.click(screen.getByRole('button', { name: 'Remove f.jpg from this upload' }));
  await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/uploads/unsubmitted', { upload_batch: entry.batch, media_id: 902 }));
  expect(askWorkerToCheck).toHaveBeenCalledWith(7, entry.batch);

  // The worker's late message for it deletes nothing more and brings nothing back.
  await act(async () => { workerListener?.({ type: 'uploaded', owner: 7, batch: entry.batch, item: entry.item, mediaId: 902, mediaUlid: ulidOf(902) }); });
  await act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });
  expect(screen.queryByRole('button', { name: 'f.jpg, uploaded' })).toBeNull();
  expect(fetchWrapper.delete).toHaveBeenCalledTimes(1);
});

it('deletes a removed file the worker completed only after the removal, and nothing a stray message names', async () => {
  jest.mocked(prepareBackgroundSync).mockResolvedValue(true);
  heldUploads();
  render(<Harness />);
  choose(NAMES);
  await waitFor(() => expect(entryNamed('f.jpg').prepared).toBeTruthy());
  const entry = entryNamed('f.jpg');
  const worker = new UploadQueue(backend, { holder: 'worker' });
  const claim = await worker.claim(7, entry.batch, entry.item);
  if (!claim || !('token' in claim)) throw new Error('worker could not claim');

  fireEvent.click(screen.getByRole('button', { name: 'Remove f.jpg from this upload' }));
  await waitFor(() => expect(askWorkerToCheck).toHaveBeenCalledWith(7, entry.batch));
  await waitFor(() => expect(entries().some((candidate) => candidate.item === entry.item)).toBe(false));
  expect(fetchWrapper.delete).not.toHaveBeenCalledWith('/api/uploads/unsubmitted', expect.anything());

  // A message naming media the queue does not confirm deletes nothing.
  await act(async () => { workerListener?.({ type: 'uploaded', owner: 7, batch: entry.batch, item: entry.item, mediaId: 77, mediaUlid: null }); });
  await act(async () => { await new Promise((resolve) => setTimeout(resolve, 0)); });
  expect(fetchWrapper.delete).not.toHaveBeenCalled();

  // The worker's completion was already on its way: it records which media, then says so.
  expect(await worker.finish(7, entry.batch, entry.item, claim.token, { mediaId: 903, mediaUlid: ulidOf(903) })).toBe(false);
  await act(async () => { workerListener?.({ type: 'uploaded', owner: 7, batch: entry.batch, item: entry.item, mediaId: 903, mediaUlid: ulidOf(903) }); });
  await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/uploads/unsubmitted', { upload_batch: entry.batch, media_id: 903 }));
});
