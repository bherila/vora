import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';

import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import { localQueueOptions, setLocalQueue } from '@/media/localUploadQueue';
import { UPLOAD_DEBUG_KEY } from '@/media/uploadDebug';
import type { MediaUploadDestination } from '@/media/uploadDestination';
import { UploadGrid } from '@/media/UploadGrid';
import { type UploadedMedia, uploadMediaFile } from '@/media/uploadMediaFile';
import { type StorageEstimateLike, UploadQueue } from '@/media/uploadQueueStore';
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

const PLENTY: StorageEstimateLike = { quota: 10 * 1024 ** 3, usage: 0 };
const ulidOf = (id: number): string => `01HZ${String(id).padStart(22, '0')}`;

function Harness() {
  const [destination, setDestination] = useState<MediaUploadDestination>({ kind: 'collection', ulid: 'fam' });
  return <UploadGrid destination={destination} onDestinationChange={setDestination} profile={{ characters: [], last_interest_ids: [] }}
    events={null} eventUploadsRequireReview collections={[{ ulid: 'fam', name: 'Family', shared: false }]} library={libraryTerms()}
    heading="Upload" back={{ href: '/library', label: 'Library' }} />;
}

function choose(names: string[]): void {
  const input = document.querySelector<HTMLInputElement>('input[type="file"]:not([hidden])');
  fireEvent.change(input!, { target: { files: names.map((name) => new File(['xx'], name, { type: 'image/jpeg' })) } });
}

function heldUploads(): Map<string, () => void> {
  const held = new Map<string, () => void>();
  let next = 100;
  jest.mocked(uploadMediaFile).mockImplementation(({ file }) => new Promise<UploadedMedia>((resolve) => {
    const id = next++;
    held.set(file.name, () => resolve({ id, ulid: ulidOf(id) }));
  }));
  return held;
}

let fetchMock: jest.Mock;
let storageEstimate: jest.Mock;

beforeEach(() => {
  jest.clearAllMocks();
  localStorage.clear();
  window.history.replaceState({}, '', '/upload');
  document.head.innerHTML = '<meta name="csrf-token" content="t">';
  setLocalQueue(new UploadQueue(new MemoryQueueBackend(), { estimate: async () => PLENTY, holder: 'this-tab' }));
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [] });
  jest.mocked(findPrivateUploadDuplicates).mockResolvedValue({ duplicates: new Set(), matches: new Map() });
  fetchMock = jest.fn(async () => ({ ok: false, status: 404, headers: { get: () => null }, text: async () => '{}' }));
  globalThis.fetch = fetchMock as unknown as typeof fetch;
  storageEstimate = jest.fn(async () => ({ usage: 4_000_000, quota: 8_000_000_000 }));
  Object.defineProperty(navigator, 'storage', { configurable: true, value: { estimate: storageEstimate } });
});

afterEach(() => {
  setLocalQueue(undefined);
  window.history.replaceState({}, '', '/');
  localStorage.clear();
});

it('shows no readout and reads no estimate for it without the local flag', async () => {
  heldUploads();
  render(<Harness />);
  choose(['a.jpg', 'b.jpg', 'c.jpg']);
  await waitFor(() => expect(document.body.textContent).toContain('saved for recovery on this device'));
  expect(screen.queryByRole('region', { name: 'Upload measurement' })).toBeNull();
  expect(localStorage.getItem(UPLOAD_DEBUG_KEY)).toBeNull();
  expect(storageEstimate).not.toHaveBeenCalled();
});

