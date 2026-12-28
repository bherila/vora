import { t } from '@/lib/i18n';

import type { DerivativeKind } from '../thumbnails/rebuildOne';
import { messageOf, requestJson, TRANSIENT_STATUSES, withRetry } from '../thumbnails/retry';
import type { DerivativeCandidate } from '../thumbnails/scan';
import type { Uploaded } from './types';

/** A photo that lacks a copy it should have. */
export interface PhotoToConvert extends Uploaded {
  /** Browsers can't show the original, so without its copy nobody sees the photo. */
  heic: boolean;
  missing: DerivativeKind[];
  /** Found only by looking in storage, so the server's count leaves it out. */
  extra?: boolean;
  /** Its copy is there, but too large. */
  oversized?: boolean;
  /** An administrator has to review it first. */
  blocked?: boolean;
}

export interface PhotoPage {
  items: PhotoToConvert[];
  next: number | null;
}

export type FetchPhotoPage = (cursor: number | null, signal: AbortSignal) => Promise<PhotoPage>;

/** Photos missing a copy by the database alone. */
export async function fetchPhotoPage(cursor: number | null, signal: AbortSignal): Promise<PhotoPage> {
  const url = `/api/admin/media/processing/photos${cursor === null ? '' : `?cursor=${cursor}`}`;
  const response = await withRetry(() => requestJson('GET', url, undefined, signal), { signal, retryStatuses: TRANSIENT_STATUSES, retryNetworkErrors: true });
  const body = response.data as { data?: unknown; meta?: { next_cursor?: number | null } } | null;
  if (!response.ok || !Array.isArray(body?.data)) throw new Error(messageOf(response, t('Couldn’t load the photos.')));
  return { items: body.data as PhotoToConvert[], next: body.meta?.next_cursor ?? null };
}

/** A row for a photo that the storage check found. Null when there is nothing to do about it. */
export function fromCandidate(found: DerivativeCandidate, kind: DerivativeKind): PhotoToConvert | null {
  const blocked = found.blocked_reason === 'review_snapshot';
  if (!found.rebuildable && !blocked) return null;
  const isPrivate = found.purpose === 'chat';
  return {
    id: found.id,
    private: isPrivate,
    name: isPrivate ? null : (found.title || found.original_filename),
    url: isPrivate ? null : `/m/${found.ulid}`,
    uploader: found.user.name,
    event: null,
    thumbnail_url: null,
    heic: /^image\/hei[cf]$/i.test(found.mime_type),
    size_bytes: null,
    missing: [kind],
    extra: blocked || !found.issues.some((issue) => issue === 'missing' || issue === 'preview_missing'),
    oversized: found.issues.includes('oversized'),
    blocked,
  };
}

/** `rows` with `more` after them; a photo in both keeps its row and gains the other's copies. */
export function mergePhotos(rows: readonly PhotoToConvert[], more: readonly PhotoToConvert[]): PhotoToConvert[] {
  const byId = new Map(rows.map((row) => [row.id, row]));
  for (const photo of more) {
    const row = byId.get(photo.id);
    if (row === undefined) {
      byId.set(photo.id, photo);
      continue;
    }
    const kinds = new Set([...row.missing, ...photo.missing]);
    byId.set(photo.id, {
      ...row,
      size_bytes: row.size_bytes ?? photo.size_bytes,
      event: row.event ?? photo.event,
      thumbnail_url: row.thumbnail_url ?? photo.thumbnail_url,
      missing: (['display', 'thumbnail'] as const).filter((kind) => kinds.has(kind)),
      extra: (row.extra ?? false) && (photo.extra ?? false),
      oversized: (row.oversized ?? false) && (photo.oversized ?? false),
      blocked: (row.blocked ?? false) || (photo.blocked ?? false),
    });
  }
  return [...byId.values()];
}
