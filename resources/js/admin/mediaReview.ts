import { t } from '@/lib/i18n';

export type ReviewAction = 'approve' | 'reject';
export const BULK_CONCURRENCY = 4;
export const REVIEW_NOTE_LIMIT = 2000;

export type ModerationAction = ReviewAction | 'hide' | 'restore' | 'keep_hidden';
type Decision = { action: ModerationAction; note: string; pendingEventReview?: boolean } | { action: 'approve'; pendingEventPhoto: true };

export function adminReviewUrl(id: number): string {
  return `/api/admin/media/${id}/moderate`;
}

/** The admin queue reads conflict responses for in-place recovery. Events
 * reload the queue, and take the address from the item: hosts have their own.
 * All submit the exact version the reviewer inspected. */
export function reviewRequest(url: string, version: string, decision: Decision) {
  const body = 'pendingEventPhoto' in decision
    ? { action: decision.action, review_version: version, pending_event_photo: true }
    : { action: decision.action, review_version: version, notes: decision.note.trim() || null, ...(decision.pendingEventReview && { pending_event_review: true }) };
  return [url, body] as const;
}

/** Each item keeps its own server lock. A lost response is never retried. */
export async function runReviewBatch<T>(
  items: readonly T[],
  submit: (item: T) => Promise<string | null>,
  onProgress?: (done: number) => void,
): Promise<string[]> {
  const errors: string[] = [];
  let next = 0;
  let done = 0;
  const worker = async (): Promise<void> => {
    while (next < items.length) {
      const item = items[next++]!;
      try {
        const error = await submit(item);
        if (error !== null) errors.push(error);
      } catch (error) {
        errors.push(error instanceof Error ? error.message : typeof error === 'string' ? error : t('Review failed.'));
      }
      onProgress?.(++done);
    }
  };
  await Promise.all(Array.from({ length: Math.min(BULK_CONCURRENCY, items.length) }, worker));
  return errors;
}
