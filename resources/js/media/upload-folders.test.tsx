import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { takeSharedFiles } from '@/events/sharedFiles';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { uploadMediaFile } from '@/media/uploadMediaFile';

import { MediaUploadPage } from './upload-page';

jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));
jest.mock('@/events/sharedFiles', () => ({ takeSharedFiles: jest.fn() }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(async () => ({})), delete: jest.fn() } }));
jest.mock('@/media/imageProcessing', () => ({
  // The same name and size stand in for the same bytes.
  computeFileHash: jest.fn(async (file: File) => Array.from(`${file.name}:${file.size}`, (c) => c.charCodeAt(0).toString(16)).join('').padEnd(64, '0').slice(0, 64)),
}));
jest.mock('@/media/uploadRequest', () => ({ ...jest.requireActual('@/media/uploadRequest'), findPrivateUploadDuplicates: jest.fn(async () => null), postUpload: jest.fn(async () => ({ already_in_event: [] })) }));
jest.mock('@/media/uploadMediaFile', () => ({ ...jest.requireActual('@/media/uploadMediaFile'), uploadMediaFile: jest.fn() }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));

const library = { upload: {
  destination: { kind: 'collection', ulid: 'abc' }, profile: null, events: null, event_uploads_require_review: true,
  collections: [{ ulid: 'abc', name: 'Family', shared: true }],
} };
const events = { upload: {
  destination: { kind: 'event', ulid: 'party' }, profile: null, event_uploads_require_review: true, collections: null,
  events: [{ ulid: 'party', name: 'Party', visibility: 'specific' }],
} };

function directory(name: string, ...batches: unknown[][]) {
  return { name, isDirectory: true, createReader: () => ({
    readEntries: (accept: (entries: unknown[]) => void) => accept(batches.shift() ?? []),
  }) };
}

function entry(name: string, type = 'image/jpeg') {
  // A FileSystemFileEntry: both flags are always present, which tells it from a File.
  return { name, isFile: true, isDirectory: false, file: (accept: (file: File) => void) => accept(new File(['photo'], name, { type })) };
}

function drop(...roots: unknown[]) {
  const items = roots.map((root) => ({ kind: 'file', webkitGetAsEntry: () => root }));
  fireEvent.drop(screen.getByRole('region', { name: 'Files' }), { dataTransfer: { items, files: [] } });
}

let nextMedia = 1;

beforeEach(() => {
  jest.clearAllMocks();
  nextMedia = 1;
  jest.mocked(readInitialData).mockReturnValue(library);
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [] });
  jest.mocked(fetchWrapper.delete).mockResolvedValue({ success: true });
  jest.mocked(uploadMediaFile).mockImplementation(async () => {
    const id = nextMedia++;
    return { id, ulid: `01HZ${String(id).padStart(22, '0')}` };
  });
  window.history.replaceState({}, '', '/upload?collection=abc&from=%2Flibrary%3Fcollection%3Dabc');
});

