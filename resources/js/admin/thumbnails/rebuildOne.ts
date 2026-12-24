/**
 * One derivative rebuild, run in the administrator's browser
 * (docs/media/thumbnail-rebuild.md): start it on the server, read the source
 * through the app's own authorized route, build the JPEG with the same code an
 * upload uses, PUT it to the presigned URL, and ask the server to verify and
 * swap it in. Every network and image step is injectable for tests.
 *
 * Each request is retried (retry.ts) while it answers 429, 502, 503 or 504, or
 * gets no answer at all, up to three more times, honouring Retry-After:
 *
 * - start, source and upload signing are safe to repeat: a repeated start
 *   leaves at most an unused rebuild row that `media:prune-orphans` closes,
 *   and signing again only signs the same key again;
 * - the storage PUT sends the same bytes to the same URL, so it is also
 *   retried on 500;
 * - complete is retried as well because the server makes it safe: a completed
 *   rebuild answers success again, and two at once are serialised under the
 *   rebuild row's lock. Only when an earlier attempt got no clear answer can a
 *   retry meet a rebuild that attempt closed; that is reported as unknown.
 *
 * 409 (stale) and 422 (refused) are never retried; their message is the error.
 */

import { t } from '@/lib/i18n';
import { prepareHeifPhoto } from '@/media/heifPhoto';
import { generatePhotoDisplay, generatePhotoThumbnail, isAnimatedImage } from '@/media/imageProcessing';
import { safeInternalUrl } from '@/security/dom-url';

import { type ApiResponse, messageOf, requestJson, type RetryOptions, TRANSIENT_STATUSES, withRetry } from './retry';

export type DerivativeKind = 'thumbnail' | 'display';
/**
 * How the server asks for the JPEG to be made (MediaDerivativeKind::browserMethod):
 * a 480px thumbnail or a 2048px display copy, from an ordinary photo or from a
 * HEIC original, whose display copy is its JPEG preview.
 */
export type DerivativeMethod = 'photo_thumbnail' | 'photo_display' | 'heif_thumbnail' | 'heif_preview';

export interface StartedRebuild {
  rebuild: string;
  kind: DerivativeKind;
  method: DerivativeMethod;
  max_edge: number;
  max_bytes: number;
  source_url: string;
  upload_url: string;
  complete_url: string;
  media: { id: number; mime_type: string; source_max_bytes: number };
}

export interface RebuildDeps {
  post: (url: string, body: unknown, signal?: AbortSignal) => Promise<ApiResponse>;
  fetch: (url: string, init: RequestInit) => Promise<Response>;
  derive: (method: DerivativeMethod, source: File, signal: AbortSignal) => Promise<Blob>;
  /** Overrides for the retry timing (tests). */
  retry?: Pick<RetryOptions, 'retries' | 'baseMs' | 'maxWaitMs' | 'random' | 'now'>;
}

async function deriveInBrowser(method: DerivativeMethod, source: File, signal: AbortSignal): Promise<Blob> {
  switch (method) {
    case 'heif_preview':
      return (await prepareHeifPhoto(source, signal)).preview;
    case 'heif_thumbnail':
      // As an upload does: the thumbnail is made from the HEIC's JPEG preview.
      return await generatePhotoThumbnail((await prepareHeifPhoto(source, signal)).preview);
    case 'photo_display':
      // As an upload does: a still JPEG would replace the animation viewers see.
      if (await isAnimatedImage(source)) throw new Error(t('An animated photo is shown as it is, without a display copy.'));
      return await generatePhotoDisplay(source);
    case 'photo_thumbnail':
      return await generatePhotoThumbnail(source);
  }
  throw new Error(t('This browser cannot build that derivative.'));
}

export const browserRebuildDeps: RebuildDeps = {
  post: (url, body, signal) => requestJson('POST', url, body, signal),
  fetch: (url, init) => fetch(url, init),
  derive: deriveInBrowser,
};

