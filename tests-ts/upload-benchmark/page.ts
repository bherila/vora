/**
 * The page scripts/upload-benchmark/measure.mjs bundles and opens in headless
 * Chromium: the real IndexedDB queue, files chosen through a real file input
 * (disk-backed, as a picker's are), and the simulated uploader in
 * queueBenchmark.ts. Not part of the app bundle.
 */
import { closeLocalBatch, setLocalQueue } from '@/media/localUploadQueue';
import { debugQueueLimits, type UploadDebugBudget } from '@/media/uploadDebug';
import { openIndexedDbBackend, UploadQueue } from '@/media/uploadQueueStore';

import { recoverAfterInterruption, type RecoveryResult, simulateUploads, type SimulationResult } from './queueBenchmark';

export interface RunConfig {
  owner: number;
  batch: string;
  /** Null: local copies off. */
  budgetMiB: UploadDebugBudget | null;
  bytesPerSecond: number;
  stopAfter: number | null;
}

export interface RunReport extends SimulationResult {
  pickerToChangeMs: number;
  usageBefore: number | null;
  peakUsage: number | null;
  frames: { count: number; stalls: number; longestMs: number };
}

async function usage(): Promise<number | null> {
  try {
    return (await navigator.storage.estimate()).usage ?? null;
  } catch {
    return null;
  }
}

async function openQueue(budgetMiB: UploadDebugBudget | null): Promise<UploadQueue | null> {
  if (budgetMiB === null) return null;
  const backend = await openIndexedDbBackend();
  if (!backend) throw new Error('IndexedDB is unavailable.');
  const limits = debugQueueLimits({ persistence: 'on', budgetMiB });
  return new UploadQueue(backend, limits ? { limits } : {});
}

function watchFrames(): () => { count: number; stalls: number; longestMs: number } {
  let last: number | null = null;
  let count = 0;
  let stalls = 0;
  let longestMs = 0;
  let stopped = false;
  const tick = (at: number): void => {
    if (stopped) return;
    if (last !== null) {
      count++;
      if (at - last > 50) stalls++;
      longestMs = Math.max(longestMs, at - last);
    }
    last = at;
    requestAnimationFrame(tick);
  };
  requestAnimationFrame(tick);
  return () => {
    stopped = true;
    return { count, stalls, longestMs };
  };
}

async function sha256(file: File): Promise<void> {
  await crypto.subtle.digest('SHA-256', await file.arrayBuffer());
}

let pending: Promise<RunReport> | null = null;

const bench = {
  /** Wait for the file input's change, then run. */
  arm(config: RunConfig): void {
    const input = document.getElementById('files') as HTMLInputElement;
    const armedAt = performance.now();
    pending = new Promise<RunReport>((resolve, reject) => {
      input.addEventListener('change', () => {
        const changedAt = performance.now();
        const files = Array.from(input.files ?? []);
        void (async () => {
          const usageBefore = await usage();
          let peakUsage = usageBefore;
          const poll = window.setInterval(() => { void usage().then((now) => { if (now !== null) peakUsage = Math.max(peakUsage ?? 0, now); }); }, 100);
          const frames = watchFrames();
          try {
            const queue = await openQueue(config.budgetMiB);
            const { result, copies } = await simulateUploads(queue, {
              owner: config.owner, batch: config.batch, files, bytesPerSecond: config.bytesPerSecond, stopAfter: config.stopAfter, hash: sha256,
            });
            if (config.stopAfter === null) await copies.idle();
            const last = await usage();
            if (last !== null) peakUsage = Math.max(peakUsage ?? 0, last);
            resolve({ ...result, pickerToChangeMs: changedAt - armedAt, usageBefore, peakUsage, frames: frames() });
          } catch (error) {
            reject(error);
          } finally {
            window.clearInterval(poll);
          }
        })();
      }, { once: true });
    });
  },

  result(): Promise<RunReport> {
    if (!pending) throw new Error('Not armed.');
    return pending;
  },

  /** After the browser was closed and opened again. */
  async recover(config: RunConfig & { sizes: number[]; confirmed: string[] }): Promise<RecoveryResult & { usage: number | null }> {
    const queue = await openQueue(config.budgetMiB === null ? null : 100);
    const result = await recoverAfterInterruption(queue, {
      owner: config.owner, batch: config.batch, files: config.sizes.map((size) => ({ size })), confirmed: config.confirmed,
    });
    return { ...result, usage: await usage() };
  },

  /** Submit or discard: the batch's copies go. Returns usage afterwards. */
  async cleanup(config: RunConfig): Promise<{ usage: number | null; blobs: number }> {
    const queue = await openQueue(config.budgetMiB === null ? null : 100);
    if (queue) {
      setLocalQueue(queue);
      await closeLocalBatch(config.owner, config.batch);
    }
    const backend = await openIndexedDbBackend();
    const blobs = backend ? await backend.run(['blobs'], 'readonly', (tx) => tx.keys('blobs', '')) : [];
    return { usage: await usage(), blobs: blobs.length };
  },
};

// Read by measure.mjs through page.evaluate. Not a global type: the app never sees it.
(window as unknown as { voraBench: typeof bench }).voraBench = bench;
