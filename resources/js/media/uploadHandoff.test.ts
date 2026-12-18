import { BATCH, FakeClock, keepPrepared } from '@/media/backgroundUploadTestKit';
import { LocalCopies, setLocalQueue } from '@/media/localUploadQueue';
import { putToSignedUrl } from '@/media/upload';
import { uploadMediaFile } from '@/media/uploadMediaFile';
import { UploadQueue } from '@/media/uploadQueueStore';
import { MemoryQueueBackend } from '@/media/uploadQueueTestBackend';
import { postUpload, UploadHttpError } from '@/media/uploadRequest';

jest.mock('@/media/uploadRequest', () => ({ ...jest.requireActual<typeof import('@/media/uploadRequest')>('@/media/uploadRequest'), postUpload: jest.fn() }));
jest.mock('@/media/upload', () => ({
  ...jest.requireActual<typeof import('@/media/upload')>('@/media/upload'), putToSignedUrl: jest.fn(),
  withRetries: (operation: () => Promise<unknown>) => operation(),
}));

const post = jest.mocked(postUpload);
const put = jest.mocked(putToSignedUrl);
const media = { mediaId: 42, mediaUlid: '01HZPRIVATE000000000000042' };
const item = 'photo';
const targets = {
  data: { id: media.mediaId, ulid: media.mediaUlid }, multipart: { enabled: false }, upload_url: 'original', upload_headers: {},
  display_upload_url: 'display', display_upload_headers: {}, thumbnail_upload_url: 'thumbnail', thumbnail_upload_headers: {},
};

beforeEach(() => {
  jest.clearAllMocks();
  post.mockImplementation(async (url) => url === '/api/uploads' ? targets : { success: true });
});

afterEach(() => setLocalQueue(undefined));

/** The worker started before the owner picked an event. */
async function setup() {
  const backend = new MemoryQueueBackend();
  const clock = new FakeClock();
  const { record } = await keepPrepared(backend, clock, item, { destination: null });
  const worker = new UploadQueue(backend, { now: () => clock.now });
  const claim = await worker.claim(1, BATCH, item);
  if (!claim || !('token' in claim)) throw new Error('Missing initial claim');
  await worker.beginPrepared(1, BATCH, item, claim.token, null);
  await worker.noteReservation(1, BATCH, item, { ...media, hash: record.fileHash }, claim.token);
  setLocalQueue(new UploadQueue(backend, { now: () => clock.now }));
  const page = new LocalCopies(1, () => null, () => {});
  page.bind(BATCH);
  const { files } = await page.restore(new Map([[media.mediaId, false]]));
  const send = async () => {
    const signal = new AbortController().signal;
    const target = { kind: 'event' as const, ulid: 'next' };
    const current = await page.claim(item, signal, target);
    try {
      const uploaded = await uploadMediaFile({
        file: files[0]!.file, title: item, destination: { kind: 'private', uploadBatch: BATCH, destination: target },
        reservation: { ...media, sessionKey: null }, prepared: current.prepared, transfer: current.transfer, signal, onProgress: jest.fn(),
        onReserved: (facts) => page.noteReservation(item, facts, current.token),
      });
      await current.transfer?.finish(uploaded);
      return uploaded;
    } finally {
      current.release();
    }
  };
  return { worker, token: claim.token, page, record, send };
}

it('replays the original private reservation and skips confirmed PUTs across worker, page, and another page attempt', async () => {
  const { worker, token, record, send } = await setup();
  await worker.noteSent(1, BATCH, item, token, media.mediaId, 'original');
  await worker.unclaim(1, BATCH, item, token);
  post.mockResolvedValueOnce(targets).mockRejectedValueOnce(new UploadHttpError(503, 'Unavailable'));
  await expect(send()).rejects.toMatchObject({ status: 503, reservation: { ...media, sessionKey: null } });
  expect(await worker.item(1, BATCH, item)).toMatchObject({ entry: { sent: { mediaId: media.mediaId, steps: ['original', 'display', 'thumbnail'] } } });
  await expect(send()).resolves.toEqual({ id: media.mediaId, ulid: media.mediaUlid });
  expect(post.mock.calls.map(([url]) => url)).toEqual(['/api/uploads', '/api/media/42/complete', '/api/uploads', '/api/media/42/complete']);
  expect(post.mock.calls[0]?.[1]).toMatchObject({ destination: null, upload_request_id: record.requestId });
  expect(post.mock.calls[2]?.[1]).toEqual(post.mock.calls[0]?.[1]);
  expect(put.mock.calls.map(([url]) => url)).toEqual(['display', 'thumbnail']);
  expect(await worker.item(1, BATCH, item)).toEqual({ finished: media });
});

it('still finds the completion if a message settled the tile while the page waited for its Web Lock', async () => {
  const { worker, token, page } = await setup();
  await worker.finish(1, BATCH, item, token, media);
  page.markFinished(item);
  const claim = await page.claim(item, new AbortController().signal);
  expect(claim.finished).toEqual(media);
});

it('retires a canceled reservation so a later retry cannot reuse its request id', async () => {
  const { worker, token, send } = await setup();
  await worker.unclaim(1, BATCH, item, token);
  put.mockRejectedValueOnce(new DOMException('Canceled', 'AbortError'));
  await expect(send()).rejects.toMatchObject({ canceled: true });
  expect(post.mock.calls.map(([url]) => url)).toEqual(['/api/uploads', '/api/media/42/cancel-upload']);
  expect(await worker.item(1, BATCH, item)).toMatchObject({ entry: { prepared: null } });
});
