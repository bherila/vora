import { t } from '@/lib/i18n';

/**
 * A bounded work queue for the admin thumbnail rebuild page: runs a worker for
 * each item with at most `concurrency` in flight, reports every item's state,
 * and stops on the abort signal. Items not started when it stops are reported
 * `stopped`; items in flight receive the signal and are reported `stopped`
 * if they end because of it.
 */

export type RebuildStatus = 'queued' | 'running' | 'done' | 'failed' | 'stopped';

export interface QueueUpdate {
  id: number;
  status: RebuildStatus;
  /** What the item is doing while running (for the per-item status line). */
  step?: string;
  error?: string;
}

export interface QueueSummary {
  done: number;
  failed: number;
  stopped: number;
}

export interface RunQueueOptions {
  concurrency: number;
  signal: AbortSignal;
  onUpdate: (update: QueueUpdate) => void;
}

export type QueueWorker<T> = (item: T, signal: AbortSignal, step: (label: string) => void) => Promise<void>;

function errorMessage(error: unknown): string {
  if (error instanceof Error && error.message !== '') return error.message;
  if (typeof error === 'string' && error !== '') return error;
  return t('The rebuild failed.');
}

export async function runQueue<T extends { id: number }>(
  items: readonly T[],
  worker: QueueWorker<T>,
  { concurrency, signal, onUpdate }: RunQueueOptions,
): Promise<QueueSummary> {
  const summary: QueueSummary = { done: 0, failed: 0, stopped: 0 };
  for (const item of items) onUpdate({ id: item.id, status: 'queued' });
  let next = 0;

  const runner = async (): Promise<void> => {
    while (next < items.length) {
      const item = items[next];
      next += 1;
      if (item === undefined) continue;
      if (signal.aborted) {
        summary.stopped += 1;
        onUpdate({ id: item.id, status: 'stopped' });
        continue;
      }
      onUpdate({ id: item.id, status: 'running', step: t('Starting') });
      try {
        await worker(item, signal, (label) => onUpdate({ id: item.id, status: 'running', step: label }));
        summary.done += 1;
        onUpdate({ id: item.id, status: 'done' });
      } catch (error) {
        if (signal.aborted) {
          summary.stopped += 1;
          onUpdate({ id: item.id, status: 'stopped' });
        } else {
          summary.failed += 1;
          onUpdate({ id: item.id, status: 'failed', error: errorMessage(error) });
        }
      }
    }
  };

  const width = Math.max(1, Math.min(Math.floor(concurrency), items.length));
  await Promise.all(Array.from({ length: width }, () => runner()));
  return summary;
}
