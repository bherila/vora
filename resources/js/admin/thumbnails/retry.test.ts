import { type ApiResponse, MAX_RETRY_WAIT_MS, parseRetryAfter, retryDelayMs, TRANSIENT_STATUSES, withRetry } from './retry';

function answer(status: number, retryAfter: string | null = null, data: unknown = null): ApiResponse {
  return { ok: status >= 200 && status < 300, status, data, headers: { get: (name) => (name === 'Retry-After' ? retryAfter : null) } };
}

function sequence(...answers: (ApiResponse | Error)[]): jest.Mock<Promise<ApiResponse>, []> {
  const queue = [...answers];
  return jest.fn(async () => {
    const next = queue.shift();
    if (next === undefined) throw new Error('No more answers');
    if (next instanceof Error) throw next;
    return next;
  });
}

const options = (signal: AbortSignal = new AbortController().signal) => ({
  signal,
  retryStatuses: TRANSIENT_STATUSES,
  retryNetworkErrors: true,
  random: () => 0,
});

afterEach(() => {
  jest.useRealTimers();
});

test('a 429 waits out Retry-After, then the retry succeeds', async () => {
  jest.useFakeTimers();
  const request = sequence(answer(429, '7'), answer(200));
  const result = withRetry(request, options());

  await jest.advanceTimersByTimeAsync(6999);
  expect(request).toHaveBeenCalledTimes(1);
  await jest.advanceTimersByTimeAsync(1);
  await expect(result).resolves.toMatchObject({ status: 200 });
  expect(request).toHaveBeenCalledTimes(2);
});

test('Retry-After as an HTTP-date, and never longer than the cap', () => {
  const now = Date.parse('2026-12-11T10:00:00Z');
  expect(parseRetryAfter('Fri, 11 Dec 2026 10:00:12 GMT', now)).toBe(12_000);
  expect(parseRetryAfter('Fri, 11 Dec 2026 09:59:00 GMT', now)).toBe(0);
  expect(parseRetryAfter('soon', now)).toBeNull();
  expect(retryDelayMs(0, '3600', { now: () => now })).toBe(MAX_RETRY_WAIT_MS);
});

test('without Retry-After it backs off exponentially with jitter, capped', () => {
  expect(retryDelayMs(0, null, { random: () => 0 })).toBe(500);
  expect(retryDelayMs(0, null, { random: () => 1 })).toBe(1000);
  expect(retryDelayMs(2, null, { random: () => 0 })).toBe(2000);
  expect(retryDelayMs(10, null, { random: () => 1 })).toBe(MAX_RETRY_WAIT_MS);
});

test('a 503 is retried three times, then its answer is returned for the caller to report', async () => {
  const request = sequence(answer(503), answer(503), answer(503), answer(503, null, { message: 'Down for maintenance.' }));
  const result = await withRetry(request, { ...options(), baseMs: 1 });

  expect(request).toHaveBeenCalledTimes(4);
  expect(result).toMatchObject({ status: 503, data: { message: 'Down for maintenance.' } });
});

test.each([409, 422, 404, 500])('a %i is final and never retried', async (status) => {
  const request = sequence(answer(status), answer(200));
  await expect(withRetry(request, { ...options(), baseMs: 1 })).resolves.toMatchObject({ status });
  expect(request).toHaveBeenCalledTimes(1);
});

test('a network error is retried only when allowed', async () => {
  const retried = sequence(new TypeError('Failed to fetch'), answer(200));
  await expect(withRetry(retried, { ...options(), baseMs: 1 })).resolves.toMatchObject({ status: 200 });

  const final = sequence(new TypeError('Failed to fetch'), answer(200));
  await expect(withRetry(final, { ...options(), baseMs: 1, retryNetworkErrors: false })).rejects.toThrow('Failed to fetch');
  expect(final).toHaveBeenCalledTimes(1);
});

test('Stop during a wait rejects at once and requests nothing more', async () => {
  jest.useFakeTimers();
  const controller = new AbortController();
  const request = sequence(answer(429, '30'), answer(200));
  const result = withRetry(request, options(controller.signal));
  const settled = jest.fn();
  result.catch(settled);

  await jest.advanceTimersByTimeAsync(1000);
  controller.abort();
  await expect(result).rejects.toMatchObject({ name: 'AbortError' });
  await jest.advanceTimersByTimeAsync(60_000);
  expect(request).toHaveBeenCalledTimes(1);
});
