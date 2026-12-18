/**
 * Photo originals kept on this device so an interrupted upload can continue
 * without the picker (#505). The server's batch stays authoritative: this is a
 * bounded cache of bytes, never a source of what to submit or who may see it.
 *
 * Worker-safe on purpose: no window, DOM, React or localStorage. The page and a
 * future service worker (#508) share one store, one byte budget and one claim
 * per transfer. Keyed by account, batch and a random item id; names, sizes and
 * dates are kept only to describe a file, never to identify its contents.
 * Nothing here holds a signed URL, cookie, bearer or CSRF token.
 */

/**
 * The budget, in one place. Conservative first defaults for #510 to tune.
 * None of them limits what can be selected, sent or stored on the server.
 */
export const UPLOAD_QUEUE_LIMITS = {
  /** Staged originals across this origin: every tab and the worker (100 MiB). */
  originBytes: 104_857_600,
  /** Attempted writes per batch, across reloads. Never refilled when space frees (100 MiB). */
  batchAttemptBytes: 104_857_600,
  /** The queue uses at most this share of the space the storage estimate says is free. */
  quotaFraction: 0.1,
  /** Local copies, names and budgets older than this are deleted at the next startup. */
  retentionMs: 7 * 24 * 60 * 60 * 1000,
  /** A transfer's claim lasts this long unless renewed; an unfinished write is abandoned after it. */
  leaseMs: 60_000,
  /** Names kept per batch for files that may need selecting again. */
  maxEntriesPerBatch: 2_000,
  /** After the browser refuses a write for quota, nobody stages for this long. */
  quotaBackoffMs: 10 * 60 * 1000,
} as const;

export type QueueLimits = { -readonly [K in keyof typeof UPLOAD_QUEUE_LIMITS]: number };

export type StoreName = 'entries' | 'blobs' | 'batches' | 'meta';

interface Keyed {
  key: string;
}

/** One short transaction. Await only its own requests inside it. */
export interface QueueTx {
  get(store: StoreName, key: string): Promise<unknown>;
  put<V extends Keyed>(store: StoreName, value: V): Promise<void>;
  delete(store: StoreName, key: string): Promise<void>;
  /** Values whose key starts with the prefix. Never used on blobs. */
  list(store: StoreName, prefix: string): Promise<unknown[]>;
  /** Keys only, so blobs are never read to find them. */
  keys(store: StoreName, prefix: string): Promise<string[]>;
}

export interface QueueBackend {
  run<T>(stores: readonly StoreName[], mode: 'readonly' | 'readwrite', body: (tx: QueueTx) => Promise<T>): Promise<T>;
}

const DB_NAME = 'vora-upload-queue';
const DB_VERSION = 1;
const STORES: readonly StoreName[] = ['entries', 'blobs', 'batches', 'meta'];

function settle<T>(request: IDBRequest<T>): Promise<T> {
  return new Promise((resolve, reject) => {
    request.onsuccess = () => resolve(request.result);
    request.onerror = () => reject(request.error ?? new Error('IndexedDB request failed.'));
  });
}

function prefixRange(prefix: string): IDBKeyRange | undefined {
  return prefix === '' ? undefined : IDBKeyRange.bound(prefix, `${prefix}\uffff`);
}

function indexedDbBackend(db: IDBDatabase): QueueBackend {
  return {
    run<T>(stores: readonly StoreName[], mode: 'readonly' | 'readwrite', body: (tx: QueueTx) => Promise<T>): Promise<T> {
      return new Promise<T>((resolve, reject) => {
        const transaction = db.transaction([...stores], mode);
        let result: { value: T } | null = null;
        let failure: unknown = null;
        transaction.oncomplete = () => (result ? resolve(result.value) : reject(failure ?? new Error('Transaction ended early.')));
        // A quota refusal usually surfaces here, at commit, as QuotaExceededError.
        transaction.onabort = () => reject(failure ?? transaction.error ?? new DOMException('Transaction aborted.', 'AbortError'));
        const tx: QueueTx = {
          get: (store, key) => settle(transaction.objectStore(store).get(key)),
          put: async (store, value) => { await settle(transaction.objectStore(store).put(value)); },
          delete: async (store, key) => { await settle(transaction.objectStore(store).delete(key)); },
          list: (store, prefix) => settle(transaction.objectStore(store).getAll(prefixRange(prefix))),
          keys: async (store, prefix) => (await settle(transaction.objectStore(store).getAllKeys(prefixRange(prefix)))).map(String),
        };
        body(tx).then((value) => { result = { value }; }, (error: unknown) => {
          failure = error;
          try { transaction.abort(); } catch { /* Already finished. */ }
        });
      });
    },
  };
}

