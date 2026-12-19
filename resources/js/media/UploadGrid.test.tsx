import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { useState } from 'react';

import { openPage } from '@/events/links';
import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import type { MediaItem } from '@/media/types';
import type { MediaUploadDestination } from '@/media/uploadDestination';
import { UploadGrid } from '@/media/UploadGrid';
import { UploadAttemptError, type UploadedMedia, uploadMediaFile } from '@/media/uploadMediaFile';
import { findPrivateUploadDuplicates, postUpload } from '@/media/uploadRequest';

jest.mock('@/initialData', () => ({ readInitialData: () => ({ upload: { ownerId: 7 }, navbar: { activeIdentityId: null, identities: [] } }) }));
jest.mock('@/restrictions', () => ({ activeRestriction: () => null }));
jest.mock('@/events/links', () => ({ ...jest.requireActual('@/events/links'), openPage: jest.fn() }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(async () => ({})), delete: jest.fn() } }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));
jest.mock('@/media/imageProcessing', () => ({
  computeFileHash: jest.fn(async (file: File) => Array.from(file.name, (c) => c.charCodeAt(0).toString(16)).join('').padEnd(64, '0').slice(0, 64)),
}));
jest.mock('@/media/uploadRequest', () => ({ ...jest.requireActual('@/media/uploadRequest'), findPrivateUploadDuplicates: jest.fn(), postUpload: jest.fn() }));
jest.mock('@/media/uploadMediaFile', () => ({ ...jest.requireActual('@/media/uploadMediaFile'), uploadMediaFile: jest.fn() }));

const hashOf = (name: string): string => Array.from(name, (c) => c.charCodeAt(0).toString(16)).join('').padEnd(64, '0').slice(0, 64);
const ulidOf = (id: number): string => `01HZ${String(id).padStart(22, '0')}`;
const family = { ulid: 'fam', name: 'Family', shared: false };

interface HarnessProps {
  initial?: MediaUploadDestination;
  shared?: boolean;
  onDestination?: (destination: MediaUploadDestination) => void;
}

function Harness({ initial = { kind: 'collection', ulid: 'fam' }, shared = false, onDestination }: HarnessProps) {
  const [destination, setDestination] = useState<MediaUploadDestination>(initial);
  return <UploadGrid
    destination={destination}
    onDestinationChange={(next) => { setDestination(next); onDestination?.(next); }}
    profile={{ characters: [], last_interest_ids: [] }}
    events={initial.kind === 'event' ? [
      { ulid: 'first', name: 'First', visibility: 'everyone' },
      { ulid: 'second', name: 'Second', visibility: 'specific' },
    ] : null}
    eventUploadsRequireReview
    collections={[{ ...family, shared }]}
    library={libraryTerms()}
    heading="Upload"
    back={{ href: '/library', label: 'Library' }}
  />;
}

function photos(...names: string[]): File[] {
  return names.map((name) => new File(['x'], name, { type: name.endsWith('.mov') ? 'video/quicktime' : 'image/jpeg' }));
}

function choose(files: File[]): void {
  const input = document.querySelector<HTMLInputElement>('input[type="file"]:not([hidden])');
  fireEvent.change(input!, { target: { files } });
}

/** An upload that waits for the test, and fails as canceled when its signal aborts. */
function holdUploads() {
  const pending: { resolve: (media: UploadedMedia) => void }[] = [];
  jest.mocked(uploadMediaFile).mockImplementation(({ signal }) => new Promise((resolve, reject) => {
    pending.push({ resolve });
    signal.addEventListener('abort', () => reject(new UploadAttemptError('Canceled.', true, null)));
  }));
  return pending;
}

/** The batch the first upload was reserved in. */
function firstBatch(): string {
  const destination = jest.mocked(uploadMediaFile).mock.calls[0]![0].destination;
  return destination.kind === 'private' ? destination.uploadBatch : '';
}

let nextMedia = 1;

beforeEach(() => {
  jest.clearAllMocks();
  localStorage.clear();
  nextMedia = 1;
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [] });
  jest.mocked(fetchWrapper.post).mockImplementation(async (_url: string, body: { media_ulids: string[] }) => ({
    success: true, data: { results: body.media_ulids.map((ulid) => ({ ulid, status: 'submitted' })) },
  }));
  jest.mocked(fetchWrapper.delete).mockResolvedValue({ success: true, deleted_count: 1, remaining: 0 });
  jest.mocked(findPrivateUploadDuplicates).mockResolvedValue({ duplicates: new Set(), matches: new Map() });
  jest.mocked(uploadMediaFile).mockImplementation(async () => {
    const id = nextMedia++;
    return { id, ulid: ulidOf(id) };
  });
});

afterEach(() => {
  Reflect.deleteProperty(window, 'matchMedia');
});

