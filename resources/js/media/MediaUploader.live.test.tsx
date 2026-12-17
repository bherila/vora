import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { computeFileHash } from '@/media/imageProcessing';
import { pairLivePhotos } from '@/media/livePhoto';
import { putToSignedUrl } from '@/media/upload';
import { postUpload } from '@/media/uploadRequest';

import { MediaUploadDialog } from './MediaUploadDialog';

interface MockFileDropzoneProps {
  onFilesChange: (files: File[]) => void;
  disabled: boolean;
}

jest.mock('@/media/uploadRequest', () => ({
  ...jest.requireActual<typeof import('@/media/uploadRequest')>('@/media/uploadRequest'),
  postUpload: jest.fn(),
  findUploadDuplicates: async () => new Set(),
}));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn(), info: jest.fn() } }));
jest.mock('@/identity', () => ({ useActiveIdentityId: () => null }));
jest.mock('@/restrictions', () => ({ activeRestriction: () => null }));
jest.mock('@/community/AudienceField', () => ({ AudienceField: () => null }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));
jest.mock('@/media/imageProcessing', () => ({
  supportsClientDerivatives: () => false,
  computeFileHash: jest.fn().mockResolvedValue('fixture-hash'),
}));
jest.mock('@/media/livePhoto', () => ({
  ...jest.requireActual<typeof import('@/media/livePhoto')>('@/media/livePhoto'),
  pairLivePhotos: jest.fn(),
}));
jest.mock('@/media/upload', () => ({
  ...jest.requireActual<typeof import('@/media/upload')>('@/media/upload'),
  putToSignedUrl: jest.fn(),
  uploadMultipartFile: jest.fn(),
  withRetries: (operation: () => Promise<unknown>) => operation(),
}));
jest.mock('@/components/media/FileDropzone', () => ({
  FileDropzone: function MockFileDropzone({ onFilesChange, disabled }: MockFileDropzoneProps) {
    return <input aria-label="Choose uploads" type="file" multiple disabled={disabled}
      onChange={(event) => onFilesChange(Array.from(event.currentTarget.files ?? []))} />;
  },
}));

const post = jest.mocked(postUpload);
const put = jest.mocked(putToSignedUrl);
const pair = jest.mocked(pairLivePhotos);

function createdUpload(id = 41, useMultipart = false) {
  return {
    data: { id },
    upload_url: 'https://storage.example.test/upload',
    upload_headers: {},
    thumbnail_upload_url: null,
    thumbnail_upload_headers: null,
    multipart: { enabled: useMultipart, threshold_bytes: 1, part_size_bytes: 16 },
  };
}


const still = new File(['still-bytes'], 'IMG_0001.JPG', { type: 'image/jpeg', lastModified: 1 });
const clip = new File(['clip-bytes-longer'], 'IMG_0001.MOV', { type: '', lastModified: 2 });
const other = new File(['other'], 'IMG_0002.JPG', { type: 'image/jpeg', lastModified: 3 });
const ID = '0A1B2C3D-1111-2222-3333-444455556666';

function choose(files: File[]): void {
  fireEvent.change(screen.getByLabelText('Choose uploads'), { target: { files } });
}

