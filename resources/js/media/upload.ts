import { t } from '@/lib/i18n';
import { retryAfterMs, UploadHttpError } from '@/media/uploadRequest';
import { isPaused, watchRequest } from '@/media/uploadWatch';

/**
 * PUT a file to a presigned URL using XHR so we can report progress (the fetch
 * API does not expose upload progress). The headers must be exactly those the
 * URL was signed with (returned by the API alongside the URL), otherwise R2
 * rejects the signature.
 */
interface PutToSignedUrlOptions {
  signal?: AbortSignal;
}

interface SignedUploadResult {
  etag: string | null;
}

interface SignedPart {
  part_number: number;
  url: string;
  headers: Record<string, string>;
}

export interface MultipartPartToSign {
  partNumber: number;
  sizeBytes: number;
}

export interface CompletedMultipartPart {
  part_number: number;
  etag: string;
}

export interface MultipartUploadSession {
  mediaId: number;
  /** The reserved media's public id, kept so a resumed upload can still be submitted. */
  mediaUlid?: string;
  uploadId: string;
  partSizeBytes: number;
  completedParts: CompletedMultipartPart[];
  createdAt: string;
  /** Publication settings verified before this session can resume. */
  context?: string;
}

interface UploadMultipartFileOptions {
  sessionKey: string;
  session: MultipartUploadSession;
  presignParts: (parts: MultipartPartToSign[]) => Promise<SignedPart[]>;
  complete: (parts: CompletedMultipartPart[]) => Promise<void>;
  abort: () => Promise<void>;
  onProgress: (fraction: number) => void;
  signal?: AbortSignal;
}

const MAX_ATTEMPTS = 6;
const MAX_BACKOFF_MS = 20_000;

export function putToSignedUrl(
  url: string,
  file: Blob,
  headers: Record<string, string>,
  onProgress: (fraction: number) => void,
  options: PutToSignedUrlOptions = {},
): Promise<void> {
  return putBlobToSignedUrl(url, file, headers, onProgress, options).then(() => {});
}

export function saveMultipartSession(key: string, session: MultipartUploadSession): void {
  window.localStorage.setItem(key, JSON.stringify(session));
}

export function readMultipartSession(key: string): MultipartUploadSession | null {
  const raw = window.localStorage.getItem(key);
  if (!raw) {
    return null;
  }

  try {
    const parsed = JSON.parse(raw) as Partial<MultipartUploadSession>;
    if (
      typeof parsed.mediaId === 'number'
      && typeof parsed.uploadId === 'string'
      && typeof parsed.partSizeBytes === 'number'
      && Array.isArray(parsed.completedParts)
    ) {
      return {
        mediaId: parsed.mediaId,
        uploadId: parsed.uploadId,
        partSizeBytes: parsed.partSizeBytes,
        completedParts: parsed.completedParts.filter(isCompletedPart),
        createdAt: typeof parsed.createdAt === 'string' ? parsed.createdAt : new Date().toISOString(),
        ...(typeof parsed.context === 'string' ? { context: parsed.context } : {}),
        ...(typeof parsed.mediaUlid === 'string' ? { mediaUlid: parsed.mediaUlid } : {}),
      };
    }
  } catch {
    /* ignore corrupt resume state */
  }

  window.localStorage.removeItem(key);
  return null;
}

export function removeMultipartSession(key: string): void {
  window.localStorage.removeItem(key);
}