it('accepts a late collection choice during upload, remembers it and submits only on the owner click', async () => {
  const pending = holdUploads();
  render(<Harness initial={{ kind: 'collection', ulid: null }} />);
  choose(photos('late.jpg'));
  await waitFor(() => expect(pending).toHaveLength(1));
  expect(findPrivateUploadDuplicates).toHaveBeenCalledWith(expect.objectContaining({ destination: null }), expect.any(AbortSignal));
  expect(screen.getByLabelText('Upload to')).toBeEnabled();
  fireEvent.change(screen.getByLabelText('Upload to'), { target: { value: 'collection:fam' } });
  expect(fetchWrapper.patch).not.toHaveBeenCalled();
  pending[0]!.resolve({ id: 3, ulid: ulidOf(3) });
  await screen.findByRole('button', { name: 'late.jpg, uploaded' });
  expect(fetchWrapper.patch).toHaveBeenCalledWith('/api/uploads/batches/' + firstBatch() + '/destination', { destination: { kind: 'collection', ulid: 'fam' } });
  expect(fetchWrapper.post).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Add 1 file to Family' }));
  await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/uploads/commit', expect.objectContaining({ media_ulids: [ulidOf(3)] })));
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);
});

it('submits a shared collection in calls of at most 100, each with its own request id and the same batch', async () => {
  const errors = jest.spyOn(console, 'error');
  render(<Harness shared />);
  choose(photos(...Array.from({ length: 101 }, (_, index) => `p${index}.jpg`)));

  const submit = await screen.findByRole('button', { name: 'Add 101 files to Family' });
  await waitFor(() => expect(submit).toBeEnabled(), { timeout: 10_000 });
  expect(screen.getByText('Submitting adds these to Family. Its members can see them after review.')).toBeVisible();
  let finish!: () => void;
  const proceed = new Promise<void>((resolve) => { finish = resolve; });
  const save = jest.mocked(fetchWrapper.post).getMockImplementation()!;
  jest.mocked(fetchWrapper.post).mockImplementationOnce(save).mockImplementationOnce(async (...args) => {
    await proceed;
    return save(...args);
  });
  fireEvent.click(submit);
  expect(await screen.findByRole('button', { name: 'Submitting 100 of 101…' })).toBeDisabled();
  finish();

  expect(await screen.findByText('Added 101 files to Family')).toBeVisible();
  const messages = errors.mock.calls.map(([message]) => String(message));
  errors.mockRestore();
  expect(messages).not.toContainEqual(expect.stringContaining('Maximum update depth exceeded'));
  const calls = jest.mocked(fetchWrapper.post).mock.calls.filter(([url]) => url === '/api/uploads/commit').map(([, body]) => body);
  expect(calls).toHaveLength(2);
  expect(calls.map((body) => body.media_ulids.length)).toEqual([100, 1]);
  expect(calls[0].request_id).not.toBe(calls[1].request_id);
  expect(calls[0].upload_batch).toBe(calls[1].upload_batch);
  expect(calls[0].destination).toEqual({ kind: 'collection', ulid: 'fam', confirm_shared: true });
  // Profile settings never go to another destination.
  expect(calls[0]).not.toHaveProperty('audience');
  const batch = firstBatch();
  expect(calls[0].upload_batch).toBe(batch);
  expect(screen.getByRole('link', { name: 'View Family' })).toHaveAttribute('href', '/library?collection=fam');
});

it('warns about a lost Submit response and retries with the same request id', async () => {
  jest.mocked(fetchWrapper.post).mockRejectedValueOnce(new Error('Lost response'));
  render(<Harness />);
  choose(photos('lost.jpg'));
  const submit = await screen.findByRole('button', { name: 'Add 1 file to Family' });
  await waitFor(() => expect(submit).toBeEnabled());
  fireEvent.click(submit);
  expect(await screen.findByText(/Some files may already be shared/)).toBeVisible();
  fireEvent.click(submit);
  await screen.findByText('Added 1 file to Family');
  const calls = jest.mocked(fetchWrapper.post).mock.calls;
  expect(calls).toHaveLength(2);
  expect(calls[1]![1].request_id).toBe(calls[0]![1].request_id);
});

it('skips a file already uploaded, explains why, and still counts a reusable copy toward Submit', async () => {
  jest.mocked(findPrivateUploadDuplicates).mockResolvedValue({
    duplicates: new Set([hashOf('old.jpg')]),
    matches: new Map([[hashOf('old.jpg'), [{ ulid: '01HZOLD0000000000000000000', where: 'library', library_item_ulid: 'owner-item', reusable: true }]]]),
  });
  render(<Harness />);
  choose(photos('old.jpg', 'new.jpg'));

  const skipped = await screen.findByRole('button', { name: 'old.jpg, skipped. Show why' });
  await screen.findByRole('button', { name: 'new.jpg, uploaded' });
  expect(jest.mocked(uploadMediaFile).mock.calls.map(([item]) => item.file.name)).toEqual(['new.jpg']);
  expect(findPrivateUploadDuplicates).toHaveBeenCalledWith(expect.objectContaining({ destination: { kind: 'collection', ulid: 'fam' } }), expect.anything());

  fireEvent.click(skipped);
  expect(skipped).toHaveAttribute('aria-expanded', 'true');
  expect(screen.getByText('Already in your Library')).toBeVisible();
  expect(screen.getByText(/It is still included when you submit/)).toBeVisible();
  expect(screen.getByRole('link', { name: 'View the one already there' })).toHaveAttribute('href', '/library/items/owner-item');
  fireEvent.keyDown(document, { key: 'Escape' });
  expect(skipped).toHaveAttribute('aria-expanded', 'false');

  fireEvent.click(screen.getByRole('button', { name: 'Add 2 files to Family' }));
  await screen.findByText('Added 2 files to Family');
  const body = jest.mocked(fetchWrapper.post).mock.calls.find(([url]) => url === '/api/uploads/commit')?.[1];
  expect(body.media_ulids).toEqual(['01HZOLD0000000000000000000', ulidOf(1)]);
  expect(body.destination).toEqual({ kind: 'collection', ulid: 'fam' });
});