describe('MediaUploadDialog Live Photos', () => {
  beforeEach(() => {
    jest.resetAllMocks();
    window.localStorage.clear();
    jest.mocked(computeFileHash).mockResolvedValue('fixture-hash');
    put.mockResolvedValue();
    let id = 41;
    post.mockImplementation(async (url, payload) => url === '/api/media' || /uploads$/.test(url)
      ? { ...createdUpload(id++), ...((payload as { live_clip?: unknown }).live_clip ? { live_upload_url: 'https://storage.example.test/live', live_upload_headers: { 'Content-Type': 'video/quicktime' } } : {}) }
      : { success: true });
    pair.mockResolvedValue({ pairs: [{ still, clip, contentId: ID, clipDurationSeconds: 2 }], rest: [other] });
    Object.defineProperty(URL, 'createObjectURL', { configurable: true, value: jest.fn(() => `blob:${window.location.origin}/preview-${Math.random()}`) });
    Object.defineProperty(URL, 'revokeObjectURL', { configurable: true, value: jest.fn() });
  });

  it('queues a still and its clip as one Live item and uploads the clip with it', async () => {
    const refresh = jest.fn();
    render(<MediaUploadDialog characters={[]} lastInterestIds={[]} onUploaded={refresh} />);
    fireEvent.click(screen.getByRole('button', { name: 'Upload media' }));
    choose([still, clip, other]);

    const queue = await screen.findByRole('list', { name: 'Selected uploads' });
    const rows = within(queue).getAllByRole('listitem');
    expect(rows.map((row) => row.getAttribute('aria-label'))).toEqual(['IMG_0001.JPG', 'IMG_0002.JPG']);
    expect(within(rows[0]!).getByText('LIVE')).toHaveAttribute('title', 'With its Live clip IMG_0001.MOV');
    expect(pair).toHaveBeenCalledWith([still, clip, other]);

    await waitFor(() => expect(screen.getByRole('button', { name: 'Upload' })).toBeEnabled());
    fireEvent.click(screen.getByRole('button', { name: 'Upload' }));
    await waitFor(() => expect(refresh).toHaveBeenCalled());

    const reservations = post.mock.calls.filter(([url]) => url === '/api/media');
    expect(reservations[0]![1]).toMatchObject({ filename: 'IMG_0001.JPG', live_clip: { filename: 'IMG_0001.MOV', content_type: 'video/quicktime', size: clip.size, content_id: ID } });
    expect(reservations[1]![1]).not.toHaveProperty('live_clip');
    expect(put.mock.calls.map(([url]) => url)).toEqual(['https://storage.example.test/upload', 'https://storage.example.test/live', 'https://storage.example.test/upload']);
    // The clip is sent as QuickTime even when the OS reported no type.
    const sent = put.mock.calls[1]![1] as File;
    expect([sent.name, sent.type, sent.size]).toEqual(['IMG_0001.MOV', 'video/quicktime', clip.size]);
    expect(post.mock.calls.filter(([url]) => /\/complete$/.test(url))).toHaveLength(2);
  });

  it.each([
    ['', 'video/quicktime'],
    ['application/octet-stream', 'video/quicktime'],
    ['video/mp4', 'video/mp4'],
  ])('queues a lone MOV reported as "%s" as an ordinary video', async (type, expected) => {
    const refresh = jest.fn();
    render(<MediaUploadDialog characters={[]} lastInterestIds={[]} onUploaded={refresh} />);
    fireEvent.click(screen.getByRole('button', { name: 'Upload media' }));
    choose([new File([clip], clip.name, { type, lastModified: clip.lastModified })]);

    expect(screen.getByLabelText(`Preview of ${clip.name}`).tagName).toBe('VIDEO');
    expect(pair).not.toHaveBeenCalled();
    await waitFor(() => expect(screen.getByRole('button', { name: 'Upload' })).toBeEnabled());
    fireEvent.click(screen.getByRole('button', { name: 'Upload' }));
    await waitFor(() => expect(refresh).toHaveBeenCalled());
    const reservations = post.mock.calls.filter(([url]) => url === '/api/media');
    expect(reservations).toHaveLength(1);
    expect(reservations[0]![1]).toMatchObject({ filename: clip.name, type: 'video', content_type: expected });
    expect(reservations[0]![1]).not.toHaveProperty('live_clip');
    expect(put.mock.calls[0]![1]).toMatchObject({ type: expected, size: clip.size, lastModified: clip.lastModified });
  });

  it('queues a selection that cannot hold a pair without reading it', () => {
    render(<MediaUploadDialog characters={[]} lastInterestIds={[]} onUploaded={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Upload media' }));
    choose([still, other]);
    expect(within(screen.getByRole('list', { name: 'Selected uploads' })).getAllByRole('listitem')).toHaveLength(2);
    expect(pair).not.toHaveBeenCalled();
  });
});