export async function uploadMultipartFile(file: File, options: UploadMultipartFileOptions): Promise<void> {
  const totalParts = Math.ceil(file.size / options.session.partSizeBytes);
  const completed = new Map<number, CompletedMultipartPart>(
    options.session.completedParts.map((part) => [part.part_number, part]),
  );

  const persist = (): void => {
    saveMultipartSession(options.sessionKey, {
      ...options.session,
      completedParts: Array.from(completed.values()).sort((a, b) => a.part_number - b.part_number),
    });
  };

  try {
    for (let partNumber = 1; partNumber <= totalParts; partNumber += 1) {
      if (completed.has(partNumber)) {
        reportMultipartProgress(file, options.session.partSizeBytes, completed.size, 0, options.onProgress);
        continue;
      }

      const start = (partNumber - 1) * options.session.partSizeBytes;
      const end = Math.min(start + options.session.partSizeBytes, file.size);
      const blob = file.slice(start, end);
      const result = await withRetries(async () => {
        const [part] = await options.presignParts([{ partNumber, sizeBytes: blob.size }]);
        if (!part) throw new Error(t('Upload part could not be signed.'));
        return putBlobToSignedUrl(
          part.url,
          blob,
          part.headers,
          (fraction) => reportMultipartProgress(file, options.session.partSizeBytes, completed.size, blob.size * fraction, options.onProgress),
          putOptions(options.signal),
        );
      }, options.signal);

      if (!result.etag) {
        throw new Error(t('Upload part completed without an ETag. Check the bucket CORS expose headers.'));
      }

      completed.set(partNumber, { part_number: partNumber, etag: result.etag });
      persist();
      reportMultipartProgress(file, options.session.partSizeBytes, completed.size, 0, options.onProgress);
    }

    options.signal?.throwIfAborted();
    // The caller retries only the idempotent API step, never its derivative uploads.
    await options.complete(Array.from(completed.values()).sort((a, b) => a.part_number - b.part_number));
    removeMultipartSession(options.sessionKey);
    options.onProgress(1);
  } catch (err) {
    // A pause is an internal restart: confirmed parts and the session survive.
    if (isAbortError(err) && !isPaused(options.signal)) {
      await options.abort().catch(() => {});
      removeMultipartSession(options.sessionKey);
    }

    throw err;
  }
}

function putBlobToSignedUrl(
  url: string,
  file: Blob,
  headers: Record<string, string>,
  onProgress: (fraction: number) => void,
  options: PutToSignedUrlOptions = {},
): Promise<SignedUploadResult> {
  return new Promise<SignedUploadResult>((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('PUT', url, true);
    for (const [name, value] of Object.entries(headers)) {
      if (name.toLowerCase() === 'content-length') {
        continue;
      }

      xhr.setRequestHeader(name, value);
    }

    // A mobile network can disappear without an error or an offline event.
    // Limit inactivity, not the total transfer time of a large file. The page
    // can trip the same watchdog early after a suspension (uploadWatch.ts).
    let timer: number;
    const stall = (): void => {
      window.clearTimeout(timer);
      reject(new UploadHttpError(408, t('Upload stalled.')));
      xhr.abort();
    };
    const activity = watchRequest(options.signal, stall);
    const watch = (): void => {
      window.clearTimeout(timer);
      activity.touch();
      timer = window.setTimeout(stall, 60_000);
    };
    xhr.upload.onprogress = (event) => {
      watch();
      if (event.lengthComputable) {
        onProgress(event.loaded / event.total);
      }
    };

    xhr.onload = () => {
      if (xhr.status >= 200 && xhr.status < 300) {
        resolve({ etag: xhr.getResponseHeader('ETag') });
      } else {
        reject(new UploadHttpError(xhr.status, t('Upload failed (HTTP :status).', { status: xhr.status }), false, null, retryAfterMs(xhr.getResponseHeader('Retry-After'))));
      }
    };

    const abort = (): void => {
      xhr.abort();
      reject(new DOMException('Upload canceled.', 'AbortError'));
    };

    if (options.signal?.aborted) {
      activity.done();
      abort();
      return;
    }

    options.signal?.addEventListener('abort', abort, { once: true });
    xhr.onerror = () => reject(new UploadHttpError(0, t('Upload failed: network error.')));
    xhr.onabort = () => reject(new DOMException('Upload canceled.', 'AbortError'));
    xhr.onloadend = () => {
      window.clearTimeout(timer);
      activity.done();
      options.signal?.removeEventListener('abort', abort);
    };
    watch();
    xhr.send(file);
  });
}

