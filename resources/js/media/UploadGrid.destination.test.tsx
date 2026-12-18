import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useState } from 'react';

import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import type { MediaUploadDestination } from '@/media/uploadDestination';
import { UploadGrid } from '@/media/UploadGrid';
import { UploadAttemptError, uploadMediaFile } from '@/media/uploadMediaFile';
import { DESTINATION_UNAVAILABLE, findPrivateUploadDuplicates, postUpload, UploadHttpError } from '@/media/uploadRequest';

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
const EVENTS_OFF = 'Events are turned off on this site. Files already uploaded stay private in Your media and are not shared. You can keep them there, choose another place yourself, or remove them.';
const GALLERIES_OFF = 'Personal galleries are turned off on this site. Files already uploaded stay private in Your media and are not shared. You can keep them there, choose another place yourself, or remove them.';
const PAUSED = 'Uploading here is paused, and nothing was sent anywhere else.';

function Harness({ initial }: { initial: MediaUploadDestination }) {
  const [destination, setDestination] = useState<MediaUploadDestination>(initial);
  return <UploadGrid
    destination={destination}
    onDestinationChange={setDestination}
    profile={{ characters: [], last_interest_ids: [] }}
    events={[{ ulid: 'first', name: 'First', visibility: 'everyone' }]}
    eventUploadsRequireReview
    collections={[{ ulid: 'fam', name: 'Family', shared: false }]}
    library={libraryTerms()} heading="Upload"
    back={{ href: '/library', label: 'Library' }}
  />;
}

function choose(...names: string[]): void {
  const input = document.querySelector<HTMLInputElement>('input[type="file"]:not([hidden])');
  fireEvent.change(input!, { target: { files: names.map((name) => new File(['x'], name, { type: 'image/jpeg' })) } });
}

function refused(message: string): UploadAttemptError {
  return new UploadAttemptError(message, false, null, false, null, 403, 0, DESTINATION_UNAVAILABLE);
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
  jest.mocked(findPrivateUploadDuplicates).mockResolvedValue({ duplicates: new Set(), matches: new Map() });
  jest.mocked(postUpload).mockResolvedValue({ already_in_event: [], duplicates: [] });
});

it('pauses every file when the destination is turned off mid-upload, explains the choices, and sends nothing elsewhere', async () => {
  // The first transfer is refused; the other is still running and is paused.
  jest.mocked(uploadMediaFile).mockRejectedValueOnce(refused(GALLERIES_OFF)).mockImplementationOnce(({ signal }) => new Promise((_resolve, reject) => {
    signal.addEventListener('abort', () => reject(new UploadAttemptError('Canceled.', true, null)));
  }));
  render(<Harness initial={{ kind: 'profile' }} />);
  choose('a.jpg', 'b.jpg');

  const alert = await screen.findByText(new RegExp(PAUSED));
  expect(alert).toHaveTextContent(GALLERIES_OFF);
  expect(screen.getByRole('link', { name: 'Your media' })).toHaveAttribute('href', '/me/media');
  await screen.findByRole('button', { name: 'a.jpg, failed. Retry' });
  await screen.findByRole('button', { name: 'b.jpg, failed. Retry' });
  expect(screen.getByRole('button', { name: /^Post \d+ files?$/ })).toBeDisabled();
  expect(uploadMediaFile).toHaveBeenCalledTimes(2);
  expect(fetchWrapper.post).not.toHaveBeenCalled();
  // No destination is chosen for the owner.
  expect(fetchWrapper.patch).not.toHaveBeenCalled();

  // The owner picks another place: the paused files continue there.
  jest.mocked(uploadMediaFile).mockImplementation(async () => {
    const id = nextMedia++;
    return { id, ulid: ulidOf(id) };
  });
  fireEvent.change(screen.getByLabelText('Upload to'), { target: { value: 'collection:fam' } });
  await waitFor(() => expect(screen.getByRole('button', { name: 'Add 2 files to Family' })).toBeEnabled());
  expect(screen.queryByText(new RegExp(PAUSED))).toBeNull();
  expect(uploadMediaFile).toHaveBeenCalledTimes(4);
});

it('pauses when Submit is refused because the destination was turned off, and Try again asks the server again', async () => {
  jest.mocked(uploadMediaFile).mockImplementation(async () => {
    const id = nextMedia++;
    return { id, ulid: ulidOf(id) };
  });
  render(<Harness initial={{ kind: 'event', ulid: 'first' }} />);
  choose('a.jpg');
  const submit = await screen.findByRole('button', { name: 'Add 1 file to First' });
  await waitFor(() => expect(submit).toBeEnabled());

  // fetchWrapper keeps only the message; the grid asks the server why.
  jest.mocked(fetchWrapper.post).mockRejectedValueOnce(new Error(EVENTS_OFF));
  jest.mocked(postUpload).mockImplementation(async (url: string, body: unknown) => {
    if (url === '/api/uploads/duplicates' && typeof body === 'object' && body !== null && 'hashes' in body) {
      throw new UploadHttpError(403, EVENTS_OFF, false, null, 0, DESTINATION_UNAVAILABLE);
    }
    return { already_in_event: [] };
  });
  fireEvent.click(submit);

  expect(await screen.findByText(new RegExp(PAUSED))).toHaveTextContent(EVENTS_OFF);
  expect(screen.queryByText(/Some files may already be shared/)).toBeNull();
  expect(submit).toBeDisabled();
  expect(postUpload).toHaveBeenCalledWith('/api/uploads/duplicates', expect.objectContaining({ destination: { kind: 'event', ulid: 'first' } }), undefined, 15000);
  expect(jest.mocked(fetchWrapper.post).mock.calls.filter(([url]) => url === '/api/uploads/commit')).toHaveLength(1);

  // Turned back on: Try again clears the pause and Submit works.
  fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
  await waitFor(() => expect(submit).toBeEnabled());
  fireEvent.click(submit);
  await screen.findByText('Added 1 file to First');
});
