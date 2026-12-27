/**
 * Scanning for the admin thumbnail rebuild page (docs/media/thumbnail-rebuild.md):
 * one batch at a time from `GET /api/admin/media/thumbnails/scan`, or batch
 * after batch with a pause between requests so a long run stays well under the
 * scan limiter (30 a minute per administrator).
 */

import { t } from '@/lib/i18n';

import type { DerivativeKind } from './rebuildOne';
import { messageOf, requestJson, type RetryOptions, TRANSIENT_STATUSES, waitFor, withRetry } from './retry';

/** Rows the server examines per scan request (it allows at most 200). */
export const SCAN_BATCH_SIZE = 100;
/** At least this long between the starts of two scan requests: 24 a minute at most. */
export const SCAN_MIN_INTERVAL_MS = 2500;

export type TypeFilter = 'all' | 'photo' | 'video';

export interface DerivativeCandidate {
  id: number;
  ulid: string;
  type: 'photo' | 'video';
  purpose: string | null;
  mime_type: string;
  title: string | null;
  original_filename: string;
  moderation_status: string | null;
  created_at: string | null;
  issues: string[];
  rebuildable: boolean;
  blocked_reason: string | null;
  user: { id: number | null; name: string | null; email: string | null };
  character_id: number | null;
}

export interface ScanPage {
  data: DerivativeCandidate[];
  meta: { scanned: number; unchecked: number; next_cursor: number | null };
}

export type FetchScanPage = (cursor: number | null, type: TypeFilter, signal: AbortSignal, kind: DerivativeKind) => Promise<ScanPage>;

export function scanUrl(cursor: number | null, type: TypeFilter, kind: DerivativeKind = 'thumbnail', limit: number = SCAN_BATCH_SIZE): string {
  const query = new URLSearchParams({ kind, limit: String(limit) });
  if (cursor !== null) query.set('cursor', String(cursor));
  if (type !== 'all') query.set('type', type);
  return `/api/admin/media/thumbnails/scan?${query.toString()}`;
}

/** One scan request, retried on 429/502/503/504 and network errors. */
export async function fetchScanPage(
  cursor: number | null,
  type: TypeFilter,
  signal: AbortSignal,
  kind: DerivativeKind = 'thumbnail',
  retry: Pick<RetryOptions, 'retries' | 'baseMs' | 'maxWaitMs' | 'random' | 'now'> = {},
): Promise<ScanPage> {
  const url = scanUrl(cursor, type, kind);
  const response = await withRetry(() => requestJson('GET', url, undefined, signal), {
    ...retry,
    signal,
    retryStatuses: TRANSIENT_STATUSES,
    retryNetworkErrors: true,
  });
  if (!response.ok) throw new Error(messageOf(response, t('The scan failed.')));
  const page = response.data as Partial<ScanPage> | null;
  if (page === null || !Array.isArray(page.data) || typeof page.meta !== 'object' || page.meta === null) {
    throw new Error(t('The scan returned an unexpected answer.'));
  }
  return page as ScanPage;
}

export interface ScanPacer {
  /** Waits until the next scan request may start, then records that it started. */
  next: (signal: AbortSignal) => Promise<void>;
}

/** Spaces scan requests at least `minIntervalMs` apart, across every way the page scans. */
export function createScanPacer(minIntervalMs: number, now: () => number = Date.now): ScanPacer {
  let last: number | null = null;
  return {
    next: async (signal) => {
      if (last !== null) await waitFor(last + minIntervalMs - now(), signal);
      signal.throwIfAborted();
      last = now();
    },
  };
}

export interface ScanLoopOptions {
  from: number | null;
  type: TypeFilter;
  kind: DerivativeKind;
  signal: AbortSignal;
  pacer: ScanPacer;
  /** Handles one batch; resolve false to stop after it. */
  onPage: (page: ScanPage) => Promise<boolean> | boolean;
}

/**
 * Scans batch after batch from `from` until the end (`next_cursor` null),
 * until `onPage` says stop, or until the signal aborts (it then rejects with an
 * AbortError and requests nothing more; an answer that arrives after Stop is
 * dropped). Resolves with the cursor to continue from, null at the end.
 */
export async function scanLoop(fetchPage: FetchScanPage, { from, type, kind, signal, pacer, onPage }: ScanLoopOptions): Promise<number | null> {
  let cursor = from;
  for (;;) {
    await pacer.next(signal);
    const page = await fetchPage(cursor, type, signal, kind);
    signal.throwIfAborted();
    const more = await onPage(page);
    cursor = page.meta.next_cursor;
    if (cursor === null || !more) return cursor;
    signal.throwIfAborted();
  }
}