function isCompletedPart(value: unknown): value is CompletedMultipartPart {
  if (typeof value !== 'object' || value === null) {
    return false;
  }

  const candidate = value as Partial<CompletedMultipartPart>;
  return typeof candidate.part_number === 'number' && typeof candidate.etag === 'string';
}

function putOptions(signal: AbortSignal | undefined): PutToSignedUrlOptions {
  return signal ? { signal } : {};
}

function reportMultipartProgress(
  file: File,
  partSizeBytes: number,
  completedPartCount: number,
  activePartLoadedBytes: number,
  onProgress: (fraction: number) => void,
): void {
  const completedBytes = Math.min(completedPartCount * partSizeBytes, file.size);
  onProgress(Math.min(1, (completedBytes + activePartLoadedBytes) / file.size));
}

/** Retry transient failures, pausing while offline without spending attempts. */
export async function withRetries<T>(operation: () => Promise<T>, signal?: AbortSignal): Promise<T> {
  let lastError: unknown;
  for (let attempt = 1; attempt <= MAX_ATTEMPTS; attempt += 1) {
    signal?.throwIfAborted();
    await waitUntilOnline(signal);
    signal?.throwIfAborted();
    try {
      return await operation();
    } catch (err) {
      if (isAbortError(err) || (err instanceof UploadHttpError && err.status < 500 && ![0, 408, 429].includes(err.status))) {
        throw err;
      }
      lastError = err;
      if (attempt < MAX_ATTEMPTS) {
        const cap = Math.min(1000 * 2 ** (attempt - 1), MAX_BACKOFF_MS);
        const wait = err instanceof UploadHttpError ? err.retryAfter : 0;
        // A timeout larger than the browser accepts would fire immediately.
        if (wait > 2_147_483_647 - cap) throw err;
        await delay(wait + Math.round(cap * (0.5 + Math.random() / 2)), signal);
      }
    }
  }
  throw lastError instanceof Error ? lastError : new Error(t('Upload failed.'));
}

/** A suspended or restored page can miss the online event: look again on return and now and then. */
const ONLINE_RECHECK_MS = 15_000;
const RECHECK_EVENTS = ['online', 'visibilitychange', 'pageshow'] as const;

function waitUntilOnline(signal?: AbortSignal): Promise<void> {
  signal?.throwIfAborted();
  if (navigator.onLine !== false) return Promise.resolve();
  return new Promise((resolve, reject) => {
    const cleanup = (): void => {
      for (const name of RECHECK_EVENTS) window.removeEventListener(name, check);
      document.removeEventListener('visibilitychange', check);
      window.clearInterval(poll);
      signal?.removeEventListener('abort', abort);
    };
    const check = (): void => {
      if (navigator.onLine === false) return;
      cleanup();
      resolve();
    };
    const abort = (): void => { cleanup(); reject(new DOMException('Upload canceled.', 'AbortError')); };
    for (const name of RECHECK_EVENTS) window.addEventListener(name, check);
    document.addEventListener('visibilitychange', check);
    const poll = window.setInterval(check, ONLINE_RECHECK_MS);
    signal?.addEventListener('abort', abort, { once: true });
  });
}

function delay(ms: number, signal?: AbortSignal): Promise<void> {
  signal?.throwIfAborted();
  return new Promise((resolve, reject) => {
    const timeoutId = window.setTimeout(() => {
      signal?.removeEventListener('abort', abort);
      resolve();
    }, ms);
    const abort = (): void => {
      window.clearTimeout(timeoutId);
      reject(new DOMException('Upload canceled.', 'AbortError'));
    };
    signal?.addEventListener('abort', abort, { once: true });
  });
}

function isAbortError(err: unknown): boolean {
  return err instanceof DOMException && err.name === 'AbortError';
}
