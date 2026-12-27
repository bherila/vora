import { t } from '@/lib/i18n';
import { watchRequest } from '@/media/uploadWatch';

/** One of the owner's own uploads with the same bytes (POST /api/uploads/duplicates, or a reserve's 409). */
export interface DuplicateMatch {
  ulid: string;
  /** event, library, not_submitted, persona or profile. */
  where: string;
  library_item_ulid?: string;
  /** Whether Submit to this destination can include it in place of a new copy. */
  reusable: boolean;
}

function readDuplicateMatch(value: unknown): DuplicateMatch | null {
  if (typeof value !== 'object' || value === null) return null;
  const { ulid, where, reusable, library_item_ulid } = value as Record<string, unknown>;
  return typeof ulid === 'string' ? {
    ulid, where: typeof where === 'string' ? where : 'profile', reusable: reusable === true,
    ...(typeof library_item_ulid === 'string' ? { library_item_ulid } : {}),
  } : null;
}

// Both the upload API and storage may return seconds or an HTTP date.
export function retryAfterMs(value?: string | null): number {
  if (!value) return 0;
  const ms = /^\d+$/.test(value) ? Number(value) * 1000 : Date.parse(value) - Date.now();
  return Number.isFinite(ms) && ms > 0 ? ms : 0;
}

/** The server's `code` when a destination's site feature was turned off (App\Exceptions\UploadDestinationUnavailable). */
export const DESTINATION_UNAVAILABLE = 'destination_unavailable';

/** Upload failures retain their status so permanent errors are never retried. */
export class UploadHttpError extends Error {
  /** A 409 duplicate's details, when the server named the copy already there. */
  constructor(readonly status: number, message: string, readonly duplicate = false, readonly duplicateMatch: DuplicateMatch | null = null, readonly retryAfter = 0,
    /** The server's machine-readable reason, such as DESTINATION_UNAVAILABLE. */
    readonly code: string | null = null) {
    super(message);
    this.name = 'UploadHttpError';
  }
}

/** Whether an upload request was refused because its destination's feature is off. */
export function isDestinationUnavailable(error: unknown): boolean {
  return typeof error === 'object' && error !== null && (error as { code?: unknown }).code === DESTINATION_UNAVAILABLE;
}

/** JSON POST for upload endpoints, with cancellation and status-aware errors. */
export function postUpload<T>(url: string, body: unknown, signal?: AbortSignal, timeoutMs = 60_000): Promise<T> {
  return requestUpload<T>(url, body, signal, timeoutMs);
}

/** JSON GET with the same errors, for reading upload state (never a write). */
export function getUpload<T>(url: string, signal?: AbortSignal, timeoutMs = 30_000): Promise<T> {
  return requestUpload<T>(url, undefined, signal, timeoutMs);
}

async function requestUpload<T>(url: string, body: unknown, signal: AbortSignal | undefined, timeoutMs: number): Promise<T> {
  signal?.throwIfAborted();
  const controller = new AbortController();
  const cancel = (): void => controller.abort();
  signal?.addEventListener('abort', cancel, { once: true });
  const timer = setTimeout(cancel, timeoutMs);
  // A response a suspended phone never received is reported as a timeout.
  const watch = watchRequest(signal, cancel);
  try {
    return await sendUpload<T>(url, body, controller.signal);
  } catch (error) {
    if (controller.signal.aborted && !signal?.aborted) throw new UploadHttpError(408, t('Upload request timed out.'));
    // A dropped connection keeps a status, so it is classed as transient.
    if (error instanceof TypeError) throw new UploadHttpError(0, error.message || t('Network error.'));
    throw error;
  } finally {
    watch.done();
    clearTimeout(timer);
    signal?.removeEventListener('abort', cancel);
  }
}

async function sendUpload<T>(url: string, body: unknown, signal: AbortSignal): Promise<T> {
  const response = await fetch(url, {
    method: body === undefined ? 'GET' : 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      ...(body === undefined ? {} : { 'Content-Type': 'application/json' }),
      'X-Requested-With': 'XMLHttpRequest',
      'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '',
    },
    ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    signal,
  });
  return readUploadResponse<T>(response);
}

/**
 * An upload API response as data, or an UploadHttpError with its status,
 * duplicate details and Retry-After. Shared with the service worker.
 */
export async function readUploadResponse<T>(response: Response): Promise<T> {
  const text = await response.text();
  let data: unknown = null;
  try {
    data = text ? JSON.parse(text) : null;
  } catch {
    // HTML errors still carry their HTTP status (e.g. a gateway failure).
  }
  if (!response.ok) {
    const message = typeof data === 'object' && data !== null && 'message' in data && typeof data.message === 'string'
      ? data.message : response.statusText || t('Upload request failed.');
    const duplicate = response.status === 409 && typeof data === 'object' && data !== null && 'duplicate' in data && !!data.duplicate;
    const code = typeof data === 'object' && data !== null && 'code' in data && typeof data.code === 'string' ? data.code : null;
    throw new UploadHttpError(response.status, message, duplicate, duplicate ? readDuplicateMatch((data as { duplicate: unknown }).duplicate) : null, retryAfterMs(response.headers?.get('Retry-After')), code);
  }
  return data as T;
}

/** A failed lookup leaves the selection intact. Reservations still check the hash. */
export async function findUploadDuplicates(url: string, hashes: string[], signal: AbortSignal): Promise<Set<string> | null> {
  try {
    const response = await postUpload<{ duplicates: string[] }>(url, { hashes }, signal, 15_000);
    return Array.isArray(response?.duplicates) ? new Set(response.duplicates) : null;
  } catch {
    return null;
  }
}

export interface PrivateDuplicateCheck {
  /** Hashes a reserve to this destination would refuse. */
  duplicates: Set<string>;
  /** The owner's own uploads for each hash. */
  matches: Map<string, DuplicateMatch[]>;
}

/**
 * The selection check for upload-now, share-on-Submit. Null when the lookup
 * fails: the files are then reserved anyway, and the reserve checks each hash.
 */
export async function findPrivateUploadDuplicates(
  body: { hashes: string[]; destination: unknown; character_id?: number | null },
  signal: AbortSignal,
): Promise<PrivateDuplicateCheck | null> {
  try {
    const response = await postUpload<{ duplicates?: unknown; matches?: unknown }>('/api/uploads/duplicates', body, signal, 15_000);
    if (!Array.isArray(response?.duplicates)) return null;
    const matches = new Map<string, DuplicateMatch[]>();
    if (typeof response.matches === 'object' && response.matches !== null) {
      for (const [hash, rows] of Object.entries(response.matches)) {
        if (Array.isArray(rows)) matches.set(hash, rows.map(readDuplicateMatch).filter((row): row is DuplicateMatch => row !== null));
      }
    }
    return { duplicates: new Set(response.duplicates.filter((hash): hash is string => typeof hash === 'string')), matches };
  } catch {
    return null;
  }
}
