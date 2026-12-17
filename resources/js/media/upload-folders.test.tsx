import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { takeSharedFiles } from '@/events/sharedFiles';
import { readInitialData } from '@/initialData';
import { uploadMediaFile } from '@/media/uploadMediaFile';

import { MediaUploadPage } from './upload-page';

jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));
jest.mock('@/events/sharedFiles', () => ({ takeSharedFiles: jest.fn() }));
jest.mock('@/media/uploadMediaFile', () => ({ uploadMediaFile: jest.fn() }));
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
  return { name, isFile: true, file: (accept: (file: File) => void) => accept(new File(['photo'], name, { type })) };
}

function drop(...roots: unknown[]) {
  const items = roots.map((root) => ({ kind: 'file', webkitGetAsEntry: () => root }));
  fireEvent.drop(screen.getByRole('button', { name: /Browse files|Add more files/ }), { dataTransfer: { items, files: [] } });
}

beforeEach(() => {
  jest.clearAllMocks();
  jest.mocked(readInitialData).mockReturnValue(library);
  window.history.replaceState({}, '', '/upload?collection=abc&from=%2Flibrary%3Fcollection%3Dabc');
});

it('queues mixed roots and all directory batches with local paths and sends only basenames to the chosen collection', async () => {
  render(<MediaUploadPage />);
  expect(screen.getByRole('heading', { name: 'Upload to Family' })).toBeVisible();
  expect(screen.getByRole('link', { name: /Back to Library/ })).toHaveAttribute('href', '/library?collection=abc');
  expect(screen.getByText(/This collection is shared/)).toBeVisible();
  expect(screen.queryByLabelText('Who can see this?')).toBeNull();

  drop(directory('Trip', [entry('one.jpg'), entry('notes.txt', 'text/plain')], [
    directory('Day 2', [directory('Photos', [entry('one.jpg')])]),
    { name: 'broken', isFile: true, file: (_accept: unknown, fail: () => void) => fail() },
  ]), entry('loose.jpg'), directory('More', [entry('clip.MOV', '')]));
  expect(await screen.findByText('0 of 4 uploaded')).toBeVisible();
  expect(screen.getByText(/Skipped 1 .*Could not read 1/)).toBeVisible();
  expect(screen.getByLabelText('Title for Trip/Day 2/Photos/one.jpg')).toHaveValue('one');
  fireEvent.click(screen.getByRole('button', { name: 'Remove Trip/one.jpg' }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Upload' })).toBeEnabled());
  fireEvent.click(screen.getByRole('button', { name: 'Upload' }));
  await screen.findByText('3 of 3 uploaded');
  const calls = jest.mocked(uploadMediaFile).mock.calls.map(([item]) => item);
  expect(calls.map(({ file }) => file.name)).toEqual(['one.jpg', 'loose.jpg', 'clip.MOV']);
  expect(calls[2]?.file.type).toBe('video/quicktime');
  for (const item of calls) expect(item.destination).toEqual({ kind: 'library', collectionUlid: 'abc' });
  expect(takeSharedFiles).not.toHaveBeenCalled();
});

it('leaves the queue alone on an empty folder and accepts ordinary drops without directory APIs', async () => {
  render(<MediaUploadPage />);
  fireEvent.drop(screen.getByRole('button', { name: /Browse files/ }), {
    dataTransfer: { files: [new File(['photo'], 'a.png', { type: 'image/png' })] },
  });
  drop(directory('empty', [entry('._a.jpg')]));
  expect(await screen.findByText(/No supported photos or videos/)).toBeVisible();
  expect(screen.getByText('0 of 1 uploaded')).toBeVisible();
});

it('queues shared files once on the event page, keeps the selected event and excludes profile controls', async () => {
  jest.mocked(readInitialData).mockReturnValue(events);
  jest.mocked(takeSharedFiles).mockResolvedValue([new File(['photo'], 'shared.jpg', { type: 'image/jpeg' })]);
  window.history.replaceState({}, '', '/upload?shared=1&event=party');
  render(<MediaUploadPage />);
  expect(await screen.findByText('0 of 1 uploaded')).toBeVisible();
  expect(window.location.search).toBe('?event=party');
  expect(screen.queryByRole('dialog')).toBeNull();
  // The only destination there is needs no picker; the event is still named.
  expect(screen.queryByLabelText('Upload to')).toBeNull();
  expect(screen.getByText('Party: Only selected attendees can view uploads.')).toBeVisible();
  expect(screen.queryByLabelText('Who can see this?')).toBeNull();
  await waitFor(() => expect(screen.getByRole('button', { name: 'Upload' })).toBeEnabled());
  fireEvent.click(screen.getByRole('button', { name: 'Upload' }));
  await waitFor(() => expect(uploadMediaFile).toHaveBeenCalledWith(expect.objectContaining({ destination: { kind: 'event', ulid: 'party' } })));
  expect(takeSharedFiles).toHaveBeenCalledTimes(1);
});

it('queues files shared to the app on Events and waits for an event before uploading', async () => {
  jest.mocked(readInitialData).mockReturnValue({ upload: { ...events.upload, destination: { kind: 'event', ulid: null } } });
  jest.mocked(takeSharedFiles).mockResolvedValue([new File(['photo'], 'shared.jpg', { type: 'image/jpeg' })]);
  // Where public/sw.js opens the page after a share.
  window.history.replaceState({}, '', '/upload?to=event&shared=1');
  render(<MediaUploadPage />);
  expect(await screen.findByText('0 of 1 uploaded')).toBeVisible();
  expect(window.location.search).toBe('?to=event');
  expect(screen.getByLabelText('Upload to')).toHaveValue('');
  expect(screen.getByRole('button', { name: 'Upload' })).toBeDisabled();
  fireEvent.change(screen.getByLabelText('Upload to'), { target: { value: 'event:party' } });
  expect(window.location.search).toBe('?event=party');
  await waitFor(() => expect(screen.getByRole('button', { name: 'Upload' })).toBeEnabled());
  expect(takeSharedFiles).toHaveBeenCalledTimes(1);
});
