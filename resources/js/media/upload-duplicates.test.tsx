import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { computeFileHash } from '@/media/imageProcessing';
import { UploaderHarness } from '@/media/mediaUploaderTestUtils';
import { putToSignedUrl } from '@/media/upload';

jest.mock('@/initialData', () => ({ readInitialData: () => ({}) }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));
jest.mock('@/community/AudienceField', () => ({ AudienceField: () => null }));
jest.mock('@/media/imageProcessing', () => ({ computeFileHash: jest.fn(), supportsClientDerivatives: () => false }));
jest.mock('@/media/upload', () => ({ ...jest.requireActual<typeof import('@/media/upload')>('@/media/upload'), putToSignedUrl: jest.fn() }));

const first = 'a'.repeat(64);
const second = 'b'.repeat(64);
const events = [
  { ulid: 'party', name: 'Party', visibility: 'everyone' as const },
  { ulid: 'picnic', name: 'Picnic', visibility: 'specific' as const },
];
const request = jest.fn<ReturnType<typeof fetch>, Parameters<typeof fetch>>();
const hash = jest.mocked(computeFileHash);
const originalFetch = globalThis.fetch;

function requestBody(options?: RequestInit): unknown {
  if (typeof options?.body !== 'string') throw new Error('Expected a JSON request');
  return JSON.parse(options.body);
}

function response(body: unknown, status = 200): Response {
  return { ok: status === 200, status, text: async () => JSON.stringify(body) } as Response;
}

function drop(...names: string[]) {
  const files = names.map((name) => new File([name], name, { type: 'image/png' }));
  fireEvent.drop(screen.getByRole('button', { name: /Browse files|Add more files/ }), { dataTransfer: { files } });
}

function uploadButton() {
  return screen.getByRole('button', { name: 'Upload' });
}

beforeEach(() => {
  jest.resetAllMocks();
  globalThis.fetch = request;
  hash.mockImplementation(async (file) => file.name === 'old.png' ? first : second);
});
afterEach(() => { globalThis.fetch = originalFetch; });

it('posts only hashes on drop, removes every confirmed match and reuses the remaining hash on upload', async () => {
  let finish!: (result: Response) => void;
  request.mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }))
    .mockResolvedValueOnce(response({ data: { id: 12 }, upload_url: '/storage', upload_headers: {}, multipart: { enabled: false } }))
    .mockResolvedValueOnce(response({ success: true }));
  render(<UploaderHarness destination={{ kind: 'event', ulid: 'party' }} events={events} />);
  drop('old.png', 'new.png', 'old.png');
  await waitFor(() => expect(request).toHaveBeenCalledTimes(1));
  expect(request.mock.calls[0]?.[0]).toBe('/api/events/party/upload-duplicates');
  expect(requestBody(request.mock.calls[0]?.[1])).toEqual({ hashes: [first, second] });
  expect(uploadButton()).toBeDisabled();
  expect(putToSignedUrl).not.toHaveBeenCalled();
  await act(async () => finish(response({ duplicates: [first] })));
  expect(screen.getByText('2 files are already shared here and were skipped.')).toBeVisible();
  expect(screen.getByText('0 of 1 uploaded')).toBeVisible();
  expect(screen.queryByText('old.png')).toBeNull();
  fireEvent.click(uploadButton());
  await screen.findByText('1 of 1 uploaded');
  expect(request.mock.calls.map(([url]) => url)).toEqual(['/api/events/party/upload-duplicates', '/api/events/party/uploads', '/api/media/12/complete']);
  expect(requestBody(request.mock.calls[1]?.[1])).toMatchObject({ file_hash: second, filename: 'new.png' });
  expect(putToSignedUrl).toHaveBeenCalledTimes(1);
  expect(hash).toHaveBeenCalledTimes(3);
});

