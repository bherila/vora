/**
 * A synthetic upload run for #510: the real page-side queue (LocalCopies,
 * QueueWriter, UploadQueue) beside a simulated uploader. Nothing goes over the
 * network. The uploader hashes each file as the grid does, then waits as long
 * as the transfer would take on a link of fixed speed shared by the two files
 * sending at once, front of the selection first, and settles each local copy
 * when its file is confirmed. Used by scripts/upload-benchmark/measure.mjs in
 * headless Chromium with IndexedDB, and by Jest with the in-memory backend.
 * Not part of the app bundle.
 */
import { latestLocalBatch, LocalCopies, type LocalSnapshot, setLocalQueue } from '@/media/localUploadQueue';
import type { QueueStats, UploadQueue } from '@/media/uploadQueueStore';
import type { SkipSet, StageCandidate } from '@/media/uploadQueueWriter';

/** The grid's upload concurrency (useUploadGrid.ts). */
export const GRID_CONCURRENCY = 2;

export interface SimulationOptions {
  owner: number;
  batch: string;
  files: readonly File[];
  /** Simulated upload speed, shared by the files sending at once. */
  bytesPerSecond: number;
  concurrency?: number;
  /** End the run, as if the page were lost, once this many files are confirmed. Null runs to the end. */
  stopAfter: number | null;
  /** Read and hash a file before it is sent, as the grid's check does. */
  hash?: (file: File) => Promise<unknown>;
  now?: () => number;
  sleep?: (ms: number) => Promise<void>;
}

export interface SimulationResult {
  /** Item ids in selection order. */
  items: string[];
  /** Items whose upload was confirmed before the run ended. */
  confirmed: string[];
  elapsedMs: number;
  firstUploadStartMs: number | null;
  firstStoredMs: number | null;
  /** When the last copy was written: the budget was spent or nothing was left to keep. */
  lastStoredMs: number | null;
  /** Most bytes and files this batch kept on the device at once. */
  peakKeptBytes: number;
  peakKeptFiles: number;
  /** Kept on the device when the run ended. */
  keptAtEnd: { files: number; bytes: number };
  stats: QueueStats | null;
  /** How late simulated transfers finished: a measure of main-thread contention. */
  timerLateMs: { max: number; mean: number };
}

type Status = 'waiting' | 'sending' | 'done';

const defaultSleep = (ms: number): Promise<void> => new Promise((resolve) => { setTimeout(resolve, ms); });

function itemId(index: number): string {
  return `00000000-0000-4000-8000-${String(index).padStart(12, '0')}`;
}

/**
 * One run. `queue` null is the baseline: no local copies, as with the debug
 * flag `off` or a browser without IndexedDB.
 */
