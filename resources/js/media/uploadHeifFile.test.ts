import { computeFileHash, generatePhotoDerivatives, generatePhotoThumbnail, supportsClientDerivatives } from '@/media/imageProcessing';
import { putToSignedUrl } from '@/media/upload';
import { postUpload } from '@/media/uploadRequest';

import { prepareHeifPhoto } from './heifPhoto';
import { uploadMediaFile } from './uploadMediaFile';

jest.mock('@/media/heifPhoto', () => ({
  ...jest.requireActual<typeof import('@/media/heifPhoto')>('@/media/heifPhoto'), prepareHeifPhoto: jest.fn(),
}));
jest.mock('@/media/imageProcessing', () => ({
  supportsClientDerivatives: jest.fn(() => false), computeFileHash: jest.fn().mockResolvedValue('original-hash'),
  generatePhotoDerivatives: jest.fn(), generatePhotoThumbnail: jest.fn(),
}));
jest.mock('@/media/uploadRequest', () => ({ ...jest.requireActual<typeof import('@/media/uploadRequest')>('@/media/uploadRequest'), postUpload: jest.fn() }));
jest.mock('@/media/upload', () => ({
  ...jest.requireActual<typeof import('@/media/upload')>('@/media/upload'), putToSignedUrl: jest.fn(),
  withRetries: (operation: () => Promise<unknown>) => operation(),
}));

const post = jest.mocked(postUpload);
const put = jest.mocked(putToSignedUrl);
const preview = jest.mocked(prepareHeifPhoto);
const original = new File(['untouched-heic-original'], 'photo.HEIC', { type: 'image/heic' });

function upload(file = original): Promise<unknown> {
  return uploadMediaFile({ file, title: '', destination: { kind: 'event', ulid: 'event-one' }, signal: new AbortController().signal, onProgress: jest.fn() });
}

beforeEach(() => {
  jest.clearAllMocks(); window.localStorage.clear();
  jest.mocked(supportsClientDerivatives).mockReturnValue(false);
  preview.mockResolvedValue({ preview: new Blob(['jpeg-preview'], { type: 'image/jpeg' }), width: 4000, height: 3000 });
  put.mockResolvedValue();
  post.mockImplementation(async (url) => url.endsWith('/uploads') ? {
    data: { id: 41 }, upload_url: 'https://storage.test/original', upload_headers: { 'Content-Type': 'image/heic' },
    thumbnail_upload_url: 'https://storage.test/thumbnail', thumbnail_upload_headers: { 'Content-Type': 'image/jpeg' },
    display_upload_url: 'https://storage.test/preview', display_upload_headers: { 'Content-Type': 'image/jpeg' },
    multipart: { enabled: false, threshold_bytes: 100, part_size_bytes: 100 },
  } : { success: true });
});

test('uploads the unchanged original and a separate required JPEG, charging/resuming by original bytes', async () => {
  await upload();
  expect(post).toHaveBeenCalledWith('/api/events/event-one/uploads', expect.objectContaining({ filename: 'photo.HEIC', content_type: 'image/heic', size: original.size, has_display: true, display_size: 12, has_thumbnail: false, thumbnail_size: null, file_hash: 'original-hash', photo_metadata: { width: 4000, height: 3000 } }), expect.any(AbortSignal));
  expect(put.mock.calls[0]?.[1]).toBe(original);
  expect(put.mock.calls[1]?.[1]).toBeInstanceOf(Blob);
  expect(jest.mocked(computeFileHash)).toHaveBeenCalledWith(original, expect.any(Function), expect.any(AbortSignal));
  expect(post).toHaveBeenCalledWith('/api/media/41/complete', {}, expect.any(AbortSignal));
});

test('normalizes missing camera MIME metadata without altering filename or original size', async () => {
  const file = new File(['same-original'], 'camera.HEIF', { lastModified: 123 });
  await upload(file);
  expect(post).toHaveBeenCalledWith('/api/events/event-one/uploads', expect.objectContaining({ filename: 'camera.HEIF', content_type: 'image/heif', size: file.size }), expect.any(AbortSignal));
  const body = put.mock.calls[0]?.[1] as File;
  expect([body.name, body.size, body.lastModified]).toEqual([file.name, file.size, 123]);
});