/** Storage answers these for a PUT it did not take; the same bytes can go again. */
const STORAGE_RETRY_STATUSES: readonly number[] = [429, 500, 502, 503, 504];

function retrying(deps: RebuildDeps, signal: AbortSignal, retryStatuses: readonly number[]): RetryOptions {
  return { ...deps.retry, signal, retryStatuses, retryNetworkErrors: true };
}

function internal(url: unknown): string {
  const safe = safeInternalUrl(url);
  if (safe === null) throw new Error(t('The server returned an unexpected URL.'));
  return safe;
}

async function readSource(deps: RebuildDeps, started: StartedRebuild, signal: AbortSignal): Promise<File> {
  const url = internal(started.source_url);
  const response = await withRetry(() => deps.fetch(url, { signal, credentials: 'same-origin', cache: 'no-store' }), retrying(deps, signal, TRANSIENT_STATUSES));
  if (!response.ok) throw new Error(response.status === 409 ? t('The media changed since this rebuild started. Scan again.') : t('Could not read the original.'));
  const limit = started.media.source_max_bytes;
  if (Number(response.headers.get('Content-Length')) > limit) throw new Error(t('The original is larger than the upload limit.'));
  const blob = await response.blob();
  if (blob.size > limit) throw new Error(t('The original is larger than the upload limit.'));
  return new File([blob], 'source', { type: started.media.mime_type });
}

export async function rebuildOne(
  mediaId: number,
  kind: DerivativeKind,
  signal: AbortSignal,
  step: (label: string) => void,
  deps: RebuildDeps = browserRebuildDeps,
): Promise<void> {
  const transient = retrying(deps, signal, TRANSIENT_STATUSES);
  const start = await withRetry(() => deps.post(`/api/admin/media/${mediaId}/derivative-rebuilds`, { kind }, signal), transient);
  if (!start.ok) throw new Error(messageOf(start, t('Could not start the rebuild.')));
  const started = (start.data as { data: StartedRebuild }).data;
  signal.throwIfAborted();

  step(t('Reading original'));
  const source = await readSource(deps, started, signal);
  signal.throwIfAborted();

  step(t('Building'));
  const derivative = await deps.derive(started.method, source, signal);
  signal.throwIfAborted();
  if (derivative.type !== 'image/jpeg' || derivative.size < 1 || derivative.size > started.max_bytes) {
    throw new Error(t('This browser could not build a JPEG within the size limit.'));
  }

  step(t('Uploading'));
  const uploadUrl = internal(started.upload_url);
  const signed = await withRetry(() => deps.post(uploadUrl, { size: derivative.size }, signal), transient);
  if (!signed.ok) throw new Error(messageOf(signed, t('Could not get an upload URL.')));
  const target = (signed.data as { data: { url: string; headers: Record<string, string> } }).data;
  const put = await withRetry(
    () => deps.fetch(target.url, { method: 'PUT', headers: target.headers, body: derivative, signal, credentials: 'omit' }),
    retrying(deps, signal, STORAGE_RETRY_STATUSES),
  );
  if (!put.ok) throw new Error(t('Storage refused the upload.'));
  signal.throwIfAborted();

  step(t('Verifying'));
  // Not aborted mid-request: once asked, the server finishes the swap anyway,
  // and the item should then read as rebuilt rather than stopped.
  const completeUrl = internal(started.complete_url);
  let unanswered = false;
  const complete = await withRetry(async () => {
    try {
      const answer = await deps.post(completeUrl, {});
      if ([502, 504].includes(answer.status)) unanswered = true;
      return answer;
    } catch (error) {
      unanswered = true;
      throw error;
    }
  }, transient);
  if (complete.ok) return;
  const code = (complete.data as { code?: unknown } | null)?.code;
  if (unanswered && code === 'closed') {
    throw new Error(t('The connection dropped while the server was checking this rebuild, and it has since been closed. Scan again to see whether it was rebuilt.'));
  }
  throw new Error(messageOf(complete, t('The server refused the rebuilt file.')));
}