it('hashes before event selection and restores skipped items and edited titles in a different event', async () => {
  request.mockResolvedValueOnce(response({ duplicates: [first] })).mockResolvedValueOnce(response({ duplicates: [] }))
    .mockResolvedValueOnce(response({ duplicates: [first] }));
  render(<UploaderHarness destination={{ kind: 'event', ulid: null }} events={events} collections={[]} />);
  drop('old.png');
  await waitFor(() => expect(screen.queryByText(/Reading files/)).toBeNull());
  expect(hash).toHaveBeenCalledTimes(1);
  expect(request).not.toHaveBeenCalled();
  fireEvent.change(screen.getByLabelText('Title for old.png'), { target: { value: 'My edit' } });
  const select = screen.getByLabelText('Upload to');
  fireEvent.change(select, { target: { value: 'event:party' } });
  await screen.findByText('1 file is already shared here and was skipped.');
  expect(screen.queryByRole('list', { name: 'Selected uploads' })).toBeNull();
  expect(uploadButton()).toBeDisabled();
  fireEvent.change(select, { target: { value: 'event:picnic' } });
  await waitFor(() => expect(uploadButton()).toBeEnabled());
  expect(screen.getByLabelText('Title for old.png')).toHaveValue('My edit');
  expect(screen.queryByText(/already shared/)).toBeNull();
  expect(request.mock.calls[1]?.[0]).toBe('/api/events/picnic/upload-duplicates');

  // Another kind of destination checks the queue again against its own endpoint.
  fireEvent.change(select, { target: { value: 'library' } });
  await screen.findByText('1 file is already in your Library and was skipped.');
  expect(request.mock.calls[2]?.[0]).toBe('/api/library/upload-duplicates');
  expect(uploadButton()).toBeDisabled();
  expect(hash).toHaveBeenCalledTimes(1);
});

it('ignores stale responses after clearing the selection and never hides unchecked files', async () => {
  let finish!: (result: Response) => void;
  request.mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; })).mockRejectedValueOnce(new Error('Offline'));
  render(<UploaderHarness destination={{ kind: 'library' }} collections={[]} />);
  drop('old.png');
  await waitFor(() => expect(request).toHaveBeenCalledTimes(1));
  expect(request.mock.calls[0]?.[0]).toBe('/api/library/upload-duplicates');
  fireEvent.click(screen.getByRole('button', { name: 'Clear selected files' }));
  expect(request.mock.calls[0]?.[1]?.signal?.aborted).toBe(true);
  drop('old.png');
  await screen.findByText(/couldn’t be checked/);
  await act(async () => finish(response({ duplicates: [first] })));
  expect(screen.getByRole('listitem', { name: 'old.png' })).toBeVisible();
  expect(uploadButton()).toBeEnabled();
});

it('counts a late duplicate conflict as skipped without swallowing unrelated conflicts', async () => {
  request.mockResolvedValueOnce(response({ duplicates: [] }))
    .mockResolvedValueOnce(response({ duplicate: { id: 4 }, message: 'Already uploaded.' }, 409))
    .mockResolvedValueOnce(response({ message: 'Another conflict.' }, 409));
  render(<UploaderHarness />);
  drop('old.png', 'new.png');
  await waitFor(() => expect(uploadButton()).toBeEnabled());
  expect(request.mock.calls[0]?.[0]).toBe('/api/media/upload-duplicates');
  fireEvent.click(uploadButton());
  await screen.findByText('Another conflict.');
  expect(screen.getByText('1 file is already uploaded and was skipped.')).toBeVisible();
  expect(screen.getByText('0 of 1 uploaded')).toBeVisible();
  expect(screen.getByRole('button', { name: 'Retry failed' })).toBeEnabled();
  expect(putToSignedUrl).not.toHaveBeenCalled();
});

it('checks later batches too, and only counts files confirmed by the server', async () => {
  hash.mockImplementation(async (file) => file.name.split('.')[0]!.padStart(64, '0'));
  request.mockResolvedValueOnce(response({ duplicates: [] }))
    .mockResolvedValueOnce(response({ duplicates: ['100'.padStart(64, '0')] }));
  render(<UploaderHarness destination={{ kind: 'event', ulid: 'party' }} events={events} />);
  drop(...Array.from({ length: 101 }, (_, i) => `${i}.png`));
  await screen.findByText('1 file is already shared here and was skipped.');
  expect(request.mock.calls.map(([, options]) => (requestBody(options) as { hashes: string[] }).hashes.length)).toEqual([100, 1]);
  expect(screen.getByText('0 of 100 uploaded')).toBeVisible();
  expect(uploadButton()).toBeEnabled();
  expect(putToSignedUrl).not.toHaveBeenCalled();
});
