import { TextEncoder as NodeTextEncoder } from 'node:util';

import { readPhotoMetadata } from '@/media/photoMetadata';
import { putToSignedUrl, readMultipartSession, saveMultipartSession, uploadMultipartFile } from '@/media/upload';
import { postUpload, UploadHttpError } from '@/media/uploadRequest';
import { readVideoCaptureTime } from '@/media/videoMetadata';

import { UploadAttemptError, uploadMediaFile } from './uploadMediaFile';

jest.mock('@/media/imageProcessing', () => ({
  supportsClientDerivatives: jest.fn(() => false), computeFileHash: jest.fn().mockResolvedValue('a'.repeat(64)),
  generatePhotoDerivatives: jest.fn(), generatePhotoThumbnail: jest.fn(), generateVideoPoster: jest.fn(),
}));
jest.mock('@/media/videoMetadata', () => ({ readVideoCaptureTime: jest.fn().mockResolvedValue('2026-10-19T10:00:00Z') }));
jest.mock('@/media/photoMetadata', () => ({ readPhotoMetadata: jest.fn().mockResolvedValue(null) }));
jest.mock('@/media/uploadRequest', () => ({ ...jest.requireActual<typeof import('@/media/uploadRequest')>('@/media/uploadRequest'), postUpload: jest.fn() }));
jest.mock('@/media/upload', () => ({
  ...jest.requireActual<typeof import('@/media/upload')>('@/media/upload'), putToSignedUrl: jest.fn(), uploadMultipartFile: jest.fn(),
  withRetries: (operation: () => Promise<unknown>) => operation(),
}));

const post = jest.mocked(postUpload);
const batch = '0b0c8a4e-3c55-4b7e-9d0f-6a4b7f0e2c11';
const reserved = (id: number, ulid: string, multipart = false) => ({
  data: { id, ulid }, upload_url: 'https://storage.test/original', upload_headers: {},
  thumbnail_upload_url: null, thumbnail_upload_headers: null,
  multipart: { enabled: multipart, threshold_bytes: 1, part_size_bytes: 4 },
});

beforeAll(() => {
  Object.assign(globalThis, { TextEncoder: globalThis.TextEncoder ?? NodeTextEncoder });
});

beforeEach(() => {
  jest.clearAllMocks();
  window.localStorage.clear();
  jest.mocked(putToSignedUrl).mockResolvedValue();
});

test('reserves a private upload with its batch and destination only, and returns the media it made', async () => {
  post.mockImplementation(async (url) => url === '/api/uploads' ? reserved(41, '01HZPRIVATE000000000000041') : { success: true });
  const result = await uploadMediaFile({
    file: new File(['photo'], 'IMG_1.jpg', { type: 'image/jpeg' }), title: 'IMG_1',
    destination: { kind: 'private', uploadBatch: batch, destination: { kind: 'event', ulid: '01HZEVENT00000000000000001' } },
    signal: new AbortController().signal, onProgress: jest.fn(),
  });

  expect(result).toEqual({ id: 41, ulid: '01HZPRIVATE000000000000041' });
  const body = post.mock.calls.find(([url]) => url === '/api/uploads')?.[1] as Record<string, unknown>;
  expect(body).toMatchObject({
    type: 'photo', filename: 'IMG_1.jpg', file_hash: 'a'.repeat(64), upload_batch: batch,
    destination: { kind: 'event', ulid: '01HZEVENT00000000000000001' },
  });
  // The server keeps it private until Submit; none of the sharing fields are sent.
  for (const field of ['audience', 'audience_user_ids', 'discoverable', 'announce', 'interest_ids', 'character_id', 'collection_ulid']) {
    expect(body).not.toHaveProperty(field);
  }
  expect(post).toHaveBeenCalledWith('/api/media/41/complete', {}, expect.any(AbortSignal));
});

