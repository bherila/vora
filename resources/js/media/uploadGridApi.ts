import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { t } from '@/lib/i18n';
import type { Audience, MediaItem } from '@/media/types';
import { withRetries } from '@/media/upload';
import type { MediaUploadDestination } from '@/media/uploadDestination';
import type { ServerUploadDestination } from '@/media/uploadMediaFile';
import { getUpload, isDestinationUnavailable, postUpload } from '@/media/uploadRequest';

/** The server's most ulids per Submit call (SubmitUploadsRequest::MAX_MEDIA). */
export const SUBMIT_CHUNK = 100;

/** Null while an Event or collection still has to be chosen. */
export function serverDestination(destination: MediaUploadDestination): ServerUploadDestination | null {
  switch (destination.kind) {
    case 'profile': return { kind: 'profile' };
    case 'library': return { kind: 'collection', ulid: null };
    case 'event': return destination.ulid ? { kind: 'event', ulid: destination.ulid } : null;
    case 'collection': return destination.ulid ? { kind: 'collection', ulid: destination.ulid } : null;
  }
}

/** The page's destination for a batch the server stored (resume). */
export function pageDestination(destination: { kind: string; ulid: string | null }): MediaUploadDestination | null {
  switch (destination.kind) {
    case 'profile': return { kind: 'profile' };
    case 'event': return destination.ulid ? { kind: 'event', ulid: destination.ulid } : null;
    case 'collection': return destination.ulid ? { kind: 'collection', ulid: destination.ulid } : { kind: 'library' };
    default: return null;
  }
}