export async function simulateUploads(queue: UploadQueue | null, options: SimulationOptions): Promise<{ result: SimulationResult; copies: LocalCopies }> {
  const now = options.now ?? (() => performance.now());
  const sleep = options.sleep ?? defaultSleep;
  const concurrency = options.concurrency ?? GRID_CONCURRENCY;
  const started = now();
  const files = options.files;
  const items = files.map((_, index) => itemId(index));
  const status: Status[] = files.map(() => 'waiting');
  const confirmed: string[] = [];
  let firstUploadStartMs: number | null = null;
  let firstStoredMs: number | null = null;
  let lastStoredMs: number | null = null;
  let peakKeptBytes = 0;
  let peakKeptFiles = 0;
  let latest: LocalSnapshot = { enabled: false, stored: 0, bytes: 0 };
  let lateTotal = 0;
  let lateMax = 0;
  let lateCount = 0;
  let ended = false;

  // The grid's choice (useUploadGrid.ts): the files furthest back, never one
  // already sending or one of the next to start.
  const next = (skip: SkipSet): StageCandidate | null => {
    const front = new Set<number>();
    for (let index = 0; index < files.length && front.size < concurrency; index++) if (status[index] === 'waiting') front.add(index);
    for (let index = files.length - 1; index >= 0; index--) {
      if (status[index] === 'waiting' && !front.has(index) && !skip.has(items[index]!)) return { item: items[index]!, file: files[index]!, clip: null };
    }
    return null;
  };

  setLocalQueue(queue);
  const copies = new LocalCopies(options.owner, next, (snapshot) => {
    // A rise in kept files is a new copy written; a fall is a confirmed upload.
    if (snapshot.stored > latest.stored) {
      const at = now() - started;
      firstStoredMs ??= at;
      lastStoredMs = at;
    }
    latest = snapshot;
    if (snapshot.stored > peakKeptFiles) peakKeptFiles = snapshot.stored;
    if (snapshot.bytes > peakKeptBytes) peakKeptBytes = snapshot.bytes;
  });
  copies.bind(options.batch);
  copies.register(files.map((file, index) => ({ item: items[index]!, name: file.name, file, clip: null, kind: 'photo' as const })));

  await new Promise<void>((resolve) => {
    let cursor = 0;
    let active = 0;
    const finish = (): void => {
      if (ended) return;
      ended = true;
      resolve();
    };
    const pump = (): void => {
      while (!ended && active < concurrency && cursor < files.length) {
        const index = cursor++;
        active++;
        status[index] = 'sending';
        void send(index);
      }
      copies.kick();
      if (!ended && active === 0 && cursor >= files.length) finish();
    };
    const send = async (index: number): Promise<void> => {
      const file = files[index]!;
      await options.hash?.(file);
      firstUploadStartMs ??= now() - started;
      const transferMs = (file.size / (options.bytesPerSecond / concurrency)) * 1000;
      const due = now() + transferMs;
      await sleep(transferMs);
      const late = Math.max(0, now() - due);
      lateTotal += late;
      lateMax = Math.max(lateMax, late);
      lateCount++;
      if (ended) return;
      status[index] = 'done';
      confirmed.push(items[index]!);
      void copies.forget([items[index]!]);
      active--;
      if (options.stopAfter !== null && confirmed.length >= options.stopAfter) finish();
      else pump();
    };
    pump();
  });

  return {
    copies,
    result: {
      items, confirmed, elapsedMs: now() - started, firstUploadStartMs, firstStoredMs, lastStoredMs, peakKeptBytes, peakKeptFiles,
      keptAtEnd: { files: latest.stored, bytes: latest.bytes }, stats: copies.stats(),
      timerLateMs: { max: lateMax, mean: lateCount ? lateTotal / lateCount : 0 },
    },
  };
}

export interface RecoveryResult {
  /** The startup check found this batch on the device. */
  found: boolean;
  /** Unconfirmed files that continue without the picker: kept and readable. */
  recoverable: number;
  recoverableBytes: number;
  /** Unconfirmed files that have to be chosen again. */
  reselect: number;
  reselectBytes: number;
  /** Time to sweep, list and check every kept file. */
  restoreMs: number;
}

/**
 * The reopened page's view, through the real startup path: sweep, find the
 * latest batch, then open and check every kept file. Files confirmed before
 * the interruption are left out, as the server's rows would tell the page.
 */
export async function recoverAfterInterruption(
  queue: UploadQueue | null,
  options: { owner: number; batch: string; files: readonly { size: number }[]; confirmed: readonly string[]; now?: () => number },
): Promise<RecoveryResult> {
  const now = options.now ?? (() => performance.now());
  const started = now();
  setLocalQueue(queue);
  const latest = await latestLocalBatch(options.owner);
  const copies = new LocalCopies(options.owner, () => null, () => {});
  copies.bind(options.batch);
  const { files } = await copies.restore(null);
  const confirmed = new Set(options.confirmed);
  const byItem = new Map(options.files.map((file, index) => [itemId(index), file.size]));
  let recoverable = 0;
  let recoverableBytes = 0;
  const kept = new Set<string>();
  for (const file of files) {
    if (confirmed.has(file.item)) continue;
    kept.add(file.item);
    recoverable++;
    recoverableBytes += file.file.size;
  }
  let reselect = 0;
  let reselectBytes = 0;
  for (const [item, size] of byItem) {
    if (confirmed.has(item) || kept.has(item)) continue;
    reselect++;
    reselectBytes += size;
  }
  return { found: latest?.batch === options.batch, recoverable, recoverableBytes, reselect, reselectBytes, restoreMs: now() - started };
}
