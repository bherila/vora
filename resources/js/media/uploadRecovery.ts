import { readInitialData } from '@/initialData';
import { fetchBatchPage, fetchUnsubmittedBatches, type UnsubmittedBatch } from '@/media/uploadGridApi';

/** A hint for the last selection on this device, never a source of media
 * IDs to submit, permissions or privacy settings. No paths or file contents. */
interface Checkpoint {
  batch: string;
  selected: number;
  recorded: boolean;
  savedAt: number;
}

const MAX_AGE = 7 * 24 * 60 * 60 * 1000;

function storageKey(): string | null {
  const owner = readInitialData<{ upload?: { ownerId: number } }>().upload?.ownerId;
  return owner ? `vora:uploads:${owner}` : null;
}

function readCheckpoint(): Checkpoint | null {
  const key = storageKey();
  if (!key) return null;
  try {
    const raw = localStorage.getItem(key);
    if (!raw) return null;
    const value = JSON.parse(raw) as Checkpoint;
    if (typeof value?.batch === 'string' && /^[a-f0-9-]{36}$/i.test(value.batch)
      && Number.isSafeInteger(value.selected) && value.selected > 0
      && typeof value.recorded === 'boolean' && Number.isFinite(value.savedAt)
      && Date.now() - value.savedAt <= MAX_AGE) return value;
    localStorage.removeItem(key);
  } catch { /* Private browsing or a damaged checkpoint. */ }
  return null;
}

export function forgetUpload(batch: string): void {
  const key = storageKey();
  try {
    if (key && readCheckpoint()?.batch === batch) localStorage.removeItem(key);
  } catch { /* Server-side resume still works without storage. */ }
}

export function rememberUpload(batch: string, selected: number, recorded: boolean): void {
  const key = storageKey();
  if (!key) return;
  if (!selected) return forgetUpload(batch);
  try {
    localStorage.setItem(key, JSON.stringify({ batch, selected, recorded, savedAt: Date.now() }));
  } catch { /* Server-side resume still works without storage. */ }
}

export interface Recovery {
  batch: UnsubmittedBatch | null;
  /** Files selected before the browser closed, possibly still awaiting duplicate checks. */
  unreserved: number;
  finished: number;
}

export async function findRecovery(): Promise<Recovery> {
  const saved = readCheckpoint();
  const batches = await fetchUnsubmittedBatches();
  let previous = batches.find((item) => item.upload_batch === saved?.batch);
  let finished = 0;
  if (saved && !previous && saved.recorded) {
    // A completed or discarded batch drops out of the drafts list. Another
    // tab may have finished it, or the last response may have been lost.
    const result = await fetchBatchPage(saved.batch);
    if (result.batch?.not_submitted_count) previous = result.batch;
    else {
      finished = result.batch?.submitted_count ?? 0;
      forgetUpload(saved.batch);
    }
  }
  const batch = previous ?? batches.find((item) => item.not_submitted_count > 0) ?? null;
  const known = previous ? previous.not_submitted_count + previous.submitted_count : 0;
  const unreserved = saved && (previous || (!saved.recorded && !batch)) ? Math.max(0, saved.selected - known) : 0;
  return { batch, unreserved, finished };
}
