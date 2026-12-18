import { asDestination, BACKGROUND_UPLOAD_LIMITS } from '@/media/backgroundUpload';
import { debugQueueLimits, readUploadDebug } from '@/media/uploadDebug';
import type { PreparedPhoto, PreparedTransfer, ServerUploadDestination } from '@/media/uploadMediaFile';
import { type BatchSummary, type EntryInput, type FinishedUpload, openIndexedDbBackend, type PreparedBlobs, type PreparedRecord, type QueueEntry, type QueueLimits, UploadQueue } from '@/media/uploadQueueStore';
import { QueueWriter, type SkipSet, type StageCandidate } from '@/media/uploadQueueWriter';

let opened: Promise<UploadQueue | null> | undefined;

function openQueue(limits: Partial<QueueLimits> | undefined): Promise<UploadQueue | null> {
  const usable = typeof indexedDB !== 'undefined' && typeof navigator !== 'undefined' && typeof navigator.storage?.estimate === 'function';
  if (!usable) return Promise.resolve(null);
  return openIndexedDbBackend().then((backend) => (backend ? new UploadQueue(backend, limits ? { limits } : {}) : null)).catch(() => null);
}

/**
 * How this page opens the queue. Always the defaults, except under the local
 * #510 measurement flag (uploadDebug.ts): off for a baseline, or a 25, 50 or
 * 100 MiB budget.
 */
export function localQueueOptions(): { enabled: boolean; limits: Partial<QueueLimits> | undefined } {
  const debug = readUploadDebug();
  return { enabled: debug?.persistence !== 'off', limits: debugQueueLimits(debug) };
}

/**
 * This page's handle on the device queue, or null where IndexedDB or storage
 * estimates are missing. Then uploads work as before, with the count-only
 * checkpoint in uploadRecovery.ts.
 */
export function localQueue(): Promise<UploadQueue | null> {
  if (!opened) {
    try {
      const { enabled, limits } = localQueueOptions();
      opened = enabled ? openQueue(limits) : Promise.resolve(null);
    } catch {
      opened = Promise.resolve(null);
    }
  }
  return opened;
}

/** Tests replace the device queue; undefined opens the real one again. */
export function setLocalQueue(queue: UploadQueue | null | undefined): void {
  opened = queue === undefined ? undefined : Promise.resolve(queue);
}

/**
 * Sign-out: delete every account's local copies before leaving. Never throws.
 * A measurement with copies off still clears what an earlier run kept.
 */
export async function clearLocalUploadCopies(): Promise<void> {
  try {
    // A missing storage estimate or a measurement with copies off must not
    // prevent sign-out cleanup.
    const queue = await localQueue();
    if (queue) await queue.clearAll();
    else {
      const backend = await openIndexedDbBackend();
      if (backend) await new UploadQueue(backend).clearAll();
    }
  } catch { /* Nothing to clear, or storage is unavailable. */ }
}

/** Startup for this account: clean up, then the latest batch with files kept or named here. */
export async function latestLocalBatch(owner: number): Promise<BatchSummary | null> {
  try {
    const queue = await localQueue();
    if (!queue) return null;
    await queue.sweep(owner);
    return (await queue.summary(owner))[0] ?? null;
  } catch {
    return null;
  }
}

/** The server says this batch ended (submitted or discarded elsewhere): never bring it back. */
export async function closeLocalBatch(owner: number, batch: string): Promise<void> {
  try {
    await (await localQueue())?.closeBatch(owner, batch);
  } catch { /* Expiry removes it later. */ }
}

export interface LocalSnapshot {
  /** Originals can be kept on this device. */
  enabled: boolean;
  /** This batch's unfinished files kept here. */
  stored: number;
  bytes: number;
}

/** A file kept on this device, ready to continue without the picker. */
export interface RestoredFile {
  item: string;
  name: string;
  file: File;
  clip: { file: File; contentId: string | null } | null;
  hash: string | null;
  /** The server's unfinished row for it, if one was reserved. */
  mediaId: number | null;
  mediaUlid: string | null;
}

export interface LocalRestore {
  files: RestoredFile[];
  /** Files known by name only: they have to be selected again. */
  reselect: string[];
}

/** A selected file, as the grid hands it over. */
export interface QueuedFile {
  item: string;
  name: string;
  file: File;
  clip: { file: File; contentId: string | null } | null;
  kind: 'photo' | 'video';
}