test('a conversion failure creates no upload or quota reservation', async () => {
  preview.mockRejectedValue(new Error('Could not decode this HEIC/HEIF photo.'));
  await expect(upload()).rejects.toThrow('Could not decode');
  expect(post).not.toHaveBeenCalled(); expect(put).not.toHaveBeenCalled();
});

test('a missing JPEG upload fails this file and removes its unfinished original reservation', async () => {
  put.mockImplementation(async (url) => { if (url.endsWith('/preview')) throw new Error('Offline'); });
  await expect(upload()).rejects.toThrow('JPEG preview could not be uploaded');
  expect(post).not.toHaveBeenCalledWith('/api/media/41/complete', {}, expect.any(AbortSignal));
  expect(post).toHaveBeenCalledWith('/api/media/41/cancel-upload', {});
});

test('the JPEG preview becomes the display copy and a 480px thumbnail is built from it for grids', async () => {
  jest.mocked(supportsClientDerivatives).mockReturnValue(true);
  const thumbnail = new Blob(['small'], { type: 'image/jpeg' });
  jest.mocked(generatePhotoDerivatives).mockResolvedValue({ thumbnail, display: null, perceptualHash: 'visual-hash', width: 2048, height: 1536 });
  await upload();
  expect(jest.mocked(generatePhotoDerivatives)).toHaveBeenCalledWith(expect.any(File), { display: false });
  expect(post).toHaveBeenCalledWith('/api/events/event-one/uploads', expect.objectContaining({ has_display: true, display_size: 12, has_thumbnail: true, thumbnail_size: 5, perceptual_hash: 'visual-hash', photo_metadata: { width: 4000, height: 3000 } }), expect.any(AbortSignal));
  const puts = put.mock.calls.map(([url, body]) => [url, body]);
  expect(puts[1]).toEqual(['https://storage.test/preview', expect.any(Blob)]);
  expect(puts[2]).toEqual(['https://storage.test/thumbnail', thumbnail]);
  expect(post).toHaveBeenCalledWith('/api/media/41/complete', {}, expect.any(AbortSignal));
});

test('a failed hash still tries the thumbnail on its own, and a failed thumbnail upload is optional', async () => {
  jest.mocked(supportsClientDerivatives).mockReturnValue(true);
  jest.mocked(generatePhotoDerivatives).mockRejectedValue(new Error('no hash'));
  jest.mocked(generatePhotoThumbnail).mockResolvedValue(new Blob(['tiny'], { type: 'image/jpeg' }));
  put.mockImplementation(async (url) => { if (url.endsWith('/thumbnail')) throw new Error('Offline'); });
  await upload();
  expect(post).toHaveBeenCalledWith('/api/events/event-one/uploads', expect.objectContaining({ has_thumbnail: true, thumbnail_size: 4, perceptual_hash: null }), expect.any(AbortSignal));
  expect(post).toHaveBeenCalledWith('/api/media/41/complete', {}, expect.any(AbortSignal));
});

test('a preview that leaves no room for the thumbnail in the shared budget is sent without one', async () => {
  jest.mocked(supportsClientDerivatives).mockReturnValue(true);
  preview.mockResolvedValue({ preview: new Blob([new Uint8Array(5 * 1024 * 1024)], { type: 'image/jpeg' }), width: 4000, height: 3000 });
  jest.mocked(generatePhotoDerivatives).mockResolvedValue({ thumbnail: new Blob(['small'], { type: 'image/jpeg' }), display: null, perceptualHash: 'visual-hash', width: 2048, height: 1536 });
  await upload();
  expect(post).toHaveBeenCalledWith('/api/events/event-one/uploads', expect.objectContaining({ has_display: true, display_size: 5 * 1024 * 1024, has_thumbnail: false, thumbnail_size: null }), expect.any(AbortSignal));
  expect(put.mock.calls.map(([url]) => url)).not.toContain('https://storage.test/thumbnail');
});