/**
 * Open the shared store, or null. A blocked upgrade, private browsing or any
 * storage error means uploads carry on exactly as they did without it.
 */
export function openIndexedDbBackend(factory?: IDBFactory): Promise<QueueBackend | null> {
  return new Promise((resolve) => {
    let done = false;
    const finish = (backend: QueueBackend | null): void => { if (!done) { done = true; resolve(backend); } };
    let request: IDBOpenDBRequest;
    try {
      // Accessing the property itself can throw when storage is denied.
      const available = factory ?? globalThis.indexedDB;
      if (!available) { finish(null); return; }
      request = available.open(DB_NAME, DB_VERSION);
    } catch {
      finish(null);
      return;
    }
    request.onupgradeneeded = () => {
      const db = request.result;
      for (const name of STORES) if (!db.objectStoreNames.contains(name)) db.createObjectStore(name, { keyPath: 'key' });
    };
    request.onblocked = () => finish(null);
    request.onerror = () => finish(null);
    request.onsuccess = () => {
      const db = request.result;
      if (done) { db.close(); return; }
      // A newer version elsewhere: step aside rather than block its upgrade.
      db.onversionchange = () => db.close();
      finish(indexedDbBackend(db));
    };
  });
}

export interface ClipFacts {
  fileName: string;
  mime: string;
  lastModified: number;
  size: number;
  contentId: string | null;
}

/** What the page knows about a selected file when it is chosen. */
export interface EntryInput {
  /** Random, stable for this selection. Never derived from the file's name or dates. */
  item: string;
  /** Selection order. */
  seq: number;
  /** The file's name, or its path in a chosen folder. Shown only to this account. */
  name: string;
  fileName: string;
  mime: string;
  lastModified: number;
  size: number;
  kind: 'photo' | 'video';
  clip: ClipFacts | null;
}

/** selected: named only. reserved: bytes charged, write pending. stored: bytes kept. failed: charged, not kept. */
export type EntryState = 'selected' | 'reserved' | 'stored' | 'failed';

interface Lease {
  holder: string;
  token: string;
  expiresAt: number;
}

export interface QueueEntry extends EntryInput {
  key: string;
  owner: number;
  batch: string;
  state: EntryState;
  /** Charged at reservation: the still and any Live Photo clip together. */
  bytes: number;
  writeToken: string | null;
  hash: string | null;
  mediaId: number | null;
  mediaUlid: string | null;
  lease: Lease | null;
  createdAt: number;
  updatedAt: number;
}

/** A removed or finished item: nothing may write it again. */
interface Tombstone {
  key: string;
  owner: number;
  batch: string;
  removed: true;
  createdAt: number;
}

interface BatchLedger {
  key: string;
  owner: number;
  batch: string;
  /** Cumulative bytes this batch has tried to stage. Only grows. */
  attemptedBytes: number;
  /** A reservation reached the server, so a missing server batch means it ended. */
  serverSeen: boolean;
  /** Discarded, submitted or cleared: nothing is staged or named again. */
  closed: boolean;
  createdAt: number;
  updatedAt: number;
}

interface OriginMeta {
  key: 'origin';
  /** Reserved or stored bytes across every owner and batch. */
  stagedBytes: number;
  /** Reserved, not yet written. */
  pendingBytes: number;
  backoffUntil: number;
}

interface BlobRecord {
  key: string;
  file: Blob;
  clip: Blob | null;
}

export type RefusalReason =
  /** No usable storage estimate: fall back to today's behavior. */
  | 'unavailable'
  /** The browser refused a write recently. */
  | 'backoff'
  | 'closed'
  /** Removed, finished, unknown or already staged. */
  | 'gone'
  /** This batch has used its write budget. */
  | 'batch'
  /** This file can never fit; smaller ones still might. */
  | 'too-large'
  /** The origin budget is full until something finishes. */
  | 'origin'
  /** The estimate leaves too little room until something finishes. */
  | 'quota';

