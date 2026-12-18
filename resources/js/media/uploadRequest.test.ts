import { DESTINATION_UNAVAILABLE, findPrivateUploadDuplicates, isDestinationUnavailable, postUpload, UploadHttpError } from '@/media/uploadRequest';

const originalFetch = globalThis.fetch;
const request = jest.fn<ReturnType<typeof fetch>, Parameters<typeof fetch>>();

function response(body: unknown, status = 200): Response {
  return { ok: status < 300, status, statusText: '', text: async () => JSON.stringify(body) } as Response;
}

beforeEach(() => {
  request.mockReset();
  globalThis.fetch = request;
});

afterAll(() => {
  globalThis.fetch = originalFetch;
});

const hash = 'c'.repeat(64);

test('the private duplicate check sends the destination and reads matches', async () => {
  request.mockResolvedValue(response({ duplicates: [hash], matches: { [hash]: [{ ulid: '01HZOLD0000000000000000000', where: 'event', reusable: false }] } }));
  const result = await findPrivateUploadDuplicates({ hashes: [hash], destination: { kind: 'profile' }, character_id: null }, new AbortController().signal);

  expect(request).toHaveBeenCalledWith('/api/uploads/duplicates', expect.objectContaining({ method: 'POST' }));
  expect(JSON.parse(request.mock.calls[0]?.[1]?.body as string)).toEqual({ hashes: [hash], destination: { kind: 'profile' }, character_id: null });
  expect(result?.duplicates).toEqual(new Set([hash]));
  expect(result?.matches.get(hash)).toEqual([{ ulid: '01HZOLD0000000000000000000', where: 'event', reusable: false }]);
});

test('a failed check returns null, leaving the reserve to refuse duplicates', async () => {
  request.mockResolvedValue(response({ message: 'Too many requests.' }, 429));
  await expect(findPrivateUploadDuplicates({ hashes: [hash], destination: { kind: 'profile' } }, new AbortController().signal)).resolves.toBeNull();
});

test('a duplicate reserve error carries the copy already there', async () => {
  request.mockResolvedValue(response({ success: false, message: 'You have already uploaded this file.', duplicate: { ulid: '01HZOLD0000000000000000000', title: null, where: 'library', reusable: true } }, 409));
  const error = await postUpload('/api/uploads', {}).catch((caught: unknown) => caught);
  expect(error).toBeInstanceOf(UploadHttpError);
  expect(error).toMatchObject({ status: 409, duplicate: true, duplicateMatch: { ulid: '01HZOLD0000000000000000000', where: 'library', reusable: true } });
});

test('a destination turned off on the site is told apart from other refusals', async () => {
  request.mockResolvedValue(response({ success: false, code: DESTINATION_UNAVAILABLE, feature: 'events', message: 'Events are turned off on this site.' }, 403));
  const error = await postUpload('/api/uploads', {}).catch((caught: unknown) => caught);
  expect(error).toMatchObject({ status: 403, code: DESTINATION_UNAVAILABLE, message: 'Events are turned off on this site.' });
  expect(isDestinationUnavailable(error)).toBe(true);

  request.mockResolvedValue(response({ success: false, message: 'Forbidden.' }, 403));
  const other = await postUpload('/api/uploads', {}).catch((caught: unknown) => caught);
  expect(other).toMatchObject({ status: 403, code: null });
  expect(isDestinationUnavailable(other)).toBe(false);
});