export interface Claim {
  token: string | null;
  release: () => void;
  /** The worker completed it privately: nothing to send. */
  finished: FinishedUpload | null;
  /** The worker reserved it and did not finish: resume or release that row first. */
  reserved: { mediaId: number; mediaUlid: string | null } | null;
  /** Prepared earlier on this page, for the worker: no need to prepare it again. */
  prepared: PreparedPhoto | null;
  /** The reservation and progress shared with the worker for this claim. */
  transfer?: PreparedTransfer;
}

/** What the page prepares for the worker: facts and derivatives, no URL or token. */
export interface PreparedForWorker {
  record: PreparedRecord;
  blobs: PreparedBlobs;
}

export interface BackgroundPreparer {
  /** The next kept file worth preparing (furthest back first), skipping these. */
  next: (skip: SkipSet) => string | null;
  prepare: (item: string, signal: AbortSignal) => Promise<PreparedForWorker | null>;
}

const NO_CLAIM: Claim = { token: null, release: () => {}, finished: null, reserved: null, prepared: null };

function preparedPhoto(entry: QueueEntry, blobs: PreparedBlobs): PreparedPhoto | null {
  const record = entry.prepared;
  if (!record) return null;
  return {
    fileHash: record.fileHash, thumbnail: blobs.thumbnail, display: blobs.display, perceptualHash: record.perceptualHash,
    width: record.width, height: record.height, inspected: record.inspected, metadata: record.metadata,
  };
}

const REGISTER_CHUNK = 200;

function sleep(ms: number, signal: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    if (signal.aborted) { reject(new DOMException('Upload canceled.', 'AbortError')); return; }
    const stop = (): void => { clearTimeout(timer); reject(new DOMException('Upload canceled.', 'AbortError')); };
    const timer = setTimeout(() => { signal.removeEventListener('abort', stop); resolve(); }, ms);
    signal.addEventListener('abort', stop, { once: true });
  });
}

/**
 * The upload page's side of the queue: names what was selected, keeps a
 * bounded set of originals while they upload, forgets each one as soon as it
 * is settled, and restores them after a reopen. Every operation is best
 * effort and serialized; none of them delays or fails an upload.
 */
export class LocalCopies {
  private batch: string | null = null;
  private writer: QueueWriter | null = null;
  private readonly stored = new Map<string, number>();
  private readonly settled = new Set<string>();
  /** Items whose names are stored: only those can be reserved. */
  private readonly known = new Set<string>();
  private queue: UploadQueue | null = null;
  private disabled = false;
  /** Background uploads (#508): files prepared for the worker, and the preparer. */
  private preparer: BackgroundPreparer | null = null;
  private readonly prepared = new Set<string>();
  private readonly prepareTried = new Set<string>();
  private preparing: AbortController | null = null;
  private chain: Promise<void> = Promise.resolve();
  private readonly ready: Promise<UploadQueue | null>;

  constructor(
    private readonly owner: number | null,
    private readonly next: (skip: SkipSet) => StageCandidate | null,
    private readonly onChange: (snapshot: LocalSnapshot) => void,
  ) {
    this.ready = owner === null ? Promise.resolve(null) : localQueue().then((queue) => {
      this.queue = queue;
      this.emit();
      return queue;
    }, () => null);
  }

  snapshot(): LocalSnapshot {
    let bytes = 0;
    for (const size of this.stored.values()) bytes += size;
    return { enabled: this.queue !== null && !this.disabled, stored: this.stored.size, bytes };
  }

  /** In-memory counters for tests and debugging. */
  stats(): ReturnType<UploadQueue['stats']> | null {
    return this.queue?.stats() ?? null;
  }

  private emit(): void {
    this.onChange(this.snapshot());
  }

  private run(operation: (queue: UploadQueue, owner: number) => Promise<void>): Promise<void> {
    const task = this.chain.then(async () => {
      const queue = await this.ready;
      if (!queue || this.owner === null || this.disabled) return;
      await operation(queue, this.owner);
    }).catch(() => { /* Persistence is never in an upload's way. */ });
    this.chain = task;
    return task;
  }

  /** Everything queued so far has run. For tests. */
  async idle(): Promise<void> {
    await this.chain;
    await this.writer?.idle();
    await this.chain;
  }