export type Reservation = { ok: true; token: string; bytes: number }
  /** batchLeft: what the batch can still attempt, when known. It only ever shrinks. */
  | { ok: false; reason: RefusalReason; batchLeft?: number };

export type StoreResult = 'stored' | 'gone' | 'quota' | 'failed';

export interface StoredFiles {
  file: File;
  clip: File | null;
}

export interface BatchSummary {
  batch: string;
  /** Files whose bytes are kept here. */
  stored: number;
  storedBytes: number;
  /** Files known only by name. */
  named: number;
  /** Still awaiting a reservation, including files we only know by name. */
  unreserved: number;
  serverSeen: boolean;
  updatedAt: number;
}

/** In-memory instrumentation for tests and debugging. No media facts. */
export interface QueueStats {
  attemptedBytes: number;
  storedBytes: number;
  peakStagedBytes: number;
  quotaErrors: number;
  refused: Partial<Record<RefusalReason, number>>;
}

export interface StorageEstimateLike {
  quota?: number | undefined;
  usage?: number | undefined;
}

export interface QueueEnvironment {
  now?: () => number;
  estimate?: () => Promise<StorageEstimateLike | null | undefined>;
  /** Who holds claims made through this queue: a tab or the worker. */
  holder?: string;
  limits?: Partial<QueueLimits>;
}

const SEP = '|';

function batchKey(owner: number, batch: string): string {
  return `${owner}${SEP}${batch}`;
}

function entryKey(owner: number, batch: string, item: string): string {
  return `${owner}${SEP}${batch}${SEP}${item}`;
}

