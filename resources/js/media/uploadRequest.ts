/** Upload failures retain their status so permanent errors are never retried. */
export class UploadHttpError extends Error {
  constructor(readonly status: number, message: string, readonly duplicate = false) {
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
    throw new UploadHttpError(response.status, message, duplicate);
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