it('uploads dropped folders at once into the chosen collection, sending basenames with folder paths apart, and skips the same file twice', async () => {
  render(<MediaUploadPage />);
  expect(screen.getByRole('heading', { name: 'Upload to Family' })).toBeVisible();
  expect(screen.getByRole('link', { name: /Back to Library/ })).toHaveAttribute('href', '/library?collection=abc');
  expect(screen.getByText(/This collection is shared/)).toBeVisible();
  expect(screen.queryByLabelText('Who can see this?')).toBeNull();

  drop(directory('Trip', [entry('one.jpg'), entry('notes.txt', 'text/plain')], [
    directory('Day 2', [directory('Photos', [entry('one.jpg')])]),
    { name: 'broken', isFile: true, file: (_accept: unknown, fail: () => void) => fail() },
  ]), entry('loose.jpg'), directory('More', [entry('clip.MOV', '')]));

  const list = await screen.findByRole('list', { name: 'Files in this upload' });
  expect(screen.getByText(/Skipped 1 .*Could not read 1/)).toBeVisible();
  await within(list).findByRole('button', { name: 'Trip/Day 2/Photos/one.jpg, skipped. Show why' });
  await waitFor(() => expect(within(list).getAllByRole('button', { name: /, uploaded$|, uploaded, processing$/ })).toHaveLength(3));

  const calls = jest.mocked(uploadMediaFile).mock.calls.map(([item]) => item);
  expect(calls.map(({ file }) => file.name)).toEqual(['one.jpg', 'loose.jpg', 'clip.MOV']);
  expect(calls[2]?.file.type).toBe('video/quicktime');
  // The folder path goes only to source_path, for files that came from a folder.
  expect(calls.map(({ sourcePath }) => sourcePath)).toEqual(['Trip/one.jpg', null, 'More/clip.MOV']);
  expect(calls.map(({ title }) => title)).toEqual(['one', 'loose', 'clip']);
  const first = calls[0]!.destination;
  const batch = first.kind === 'private' ? first.uploadBatch : '';
  expect(batch).toMatch(/^[0-9a-f-]{36}$/);
  for (const item of calls) expect(item.destination).toEqual({ kind: 'private', uploadBatch: batch, destination: { kind: 'collection', ulid: 'abc' } });

  // Why the repeat was skipped.
  fireEvent.click(within(list).getByRole('button', { name: 'Trip/Day 2/Photos/one.jpg, skipped. Show why' }));
  expect(screen.getByText('Already in this upload')).toBeVisible();
  expect(screen.getByText('You added this photo twice, so it is uploaded once.')).toBeVisible();

  // Removing an uploaded file deletes it from this batch, only while it is not submitted.
  fireEvent.click(screen.getByRole('button', { name: 'Remove Trip/one.jpg from this upload' }));
  await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/uploads/unsubmitted', { upload_batch: batch, media_id: 1 }));
  expect(within(list).queryByRole('button', { name: /^Trip\/one\.jpg/ })).toBeNull();
  expect(takeSharedFiles).not.toHaveBeenCalled();
});

it('shows an empty folder notice and accepts ordinary drops without directory APIs', async () => {
  render(<MediaUploadPage />);
  fireEvent.drop(screen.getByRole('region', { name: 'Files' }), {
    dataTransfer: { files: [new File(['photo'], 'a.png', { type: 'image/png' })] },
  });
  await screen.findByRole('button', { name: 'a.png, uploaded' });
  drop(directory('empty', [entry('._a.jpg')]));
  expect(await screen.findByText(/No supported photos or videos/)).toBeVisible();
  expect(screen.getByText('1 file')).toBeVisible();
});

it('uploads shared files once on the event page, keeping the selected event and leaving out profile controls', async () => {
  jest.mocked(readInitialData).mockReturnValue({ ...events, instance: { modules: { chat: false } } });
  jest.mocked(takeSharedFiles).mockResolvedValue([new File(['photo'], 'shared.jpg', { type: 'image/jpeg' })]);
  window.history.replaceState({}, '', '/upload?shared=1&event=party');
  render(<MediaUploadPage />);
  expect(await screen.findByRole('button', { name: 'shared.jpg, uploaded' })).toBeVisible();
  expect(window.location.search).toBe('?event=party');
  expect(screen.queryByRole('dialog')).toBeNull();
  // The only destination there is needs no picker; the event is still named.
  expect(screen.queryByLabelText('Upload to')).toBeNull();
  expect(screen.getByText('Selected attendees of Party, after review. Event access decides this.')).toBeVisible();
  expect(screen.queryByLabelText('Who can see this?')).toBeNull();
  expect(uploadMediaFile).toHaveBeenCalledWith(expect.objectContaining({ destination: expect.objectContaining({ destination: { kind: 'event', ulid: 'party' } }) }));
  expect(screen.getByRole('button', { name: 'Add 1 file to Party' })).toBeEnabled();
  expect(takeSharedFiles).toHaveBeenCalledTimes(1);
});