it('keeps Submit disabled while files upload and says why, then posts with the profile’s privacy', async () => {
  const pending = holdUploads();
  render(<Harness initial={{ kind: 'profile' }} />);
  choose(photos('a.jpg'));

  await screen.findByRole('button', { name: /a\.jpg, (preparing|uploading)/ });
  const submit = screen.getByRole('button', { name: 'Post 1 file' });
  expect(submit).toBeDisabled();
  expect(screen.getByRole('tooltip')).toHaveTextContent('Wait for uploads to finish');
  expect(screen.getByText('Available when uploading finishes (1 left).')).toBeVisible();
  const [progress, wake] = screen.getAllByRole('status');
  expect(progress).toHaveTextContent('Uploading 1 file');
  expect(wake).toHaveTextContent('Keep Vora open and your screen awake.');

  pending[0]!.resolve({ id: 7, ulid: ulidOf(7) });
  await waitFor(() => expect(submit).toBeEnabled());
  expect(screen.queryByRole('tooltip')).toBeNull();
  expect(screen.getByRole('status')).toHaveTextContent('1 of 1 uploaded');

  fireEvent.click(submit);
  await screen.findByText('Added 1 file to your profile');
  const body = jest.mocked(fetchWrapper.post).mock.calls.find(([url]) => url === '/api/uploads/commit')?.[1];
  expect(body).toMatchObject({
    destination: { kind: 'profile' }, media_ulids: [ulidOf(7)],
    character_id: null, audience: 'everyone', audience_user_ids: [], discoverable: true, interest_ids: [], announce: true,
  });
  expect(screen.getByRole('link', { name: 'View your profile' })).toHaveAttribute('href', '/me');
});

it('stops and discards only this batch after confirming', async () => {
  holdUploads();
  render(<Harness />);
  choose(photos('a.jpg'));
  await screen.findByRole('button', { name: /a\.jpg, (preparing|uploading)/ });
  const batch = firstBatch();

  fireEvent.click(screen.getByRole('button', { name: 'Stop uploading' }));
  const dialog = await screen.findByRole('alertdialog', { name: 'Stop uploading?' });
  expect(within(dialog).getByText(/1 file is still uploading and won’t finish/)).toBeVisible();
  fireEvent.click(within(dialog).getByRole('button', { name: 'Keep uploading' }));
  await waitFor(() => expect(screen.queryByRole('alertdialog')).toBeNull());
  expect(jest.mocked(uploadMediaFile).mock.calls[0]?.[0].signal.aborted).toBe(false);

  fireEvent.click(screen.getByRole('button', { name: 'Stop uploading' }));
  fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Stop and discard' }));
  await screen.findByText('Drop photos, videos or folders here');
  expect(jest.mocked(uploadMediaFile).mock.calls[0]?.[0].signal.aborted).toBe(true);
  expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/uploads/unsubmitted', { upload_batch: batch });
  expect(fetchWrapper.delete).toHaveBeenCalledTimes(1);
});

