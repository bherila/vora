import type { UploadQueue } from '@/media/uploadQueueStore';

/** Items not to offer the writer. */
export interface SkipSet {
  has(item: string): boolean;
}

/** A file worth keeping: still unsent, and its bytes on hand. */
export interface StageCandidate {
  item: string;
  file: Blob;
  clip: Blob | null;
}

export interface QueueWriterOptions {
  queue: UploadQueue;
  owner: number;
  batch: string;
  /**
   * The next file to keep, skipping items already tried. Asked only when the
   * writer is free, so no list of pending bytes builds up (backpressure).
   */
  next: (tried: SkipSet) => StageCandidate | null;
  onStored?: (item: string, bytes: number) => void;
}

/**
 * Copies chosen originals into the queue one at a time, alongside the upload
 * and never in its way: nothing waits for it, and each file is one short
 * transaction to reserve and one to write. It stops for good when the batch
 * has used its budget, the browser refuses a write or storage is unusable,
 * and waits for the next kick when the origin is full for now. Worker-safe.
 */
export class QueueWriter {
  private readonly tried = new Set<string>();
  private running: Promise<void> | null = null;
  private stopped = false;
  /** What the batch can still attempt. Larger files are skipped without asking. */
  private batchLeft = Infinity;

  constructor(private readonly options: QueueWriterOptions) {}

  /** Look for work. Cheap when already busy or stopped. */
  kick(): void {
    if (this.running || this.stopped) return;
    this.running = this.loop().catch(() => { this.stopped = true; }).finally(() => { this.running = null; });
  }

  stop(): void {
    this.stopped = true;
  }

  get done(): boolean {
    return this.stopped;
  }

  /** Never stage this item: it finished, was removed or is staged already. */
  skip(item: string): void {
    this.tried.add(item);
  }

  /** Resolves when the current pass ends. For tests. */
  idle(): Promise<void> {
    return this.running ?? Promise.resolve();
  }

  private async loop(): Promise<void> {
    const { queue, owner, batch } = this.options;
    for (;;) {
      if (this.stopped) return;
      const candidate = this.options.next(this.tried);
      if (!candidate) return;
      if (candidate.file.size + (candidate.clip?.size ?? 0) > this.batchLeft) {
        this.tried.add(candidate.item);
        continue;
      }
      // A reservation is always followed by its write (or its release), even
      // if stop() arrives in between: a closed batch turns the write away.
      const reservation = await queue.reserve(owner, batch, candidate.item);
      if (!reservation.ok) {
        if (reservation.batchLeft !== undefined) this.batchLeft = Math.min(this.batchLeft, reservation.batchLeft);
        switch (reservation.reason) {
          case 'too-large':
          case 'gone':
            // Skip it and keep going: it still uploads directly.
            this.tried.add(candidate.item);
            continue;
          case 'origin':
          case 'quota':
            // Full for now. Space frees as uploads finish; the next kick tries again.
            return;
          default:
            this.stopped = true;
            return;
        }
      }
      this.tried.add(candidate.item);
      this.batchLeft -= reservation.bytes;
      const result = await queue.store(owner, batch, candidate.item, reservation.token, candidate.file, candidate.clip);
      if (result === 'stored') this.options.onStored?.(candidate.item, reservation.bytes);
      // No retry storm: one refusal ends staging for this page.
      else if (result === 'quota' || result === 'failed') {
        this.stopped = true;
        return;
      }
    }
  }
}