it('uploads privately before an Event is chosen and saves the late choice without reuploading', async () => {
  jest.mocked(readInitialData).mockReturnValue({ upload: { ...events.upload, destination: { kind: 'event', ulid: null } } });
  jest.mocked(takeSharedFiles).mockResolvedValue([new File(['photo'], 'shared.jpg', { type: 'image/jpeg' })]);
  // Where public/sw.js opens the page after a share.
  window.history.replaceState({}, '', '/upload?to=event&shared=1');
  render(<MediaUploadPage />);
  const normalUpload = await screen.findByText('Continue to upload');
  expect(uploadMediaFile).not.toHaveBeenCalled();
  fireEvent.click(normalUpload);
  expect(await screen.findByRole('button', { name: 'shared.jpg, uploaded' })).toBeVisible();
  expect(window.location.search).toBe('?to=event');
  expect(screen.getByLabelText('Upload to')).toHaveValue('');
  expect(screen.getByText(/Choose an event. Your files stay private/)).toBeVisible();
  expect(uploadMediaFile).toHaveBeenCalledWith(expect.objectContaining({ destination: expect.objectContaining({ kind: 'private', destination: null }) }));
  expect(screen.getByLabelText('Upload to')).toBeEnabled();
  expect(fetchWrapper.post).not.toHaveBeenCalled();

  fireEvent.change(screen.getByLabelText('Upload to'), { target: { value: 'event:party' } });
  expect(window.location.search).toBe('?event=party');
  expect(await screen.findByRole('button', { name: 'shared.jpg, uploaded' })).toBeVisible();
  expect(uploadMediaFile).toHaveBeenCalledTimes(1);
  await waitFor(() => expect(fetchWrapper.patch).toHaveBeenCalledWith(expect.stringMatching(/\/destination$/), { destination: { kind: 'event', ulid: 'party' } }));
  expect(screen.getByRole('button', { name: 'Add 1 file to Party' })).toBeEnabled();
  expect(takeSharedFiles).toHaveBeenCalledTimes(1);
});

it('keeps the event picker beside phone upload progress until the owner chooses, then requires Add', async () => {
  Object.defineProperty(window, 'matchMedia', {
    configurable: true,
    value: (query: string) => ({ matches: query.includes('max-width'), media: query, addEventListener: jest.fn(), removeEventListener: jest.fn() }),
  });
  try {
    jest.mocked(readInitialData).mockReturnValue({ upload: { ...events.upload, destination: { kind: 'event', ulid: null } } });
    window.history.replaceState({}, '', '/upload?to=event');
    render(<MediaUploadPage />);
    expect(screen.getByText(/Upload now and choose an event later/)).toBeVisible();
    fireEvent.change(document.querySelector('input[type="file"]')!, { target: { files: [new File(['photo'], 'late.jpg', { type: 'image/jpeg' })] } });
    await screen.findByRole('button', { name: 'late.jpg, uploaded' });
    const picker = screen.getByLabelText('Upload to');
    const controls = within(screen.getByRole('region', { name: 'Upload controls' }));
    expect(controls.getByLabelText('Upload to')).toBe(picker);
    expect(controls.getByRole('status')).toHaveTextContent('1 of 1 uploaded');
    expect(screen.queryByRole('button', { name: 'Add 1 file' })).toBeNull();
    fireEvent.change(picker, { target: { value: 'event:party' } });
    expect(screen.getByText('Selected attendees of Party')).toBeVisible();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Add 1 file' })).toBeEnabled());
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    expect(uploadMediaFile).toHaveBeenCalledTimes(1);
  } finally {
    Reflect.deleteProperty(window, 'matchMedia');
  }
});

it('explains how to get access if no event is available while allowing private uploads', async () => {
  jest.mocked(readInitialData).mockReturnValue({ upload: { ...events.upload, events: [], destination: { kind: 'event', ulid: null } } });
  window.history.replaceState({}, '', '/upload?to=event');
  render(<MediaUploadPage />);
  expect(screen.getByText(/You can upload privately now/)).toBeVisible();
  expect(screen.getByLabelText('Upload to')).toBeDisabled();
  drop(directory('Trip', [entry('private.jpg')]));
  await screen.findByRole('button', { name: 'Trip/private.jpg, uploaded' });
  expect(screen.getByText(/No events are available. Ask an organizer for access/)).toBeVisible();
  expect(fetchWrapper.post).not.toHaveBeenCalled();
});