it('allows retry of stopped files if the discard request fails', async () => {
  const pending = holdUploads();
  jest.mocked(fetchWrapper.delete).mockRejectedValueOnce(new Error('Offline'));
  render(<Harness />);
  choose(photos('a.jpg'));
  await screen.findByRole('button', { name: /a\.jpg, (preparing|uploading)/ });
  fireEvent.click(screen.getByRole('button', { name: 'Stop uploading' }));
  const dialog = await screen.findByRole('alertdialog');
  fireEvent.click(within(dialog).getByRole('button', { name: 'Stop and discard' }));
  fireEvent.click(await within(dialog).findByRole('button', { name: 'Stay here' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Retry 1 failed' }));
  await waitFor(() => expect(pending).toHaveLength(2));
  pending[1]!.resolve({ id: 1, ulid: ulidOf(1) });
  await waitFor(() => expect(screen.getByRole('button', { name: 'Add 1 file to Family' })).toBeEnabled());
});

it('shows the duration from a newly selected video before Submit', async () => {
  jest.mocked(uploadMediaFile).mockImplementationOnce(async ({ onDuration }) => {
    onDuration?.(75000);
    return { id: 1, ulid: ulidOf(1) };
  });
  render(<Harness />);
  choose(photos('clip.mov'));
  expect(await screen.findByText('1:15')).toBeVisible();
});

it('asks before leaving: keep uploading, leave and keep private, or discard', async () => {
  render(<Harness />);
  choose(photos('a.jpg'));
  await screen.findByRole('button', { name: 'a.jpg, uploaded' });

  fireEvent.click(screen.getByRole('link', { name: /Back to Library/ }));
  const dialog = await screen.findByRole('alertdialog', { name: 'Leave this page?' });
  expect(within(dialog).getByText(/Keep it private in Your media to submit later, or discard it/)).toBeVisible();
  expect(within(dialog).getByRole('button', { name: 'Stay here' })).toBeVisible();
  expect(within(dialog).getByRole('button', { name: 'Discard and leave' })).toBeVisible();
  fireEvent.click(within(dialog).getByRole('button', { name: 'Leave and keep private' }));

  await waitFor(() => expect(openPage).toHaveBeenCalledWith('/library'));
  expect(fetchWrapper.delete).not.toHaveBeenCalled();
});

it('offers an earlier batch not submitted yet, and continues it at its stored destination', async () => {
  const onDestination = jest.fn();
  jest.mocked(fetchWrapper.get).mockImplementation(async (url: string) => url === '/api/uploads/batches'
    ? { data: [{ upload_batch: 'b1', destination: { kind: 'collection', ulid: 'fam', name: 'Family' }, updated_at: null, not_submitted_count: 2 }] }
    : {
      data: [
        { id: 3, ulid: ulidOf(3), type: 'photo', title: 'a', original_filename: 'a.jpg', upload_status: 'ready', thumbnail_url: null, video: null } as MediaItem,
        { id: 4, ulid: ulidOf(4), type: 'video', title: 'b', original_filename: 'b.mov', upload_status: 'ready', thumbnail_url: null, video: { status: 'processing', master_url: null }, video_duration_ms: 8000 } as MediaItem,
      ],
      meta: { current_page: 1, last_page: 1 },
    });
  render(<Harness initial={{ kind: 'library' }} onDestination={onDestination} />);

  const offer = await screen.findByRole('region', { name: 'Not submitted' });
  expect(within(offer).getByText('You have 2 uploaded files you haven’t submitted')).toBeVisible();
  expect(within(offer).getByText(/Meant for Family/)).toBeVisible();
  fireEvent.click(within(offer).getByRole('button', { name: 'Continue' }));

  await screen.findByRole('button', { name: 'a.jpg, uploaded' });
  expect(screen.getByRole('button', { name: 'b.mov, uploaded, processing' })).toBeVisible();
  expect(screen.getByText('0:08')).toBeVisible();
  expect(onDestination).toHaveBeenCalledWith({ kind: 'collection', ulid: 'fam' });
  expect(fetchWrapper.get).toHaveBeenCalledWith('/api/uploads/batches/b1?page=1');
  expect(screen.queryByRole('region', { name: 'Not submitted' })).toBeNull();

  // New files join the same batch, which Submit then shares.
  choose(photos('c.jpg'));
  await screen.findByRole('button', { name: 'c.jpg, uploaded' });
  expect(jest.mocked(uploadMediaFile).mock.calls[0]?.[0].destination).toEqual({ kind: 'private', uploadBatch: 'b1', destination: { kind: 'collection', ulid: 'fam' } });
  fireEvent.click(screen.getByRole('button', { name: 'Add 3 files to Family' }));
  await screen.findByText('Added 3 files to Family');
  const body = jest.mocked(fetchWrapper.post).mock.calls.find(([url]) => url === '/api/uploads/commit')?.[1];
  expect(body).toMatchObject({ upload_batch: 'b1', media_ulids: [ulidOf(3), ulidOf(4), ulidOf(1)] });
});

it('discards an earlier batch from the offer, and only that batch', async () => {
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [{ upload_batch: 'b1', destination: { kind: 'profile', ulid: null, name: null }, updated_at: null, not_submitted_count: 2 }] });
  render(<Harness />);
  const offer = await screen.findByRole('region', { name: 'Not submitted' });
  fireEvent.click(within(offer).getByRole('button', { name: 'Discard' }));
  fireEvent.click(within(await screen.findByRole('alertdialog')).getByRole('button', { name: 'Delete 2 uploads' }));
  await waitFor(() => expect(screen.queryByRole('region', { name: 'Not submitted' })).toBeNull());
  expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/uploads/unsubmitted', { upload_batch: 'b1' });
});

describe('on a phone', () => {
  beforeEach(() => {
    Object.defineProperty(window, 'matchMedia', {
      configurable: true,
      value: (query: string) => ({ matches: query.includes('max-width'), media: query, addEventListener: jest.fn(), removeEventListener: jest.fn() }),
    });
  });

  it('says it is waiting on the Submit button, and removes files in Select mode', async () => {
    const pending = holdUploads();
    render(<Harness />);
    expect(screen.getByRole('button', { name: 'Choose photos & videos' })).toBeVisible();
    choose(photos('a.jpg', 'b.jpg'));

    expect(await screen.findByRole('button', { name: 'Waiting for uploads…' })).toBeDisabled();
    expect(screen.getByText(/You can submit when uploading finishes \(2 left\)\./)).toBeVisible();
    const reminder = screen.getByText(/Keep Vora open until uploading finishes/);
    expect(reminder).toBeVisible();
    expect(reminder).toHaveTextContent('Switching apps may pause uploads. Check for files to retry or reselect when you return.');
    expect(screen.queryByRole('button', { name: /^Remove / })).toBeNull();

    await waitFor(() => expect(pending).toHaveLength(2));
    pending[0]!.resolve({ id: 1, ulid: ulidOf(1) });
    pending[1]!.resolve({ id: 2, ulid: ulidOf(2) });
    await screen.findByRole('button', { name: 'Add 2 files' });

    fireEvent.click(screen.getByRole('button', { name: 'Select' }));
    expect(screen.getByText('Tap files to remove')).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: 'Select a.jpg' }));
    expect(screen.getByRole('button', { name: 'Select a.jpg' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByText('1 file selected')).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: 'Remove' }));

    await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/uploads/unsubmitted', { upload_batch: firstBatch(), media_id: 1 }));
    expect(screen.queryByRole('button', { name: /^a\.jpg/ })).toBeNull();
    expect(screen.getByRole('button', { name: 'Add 1 file' })).toBeEnabled();
  });

  it('removes selected uploads in one request scoped to their batch', async () => {
    render(<Harness />);
    choose(photos('a.jpg', 'b.jpg', 'c.jpg'));
    await screen.findByRole('button', { name: 'Add 3 files' });
    fireEvent.click(screen.getByRole('button', { name: 'Select' }));
    for (const name of ['Select a.jpg', 'Select c.jpg']) fireEvent.click(screen.getByRole('button', { name }));
    fireEvent.click(screen.getByRole('button', { name: 'Remove' }));
    await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/uploads/unsubmitted', { upload_batch: firstBatch(), media_ids: [1, 3] }));
    expect(fetchWrapper.delete).toHaveBeenCalledTimes(1);
    expect(screen.getByRole('button', { name: 'Add 1 file' })).toBeEnabled();
  });

  it('opens a skipped file’s reason in a bottom sheet', async () => {
    render(<Harness />);
    choose([new File(['x'], 'IMG_2047.AAE', { type: 'application/octet-stream' })]);
    fireEvent.click(await screen.findByRole('button', { name: 'IMG_2047.AAE, skipped. Show why' }));
    const sheet = await screen.findByRole('dialog', { name: 'Not a photo or video' });
    expect(within(sheet).getByText('This is an edit file from Photos. Only photos and videos are uploaded.')).toBeVisible();
    fireEvent.click(within(sheet).getByRole('button', { name: 'OK' }));
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(uploadMediaFile).not.toHaveBeenCalled();
  });
});