test('keeps the media ulid with a resumable video session, so a resumed upload can still be submitted', async () => {
  post.mockImplementation(async (url) => url === '/api/uploads' ? reserved(52, '01HZVIDEO0000000000000052', true)
    : url.endsWith('/multipart/init') ? { data: { upload_id: 'up', part_size_bytes: 4, expires_in_minutes: 60 } } : { success: true });
  let saved: unknown = null;
  jest.mocked(uploadMultipartFile).mockImplementation(async (_file, options) => { saved = readMultipartSession(options.sessionKey); });
  const video = new File(['moving pictures'], 'clip.mov', { type: 'video/quicktime' });
  const destination = { kind: 'private' as const, uploadBatch: batch, destination: { kind: 'collection' as const, ulid: null } };

  await expect(uploadMediaFile({ file: video, title: 'clip', destination, signal: new AbortController().signal, onProgress: jest.fn() }))
    .resolves.toEqual({ id: 52, ulid: '01HZVIDEO0000000000000052' });
  expect(saved).toMatchObject({ mediaId: 52, mediaUlid: '01HZVIDEO0000000000000052' });
  expect(readVideoCaptureTime).toHaveBeenCalled();
  expect(post.mock.calls[0]?.[1]).toMatchObject({ captured_at: '2026-10-19T10:00:00Z' });

  // After a reload the same bytes resume the stored session, with its ulid.
  const key = `vora:media:multipart:v2:private:${batch}:collection:none:${'a'.repeat(64)}`;
  saveMultipartSession(key, { mediaId: 52, mediaUlid: '01HZVIDEO0000000000000052', uploadId: 'up', partSizeBytes: 4, completedParts: [], createdAt: '2026-12-17', context: JSON.stringify({ private: destination.destination, title: 'clip' }) });
  post.mockClear();
  await expect(uploadMediaFile({ file: video, title: 'clip', destination, signal: new AbortController().signal, onProgress: jest.fn() }))
    .resolves.toEqual({ id: 52, ulid: '01HZVIDEO0000000000000052' });
  expect(post).not.toHaveBeenCalledWith('/api/uploads', expect.anything(), expect.anything());

  // A new batch must not claim the earlier batch's pending upload.
  await uploadMediaFile({ file: video, title: 'clip', destination: { ...destination, uploadBatch: 'another-batch' }, signal: new AbortController().signal, onProgress: jest.fn() });
  expect(post).toHaveBeenCalledWith('/api/uploads', expect.objectContaining({ upload_batch: 'another-batch' }), expect.anything());
});

test('an interrupted private video resumes the same parts after changing events', async () => {
  post.mockImplementation(async (url) => url === '/api/uploads' ? reserved(52, 'clip-id', true)
    : url.endsWith('/multipart/init') ? { data: { upload_id: 'up', part_size_bytes: 4, expires_in_minutes: 60 } } : { success: true });
  const file = new File(['moving pictures'], 'clip.mov', { type: 'video/quicktime' });
  const upload = async (ulid: string) => uploadMediaFile({
    file, title: 'clip', destination: { kind: 'private', uploadBatch: batch, destination: { kind: 'event', ulid } },
    signal: new AbortController().signal, onProgress: jest.fn(),
  });
  let key = '';
  jest.mocked(uploadMultipartFile).mockImplementationOnce(async (_file, options) => {
    key = options.sessionKey;
    throw new Error('Interrupted');
  });
  await expect(upload('first')).rejects.toBeInstanceOf(UploadAttemptError);
  expect(readMultipartSession(key)).toMatchObject({ mediaId: 52 });
  jest.mocked(uploadMultipartFile).mockResolvedValueOnce();
  await expect(upload('second')).resolves.toEqual({ id: 52, ulid: 'clip-id' });
  expect(post.mock.calls.filter(([url]) => url === '/api/uploads')).toHaveLength(1);
  expect(jest.mocked(uploadMultipartFile).mock.calls[1]![1].sessionKey).toBe(key);
});

test('a refused duplicate names the copy already there', async () => {
  post.mockRejectedValue(new UploadHttpError(409, 'You have already uploaded this file.', true, { ulid: '01HZOLD0000000000000000000', where: 'not_submitted', reusable: true }));
  const attempt = uploadMediaFile({
    file: new File(['photo'], 'IMG_1.jpg', { type: 'image/jpeg' }), title: '',
    destination: { kind: 'private', uploadBatch: batch, destination: { kind: 'profile' } },
    signal: new AbortController().signal, onProgress: jest.fn(),
  });
  await expect(attempt).rejects.toBeInstanceOf(UploadAttemptError);
  await attempt.catch((error: UploadAttemptError) => {
    expect(error.duplicate).toBe(true);
    expect(error.duplicateMatch).toEqual({ ulid: '01HZOLD0000000000000000000', where: 'not_submitted', reusable: true });
  });
});