  /** Follow the grid to a batch. */
  bind(batch: string): void {
    if (this.batch === batch) return;
    this.writer?.stop();
    this.writer = null;
    this.stopPreparing();
    this.batch = batch;
    this.stored.clear();
    this.settled.clear();
    this.known.clear();
    this.prepared.clear();
    this.prepareTried.clear();
    this.emit();
  }

  private stopPreparing(): void {
    this.preparing?.abort();
    this.preparing = null;
  }

  /**
   * Prepare a few kept files ahead for the worker, one at a time and only
   * while the page itself is not preparing one. Bounded: at most
   * BACKGROUND_UPLOAD_LIMITS.prepareAhead unsent files at once, charged to the
   * same budgets as the originals. A file the page reaches first reuses them.
   */
  enableBackground(preparer: BackgroundPreparer | null): void {
    this.preparer = preparer;
    if (!preparer) this.stopPreparing();
    this.kickPrepare();
  }

  /** Kept files prepared for the worker and not yet sent. */
  backgroundReady(): number {
    let count = 0;
    for (const item of this.prepared) if (this.stored.has(item) && !this.settled.has(item)) count++;
    return count;
  }

  private kickPrepare(): void {
    const preparer = this.preparer;
    const batch = this.batch;
    if (this.preparing || !preparer || !this.queue || this.owner === null || this.disabled || !batch) return;
    if (this.backgroundReady() >= BACKGROUND_UPLOAD_LIMITS.prepareAhead) return;
    const item = preparer.next({ has: (candidate) => this.prepareTried.has(candidate) || this.prepared.has(candidate) || !this.stored.has(candidate) || this.settled.has(candidate) });
    if (!item) return;
    this.prepareTried.add(item);
    const controller = new AbortController();
    this.preparing = controller;
    void (async () => {
      let stop = false;
      try {
        const result = await preparer.prepare(item, controller.signal);
        if (!result || controller.signal.aborted || this.batch !== batch || this.settled.has(item)) return;
        let outcome = 'failed';
        await this.run(async (queue, owner) => { outcome = await queue.prepare(owner, batch, item, result.record, result.blobs); });
        if (outcome === 'prepared' && this.batch === batch) this.prepared.add(item);
        // Out of room or storage refused: the page sends the rest itself.
        stop = ['batch', 'quota', 'backoff', 'unavailable', 'closed', 'failed'].includes(outcome);
      } catch {
        /* Not prepared: the page sends it as before. */
      } finally {
        if (this.preparing === controller) this.preparing = null;
        if (stop) this.preparer = null;
        else if (!controller.signal.aborted) this.kickPrepare();
      }
    })();
  }

  /** Record the destination the page would reserve with now (null: none chosen). */
  noteIntent(destination: unknown): void {
    const batch = this.batch;
    if (!batch) return;
    void this.run((queue, owner) => queue.noteIntent(owner, batch, destination));
  }

  /** The owner stopped or left (true), or continued (false): the worker follows. */
  hold(held: boolean, batch = this.batch): Promise<void> {
    if (!batch) return Promise.resolve();
    return this.run((queue, owner) => queue.hold(owner, batch, held));
  }

  /** Files of this batch the worker completed, by item. Empty when unknown. */
  async finishedElsewhere(): Promise<Map<string, FinishedUpload>> {
    const batch = this.batch;
    const queue = await this.ready;
    if (!queue || this.owner === null || !batch || this.disabled) return new Map();
    await this.chain;
    try {
      return await queue.finishedItems(this.owner, batch);
    } catch {
      return new Map();
    }
  }

  /** The worker finished this file: it is settled here too. */
  markFinished(item: string): void {
    if (this.settled.has(item)) return;
    this.settled.add(item);
    this.writer?.skip(item);
    if (this.stored.delete(item)) this.emit();
    this.kick();
  }

  /** Keep a few more originals if there is room, and prepare a few for the worker. */
  kick(): void {
    const queue = this.queue;
    const batch = this.batch;
    if (!queue || this.owner === null || this.disabled || !batch) return;
    this.kickPrepare();
    if (!this.writer) {
      this.writer = new QueueWriter({
        queue, owner: this.owner, batch,
        // A file whose name is still being stored is offered on a later kick.
        next: (tried) => this.next({ has: (item) => tried.has(item) || !this.known.has(item) }),
        onStored: (item, bytes) => {
          if (this.batch !== batch || this.settled.has(item)) return;
          this.stored.set(item, bytes);
          this.emit();
          this.kickPrepare();
        },
      });
      for (const item of [...this.settled, ...this.stored.keys()]) this.writer.skip(item);
    }
    this.writer.kick();
  }