describe('screen wake status', () => {
  const awake = 'Keeping screen awake';
  const notAwake = /^Keep Vora open and your screen awake\. Uploads may pause if you lock your (phone|device)\.$/;
  let release: jest.Mock;
  let grants: (() => void)[];

  /** A wake lock request that waits for the test; `granted` false refuses it. */
  function wakeLock(granted: boolean): void {
    grants = [];
    release = jest.fn(async () => undefined);
    Object.defineProperty(navigator, 'wakeLock', {
      configurable: true,
      value: {
        request: jest.fn(() => new Promise((resolve, reject) => {
          grants.push(() => granted ? resolve(Object.assign(new EventTarget(), { released: false, type: 'screen', release })) : reject(new DOMException('Denied', 'NotAllowedError')));
        })),
      },
    });
  }

  function phone(): void {
    Object.defineProperty(window, 'matchMedia', {
      configurable: true,
      value: (query: string) => ({ matches: query.includes('max-width'), media: query, addEventListener: jest.fn(), removeEventListener: jest.fn() }),
    });
  }

  afterEach(() => { delete (navigator as { wakeLock?: unknown }).wakeLock; });

  it('requests the lock before the phone picker opens and keeps it through iCloud preparation and upload', async () => {
    phone();
    wakeLock(true);
    const pending = holdUploads();
    render(<Harness />);
    const input = document.querySelector<HTMLInputElement>('input[type="file"]')!;
    const click = jest.spyOn(input, 'click').mockImplementation(() => undefined);
    fireEvent.click(screen.getByRole('button', { name: 'Choose photos & videos' }));
    expect(click).toHaveBeenCalledTimes(1);
    expect(jest.mocked(navigator.wakeLock.request).mock.invocationCallOrder[0]).toBeLessThan(click.mock.invocationCallOrder[0]!);
    expect(screen.getByText(/Waiting for your selection/)).toBeVisible();
    expect(uploadMediaFile).not.toHaveBeenCalled();
    await act(async () => { grants[0]!(); });
    expect(screen.getByText(awake)).toBeVisible();
    choose(photos('cloud.jpg'));
    await waitFor(() => expect(pending).toHaveLength(1));
    expect(screen.queryByText(/Waiting for your selection/)).toBeNull();
    expect(screen.getByText(awake)).toBeVisible();
    expect(release).not.toHaveBeenCalled();
    expect(grants).toHaveLength(1);

    // Cancel a second picker while the first transfer is still running.
    fireEvent.click(screen.getByRole('button', { name: 'Add more photos and videos' }));
    fireEvent(input, new Event('cancel'));
    expect(release).not.toHaveBeenCalled();
    pending[0]!.resolve({ id: 1, ulid: ulidOf(1) });
    await waitFor(() => expect(release).toHaveBeenCalledTimes(1));
    expect(uploadMediaFile).toHaveBeenCalledTimes(1);
  });

  it('warns about a denied lock before the first phone selection arrives and clears the warning on cancel', async () => {
    phone();
    wakeLock(false);
    render(<Harness />);
    fireEvent.click(screen.getByRole('button', { name: 'Choose photos & videos' }));
    await act(async () => { grants[0]!(); });
    expect(screen.getByText(notAwake)).toBeVisible();
    fireEvent(document.querySelector('input[type="file"]')!, new Event('cancel'));
    expect(screen.queryByText(notAwake)).toBeNull();
    expect(uploadMediaFile).not.toHaveBeenCalled();
  });

  it('releases a late grant after picker cancellation and can pick again', async () => {
    phone();
    wakeLock(true);
    render(<Harness />);
    const button = screen.getByRole('button', { name: 'Choose photos & videos' });
    expect(screen.getByText(/iCloud.*few/i)).toBeVisible();
    fireEvent.click(button);
    fireEvent(document.querySelector('input[type="file"]')!, new Event('cancel'));
    await act(async () => { grants[0]!(); });
    expect(release).toHaveBeenCalledTimes(1);
    expect(screen.queryByText(/Waiting for your selection/)).toBeNull();
    fireEvent.click(button);
    await act(async () => { grants[1]!(); });
    choose([]);
    expect(release).toHaveBeenCalledTimes(2);
    expect(uploadMediaFile).not.toHaveBeenCalled();
  });

  it('bounds a silent picker but still accepts a late selection even if the new request is denied', async () => {
    jest.useFakeTimers();
    try {
      phone();
      wakeLock(true);
      const pending = holdUploads();
      render(<Harness />);
      fireEvent.click(screen.getByRole('button', { name: 'Choose photos & videos' }));
      await act(async () => { grants[0]!(); });
      act(() => jest.advanceTimersByTime(61_000));
      expect(release).not.toHaveBeenCalled();
      act(() => jest.advanceTimersByTime(10 * 60_000));
      expect(release).toHaveBeenCalledTimes(1);
      expect(screen.queryByText(/Waiting for your selection/)).toBeNull();

      wakeLock(false);
      choose(photos('slow.jpg'));
      await waitFor(() => expect(pending).toHaveLength(1));
      await act(async () => { grants[0]!(); });
      expect(screen.getByText(notAwake)).toBeVisible();
    } finally {
      jest.useRealTimers();
    }
  });

  it.each([['desktop', false], ['phone', true]])('says the screen stays awake beside progress on a %s, and releases it when uploads finish', async (_layout, compact) => {
    if (compact) phone();
    wakeLock(true);
    const pending = holdUploads();
    render(<Harness />);
    choose(photos('a.jpg'));
    await waitFor(() => expect(pending).toHaveLength(1));

    // Nothing, not a failure, while the browser decides.
    expect(screen.queryByText(notAwake)).toBeNull();
    await act(async () => { grants[0]!(); });
    const status = screen.getByText(awake);
    expect(status).toBeVisible();
    expect(status).toHaveAttribute('role', 'status');
    expect(status.closest('[aria-label="Upload controls"]')).not.toBeNull();
    expect(status.querySelector('svg')).toHaveAttribute('aria-hidden', 'true');
    expect(screen.getByRole('button', { name: compact ? 'Stop' : 'Stop uploading' })).toBeEnabled();

    pending[0]!.resolve({ id: 1, ulid: ulidOf(1) });
    const submit = await screen.findByRole('button', { name: compact ? 'Add 1 file' : 'Add 1 file to Family' });
    await waitFor(() => expect(submit).toBeEnabled());
    expect(release).toHaveBeenCalledTimes(1);
    expect(screen.queryByText(awake)).toBeNull();
  });

  it.each([['desktop', false, 'device'], ['phone', true, 'phone']])('explains a refused lock on a %s without a dialog or toast', async (_layout, compact, device) => {
    if (compact) phone();
    wakeLock(false);
    const pending = holdUploads();
    render(<Harness />);
    choose(photos('a.jpg'));
    await waitFor(() => expect(pending).toHaveLength(1));
    await act(async () => { grants[0]!(); });

    const status = screen.getByText(`Keep Vora open and your screen awake. Uploads may pause if you lock your ${device}.`);
    expect(status).toHaveAttribute('role', 'status');
    expect(status.closest('[aria-label="Upload controls"]')).not.toBeNull();
    expect(screen.queryByRole('dialog')).toBeNull();
    expect(screen.queryByText(awake)).toBeNull();
    if (compact) expect(screen.getByRole('button', { name: 'Add more photos and videos' })).toBeEnabled();
    else expect(screen.getByRole('button', { name: 'Add files' })).toBeEnabled();
  });

  it('explains the missing API on a phone and requests nothing once uploads finish', async () => {
    phone();
    const pending = holdUploads();
    render(<Harness />);
    expect(screen.queryByText(notAwake)).toBeNull();
    choose(photos('a.jpg'));
    expect(await screen.findByText(notAwake)).toBeVisible();
    await waitFor(() => expect(pending).toHaveLength(1));
    pending[0]!.resolve({ id: 1, ulid: ulidOf(1) });
    await waitFor(() => expect(screen.getByRole('button', { name: 'Add 1 file' })).toBeEnabled());
    expect(screen.queryByText(notAwake)).toBeNull();
  });

  it('keeps the screen awake while Submit confirms files, and lets go afterwards', async () => {
    wakeLock(true);
    let confirm: (value: unknown) => void = () => undefined;
    jest.mocked(fetchWrapper.post).mockImplementation((_url: string, body: { media_ulids: string[] }) => new Promise((resolve) => {
      confirm = () => resolve({ success: true, data: { results: body.media_ulids.map((ulid) => ({ ulid, status: 'submitted' })) } });
    }));
    render(<Harness />);
    choose(photos('a.jpg'));
    await waitFor(() => expect(grants).toHaveLength(1));
    await act(async () => { grants[0]!(); });
    const submit = await screen.findByRole('button', { name: 'Add 1 file to Family' });
    await waitFor(() => expect(submit).toBeEnabled());
    expect(release).toHaveBeenCalledTimes(1);

    fireEvent.click(submit);
    await waitFor(() => expect(grants).toHaveLength(2));
    await act(async () => { grants[1]!(); });
    expect(screen.getByText(awake)).toBeVisible();
    await act(async () => { confirm(undefined); });
    await screen.findByRole('link', { name: 'View Family' });
    expect(release).toHaveBeenCalledTimes(2);
    expect(screen.queryByText(awake)).toBeNull();
  });
});