/** A random v4 UUID, also where randomUUID is missing (older Safari, insecure origins). */
function randomId(): string {
  if (typeof globalThis.crypto.randomUUID === 'function') return globalThis.crypto.randomUUID();
  const bytes = globalThis.crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6]! & 0x0f) | 0x40;
  bytes[8] = (bytes[8]! & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

function isNumber(value: unknown): value is number {
  return typeof value === 'number' && Number.isFinite(value);
}

function isClip(value: unknown): value is ClipFacts {
  const clip = value as ClipFacts | null;
  return typeof clip?.fileName === 'string' && typeof clip.mime === 'string' && isNumber(clip.lastModified) && isNumber(clip.size)
    && (clip.contentId === null || typeof clip.contentId === 'string');
}

/** A damaged or foreign record reads as absent. */
function asEntry(value: unknown): QueueEntry | null {
  const entry = value as QueueEntry | null;
  if (typeof entry !== 'object' || entry === null || 'removed' in entry) return null;
  const valid = typeof entry.key === 'string' && isNumber(entry.owner) && typeof entry.batch === 'string' && typeof entry.item === 'string'
    && entry.key === entryKey(entry.owner, entry.batch, entry.item)
    && isNumber(entry.seq) && typeof entry.name === 'string' && typeof entry.fileName === 'string' && typeof entry.mime === 'string'
    && isNumber(entry.lastModified) && isNumber(entry.size) && entry.size >= 0 && (entry.kind === 'photo' || entry.kind === 'video')
    && (entry.clip === null || isClip(entry.clip)) && ['selected', 'reserved', 'stored', 'failed'].includes(entry.state)
    && isNumber(entry.bytes) && isNumber(entry.createdAt) && isNumber(entry.updatedAt)
    && (entry.hash === null || typeof entry.hash === 'string') && (entry.mediaId === null || isNumber(entry.mediaId));
  return valid ? entry : null;
}

function isTombstone(value: unknown): value is Tombstone {
  return typeof value === 'object' && value !== null && (value as Tombstone).removed === true && isNumber((value as Tombstone).createdAt);
}

function asLedger(value: unknown): BatchLedger | null {
  const ledger = value as BatchLedger | null;
  return typeof ledger === 'object' && ledger !== null && isNumber(ledger.attemptedBytes) && typeof ledger.closed === 'boolean'
    && isNumber(ledger.createdAt) && isNumber(ledger.updatedAt) ? ledger : null;
}

function asMeta(value: unknown): OriginMeta {
  const meta = value as OriginMeta | null;
  return meta && isNumber(meta.stagedBytes) && isNumber(meta.pendingBytes) && isNumber(meta.backoffUntil)
    ? { ...meta } : { key: 'origin', stagedBytes: 0, pendingBytes: 0, backoffUntil: 0 };
}

function isQuotaError(error: unknown): boolean {
  return typeof error === 'object' && error !== null && (error as { name?: unknown }).name === 'QuotaExceededError';
}

/** Bytes an entry holds against the origin budget. */
function staged(entry: QueueEntry): number {
  return entry.state === 'reserved' || entry.state === 'stored' ? entry.bytes : 0;
}

/** Read one byte, so an evicted or damaged file is found before it is offered. */
async function readable(blob: Blob): Promise<boolean> {
  if (blob.size === 0) return true;
  const head = blob.slice(0, 1);
  try {
    if (typeof head.arrayBuffer === 'function') {
      await head.arrayBuffer();
      return true;
    }
    if (typeof FileReader === 'function') {
      return await new Promise<boolean>((resolve) => {
        const reader = new FileReader();
        reader.onload = () => resolve(true);
        reader.onerror = () => resolve(false);
        reader.readAsArrayBuffer(head);
      });
    }
    return true;
  } catch {
    return false;
  }
}

function asFile(blob: Blob, name: string, mime: string, lastModified: number): File {
  return blob instanceof File ? blob : new File([blob], name, { type: mime, lastModified });
}

/**
 * The account-scoped queue. Every write is one short transaction; budgets are
 * reserved from file sizes before any bytes are copied. Callers treat any
 * rejection as "not kept" and carry on uploading.
 */
export class UploadQueue {
  readonly holder: string;
  readonly limits: QueueLimits;
  private readonly now: () => number;
  private readonly estimate: () => Promise<StorageEstimateLike | null | undefined>;
  private readonly counters: QueueStats = { attemptedBytes: 0, storedBytes: 0, peakStagedBytes: 0, quotaErrors: 0, refused: {} };

  constructor(private readonly backend: QueueBackend, environment: QueueEnvironment = {}) {
    this.now = environment.now ?? (() => Date.now());
    this.estimate = environment.estimate ?? (() => {
      const storage = (globalThis.navigator as Navigator | undefined)?.storage;
      return typeof storage?.estimate === 'function' ? storage.estimate() : Promise.resolve(null);
    });
    this.holder = environment.holder ?? randomId();
    this.limits = { ...UPLOAD_QUEUE_LIMITS, ...environment.limits };
  }

  stats(): QueueStats {
    return { ...this.counters, refused: { ...this.counters.refused } };
  }

  private refuse(reason: RefusalReason, batchLeft?: number): Reservation {
    this.counters.refused[reason] = (this.counters.refused[reason] ?? 0) + 1;
    return batchLeft === undefined ? { ok: false, reason } : { ok: false, reason, batchLeft };
  }

  private async ledger(tx: QueueTx, owner: number, batch: string): Promise<BatchLedger> {
    const now = this.now();
    return asLedger(await tx.get('batches', batchKey(owner, batch)))
      ?? { key: batchKey(owner, batch), owner, batch, attemptedBytes: 0, serverSeen: false, closed: false, createdAt: now, updatedAt: now };
  }

  /**
   * Name newly selected files and return the items added. Bounded per batch;
   * removed items and closed batches are never named again.
   */
  async register(owner: number, batch: string, inputs: readonly EntryInput[]): Promise<string[]> {
    if (inputs.length === 0) return [];
    const now = this.now();
    return this.backend.run(['entries', 'batches'], 'readwrite', async (tx) => {
      const ledger = await this.ledger(tx, owner, batch);
      if (ledger.closed) return [];
      const existing = new Set(await tx.keys('entries', `${batchKey(owner, batch)}${SEP}`));
      let room = this.limits.maxEntriesPerBatch - existing.size;
      const added: string[] = [];
      for (const input of inputs) {
        const key = entryKey(owner, batch, input.item);
        if (room <= 0) break;
        if (existing.has(key)) continue;
        const entry: QueueEntry = {
          ...input, key, owner, batch, state: 'selected', bytes: 0, writeToken: null, hash: null, mediaId: null, mediaUlid: null,
          lease: null, createdAt: now, updatedAt: now,
        };
        await tx.put('entries', entry);
        existing.add(key);
        room--;
        added.push(input.item);
      }
      await tx.put('batches', { ...ledger, updatedAt: now });
      return added;
    });
  }

  /**
   * Charge a file's size before copying it. The origin cap, the batch's
   * cumulative cap and the share of free space all have to allow it, in one
   * transaction, so tabs and the worker can't both take the last space.
   */
  async reserve(owner: number, batch: string, item: string): Promise<Reservation> {
    let estimate: StorageEstimateLike | null | undefined;
    try {
      estimate = await this.estimate();
    } catch {
      estimate = null;
    }
    if (!estimate || !isNumber(estimate.quota) || !isNumber(estimate.usage) || estimate.quota <= 0) return this.refuse('unavailable');
    const free = Math.max(0, estimate.quota - estimate.usage);
    const now = this.now();
    const limits = this.limits;
    let left: number | undefined;
    const result = await this.backend.run(['entries', 'batches', 'meta'], 'readwrite', async (tx): Promise<{ ok: true; token: string; bytes: number } | RefusalReason> => {
      const meta = asMeta(await tx.get('meta', 'origin'));
      if (meta.backoffUntil > now) return 'backoff';
      const ledger = await this.ledger(tx, owner, batch);
      if (ledger.closed) return 'closed';
      const entry = asEntry(await tx.get('entries', entryKey(owner, batch, item)));
      if (!entry || entry.state !== 'selected' || entry.kind !== 'photo') return 'gone';
      const bytes = entry.size + (entry.clip?.size ?? 0);
      const batchLeft = limits.batchAttemptBytes - ledger.attemptedBytes;
      left = Math.max(0, batchLeft);
      if (batchLeft <= 0) return 'batch';
      if (bytes > batchLeft || bytes > limits.originBytes) return 'too-large';
      if (meta.stagedBytes + bytes > limits.originBytes) return 'origin';
      // The estimate counts what this queue already wrote as used. Measure the
      // share against the space free without the queue, including pending writes.
      const written = Math.max(0, meta.stagedBytes - meta.pendingBytes);
      const allowance = Math.floor(limits.quotaFraction * (free + written));
      if (bytes > allowance) return 'too-large';
      if (meta.stagedBytes + bytes > allowance) return 'quota';
      const token = randomId();
      await tx.put('entries', { ...entry, state: 'reserved', bytes, writeToken: token, updatedAt: now });
      await tx.put('batches', { ...ledger, attemptedBytes: ledger.attemptedBytes + bytes, updatedAt: now });
      await tx.put('meta', { ...meta, stagedBytes: meta.stagedBytes + bytes, pendingBytes: meta.pendingBytes + bytes });
      return { ok: true, token, bytes };
    });
    if (typeof result === 'string') return this.refuse(result, left);
    this.counters.attemptedBytes += result.bytes;
    return result;
  }

  /** Copy the reserved bytes. A late write for a removed or released item does nothing. */
  async store(owner: number, batch: string, item: string, token: string, file: Blob, clip: Blob | null): Promise<StoreResult> {
    const key = entryKey(owner, batch, item);
    try {
      const result = await this.backend.run(['entries', 'blobs', 'meta'], 'readwrite', async (tx): Promise<StoreResult> => {
        const entry = asEntry(await tx.get('entries', key));
        if (!entry || entry.state !== 'reserved' || entry.writeToken !== token) return 'gone';
        if (file.size + (clip?.size ?? 0) !== entry.bytes || (entry.clip === null) !== (clip === null)) return 'gone';
        const record: BlobRecord = { key, file, clip };
        await tx.put('blobs', record);
        await tx.put('entries', { ...entry, state: 'stored', updatedAt: this.now() });
        const meta = asMeta(await tx.get('meta', 'origin'));
        await tx.put('meta', { ...meta, pendingBytes: Math.max(0, meta.pendingBytes - entry.bytes) });
        this.counters.peakStagedBytes = Math.max(this.counters.peakStagedBytes, meta.stagedBytes);
        return 'stored';
      });
      if (result === 'stored') this.counters.storedBytes += file.size + (clip?.size ?? 0);
      else await this.release(key, token, false);
      return result;
    } catch (error) {
      const quota = isQuotaError(error);
      if (quota) this.counters.quotaErrors++;
      await this.release(key, token, quota).catch(() => undefined);
      return quota ? 'quota' : 'failed';
    }
  }

  /** A write that did not happen: the batch stays charged, the origin space is freed. */
  private release(key: string, token: string, quota: boolean): Promise<void> {
    const now = this.now();
    return this.backend.run(['entries', 'meta'], 'readwrite', async (tx) => {
      const meta = asMeta(await tx.get('meta', 'origin'));
      const entry = asEntry(await tx.get('entries', key));
      if (entry && entry.state === 'reserved' && entry.writeToken === token) {
        await tx.put('entries', { ...entry, state: 'failed', writeToken: null, updatedAt: now });
        meta.stagedBytes = Math.max(0, meta.stagedBytes - entry.bytes);
        meta.pendingBytes = Math.max(0, meta.pendingBytes - entry.bytes);
      }
      if (quota) meta.backoffUntil = now + this.limits.quotaBackoffMs;
      await tx.put('meta', meta);
    });
  }

  /** Record what the server reserved, so a reopened page can match its rows. Refused to a stale claim. */
  async noteReservation(owner: number, batch: string, item: string, facts: { mediaId: number; mediaUlid: string | null; hash: string | null }, claim?: string | null): Promise<boolean> {
    const now = this.now();
    return this.backend.run(['entries', 'batches'], 'readwrite', async (tx) => {
      const ledger = await this.ledger(tx, owner, batch);
      if (ledger.closed) return false;
      await tx.put('batches', { ...ledger, serverSeen: true, updatedAt: now });
      const entry = asEntry(await tx.get('entries', entryKey(owner, batch, item)));
      if (!entry) return false;
      const active = entry.lease && entry.lease.expiresAt > now ? entry.lease.token : null;
      if (active !== (claim ?? null)) return false;
      await tx.put('entries', { ...entry, mediaId: facts.mediaId, mediaUlid: facts.mediaUlid, hash: facts.hash ?? entry.hash, updatedAt: now });
      return true;
    });
  }

  /**
   * Claim one transfer for this holder. A claim not renewed within the lease
   * is abandoned and can be taken over. Returns the token, or when to try again.
   */
  async claim(owner: number, batch: string, item: string): Promise<{ token: string } | { until: number } | null> {
    const now = this.now();
    return this.backend.run(['entries'], 'readwrite', async (tx) => {
      const entry = asEntry(await tx.get('entries', entryKey(owner, batch, item)));
      if (!entry) return null;
      if (entry.lease && entry.lease.expiresAt > now) return { until: entry.lease.expiresAt };
      const token = randomId();
      await tx.put('entries', { ...entry, lease: { holder: this.holder, token, expiresAt: now + this.limits.leaseMs } });
      return { token };
    });
  }

  /** Extend a claim; false once another holder has taken it over. */
  async renew(owner: number, batch: string, item: string, token: string): Promise<boolean> {
    const now = this.now();
    return this.backend.run(['entries'], 'readwrite', async (tx) => {
      const entry = asEntry(await tx.get('entries', entryKey(owner, batch, item)));
      if (!entry || entry.lease?.token !== token) return false;
      await tx.put('entries', { ...entry, lease: { ...entry.lease, expiresAt: now + this.limits.leaseMs } });
      return true;
    });
  }

  async unclaim(owner: number, batch: string, item: string, token: string): Promise<void> {
    await this.backend.run(['entries'], 'readwrite', async (tx) => {
      const entry = asEntry(await tx.get('entries', entryKey(owner, batch, item)));
      if (entry?.lease?.token === token) await tx.put('entries', { ...entry, lease: null });
    });
  }

  private async drop(tx: QueueTx, meta: OriginMeta, entry: QueueEntry): Promise<void> {
    meta.stagedBytes = Math.max(0, meta.stagedBytes - staged(entry));
    if (entry.state === 'reserved') meta.pendingBytes = Math.max(0, meta.pendingBytes - entry.bytes);
    await tx.delete('blobs', entry.key);
    await tx.delete('entries', entry.key);
  }

  /**
   * Forget files for good: confirmed on the server, a definitive duplicate,
   * removed or canceled. A tombstone stops any late write from bringing them back.
   */
  async forget(owner: number, batch: string, items: readonly string[]): Promise<void> {
    if (items.length === 0) return;
    const now = this.now();
    await this.backend.run(['entries', 'blobs', 'meta'], 'readwrite', async (tx) => {
      const meta = asMeta(await tx.get('meta', 'origin'));
      for (const item of items) {
        const key = entryKey(owner, batch, item);
        const entry = asEntry(await tx.get('entries', key));
        if (entry) await this.drop(tx, meta, entry);
        else await tx.delete('blobs', key);
        const tombstone: Tombstone = { key, owner, batch, removed: true, createdAt: now };
        await tx.put('entries', tombstone);
      }
      await tx.put('meta', meta);
    });
  }

  /** Discarded, submitted, ended on the server or cleared: delete it all and never stage it again. */
  async closeBatch(owner: number, batch: string): Promise<void> {
    const now = this.now();
    await this.backend.run(['entries', 'blobs', 'batches', 'meta'], 'readwrite', async (tx) => {
      const meta = asMeta(await tx.get('meta', 'origin'));
      for (const value of await tx.list('entries', `${batchKey(owner, batch)}${SEP}`)) {
        const entry = asEntry(value);
        if (entry) await this.drop(tx, meta, entry);
        else if (typeof (value as Keyed | null)?.key === 'string') await tx.delete('entries', (value as Keyed).key);
      }
      const ledger = await this.ledger(tx, owner, batch);
      await tx.put('batches', { ...ledger, closed: true, updatedAt: now });
      await tx.put('meta', meta);
    });
  }

  /**
   * Delete this account's local copies and names. Uploaded drafts are not
   * touched. Its batch budgets stay spent, so clearing never refills them.
   */
  async clearOwner(owner: number): Promise<void> {
    const now = this.now();
    await this.backend.run(['entries', 'blobs', 'batches', 'meta'], 'readwrite', async (tx) => {
      const meta = asMeta(await tx.get('meta', 'origin'));
      for (const value of await tx.list('entries', `${owner}${SEP}`)) {
        const entry = asEntry(value);
        if (entry) await this.drop(tx, meta, entry);
        else if (typeof (value as Keyed | null)?.key === 'string') await tx.delete('entries', (value as Keyed).key);
      }
      for (const value of await tx.list('batches', `${owner}${SEP}`)) {
        const ledger = asLedger(value);
        if (ledger && !ledger.closed) await tx.put('batches', { ...ledger, closed: true, updatedAt: now });
      }
      await tx.put('meta', meta);
    });
  }

  /** Sign-out on a shared device: every account's copies and names go. */
  async clearAll(): Promise<void> {
    const now = this.now();
    await this.backend.run(['entries', 'blobs', 'batches', 'meta'], 'readwrite', async (tx) => {
      // A tab may still be registering a large selection in chunks. Block
      // subsequent chunks in the same transaction that removes the files.
      for (const value of await tx.list('batches', '')) {
        const ledger = asLedger(value);
        if (ledger && !ledger.closed) await tx.put('batches', { ...ledger, closed: true, updatedAt: now });
      }
      for (const key of await tx.keys('entries', '')) await tx.delete('entries', key);
      for (const key of await tx.keys('blobs', '')) await tx.delete('blobs', key);
      const meta = asMeta(await tx.get('meta', 'origin'));
      await tx.put('meta', { ...meta, stagedBytes: 0, pendingBytes: 0 });
    });
  }

  /**
   * Startup cleanup for the signed-in account: other accounts' copies,
   * anything past retention, abandoned writes, damaged records and orphaned
   * bytes. Recounts the origin budget from what remains, so a restart never
   * charges the same bytes twice. Reads metadata and blob keys, never blobs.
   */
  async sweep(owner: number): Promise<void> {
    const now = this.now();
    const limits = this.limits;
    await this.backend.run(['entries', 'blobs', 'batches', 'meta'], 'readwrite', async (tx) => {
      const meta = asMeta(await tx.get('meta', 'origin'));
      let stagedBytes = 0;
      let pendingBytes = 0;
      const kept = new Set<string>();
      for (const value of await tx.list('entries', '')) {
        const key = (value as Keyed | null)?.key;
        if (typeof key !== 'string') continue;
        const entry = asEntry(value);
        if (!entry) {
          const expired = !isTombstone(value) || now - value.createdAt > limits.retentionMs || value.owner !== owner;
          if (expired) await tx.delete('entries', key);
          continue;
        }
        if (entry.owner !== owner || now - entry.createdAt > limits.retentionMs) {
          await tx.delete('entries', key);
          continue;
        }
        let current = entry;
        if (entry.state === 'reserved' && now - entry.updatedAt > limits.leaseMs) {
          // A write that never finished: still charged to its batch, no longer staged.
          current = { ...entry, state: 'failed', writeToken: null, updatedAt: now };
          await tx.put('entries', current);
        }
        stagedBytes += staged(current);
        if (current.state === 'reserved') pendingBytes += current.bytes;
        if (current.state === 'stored') kept.add(key);
      }
      for (const key of await tx.keys('blobs', '')) if (!kept.has(key)) await tx.delete('blobs', key);
      for (const value of await tx.list('batches', '')) {
        const ledger = asLedger(value);
        const key = (value as Keyed | null)?.key;
        if (typeof key !== 'string') continue;
        // Recent entries still need their budget, even when the batch was
        // first opened more than a week ago.
        if (!ledger || now - ledger.updatedAt > limits.retentionMs) await tx.delete('batches', key);
        else if (ledger.owner !== owner && !ledger.closed) await tx.put('batches', { ...ledger, closed: true, updatedAt: now });
      }
      await tx.put('meta', { ...meta, stagedBytes, pendingBytes });
    });
  }

  /** Per-batch counts for this account. Metadata only. */
  async summary(owner: number): Promise<BatchSummary[]> {
    return this.backend.run(['entries', 'batches'], 'readonly', async (tx) => {
      const batches = new Map<string, BatchSummary>();
      for (const value of await tx.list('batches', `${owner}${SEP}`)) {
        const ledger = asLedger(value);
        if (ledger && !ledger.closed) batches.set(ledger.batch, { batch: ledger.batch, stored: 0, storedBytes: 0, named: 0, unreserved: 0, serverSeen: ledger.serverSeen, updatedAt: ledger.updatedAt });
      }
      for (const value of await tx.list('entries', `${owner}${SEP}`)) {
        const entry = asEntry(value);
        const summary = entry ? batches.get(entry.batch) : undefined;
        if (!entry || !summary) continue;
        if (entry.mediaId === null) summary.unreserved++;
        if (entry.state === 'stored') {
          summary.stored++;
          summary.storedBytes += entry.bytes;
        } else {
          summary.named++;
        }
        summary.updatedAt = Math.max(summary.updatedAt, entry.updatedAt);
      }
      return [...batches.values()].filter((summary) => summary.stored + summary.named > 0).sort((a, b) => b.updatedAt - a.updatedAt);
    });
  }

  /** This batch's entries in selection order. Metadata only. */
  async entries(owner: number, batch: string): Promise<QueueEntry[]> {
    return this.backend.run(['entries'], 'readonly', async (tx) => {
      const values = await tx.list('entries', `${batchKey(owner, batch)}${SEP}`);
      return values.flatMap((value) => asEntry(value) ?? []).sort((a, b) => a.seq - b.seq);
    });
  }

  /** Bytes and files this account keeps here. */
  async usage(owner: number): Promise<{ files: number; bytes: number }> {
    const summaries = await this.summary(owner);
    return summaries.reduce((total, summary) => ({ files: total.files + summary.stored, bytes: total.bytes + summary.storedBytes }), { files: 0, bytes: 0 });
  }

  /**
   * One stored file, checked before it is offered: its record must match the
   * entry's sizes and its first byte must still be readable. Null otherwise.
   */
  async open(entry: QueueEntry): Promise<StoredFiles | null> {
    if (entry.state !== 'stored') return null;
    const record = await this.backend.run(['blobs'], 'readonly', (tx) => tx.get('blobs', entry.key)) as BlobRecord | undefined;
    const file = record?.file;
    const clip = record?.clip ?? null;
    if (!(file instanceof Blob) || (clip !== null && !(clip instanceof Blob))) return null;
    if (file.size !== entry.size || (entry.clip === null) !== (clip === null) || (clip && entry.clip && clip.size !== entry.clip.size)) return null;
    if (!await readable(file) || (clip && !await readable(clip))) return null;
    return {
      file: asFile(file, entry.fileName, entry.mime, entry.lastModified),
      clip: clip && entry.clip ? asFile(clip, entry.clip.fileName, entry.clip.mime, entry.clip.lastModified) : null,
    };
  }
}