  /** Name newly selected files, then look for room to keep them. */
  register(files: readonly QueuedFile[]): void {
    const batch = this.batch;
    if (!batch || files.length === 0) return;
    const seq = Date.now() * 4096;
    const inputs: EntryInput[] = files.map((queued, index) => ({
      item: queued.item, seq: seq + index, name: queued.name, fileName: queued.file.name, mime: queued.file.type,
      lastModified: queued.file.lastModified, size: queued.file.size, kind: queued.kind,
      clip: queued.clip ? {
        fileName: queued.clip.file.name, mime: queued.clip.file.type, lastModified: queued.clip.file.lastModified,
        size: queued.clip.file.size, contentId: queued.clip.contentId,
      } : null,
    }));
    void this.run(async (queue, owner) => {
      for (let start = 0; start < inputs.length; start += REGISTER_CHUNK) {
        const added = await queue.register(owner, batch, inputs.slice(start, start + REGISTER_CHUNK));
        if (this.batch === batch) added.forEach((item) => this.known.add(item));
      }
    }).then(() => this.kick());
  }

  /** Confirmed on the server, a definitive duplicate, removed or canceled: delete the local copy. */
  forget(items: readonly string[]): Promise<void> {
    const batch = this.batch;
    const fresh = items.filter((item) => !this.settled.has(item));
    if (!batch || fresh.length === 0) return this.chain;
    let changed = false;
    for (const item of fresh) {
      this.settled.add(item);
      this.prepared.delete(item);
      this.writer?.skip(item);
      changed = this.stored.delete(item) || changed;
    }
    if (changed) this.emit();
    return this.run((queue, owner) => queue.forget(owner, batch, fresh)).then(() => this.kick());
  }

  /** Record the server's reservation, so a reopened page can match its row. */
  noteReservation(item: string, facts: { mediaId: number; mediaUlid: string | null; hash: string | null }, claim: string | null): Promise<void> {
    const batch = this.batch;
    if (!batch || this.settled.has(item)) return Promise.resolve();
    return this.run(async (queue, owner) => { await queue.noteReservation(owner, batch, item, facts, claim); });
  }

  /**
   * Claim a kept file's transfer for this tab. A claim held elsewhere (a
   * worker) is waited out; one never renewed is taken over. Renewed while
   * the transfer runs. Files not kept here need no claim.
   */
  async claim(item: string, signal: AbortSignal, destination: ServerUploadDestination | null = null): Promise<Claim> {
    const none = NO_CLAIM;
    const batch = this.batch;
    const owner = this.owner;
    // Files without a local copy never wait for IndexedDB to open.
    const queue = this.queue;
    if (!queue || owner === null || !batch || this.disabled) return none;
    /** The worker may have finished it while this page waited. */
    const finished = async (): Promise<Claim> => {
      const found = await queue.item(owner, batch, item).catch(() => null);
      return found && 'finished' in found ? { ...none, finished: found.finished } : none;
    };
    // An uploaded message can settle this item while we wait for the Web
    // Lock. Its bytes are gone, but its completion still belongs to this tile.
    if (!this.stored.has(item)) return this.settled.has(item) ? finished() : none;
    let token: string | null = null;
    try {
      // A slow transfer may outlive any number of lease renewals.
      while (token === null) {
        const result = await queue.claim(owner, batch, item);
        if (!result) return await finished();
        if ('token' in result) token = result.token;
        else await sleep(Math.min(queue.limits.leaseMs, Math.max(0, result.until - Date.now()) + 250), signal);
      }
    } catch (error) {
      if (signal.aborted) throw error;
      return none;
    }
    const held = token;
    const timer = setInterval(() => { void queue.renew(owner, batch, item, held).catch(() => false); }, Math.max(1_000, queue.limits.leaseMs / 3));
    const release = (): void => {
      clearInterval(timer);
      void queue.unclaim(owner, batch, item, held).catch(() => undefined);
    };
    let reserved: Claim['reserved'] = null;
    let prepared: PreparedPhoto | null = null;
    try {
      const found = await queue.item(owner, batch, item);
      if (found && 'entry' in found) {
        const { entry } = found;
        reserved = entry.mediaId === null ? null : { mediaId: entry.mediaId, mediaUlid: entry.mediaUlid };
        const blobs = entry.prepared ? await queue.openPrepared(entry) : null;
        if (entry.prepared && blobs) {
          const first = await queue.beginPrepared(owner, batch, item, held, destination);
          const original = first ? asDestination(first.destination) : undefined;
          if (original !== undefined) {
            prepared = preparedPhoto(entry, blobs);
            const transfer: PreparedTransfer = {
              requestId: entry.prepared.requestId, destination: original, mediaId: entry.mediaId,
              confirmed: entry.sent?.mediaId === entry.mediaId ? entry.sent.steps : [],
              noteSent: async (mediaId, step) => { await queue.noteSent(owner, batch, item, held, mediaId, step).catch(() => false); },
              finish: async (media) => { await queue.finish(owner, batch, item, held, { mediaId: media.id, mediaUlid: media.ulid }).catch(() => false); },
              abandon: () => queue.unprepare(owner, batch, item).catch(() => undefined),
            };
            return { token: held, release, finished: null, reserved, prepared, transfer };
          }
        }
      }
    } catch { /* Sent as a fresh file. */ }
    return { token: held, release, finished: null, reserved, prepared };
  }

