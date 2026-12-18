import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';

import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import { type MediaUploadDestination, OUTSIDE_CAPTURE_WINDOW, type UploadEventOption } from '@/media/uploadDestination';
import { UploadGrid } from '@/media/UploadGrid';
import { UploadAttemptError, uploadMediaFile } from '@/media/uploadMediaFile';
import { findPrivateUploadDuplicates, postUpload } from '@/media/uploadRequest';

jest.mock('@/initialData', () => ({ readInitialData: () => ({ upload: { ownerId: 7 }, navbar: { activeIdentityId: null, identities: [] } }) }));
jest.mock('@/restrictions', () => ({ activeRestriction: () => null }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(async () => ({})), delete: jest.fn() } }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));
jest.mock('@/media/imageProcessing', () => ({
  computeFileHash: jest.fn(async (file: File) => Array.from(file.name, (c) => c.charCodeAt(0).toString(16)).join('').padEnd(64, '0').slice(0, 64)),
}));
jest.mock('@/media/uploadRequest', () => ({ ...jest.requireActual('@/media/uploadRequest'), findPrivateUploadDuplicates: jest.fn(), postUpload: jest.fn() }));
jest.mock('@/media/uploadMediaFile', () => ({ ...jest.requireActual('@/media/uploadMediaFile'), uploadMediaFile: jest.fn() }));

const ulidOf = (id: number): string => `01HZ${String(id).padStart(22, '0')}`;
const TAKEN = 'Taken Nov 20, 2026, outside this Event (Dec 5–6, 2026, with 3 hours either side).';
const events: UploadEventOption[] = [
  { ulid: 'first', name: 'First', visibility: 'everyone',
    capture_window: { from: '2026-12-05T14:00:00+00:00', to: '2026-12-07T10:00:00+00:00', hours: 3, description: 'Dec 5–6, 2026, with 3 hours either side' } },
  { ulid: 'second', name: 'Second', visibility: 'everyone', capture_window: null },
];

function Harness({ initial }: { initial: MediaUploadDestination }) {
  const [destination, setDestination] = useState<MediaUploadDestination>(initial);
  return <UploadGrid destination={destination} onDestinationChange={setDestination}
    profile={{ characters: [], last_interest_ids: [] }} events={events} eventUploadsRequireReview collections={null}
    library={libraryTerms()} heading="Upload" back={{ href: '/events', label: 'Events' }} />;
}

function choose(...names: string[]): void {
  const input = document.querySelector<HTMLInputElement>('input[type="file"]:not([hidden])');
  fireEvent.change(input!, { target: { files: names.map((name) => new File(['x'], name, { type: 'image/jpeg' })) } });
}

beforeEach(() => {
  jest.clearAllMocks();
  localStorage.clear();
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [] });
  jest.mocked(fetchWrapper.post).mockImplementation(async (_url: string, body: { media_ulids: string[] }) => ({
    success: true, data: { results: body.media_ulids.map((ulid) => ({ ulid, status: 'submitted' })) },
  }));
  jest.mocked(findPrivateUploadDuplicates).mockResolvedValue({ duplicates: new Set(), matches: new Map() });
  jest.mocked(postUpload).mockResolvedValue({ already_in_event: [] });
});

it('skips a photo the Event refuses at reserve, says when it was taken, and submits the rest', async () => {
  jest.mocked(uploadMediaFile).mockImplementation(async ({ file }) => {
    if (file.name === 'early.jpg') throw new UploadAttemptError(TAKEN, false, null, false, null, 422, 0, OUTSIDE_CAPTURE_WINDOW);
    return { id: 2, ulid: ulidOf(2) };
  });
  render(<Harness initial={{ kind: 'event', ulid: 'first' }} />);
  expect(screen.getByText('First only accepts photos and videos taken during it (Dec 5–6, 2026, with 3 hours either side). Files without a capture time are accepted.')).toBeVisible();
  choose('early.jpg', 'party.jpg');

  const skipped = await screen.findByRole('button', { name: 'early.jpg, skipped. Show why' });
  await screen.findByRole('button', { name: 'party.jpg, uploaded' });
  expect(screen.getByText(/1 file taken outside First won’t be added/)).toBeVisible();
  fireEvent.click(skipped);
  expect(screen.getByText('Taken outside First')).toBeVisible();
  expect(screen.getByText(`${TAKEN} It won’t be added.`)).toBeVisible();

  fireEvent.click(screen.getByRole('button', { name: 'Add 1 file to First' }));
  await screen.findByText('Added 1 file to First');
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/uploads/commit', expect.objectContaining({ media_ulids: [ulidOf(2)] }));
});

it('marks drafts the newly chosen Event refuses and keeps them private', async () => {
  let next = 1;
  jest.mocked(uploadMediaFile).mockImplementation(async () => { const id = next++; return { id, ulid: ulidOf(id) }; });
  jest.mocked(postUpload).mockResolvedValue({ already_in_event: [], outside_window: [{ ulid: ulidOf(1), message: TAKEN }] });
  render(<Harness initial={{ kind: 'event', ulid: 'second' }} />);
  choose('early.jpg', 'party.jpg');
  await screen.findByRole('button', { name: 'party.jpg, uploaded' });
  expect(screen.queryByText(/only accepts photos and videos taken during it/)).toBeNull();

  fireEvent.change(screen.getByLabelText('Upload to'), { target: { value: 'event:first' } });
  fireEvent.click(await screen.findByRole('button', { name: 'early.jpg, skipped. Show why' }));
  expect(screen.getByText(`${TAKEN} It won’t be added. This upload stays private in Your media.`)).toBeVisible();
  expect(screen.getByText(/Skipped drafts stay private in Your media/)).toBeVisible();
  const submit = screen.getByRole('button', { name: 'Add 1 file to First' });
  await waitFor(() => expect(submit).toBeEnabled());
  fireEvent.click(submit);
  await screen.findByText('Added 1 file to First');
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/uploads/commit', expect.objectContaining({ media_ulids: [ulidOf(2)] }));
});