test('sends a folder path as source_path only with a private reservation', async () => {
  post.mockImplementation(async (url) => url === '/api/uploads' || url === '/api/library/uploads' ? reserved(61, '01HZPRIVATE000000000000061') : { success: true });
  const photo = new File(['photo'], 'IMG_1.jpg', { type: 'image/jpeg' });
  const destination = { kind: 'private' as const, uploadBatch: batch, destination: { kind: 'profile' as const } };

  await uploadMediaFile({ file: photo, title: 'IMG_1', destination, sourcePath: 'Trip/Day 1/IMG_1.jpg', signal: new AbortController().signal, onProgress: jest.fn() });
  const body = post.mock.calls.find(([url]) => url === '/api/uploads')?.[1] as Record<string, unknown>;
  expect(body).toMatchObject({ filename: 'IMG_1.jpg', title: 'IMG_1', source_path: 'Trip/Day 1/IMG_1.jpg' });

  // A loosely chosen file has none.
  post.mockClear();
  await uploadMediaFile({ file: photo, title: 'IMG_1', destination, sourcePath: null, signal: new AbortController().signal, onProgress: jest.fn() });
  expect(post.mock.calls.find(([url]) => url === '/api/uploads')?.[1]).not.toHaveProperty('source_path');

  // The older per-destination routes never send it.
  post.mockClear();
  await uploadMediaFile({ file: photo, title: 'IMG_1', destination: { kind: 'library', collectionUlid: null }, sourcePath: 'Trip/IMG_1.jpg', signal: new AbortController().signal, onProgress: jest.fn() });
  expect(post.mock.calls.find(([url]) => url === '/api/library/uploads')?.[1]).not.toHaveProperty('source_path');
});

test.each([
  ['profile', { kind: 'profile' as const }],
  ['collection', { kind: 'collection' as const, ulid: '01HZCOLLECTION000000000001' }],
])('sends the capture time as read for a private upload to a %s', async (_name, target) => {
  jest.mocked(readPhotoMetadata).mockResolvedValueOnce({ has_gps: false, has_capture_time: true, has_camera: true, captured_at: '2026-06-01T14:30:00' });
  post.mockImplementation(async (url) => url === '/api/uploads' ? reserved(71, '01HZPRIVATE000000000000071') : { success: true });
  await uploadMediaFile({
    file: new File(['photo'], 'IMG_1.jpg', { type: 'image/jpeg' }), title: 'IMG_1',
    destination: { kind: 'private', uploadBatch: batch, destination: target }, signal: new AbortController().signal, onProgress: jest.fn(),
  });
  // No offset in EXIF: sent as read, for the server to keep until a destination is known.
  expect(post.mock.calls.find(([url]) => url === '/api/uploads')?.[1]).toMatchObject({ captured_at: '2026-06-01T14:30:00' });
});

test('reserves and completes a private file before any destination exists', async () => {
  post.mockImplementation(async (url) => url === '/api/uploads' ? reserved(42, '01HZPRIVATE000000000000042') : { success: true });
  await uploadMediaFile({
    file: new File(['photo'], 'pic.jpg', { type: 'image/jpeg' }), title: 'pic',
    destination: { kind: 'private', uploadBatch: batch, destination: null },
    signal: new AbortController().signal, onProgress: jest.fn(),
  });
  expect(post).toHaveBeenCalledWith('/api/uploads', expect.objectContaining({ destination: null, upload_batch: batch }), expect.any(AbortSignal));
  expect(post).toHaveBeenCalledWith('/api/media/42/complete', {}, expect.any(AbortSignal));
});

test('an interrupted direct PUT reuses the reservation only for the exact request', async () => {
  post.mockImplementation(async (url) => url === '/api/uploads' ? reserved(44, 'private') : { success: true });
  let duringPut = '';
  jest.mocked(putToSignedUrl).mockImplementationOnce(async () => {
    duringPut = localStorage.getItem('vora:uploads:reservations')!;
  });
  const run = (title: string) => uploadMediaFile({
    file: new File(['image'], 'private.jpg', { type: 'image/jpeg' }), title,
    destination: { kind: 'private', uploadBatch: batch, destination: null },
    signal: new AbortController().signal, onProgress: jest.fn(),
  });
  await run('private');
  expect(duringPut).toBeTruthy();
  expect(duringPut).not.toContain('private');
  expect(localStorage.getItem('vora:uploads:reservations')).toBeNull();
  localStorage.setItem('vora:uploads:reservations', duringPut);
  await run('private');
  localStorage.setItem('vora:uploads:reservations', duringPut);
  await run('different');
  const ids = post.mock.calls.filter(([url]) => url === '/api/uploads').map(([, body]) => (body as { upload_request_id: string }).upload_request_id);
  expect(ids[0]).toBeTruthy();
  expect(ids[1]).toBe(ids[0]);
  expect(ids[2]).not.toBe(ids[0]);
});