  /**
   * After a reopen: match this batch's entries with the server's rows (media
   * id to ready). Finished or vanished rows are forgotten, never revived.
   * Kept files that are readable come back; the rest are named for selection
   * again and their names are handed to the page, not kept.
   */
  async restore(rows: ReadonlyMap<number, boolean> | null): Promise<LocalRestore> {
    const batch = this.batch;
    const queue = await this.ready;
    const owner = this.owner;
    const result: LocalRestore = { files: [], reselect: [] };
    if (!queue || owner === null || !batch || this.disabled) return result;
    try {
      const forget: string[] = [];
      for (const entry of await queue.entries(owner, batch)) {
        const onServer = entry.mediaId === null ? undefined : rows?.get(entry.mediaId);
        if (entry.mediaId !== null && onServer !== false) {
          // Finished there, or removed, discarded or submitted elsewhere.
          forget.push(entry.item);
          continue;
        }
        const kept = await queue.open(entry).catch(() => null);
        if (kept) {
          result.files.push({
            item: entry.item, name: entry.name, file: kept.file,
            clip: kept.clip ? { file: kept.clip, contentId: entry.clip?.contentId ?? null } : null,
            hash: entry.hash, mediaId: entry.mediaId, mediaUlid: entry.mediaUlid,
          });
          this.stored.set(entry.item, entry.bytes);
          if (entry.prepared) this.prepared.add(entry.item);
          this.writer?.skip(entry.item);
          continue;
        }
        // Not kept, or no longer readable: both halves of a Live Photo are reselected together.
        forget.push(entry.item);
        // The server's own unfinished row already names a reserved file.
        if (entry.mediaId === null) result.reselect.push(entry.name);
      }
      if (this.batch === batch) await this.run((store) => store.forget(owner, batch, forget));
      this.emit();
    } catch {
      return { files: [], reselect: [] };
    }
    return result;
  }

  /** Discarded, submitted or started over: delete the batch's copies and names. */
  closeBatch(batch: string): void {
    if (batch === this.batch) {
      this.writer?.stop();
      this.stopPreparing();
      this.stored.clear();
      this.prepared.clear();
      this.emit();
    }
    void this.run((queue, owner) => queue.closeBatch(owner, batch));
  }

  /** The owner's "Clear local copies": uploads continue, drafts stay, nothing more is kept for these batches. */
  async clear(): Promise<boolean> {
    this.writer?.stop();
    this.stopPreparing();
    this.preparer = null;
    // The generic persistence path swallows errors to keep uploads running.
    // Report success to the owner only once the clear transaction commits.
    let cleared = false;
    await this.run(async (queue, owner) => {
      await queue.clearOwner(owner);
      this.stored.clear();
      this.prepared.clear();
      this.emit();
      cleared = true;
    });
    return cleared;
  }

  /** A different account signed in: delete this account's copies and stop. */
  forgetOwner(): void {
    void this.clear().then(() => {
      this.disabled = true;
      this.emit();
    });
  }
}
