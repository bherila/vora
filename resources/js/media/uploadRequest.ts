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

/** Upload failures retain their status so permanent errors are never retried. */
export class UploadHttpError extends Error {
  /** A 409 duplicate's details, when the server named the copy already there. */
  constructor(readonly status: number, message: string, readonly duplicate = false, readonly duplicateMatch: DuplicateMatch | null = null) {
    super(message);
    this.name = 'UploadHttpError';
  }
}

/** JSON POST for upload endpoints, with cancellation and status-aware errors. */
export async function postUpload<T>(url: string, body: unknown, signal?: AbortSignal): Promise<T> {
  const response = await fetch(url, {
    method: 'POST',
    credentials: 'same-origin',
    headers: {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '',
    },
    body: JSON.stringify(body),
    ...(signal ? { signal } : {}),
  });
  const text = await response.text();
  let data: unknown = null;
  try {
    data = text ? JSON.parse(text) : null;
  } catch {
    // HTML errors still carry their HTTP status (e.g. a gateway failure).
  }
  if (!response.ok) {
    const message = typeof data === 'object' && data !== null && 'message' in data && typeof data.message === 'string'
      ? data.message : response.statusText || 'Upload request failed.';
    const duplicate = response.status === 409 && typeof data === 'object' && data !== null && 'duplicate' in data && !!data.duplicate;
    throw new UploadHttpError(response.status, message, duplicate, duplicate ? readDuplicateMatch((data as { duplicate: unknown }).duplicate) : null);
  }
  return data as T;
}

/** A failed lookup leaves the selection intact. Reservations still check the hash. */
export async function findUploadDuplicates(url: string, hashes: string[], signal: AbortSignal): Promise<Set<string> | null> {
  const controller = new AbortController();
  const abort = () => controller.abort();
  signal.addEventListener('abort', abort);
  const timeout = setTimeout(abort, 15_000);
  try {
    const response = await postUpload<{ duplicates: string[] }>(url, { hashes }, controller.signal);
    return Array.isArray(response?.duplicates) ? new Set(response.duplicates) : null;
  } catch {
    return null;
  } finally {
    clearTimeout(timeout);
    signal.removeEventListener('abort', abort);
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
  const controller = new AbortController();
  const abort = () => controller.abort();
  signal.addEventListener('abort', abort);
  const timeout = setTimeout(abort, 15_000);
  try {
    const response = await postUpload<{ duplicates?: unknown; matches?: unknown }>('/api/uploads/duplicates', body, controller.signal);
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
  } finally {
    clearTimeout(timeout);
    signal.removeEventListener('abort', abort);
  }
}
