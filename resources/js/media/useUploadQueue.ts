import { useCallback, useEffect, useRef, useState } from 'react';

import { computeFileHash } from '@/media/imageProcessing';
import type { QueuedUpload } from '@/media/UploadQueue';
import { findUploadDuplicates } from '@/media/uploadRequest';

interface Selection extends QueuedUpload {
  check?: {
    destination: string | null;
    hash: string | null;
    result: 'duplicate' | 'new' | 'unknown';
  };
}

const BATCH_SIZE = 100;

async function checkBatch(items: Selection[], destination: string | null, signal: AbortSignal) {
  const hashes = new Map<number, string | null>();
  // Read one original at a time. A folder may contain hundreds of large videos.
  for (const item of items) {
    signal.throwIfAborted();
    const hash = item.check?.hash ?? await computeFileHash(item.file, undefined, signal).catch(() => null);
    hashes.set(item.id, hash);
  }
  signal.throwIfAborted();
  const distinct = [...new Set(hashes.values())].filter((hash): hash is string => hash !== null);
  const duplicates = destination && distinct.length
    ? await findUploadDuplicates(destination, distinct, signal)
    : null;
  return { hashes, duplicates };
}

/**
 * Keep skipped selections locally until the batch is cleared. Changing events
 * restores the original order and edited titles, and reuses the byte hashes.
 * A null destination means the user hasn't chosen an available event yet.
 */
export function useUploadQueue(destination: string | null) {
  const [selection, setSelection] = useState<Selection[]>([]);
  const selectionRef = useRef<Selection[]>([]);
  const job = useRef<{ controller: AbortController; done: Promise<void> } | null>(null);

  const updateQueue = useCallback((update: (items: Selection[]) => Selection[]) => {
    selectionRef.current = update(selectionRef.current);
    setSelection(selectionRef.current);
  }, []);

  const updateItem = (id: number, update: Partial<Selection>): void => {
    updateQueue((items) => items.map((item) => item.id === id ? { ...item, ...update } : item));
  };

  const checkNext = useCallback(() => {
    if (job.current) return job.current.done;
    const batch = selectionRef.current.filter((item) => item.check?.destination !== destination).slice(0, BATCH_SIZE);
    if (!batch.length) return;
    const controller = new AbortController();
    const done = checkBatch(batch, destination, controller.signal).then(({ hashes, duplicates }) => {
      if (controller.signal.aborted) return;
      updateQueue((items) => items.map((item) => {
        if (!hashes.has(item.id)) return item;
        const hash = hashes.get(item.id) ?? null;
        const result = !hash || !duplicates ? 'unknown' : duplicates.has(hash) ? 'duplicate' : 'new';
        return { ...item, check: { destination, hash, result } };
      }));
    }).catch((error: unknown) => {
      if (!controller.signal.aborted) throw error;
    }).finally(() => {
      if (job.current?.controller === controller) job.current = null;
    });
    job.current = { controller, done };
    return done;
  }, [destination, updateQueue]);

  const firstUnchecked = selection.find((item) => item.check?.destination !== destination)?.id;
  useEffect(() => {
    if (firstUnchecked === undefined) return;
    void checkNext();
    const active = job.current;
    return () => {
      active?.controller.abort();
      if (job.current === active) job.current = null;
    };
  }, [firstUnchecked, checkNext]);

  const skipped = (item: Selection) => item.check?.destination === destination && item.check.result === 'duplicate';
  const pending = selection.filter((item) => !skipped(item));
  const unchecked = pending.filter((item) => item.check?.destination !== destination).length;
  const unverified = destination !== null && pending.some((item) => item.status === 'queued'
    && item.check?.destination === destination && item.check.result === 'unknown');

  return {
    pending, selectionRef, updateQueue, updateItem, checkNext, skipped, unchecked, unverified,
    skippedCount: selection.length - pending.length,
  };
}
