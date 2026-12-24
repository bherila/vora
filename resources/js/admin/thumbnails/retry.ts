import { t } from '@/lib/i18n';

/**
 * Requests and retries for the admin thumbnail rebuild page
 * (docs/media/thumbnail-rebuild.md). A long scan or "Fix all" run makes
 * hundreds of requests, so a rate limit (429) or a passing gateway or
 * maintenance answer (502, 503, 504) is waited out and retried a few times
 * instead of failing the item. Other client errors (a 409 stale or 422 refused
 * rebuild) are final: their message is the item's error.
 */

/** Answers that mean "try again later"; each caller picks which it retries. */
export const NOT_PROCESSED_STATUSES: readonly number[] = [429, 503];
export const TRANSIENT_STATUSES: readonly number[] = [429, 502, 503, 504];

const DEFAULT_RETRIES = 3;
const DEFAULT_BASE_MS = 1000;
/** No single wait is longer than this, whatever Retry-After asks for. */
export const MAX_RETRY_WAIT_MS = 30_000;

export interface HeaderReader {
  get: (name: string) => string | null;
}

/** A JSON answer with its status, whatever the status. */
export interface ApiResponse {
  ok: boolean;
  status: number;
  data: unknown;
  headers?: HeaderReader;
}

export interface RetryOptions {
  signal: AbortSignal;
  /** HTTP statuses worth another attempt. */
  retryStatuses: readonly number[];
  /** Whether a request that never got an answer (a network error) is retried. */
  retryNetworkErrors: boolean;
  /** Further attempts after the first (default 3). */
  retries?: number;
  baseMs?: number;
  maxWaitMs?: number;
  random?: () => number;
  now?: () => number;
  /** Told before each wait, e.g. to show "Waiting to retry". */
  onRetry?: (attempt: number, waitMs: number) => void;
}

export function abortError(): DOMException {
  return new DOMException('Stopped.', 'AbortError');
}

export function isAbortError(error: unknown): boolean {
  return error instanceof DOMException && error.name === 'AbortError';
}

/** Resolves after `ms`, or rejects at once when the signal aborts. */
export function waitFor(ms: number, signal: AbortSignal): Promise<void> {
  if (signal.aborted) return Promise.reject(abortError());
  if (ms <= 0) return Promise.resolve();
  return new Promise((resolve, reject) => {
    const abort = (): void => {
      clearTimeout(timer);
      reject(abortError());
    };
    const timer = setTimeout(() => {
      signal.removeEventListener('abort', abort);
      resolve();
    }, ms);
    signal.addEventListener('abort', abort, { once: true });
  });
}

/** Retry-After in milliseconds (delta-seconds or an HTTP-date), or null. */
export function parseRetryAfter(value: string | null, now: number): number | null {
  if (value === null || value.trim() === '') return null;
  const trimmed = value.trim();
  if (/^\d+$/.test(trimmed)) return Number(trimmed) * 1000;
  const date = Date.parse(trimmed);
  if (Number.isNaN(date)) return null;
  return Math.max(0, date - now);
}

/**
 * How long to wait before retry number `attempt` (0 for the first retry):
 * Retry-After when the server sent one, otherwise exponential backoff with
 * jitter (half fixed, half random). Never longer than `maxWaitMs`.
 */
export function retryDelayMs(
  attempt: number,
  retryAfter: string | null,
  { baseMs = DEFAULT_BASE_MS, maxWaitMs = MAX_RETRY_WAIT_MS, random = Math.random, now = Date.now }: Pick<RetryOptions, 'baseMs' | 'maxWaitMs' | 'random' | 'now'> = {},
): number {
  const asked = parseRetryAfter(retryAfter, now());
  if (asked !== null) return Math.min(asked, maxWaitMs);
  const ceiling = Math.min(baseMs * 2 ** attempt, maxWaitMs);
  return Math.round(ceiling / 2 + random() * (ceiling / 2));
}

/**
 * Runs `request` and retries it while it answers one of `retryStatuses` (or,
 * when allowed, fails without an answer), up to `retries` more times. Resolves
 * with the last answer, retried or not, so the caller reads its message;
 * rejects with the last network error, or an AbortError as soon as the signal
 * aborts (no request is made after that).
 */
export async function withRetry<T extends { status: number; headers?: HeaderReader }>(
  request: () => Promise<T>,
  options: RetryOptions,
): Promise<T> {
  const retries = options.retries ?? DEFAULT_RETRIES;
  for (let attempt = 0; ; attempt += 1) {
    if (options.signal.aborted) throw abortError();
    let retryAfter: string | null = null;
    try {
      const response = await request();
      if (!options.retryStatuses.includes(response.status) || attempt >= retries) return response;
      retryAfter = response.headers?.get('Retry-After') ?? null;
    } catch (error) {
      if (options.signal.aborted || isAbortError(error)) throw error;
      if (!options.retryNetworkErrors || attempt >= retries) throw error;
    }
    const wait = retryDelayMs(attempt, retryAfter, options);
    options.onRetry?.(attempt + 1, wait);
    await waitFor(wait, options.signal);
  }
}

function csrfToken(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

/**
 * A same-origin JSON request that resolves with the status, body and headers
 * whatever the status (fetchWrapper's get() hides the status and headers that
 * retrying needs). Rejects only when no answer arrived or the signal aborted.
 */
export async function requestJson(method: 'GET' | 'POST', url: string, body?: unknown, signal?: AbortSignal): Promise<ApiResponse> {
  const response = await fetch(url, {
    method,
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-CSRF-TOKEN': csrfToken(),
      ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
    },
    ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    ...(signal === undefined ? {} : { signal }),
  });
  const text = await response.text();
  let data: unknown = null;
  if (text !== '') {
    try {
      data = JSON.parse(text) as unknown;
    } catch {
      // An HTML error page (a gateway failure) still carries its status.
      data = text;
    }
  }
  return { ok: response.ok, status: response.status, data, headers: response.headers };
}

/** The server's message for a failed answer, or `fallback`. */
export function messageOf(response: ApiResponse, fallback: string): string {
  const data = response.data as { message?: unknown } | string | null;
  if (typeof data === 'string' && data !== '' && data.length < 300 && !data.trimStart().startsWith('<')) return data;
  if (data !== null && typeof data === 'object' && typeof data.message === 'string' && data.message !== '') return data.message;
  if (response.status === 429) return t('Too many requests. Wait a minute and try again.');
  if ([502, 503, 504].includes(response.status)) return t('The server is unavailable (:status). Try again later.', { status: response.status });
  return fallback;
}
