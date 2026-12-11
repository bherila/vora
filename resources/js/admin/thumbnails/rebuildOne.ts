/**
 * One derivative rebuild, run in the administrator's browser
 * (docs/media/thumbnail-rebuild.md): start it on the server, read the source
 * through the app's own authorized route, build the JPEG with the same code an
 * upload uses, PUT it to the presigned URL, and ask the server to verify and
 * swap it in. Every network and image step is injectable for tests.
 */

import { fetchWrapper } from '@/fetchWrapper';
import { prepareHeifPhoto } from '@/media/heifPhoto';
import { generatePhotoThumbnail } from '@/media/imageProcessing';
import { safeInternalUrl } from '@/security/dom-url';

export type DerivativeKind = 'thumbnail';
export type DerivativeMethod = 'photo_thumbnail' | 'heif_preview';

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

interface ApiResponse {
  ok: boolean;
  status: number;
  data: unknown;
}

export interface RebuildDeps {
  post: (url: string, body: unknown) => Promise<ApiResponse>;
  fetch: (url: string, init: RequestInit) => Promise<Response>;
  derive: (method: DerivativeMethod, source: File, signal: AbortSignal) => Promise<Blob>;
}

async function deriveInBrowser(method: DerivativeMethod, source: File, signal: AbortSignal): Promise<Blob> {
  if (method === 'heif_preview') return (await prepareHeifPhoto(source, signal)).preview;
  return await generatePhotoThumbnail(source);
}

export const browserRebuildDeps: RebuildDeps = {
  post: (url, body) => fetchWrapper.postResponse(url, body),
  fetch: (url, init) => fetch(url, init),
  derive: deriveInBrowser,
};

function messageOf(response: ApiResponse, fallback: string): string {
  const data = response.data as { message?: unknown } | string | null;
  if (typeof data === 'string' && data !== '' && data.length < 300) return data;
  if (data !== null && typeof data === 'object' && typeof data.message === 'string') return data.message;
  return response.status === 429 ? 'Too many requests. Wait a minute and try again.' : fallback;
}

function internal(url: unknown): string {
  const safe = safeInternalUrl(url);
  if (safe === null) throw new Error('The server returned an unexpected URL.');
  return safe;
}

async function readSource(deps: RebuildDeps, started: StartedRebuild, signal: AbortSignal): Promise<File> {
  const response = await deps.fetch(internal(started.source_url), { signal, credentials: 'same-origin', cache: 'no-store' });
  if (!response.ok) throw new Error(response.status === 409 ? 'The media changed since this rebuild started. Scan again.' : 'Could not read the original.');
  const limit = started.media.source_max_bytes;
  if (Number(response.headers.get('Content-Length')) > limit) throw new Error('The original is larger than the upload limit.');
  const blob = await response.blob();
  if (blob.size > limit) throw new Error('The original is larger than the upload limit.');
  return new File([blob], 'source', { type: started.media.mime_type });
}

export async function rebuildOne(
  mediaId: number,
  kind: DerivativeKind,
  signal: AbortSignal,
  step: (label: string) => void,
  deps: RebuildDeps = browserRebuildDeps,
): Promise<void> {
  const start = await deps.post(`/api/admin/media/${mediaId}/derivative-rebuilds`, { kind });
  if (!start.ok) throw new Error(messageOf(start, 'Could not start the rebuild.'));
  const started = (start.data as { data: StartedRebuild }).data;
  signal.throwIfAborted();

  step('Reading original');
  const source = await readSource(deps, started, signal);
  signal.throwIfAborted();

  step('Building');
  const derivative = await deps.derive(started.method, source, signal);
  signal.throwIfAborted();
  if (derivative.type !== 'image/jpeg' || derivative.size < 1 || derivative.size > started.max_bytes) {
    throw new Error('This browser could not build a JPEG within the size limit.');
  }

  step('Uploading');
  const signed = await deps.post(internal(started.upload_url), { size: derivative.size });
  if (!signed.ok) throw new Error(messageOf(signed, 'Could not get an upload URL.'));
  const target = (signed.data as { data: { url: string; headers: Record<string, string> } }).data;
  const put = await deps.fetch(target.url, { method: 'PUT', headers: target.headers, body: derivative, signal, credentials: 'omit' });
  if (!put.ok) throw new Error('Storage refused the upload.');
  signal.throwIfAborted();

  step('Verifying');
  const complete = await deps.post(internal(started.complete_url), {});
  if (!complete.ok) throw new Error(messageOf(complete, 'The server refused the rebuilt file.'));
}
