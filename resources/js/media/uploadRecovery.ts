import { readInitialData } from '@/initialData';
import { closeLocalBatch, latestLocalBatch } from '@/media/localUploadQueue';
import { fetchBatchPage, fetchUnsubmittedBatches, readBatchState, type UnsubmittedBatch } from '@/media/uploadGridApi';
import type { BatchSummary } from '@/media/uploadQueueStore';
import { UploadHttpError } from '@/media/uploadRequest';

/** A hint for the last selection on this device, never a source of media
 * IDs to submit, permissions or privacy settings. No paths or file contents. */
interface Checkpoint {
  batch: string;
  selected: number;
  recorded: boolean;
  savedAt: number;
}

const MAX_AGE = 7 * 24 * 60 * 60 * 1000;

function ownerId(): number | null {
  return readInitialData<{ upload?: { ownerId: number } }>().upload?.ownerId ?? null;
}

function storageKey(): string | null {
  const owner = ownerId();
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

/** Files this device kept or named for one of this account's batches. */
export interface LocalRecovery extends BatchSummary {
  /** True while the server has drafts to offer. */
  onServer: boolean;
  /** The final draft was removed but this device still has unreserved files. */
  emptyBatch?: UnsubmittedBatch;
}

export interface Recovery {
  batch: UnsubmittedBatch | null;
  /** Files selected before the browser closed, possibly still awaiting duplicate checks. */
  unreserved: number;
  finished: number;
  /** Files kept here, with or without remaining server drafts. */
  local: LocalRecovery | null;
}

/**
 * Match this device's latest kept batch with the server, for this account
 * only (the queue is keyed by account, and the server answers 404 for any
 * other account's batch). A batch the server says has ended is deleted here,
 * never revived.
 */
async function checkLocal(owner: number, batches: UnsubmittedBatch[]): Promise<
  { local: LocalRecovery; server: UnsubmittedBatch | null } | { closed: string; finished: number } | null
> {
  const kept = await latestLocalBatch(owner);
  if (!kept) return null;
  let server = batches.find((item) => item.upload_batch === kept.batch) ?? null;
  if (!server) {
    try {
      server = (await readBatchState(kept.batch, () => false)).summary;
    } catch (error) {
      if (!(error instanceof UploadHttpError) || error.status !== 404) throw error;
      if (!kept.serverSeen) return { local: { ...kept, onServer: false }, server: null };
    }
  }
  if (server?.not_submitted_count && !server.discarded) {
    return { local: { ...kept, onServer: true }, server };
  }
  if (server && canContinueEmptyBatch(server) && kept.unreserved > 0) {
    return { local: { ...kept, onServer: false, emptyBatch: server }, server: null };
  }
  await closeLocalBatch(owner, kept.batch);
  return { closed: kept.batch, finished: server?.submitted_count ?? 0 };
}

/** Older servers report the same counts for a discarded batch. Require an explicit signal. */
export function canContinueEmptyBatch(batch: UnsubmittedBatch): boolean {
  return batch.discarded === false && batch.not_submitted_count === 0 && batch.submitted_count === 0;
}

export async function findRecovery(): Promise<Recovery> {
  let saved = readCheckpoint();
  const owner = ownerId();
  const batches = await fetchUnsubmittedBatches();
  const checked = owner === null ? null : await checkLocal(owner, batches);
  let finished = 0;
  if (saved && checked && 'closed' in checked && checked.closed === saved.batch) {
    forgetUpload(saved.batch);
    finished = checked.finished;
    saved = null;
  }
  const found = checked && 'local' in checked ? checked : null;
  let previous = batches.find((item) => item.upload_batch === saved?.batch);
  // The device check already resolved this batch, including an expected
  // pre-reservation 404. Older clients could mark a local-only resume recorded.
  if (saved && !previous && saved.recorded && saved.batch !== found?.local.batch) {
    // A completed or discarded batch drops out of the drafts list. Another
    // tab may have finished it, or the last response may have been lost.
    const result = await fetchBatchPage(saved.batch);
    if (result.batch?.not_submitted_count) previous = result.batch;
    else {
      finished = result.batch?.submitted_count ?? 0;
      forgetUpload(saved.batch);
    }
  }
  // A batch with files kept here is the one to continue.
  if (!previous && found?.server) previous = found.server;
  const batch = previous ?? batches.find((item) => item.not_submitted_count > 0) ?? null;
  const known = previous ? previous.not_submitted_count + previous.submitted_count : 0;
  const local = found && (found.local.onServer ? found.local.batch === batch?.upload_batch : true) ? found.local : null;
  // The count checkpoint can be missing or belong to a different selection.
  // The queue itself still knows which names have no server row.
  const checkpoint = saved && (previous?.upload_batch === saved.batch || (!saved.recorded && !batch)) ? saved.selected - known : 0;
  const unreserved = Math.max(checkpoint, local?.onServer ? local.unreserved : 0);
  return { batch, unreserved, finished, local };
}