it('switches events mid-flight, keeps completed drafts and excludes copies already in the new event', async () => {
  const pending = holdUploads();
  jest.mocked(postUpload).mockResolvedValue({ already_in_event: [ulidOf(1)] });
  render(<Harness initial={{ kind: 'event', ulid: 'first' }} />);
  choose(photos('first.jpg', 'second.jpg'));
  await waitFor(() => expect(pending).toHaveLength(2));
  pending[0]!.resolve({ id: 1, ulid: ulidOf(1) });
  await screen.findByRole('button', { name: 'first.jpg, uploaded' });
  const picker = screen.getByLabelText('Upload to');
  expect(screen.queryByRole('option', { name: 'Your profile' })).toBeNull();
  fireEvent.change(picker, { target: { value: 'event:second' } });
  pending[1]!.resolve({ id: 2, ulid: ulidOf(2) });
  expect(await screen.findByText(/1 already in Second · 1 to add/)).toBeVisible();
  expect(fetchWrapper.patch).toHaveBeenCalledWith('/api/uploads/batches/' + firstBatch() + '/destination', { destination: { kind: 'event', ulid: 'second' } });
  expect(postUpload).toHaveBeenCalledWith('/api/uploads/duplicates', {
    destination: { kind: 'event', ulid: 'second' }, draft_ulids: [ulidOf(1), ulidOf(2)],
  }, expect.any(AbortSignal), 15000);
  fireEvent.click(screen.getByRole('button', { name: 'first.jpg, skipped. Show why' }));
  expect(screen.getByText('Already in Second')).toBeVisible();
  fireEvent.change(picker, { target: { value: 'event:first' } });
  expect(screen.getByRole('button', { name: 'Add 2 files to First' })).toBeEnabled();
  fireEvent.change(picker, { target: { value: 'event:second' } });
  await waitFor(() => expect(screen.getByRole('button', { name: 'Add 1 file to Second' })).toBeEnabled());
  expect(fetchWrapper.post).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Add 1 file to Second' }));
  await screen.findByText('Added 1 file to Second');
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/uploads/commit', expect.objectContaining({
    destination: { kind: 'event', ulid: 'second' }, media_ulids: [ulidOf(2)],
  }));
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
  expect(fetchWrapper.delete).not.toHaveBeenCalled();
});