it('shows counters and the storage estimate under the flag, without names, requests or logs', async () => {
  const logs = (['log', 'info', 'warn', 'error', 'debug'] as const).map((level) => jest.spyOn(console, level).mockImplementation(() => {}));
  window.history.replaceState({}, '', '/upload?upload-debug=1');
  const held = heldUploads();
  render(<Harness />);
  const readout = await screen.findByRole('region', { name: 'Upload measurement' });
  expect(localStorage.getItem(UPLOAD_DEBUG_KEY)).toBe('1');
  const requestsBefore = fetchMock.mock.calls.length;

  choose(['secret-a.jpg', 'secret-b.jpg', 'secret-c.jpg', 'secret-d.jpg']);
  await waitFor(() => expect(readout.textContent).toContain('Kept now: 2 files'));
  await waitFor(() => expect(readout.textContent).toContain('Storage estimate: 4.0 MB used of 8000.0 MB'));
  expect(readout.textContent).toContain('Mode: local copies on, default budget');
  expect(readout.textContent).toContain('Files: 4 selected, 2 uploading, 0 uploaded');

  await waitFor(() => expect(held.size).toBeGreaterThan(0));
  await act(async () => { held.get('secret-a.jpg')!(); });
  await waitFor(() => expect(readout.textContent).toContain('1 uploaded'));
  await waitFor(() => expect(readout.textContent).toMatch(/Attempted writes: 0\.0 MB; stored 0\.0 MB/), { timeout: 3_000 });

  expect(readout.textContent).not.toMatch(/secret|\.jpg|image\/|01HZ/);
  // The readout itself asks nothing of the network; uploads go through the mocked uploader.
  expect(fetchMock.mock.calls.length).toBe(requestsBefore);
  for (const spy of logs) expect(spy).not.toHaveBeenCalled();
  logs.forEach((spy) => spy.mockRestore());
});

it('keeps the flag for a reopened page and removes it on clear', async () => {
  window.history.replaceState({}, '', '/upload?upload-debug=50');
  const { unmount } = render(<Harness />);
  await screen.findByRole('region', { name: 'Upload measurement' });
  expect(screen.getByRole('region', { name: 'Upload measurement' }).textContent).toContain('local copies on, 50 MiB budget');
  unmount();

  window.history.replaceState({}, '', '/upload');
  const second = render(<Harness />);
  expect(await screen.findByRole('region', { name: 'Upload measurement' })).toBeTruthy();
  second.unmount();

  window.history.replaceState({}, '', '/upload?upload-debug=clear');
  render(<Harness />);
  await act(async () => {});
  expect(screen.queryByRole('region', { name: 'Upload measurement' })).toBeNull();
  expect(localStorage.getItem(UPLOAD_DEBUG_KEY)).toBeNull();
});

describe('localQueueOptions', () => {
  it('uses the defaults for the normal app', () => {
    expect(localQueueOptions()).toEqual({ enabled: true, limits: undefined });
  });

  it('turns local copies off for a baseline, and narrows the budget only under the flag', () => {
    localStorage.setItem(UPLOAD_DEBUG_KEY, 'off');
    expect(localQueueOptions()).toEqual({ enabled: false, limits: undefined });
    localStorage.setItem(UPLOAD_DEBUG_KEY, '25');
    expect(localQueueOptions()).toEqual({ enabled: true, limits: { originBytes: 26_214_400, batchAttemptBytes: 26_214_400 } });
    localStorage.setItem(UPLOAD_DEBUG_KEY, '512');
    expect(localQueueOptions()).toEqual({ enabled: true, limits: undefined });
  });

  it('applies the budget to the queue a page opens', async () => {
    const queue = new UploadQueue(new MemoryQueueBackend(), { limits: localQueueOptions().limits ?? {} });
    expect(queue.limits.originBytes).toBe(104_857_600);
    localStorage.setItem(UPLOAD_DEBUG_KEY, '50');
    const narrowed = new UploadQueue(new MemoryQueueBackend(), { limits: localQueueOptions().limits ?? {} });
    expect(narrowed.limits.originBytes).toBe(52_428_800);
    expect(narrowed.limits.batchAttemptBytes).toBe(52_428_800);
    expect(narrowed.limits.quotaFraction).toBe(queue.limits.quotaFraction);
  });
});