export function newUuid(): string {
  if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') return crypto.randomUUID();
  // RFC 4122 v4 from getRandomValues, for browsers without randomUUID.
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6]! & 0x0f) | 0x40;
  bytes[8] = (bytes[8]! & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/** A session that still has files not submitted (GET /api/uploads/batches). */
export interface UnsubmittedBatch {
  upload_batch: string;
  discarded?: boolean | null;
  destination: { kind: string; ulid: string | null; name: string | null };
  updated_at: string | null;
  not_submitted_count: number;
  pending_count: number;
  submitted_count: number;
}

export async function fetchUnsubmittedBatches(): Promise<UnsubmittedBatch[]> {
  const response = await fetchWrapper.get('/api/uploads/batches') as { data?: UnsubmittedBatch[] };
  return Array.isArray(response?.data) ? response.data : [];
}

interface BatchPage {
  batch?: UnsubmittedBatch;
  data: MediaItem[];
  meta: { last_page: number; total?: number };
}

export async function fetchBatchPage(batch: string, page = 1): Promise<BatchPage> {
  const response = await fetchWrapper.get(`/api/uploads/batches/${encodeURIComponent(batch)}?page=${page}`) as BatchPage;
  if (!Array.isArray(response?.data) || !response.meta) throw new Error(t('Could not confirm the remaining uploads.'));
  return response;
}

/** Never present a partial snapshot as the whole batch. A concurrent
 * Submit can move rows across page boundaries during recovery. */
export async function fetchBatchMedia(batch: string): Promise<{ items: MediaItem[]; summary?: UnsubmittedBatch }> {
  const items: MediaItem[] = [];
  const changed = new Error(t('These uploads changed. Reload to check which files remain.'));
  const first = await fetchBatchPage(batch);
  for (let page = 1; page <= first.meta.last_page; page++) {
    const current = page === 1 ? first : await fetchBatchPage(batch, page);
    if (current.meta.total !== first.meta.total || current.meta.last_page !== first.meta.last_page
      || current.batch?.submitted_count !== first.batch?.submitted_count
      || (current.batch && current.batch.not_submitted_count !== current.meta.total)) throw changed;
    items.push(...current.data);
  }
  if ((first.meta.total !== undefined && items.length !== first.meta.total)
    || new Set(items.map((item) => item.id)).size !== items.length) throw changed;
  return { items, ...(first.batch ? { summary: first.batch } : {}) };
}

/** Pages read when checking a batch after the page returns (100 rows each). */
const MAX_STATE_PAGES = 20;

/** What the server holds for a batch, read after a suspension. */
export interface BatchState {
  summary: UnsubmittedBatch | null;
  /** Unsubmitted rows by media id, true once ready. Null when only the summary was needed. */
  rows: Map<number, boolean> | null;
  /** Every page agreed, so a row missing from rows is really gone. */
  complete: boolean;
}

/**
 * One bounded read of the batch: its counts, then its rows only when the
 * caller needs them. Bounded retries honor Retry-After and offline waits.
 * Errors keep their HTTP status (401 sign-in, 404 not this account's batch).
 */
export async function readBatchState(batch: string, needRows: (summary: UnsubmittedBatch | null) => boolean, signal?: AbortSignal): Promise<BatchState> {
  const read = (page: number): Promise<BatchPage> => withRetries(async () => {
    const response = await getUpload<BatchPage>(`/api/uploads/batches/${encodeURIComponent(batch)}?page=${page}`, signal);
    if (!Array.isArray(response?.data) || !response.meta) throw new Error(t('Could not confirm the remaining uploads.'));
    return response;
  }, signal);
  const first = await read(1);
  const summary = first.batch ?? null;
  if (!needRows(summary)) return { summary, rows: null, complete: false };
  const rows = new Map<number, boolean>();
  let complete = first.meta.last_page <= MAX_STATE_PAGES;
  for (let page = 1; page <= Math.min(first.meta.last_page, MAX_STATE_PAGES); page++) {
    const current = page === 1 ? first : await read(page);
    // A Submit or delete elsewhere moves rows between pages. A row can then
    // be missed, so absence proves nothing; a row that is present still counts.
    if (current.meta.total !== first.meta.total || current.meta.last_page !== first.meta.last_page
      || current.batch?.submitted_count !== summary?.submitted_count
      || (current.batch && current.batch.not_submitted_count !== current.meta.total)) complete = false;
    for (const item of current.data) rows.set(item.id, item.upload_status === 'ready');
  }
  if (first.meta.total !== undefined && rows.size !== first.meta.total) complete = false;
  return { summary, rows, complete };
}

/** Who this browser is signed in as now, and the form token for that session. */
export interface SignedIn {
  ownerId: number | null;
  token: string | null;
}

/**
 * After an expired sign-in, read this page again to learn whether the owner
 * signed back in. Only the same owner's fresh token is ever adopted.
 */
export async function readSignedIn(signal?: AbortSignal): Promise<SignedIn> {
  const response = await fetch(window.location.href, {
    credentials: 'same-origin', redirect: 'manual', headers: { Accept: 'text/html' }, ...(signal ? { signal } : {}),
  });
  if (response.type === 'opaqueredirect' || !response.ok) return { ownerId: null, token: null };
  const page = new DOMParser().parseFromString(await response.text(), 'text/html');
  let ownerId: number | null = null;
  try {
    const data = JSON.parse(page.getElementById('initial-data')?.textContent ?? '{}') as { upload?: { ownerId?: unknown } };
    ownerId = typeof data.upload?.ownerId === 'number' ? data.upload.ownerId : null;
  } catch { /* Not the upload page: treat as signed out. */ }
  return { ownerId, token: page.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? null };
}

/** The owner this page was rendered for. */
export function pageOwnerId(): number | null {
  return readInitialData<{ upload?: { ownerId?: number } }>().upload?.ownerId ?? null;
}

/** Any well-formed hash: the check only needs the destination resolved. */
const PROBE_HASH = '0'.repeat(64);

/**
 * After a refused Submit (whose transport keeps only the message): the
 * server's explanation when this destination's site feature is off, else
 * null. Never throws.
 */
export async function destinationUnavailable(destination: ServerUploadDestination): Promise<string | null> {
  try {
    await postUpload('/api/uploads/duplicates', { hashes: [PROBE_HASH], destination }, undefined, 15_000);
    return null;
  } catch (error) {
    return isDestinationUnavailable(error) && error instanceof Error ? error.message : null;
  }
}

/** Profile Submit settings; other destinations take their access from the destination. */
export interface ProfileSubmitSettings {
  characterId: number | null;
  audience: Audience;
  audienceUserIds: number[];
  discoverable: boolean;
  announce: boolean;
  interestIds: number[];
}

export interface SubmitOptions {
  uploadBatch: string;
  destination: ServerUploadDestination;
  /** Only for a shared collection: the owner was told its members will see these. */
  confirmShared?: boolean;
  profile?: ProfileSubmitSettings | null;
  ulids: string[];
  /** Retry the same chunk with the same id until its contents or settings change. */
  requestIds?: Map<string, string>;
}

interface CommitResponse {
  data?: { results?: { ulid: string; status: string }[] };
}

/**
 * Submit in calls of at most 100, each with its own request id (a retry of
 * one call would resend the same id) and the same batch.
 */
export async function submitUploads({ uploadBatch, destination, confirmShared, profile, ulids, requestIds }: SubmitOptions, onChunk?: (done: number) => void): Promise<number> {
  const profileFields = destination.kind === 'profile' && profile ? (profile.characterId !== null
    ? { character_id: profile.characterId, interest_ids: profile.interestIds, announce: profile.announce }
    : {
      character_id: null,
      audience: profile.audience,
      audience_user_ids: profile.audience === 'specific' ? profile.audienceUserIds : [],
      discoverable: profile.discoverable,
      interest_ids: profile.interestIds,
      announce: profile.announce,
    }) : {};
  let done = 0;
  for (let start = 0; start < ulids.length; start += SUBMIT_CHUNK) {
    const chunk = ulids.slice(start, start + SUBMIT_CHUNK);
    const payload = {
      upload_batch: uploadBatch,
      destination: { ...destination, ...(confirmShared ? { confirm_shared: true } : {}) },
      media_ulids: chunk,
      ...profileFields,
    };
    const fingerprint = JSON.stringify(payload);
    const requestId = requestIds?.get(fingerprint) ?? newUuid();
    requestIds?.set(fingerprint, requestId);
    const response = await fetchWrapper.post('/api/uploads/commit', { ...payload, request_id: requestId }) as CommitResponse;
    if (response?.data?.results?.length !== chunk.length) throw new Error(t('Could not confirm every file. Retry Submit.'));
    done += chunk.length;
    onChunk?.(done);
  }
  return done;
}