it('rechecks a skipped photo for a different event without re-uploading the rest', async () => {
  const hash = hashOf('old.jpg');
  jest.mocked(findPrivateUploadDuplicates).mockResolvedValueOnce({
    duplicates: new Set([hash]),
    matches: new Map([[hash, [{ ulid: ulidOf(55), where: 'event', reusable: true }]]]),
  });
  jest.mocked(postUpload).mockResolvedValue({ already_in_event: [] });
  render(<Harness initial={{ kind: 'event', ulid: 'first' }} />);
  choose(photos('old.jpg', 'new.jpg'));
  await screen.findByText('1 already in First · 1 to add.');
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);
  fireEvent.change(screen.getByLabelText('Upload to'), { target: { value: 'event:second' } });
  await waitFor(() => expect(screen.getByRole('button', { name: 'Add 2 files to Second' })).toBeEnabled());
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
  expect(jest.mocked(uploadMediaFile).mock.calls.map(([arg]) => arg.file.name)).toEqual(['new.jpg', 'old.jpg']);
});

it('checks a 600 photo folder of duplicates in bounded rounds even when the network queue is idle', async () => {
  jest.mocked(findPrivateUploadDuplicates).mockImplementation(async ({ hashes }) => ({
    duplicates: new Set(hashes),
    matches: new Map(hashes.map((hash) => [hash, [{ ulid: hash, where: 'event', reusable: true }]])),
  }));
  render(<Harness initial={{ kind: 'event', ulid: 'first' }} />);
  choose(photos(...Array.from({ length: 600 }, (_, i) => `photo-${i}.jpg`)));
  expect(await screen.findByText(/600 already in First · 0 to add/)).toBeVisible();
  expect(findPrivateUploadDuplicates).toHaveBeenCalledTimes(9);
  expect(uploadMediaFile).not.toHaveBeenCalled();
  expect(fetchWrapper.post).not.toHaveBeenCalled();
});

it('recovers only the private remainder after a lost chunk response, with an explicit Submit', async () => {
  const batch = { upload_batch: crypto.randomUUID(), destination: { kind: 'collection', ulid: 'fam', name: 'Family' },
    not_submitted_count: 2, pending_count: 1, submitted_count: 500 };
  const rows = [
    { id: 501, ulid: ulidOf(501), type: 'photo', original_filename: 'draft.jpg', upload_status: 'ready' },
    { id: 502, ulid: ulidOf(502), type: 'video', original_filename: 'unfinished.mov', upload_status: 'pending' },
  ];
  jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/uploads/batches'
    ? { data: [batch] } : { data: rows, batch, meta: { last_page: 1, total: 2 } });
  render(<Harness />);
  expect(await screen.findByText('500 already submitted · 1 uploaded privately · 1 unfinished')).toBeVisible();
  fireEvent.click(screen.getByRole('button', { name: 'Continue' }));
  expect(await screen.findByText(/500 files already submitted/)).toBeVisible();
  fireEvent.click(screen.getByText('1 unfinished transfer'));
  expect(screen.getByText('unfinished.mov')).toBeVisible();
  expect(fetchWrapper.post).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Add 1 file to Family' }));
  await screen.findByText('Added 1 file to Family');
  expect(fetchWrapper.post).toHaveBeenCalledTimes(1);
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/uploads/commit', expect.objectContaining({
    media_ulids: [ulidOf(501)], upload_batch: batch.upload_batch,
  }));
});

it('checks the original batch after a lost final response instead of submitting twice', async () => {
  jest.mocked(fetchWrapper.post).mockRejectedValueOnce(new Error('Lost response'));
  const first = render(<Harness />);
  choose(photos('private.jpg'));
  const submit = await screen.findByRole('button', { name: 'Add 1 file to Family' });
  await waitFor(() => expect(submit).toBeEnabled());
  fireEvent.click(submit);
  await screen.findByText(/Some files may already be shared/);
  const batch = firstBatch();
  first.unmount();
  jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/uploads/batches'
    ? { data: [] } : { data: [], batch: { submitted_count: 1, not_submitted_count: 0 }, meta: { last_page: 1, total: 0 } });
  render(<Harness />);
  expect(await screen.findByText(/1 file already submitted/)).toBeVisible();
  expect(fetchWrapper.get).toHaveBeenCalledWith('/api/uploads/batches/' + batch + '?page=1');
  expect(fetchWrapper.post).toHaveBeenCalledTimes(1);
  expect(localStorage.getItem('vora:uploads:7')).toBeNull();
});

it('accounts for files that never reached reserve and never stores their names', async () => {
  const pending = holdUploads();
  const first = render(<Harness />);
  choose(photos('private.jpg', 'travel.jpg', 'home.jpg'));
  await waitFor(() => expect(pending).toHaveLength(2));
  const saved = localStorage.getItem('vora:uploads:7')!;
  expect(JSON.parse(saved)).toMatchObject({ selected: 3, batch: firstBatch() });
  expect(saved).not.toContain('.jpg');
  first.unmount();
  render(<Harness />);
  expect(await screen.findByRole('button', { name: 'Reselect files' })).toBeEnabled();
  expect(screen.getByText(/up to 3/)).toBeVisible();
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
});

it('refuses to restore a partial list when another tab submits between pages', async () => {
  const batch = { upload_batch: crypto.randomUUID(), destination: { kind: 'collection', ulid: 'fam', name: 'Family' },
    not_submitted_count: 101, pending_count: 0, submitted_count: 0 };
  jest.mocked(fetchWrapper.get).mockResolvedValueOnce({ data: [batch] })
    .mockResolvedValueOnce({ data: [{ id: 1 }], batch, meta: { last_page: 2, total: 101 } })
    .mockResolvedValueOnce({ data: [], batch, meta: { last_page: 1, total: 1 } });
  render(<Harness />);
  fireEvent.click(await screen.findByRole('button', { name: 'Continue' }));
  await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledTimes(3));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Continue' })).toBeEnabled());
  expect(fetchWrapper.post).not.toHaveBeenCalled();
});

it('does not ask for files again after the owner discarded a completed transfer elsewhere', async () => {
  const first = render(<Harness />);
  choose(photos('removed.jpg'));
  await screen.findByRole('button', { name: 'removed.jpg, uploaded' });
  first.unmount();
  jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/uploads/batches'
    ? { data: [] } : { data: [], batch: { submitted_count: 0, not_submitted_count: 0 }, meta: { last_page: 1, total: 0 } });
  render(<Harness />);
  await waitFor(() => expect(localStorage.getItem('vora:uploads:7')).toBeNull());
  expect(screen.queryByRole('button', { name: 'Reselect files' })).toBeNull();
  expect(screen.queryByRole('region', { name: 'Not submitted' })).toBeNull();
});

it('defaults a recovered profile batch to Only me until the owner chooses a new audience', async () => {
  const batch = { upload_batch: crypto.randomUUID(), destination: { kind: 'profile', ulid: null, name: null },
    not_submitted_count: 1, pending_count: 0, submitted_count: 100 };
  jest.mocked(fetchWrapper.get).mockImplementation(async (url) => url === '/api/uploads/batches'
    ? { data: [batch] } : { data: [{ id: 101, ulid: ulidOf(101), type: 'photo', original_filename: 'draft.jpg', upload_status: 'ready' }],
      batch, meta: { last_page: 1, total: 1 } });
  render(<Harness />);
  fireEvent.click(await screen.findByRole('button', { name: 'Continue' }));
  await screen.findByText(/Review your posting identity/);
  expect(fetchWrapper.post).not.toHaveBeenCalled();
  fireEvent.click(screen.getByRole('button', { name: 'Post 1 file' }));
  await screen.findByText('Added 1 file to your profile');
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/uploads/commit', expect.objectContaining({
    audience: 'specific', audience_user_ids: [], announce: false, discoverable: false,
  }));
});
