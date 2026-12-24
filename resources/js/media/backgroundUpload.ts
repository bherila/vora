/**
 * Background transfers for small batches of private photos (#508). The
 * service worker runs this in a Background Sync event, which the upload page
 * registers when it is hidden. Best effort: the browser decides when (and
 * whether) the event runs and may stop the worker at any moment; a locked
 * phone may make no progress at all. Everything here is bounded, and anything
 * it cannot finish is left exactly where the page will find it.
 *
 * It sends only photos the page already kept on this device (#505) AND
 * prepared there (derivatives and facts, preparePhoto), with the protocol the
 * page uses (privateTransfer.ts). It never makes a copy, never refills a
 * budget, never prepares anything itself and never sends half a Live Photo.
 * It ends at private completion: it never submits, shares, moderates or
 * deletes uploaded drafts.
 *
 * Before sending anything it reads the upload page with the browser's own
 * session, without following a redirect, to learn who is signed in and that
 * session's form token. Both are held in memory for this one event. Other
 * accounts' files, and batches the owner stopped, discarded or left, are left
 * alone. A visible page and this worker never send the same file at once: both
 * hold the file's Web Lock (vora:upload:<sha256>) and the queue's lease.
 */
import { t } from '@/lib/i18n';
import { privateUploadPayload, sendDirect, type ServerUploadDestination, type SignedTargets, type TransferIo, type TransferStep } from '@/media/privateTransfer';
import type { BackgroundCandidate, ItemState, UploadQueue } from '@/media/uploadQueueStore';
import { isDestinationUnavailable, readUploadResponse, UploadHttpError } from '@/media/uploadRequest';

const MiB = 1024 * 1024;

/** One sync event's budget. Small on purpose; #510 tunes it with device measurements. */
export const BACKGROUND_UPLOAD_LIMITS = {
  /** Files sent in one event. */
  files: 8,
  /** Original and derivative bytes sent in one event. */
  bytes: 32 * MiB,
  /** The whole event, after which the transfer in flight is paused (its reservation is kept). */
  eventMs: 120_000,
  /** No new file starts after this. */
  startWithinMs: 75_000,
  /** Tries per request; transient failures only. */
  attempts: 3,
  /** Longest wait between tries, Retry-After included. Longer waits end the event for the browser to retry. */
  maxWaitMs: 10_000,
  /** A JSON request that has not answered by then counts as a timeout. */
  requestMs: 30_000,
  /** Server pages read to find a lost completion (100 rows each). */
  statePages: 5,
  /** Files the page prepares ahead for the worker, at most. */
  prepareAhead: 8,
} as const;

export type BackgroundLimits = { -readonly [K in keyof typeof BACKGROUND_UPLOAD_LIMITS]: number };

/** The one Background Sync tag: registering it again while pending is coalesced by the browser. */
export const BACKGROUND_SYNC_TAG = 'vora-private-uploads';
/** Progress between the worker and open pages. Same origin only; no names, URLs or tokens. */
export const UPLOAD_SYNC_CHANNEL = 'vora-upload-sync';
export const UPLOAD_SYNC_PROBE = 'vora-upload-sync:v1';

/** From the worker to open pages. */
export type WorkerMessage =
  | { type: 'sending'; owner: number; batch: string; item: string }
  | { type: 'uploaded'; owner: number; batch: string; item: string; mediaId: number; mediaUlid: string | null }
  /** Left for the page: it needs the page (a refusal, a missing copy) or someone else has it. */
  | { type: 'deferred'; owner: number; batch: string; item: string }
  | { type: 'ended'; owner: number; sent: number };

/** From a page to the worker: something changed (Stop, remove, discard, leave); look again now. */
export interface PageMessage {
  type: 'check';
  owner: number;
  batch: string;
}

export function isWorkerMessage(value: unknown): value is WorkerMessage {
  const message = value as WorkerMessage | null;
  return typeof message === 'object' && message !== null && typeof message.owner === 'number'
    && ['sending', 'uploaded', 'deferred', 'ended'].includes(message.type);
}

export function isPageMessage(value: unknown): value is PageMessage {
  const message = value as PageMessage | null;
  return typeof message === 'object' && message !== null && message.type === 'check' && typeof message.owner === 'number' && typeof message.batch === 'string';
}

export interface LockManagerLike {
  request<T>(name: string, options: { ifAvailable: true }, callback: (lock: unknown) => Promise<T>): Promise<T>;
}

export interface BackgroundEnv {
  queue: UploadQueue;
  fetch: (input: string, init: RequestInit) => Promise<Response>;
  /** Web Locks. Without them the worker never sends. */
  locks: LockManagerLike | null;
  /** This site's origin, for same-origin API calls. */
  origin: string;
  now: () => number;
  sleep: (ms: number, signal: AbortSignal) => Promise<void>;
  /** Run fn after ms; returns a cancel function. Used only within one event. */
  after: (ms: number, fn: () => void) => () => void;
  post: (message: WorkerMessage) => void;
  online: () => boolean;
  saveData: () => boolean;
  limits?: Partial<BackgroundLimits>;
}

/**
 * How a run ended. 'retry' and 'more' ask the browser to run the event again
 * later (its own backoff); the rest end it.
 */
export type RunOutcome =
  /** No Web Locks, or the owner asked the browser to save data. */
  | 'unavailable'
  /** No session, another account, or a sign-in page: nothing was sent. */
  | 'signed-out'
  | 'nothing'
  | 'done'
  /** The budget ran out with work left. */
  | 'more'
  /** Offline, throttled, unavailable or out of time: try again later. */
  | 'retry';

type ItemResult = 'uploaded' | 'skipped' | 'deferred' | 'signed-out' | 'retry' | 'halted';

/** The session the page would use, read once per event. */
export interface WorkerSession {
  ownerId: number;
  token: string;
}

const PAUSED = t('Background upload paused.');

function abortError(message = PAUSED): DOMException {
  return new DOMException(message, 'AbortError');
}

function isAbort(error: unknown): boolean {
  return typeof error === 'object' && error !== null && (error as { name?: unknown }).name === 'AbortError';
}

function transient(status: number): boolean {
  return status === 0 || status === 408 || status === 429 || status >= 500;
}

/** The destination the page recorded, or undefined when it is not one the reserve accepts. */
export function asDestination(value: unknown): ServerUploadDestination | null | undefined {
  if (value === null) return null;
  const destination = value as { kind?: unknown; ulid?: unknown } | undefined;
  if (destination?.kind === 'profile') return { kind: 'profile' };
  if (destination?.kind === 'event' && typeof destination.ulid === 'string') return { kind: 'event', ulid: destination.ulid };
  if (destination?.kind === 'collection' && (destination.ulid === null || typeof destination.ulid === 'string')) return { kind: 'collection', ulid: destination.ulid };
  return undefined;
}

const CSRF = /<meta\s+name="csrf-token"\s+content="([^"]+)"/i;
const INITIAL_DATA = /<script\s+id="initial-data"[^>]*>([\s\S]*?)<\/script>/i;

/**
 * Who is signed in, and that session's form token, from the upload page the
 * browser would load. A redirect (to sign in, approval or a ban notice) is
 * never followed: it means nobody this worker may send for.
 */
export async function readSession(env: Pick<BackgroundEnv, 'fetch' | 'origin'>, signal: AbortSignal): Promise<WorkerSession | null> {
  const response = await env.fetch(`${env.origin}/upload`, {
    method: 'GET', credentials: 'same-origin', redirect: 'manual', cache: 'no-store', headers: { Accept: 'text/html' }, signal,
  });
  if (response.type === 'opaqueredirect' || response.redirected || response.status !== 200) return null;
  const html = await response.text();
  const token = CSRF.exec(html)?.[1];
  const data = INITIAL_DATA.exec(html)?.[1];
  if (!token || !data) return null;
  try {
    const ownerId = (JSON.parse(data) as { upload?: { ownerId?: unknown } }).upload?.ownerId;
    return typeof ownerId === 'number' && Number.isInteger(ownerId) ? { ownerId, token } : null;
  } catch {
    return null;
  }
}

/** A stop the worker found at a checkpoint. */
class Stopped extends Error {
  constructor(readonly state: Exclude<ItemState, 'ok'>) {
    super(t('Background upload stopped: :state.', { state }));
  }
}

interface ServerRows {
  /** Media id to ready. */
  rows: Map<number, boolean>;
  /** Every page agreed, so a missing row is really gone. */
  complete: boolean;
  /** The server has no such batch for this account. */
  missing: boolean;
  ended: boolean;
}

/**
 * One background run. Create one per sync event; interrupt() lets an open
 * page stop the file in flight at once when it changes something.
 */
export class BackgroundUploader {
  private readonly limits: BackgroundLimits;
  private attempts = 0;
  private attemptedBytes = 0;
  private readonly deadline = new AbortController();
  private current: { owner: number; batch: string; controller: AbortController } | null = null;
  private readonly rowCache = new Map<string, Promise<ServerRows | null>>();
  /** Batches whose destination the site turned off: left for the page, which explains the choices. */
  private readonly pausedBatches = new Set<string>();

  constructor(private readonly env: BackgroundEnv) {
    this.limits = { ...BACKGROUND_UPLOAD_LIMITS, ...env.limits };
  }

  /** A page changed this batch: the file in flight re-checks now. */
  interrupt(owner: number, batch: string): void {
    if (this.current && this.current.owner === owner && this.current.batch === batch) this.current.controller.abort(abortError(t('Background upload interrupted.')));
  }

  async run(): Promise<RunOutcome> {
    const { env } = this;
    if (!env.locks || env.saveData()) return 'unavailable';
    if (!env.online()) return 'retry';
    const started = env.now();
    const cancelDeadline = env.after(this.limits.eventMs, () => this.deadline.abort(abortError()));
    let sent = 0;
    let owner: number | null = null;
    try {
      let session: WorkerSession | null;
      try {
        session = await readSession(env, this.withTimeout(this.deadline.signal));
      } catch {
        return 'retry';
      }
      if (!session) return 'signed-out';
      owner = session.ownerId;
      const work = await env.queue.backgroundWork(session.ownerId);
      if (work.length === 0) return 'nothing';
      const io = this.io(session.token);
      let left = false;
      for (const candidate of work) {
        const size = candidate.entry.bytes + (candidate.entry.preparedBytes ?? 0);
        // An individually oversized photo stays with the page. Smaller
        // photos further down the queue may still fit.
        if (size > this.limits.bytes) continue;
        if (this.pausedBatches.has(`${candidate.entry.owner}:${candidate.entry.batch}`)) continue;
        if (this.attempts >= this.limits.files || this.attemptedBytes + size > this.limits.bytes || env.now() - started >= this.limits.startWithinMs || this.deadline.signal.aborted) {
          left = true;
          break;
        }
        const result = await this.send(io, candidate);
        if (result === 'uploaded') sent++;
        if (result === 'signed-out') return 'signed-out';
        if (result === 'retry' || result === 'halted') return 'retry';
      }
      return left ? 'more' : 'done';
    } finally {
      cancelDeadline();
      if (owner !== null) env.post({ type: 'ended', owner, sent });
    }
  }

  /** A JSON request's own timeout, on top of the event's deadline. */
  private withTimeout(signal: AbortSignal): AbortSignal {
    const controller = new AbortController();
    const abort = (): void => controller.abort(signal.reason);
    if (signal.aborted) abort();
    else signal.addEventListener('abort', abort, { once: true });
    const cancel = this.env.after(this.limits.requestMs, () => controller.abort(new UploadHttpError(408, t('Upload request timed out.'))));
    controller.signal.addEventListener('abort', () => { cancel(); signal.removeEventListener('abort', abort); }, { once: true });
    return controller.signal;
  }

  private io(token: string): TransferIo {
    const { env, limits } = this;
    const deadline = this.deadline.signal;
    const call = async (url: string, init: RequestInit, signal: AbortSignal): Promise<Response> => {
      try {
        return await env.fetch(url, { ...init, signal });
      } catch (error) {
        if (signal.aborted) {
          // Our own request timeout is a 408; a pause or interruption stays an abort.
          throw signal.reason instanceof UploadHttpError ? signal.reason : abortError();
        }
        throw new UploadHttpError(0, error instanceof Error ? error.message : t('Network error.'));
      }
    };
    return {
      put: async (url, blob, headers, signal) => {
        // Count every attempt, including retries and interrupted PUTs.
        if (this.attemptedBytes + blob.size > limits.bytes) {
          this.deadline.abort(abortError());
          throw abortError();
        }
        this.attemptedBytes += blob.size;
        const sendHeaders = Object.fromEntries(Object.entries(headers).filter(([name]) => name.toLowerCase() !== 'content-length'));
        const response = await call(url, { method: 'PUT', body: blob, headers: sendHeaders, credentials: 'omit', mode: 'cors', cache: 'no-store' }, signal);
        // Storage errors keep their status and Retry-After.
        if (!response.ok) await readUploadResponse(response);
      },
      post: async <T>(url: string, body: unknown, signal: AbortSignal): Promise<T> => {
        signal.throwIfAborted();
        // Keep the response to an in-flight mutation, even if a page removes
        // the tile. It identifies the reservation to cancel or reconcile.
        const response = await call(`${env.origin}${url}`, {
          method: 'POST', credentials: 'same-origin', redirect: 'manual', cache: 'no-store',
          headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token },
          body: JSON.stringify(body),
        }, this.withTimeout(deadline));
        // A redirect here is a sign-in page: never followed, treated as signed out.
        if (response.type === 'opaqueredirect') throw new UploadHttpError(401, t('Signed out.'));
        return readUploadResponse<T>(response);
      },
      retry: async <T>(operation: () => Promise<T>, signal: AbortSignal): Promise<T> => {
        for (let attempt = 1; ; attempt++) {
          signal.throwIfAborted();
          if (!env.online()) throw new UploadHttpError(0, t('Offline.'));
          try {
            return await operation();
          } catch (error) {
            if (isAbort(error) || !(error instanceof UploadHttpError) || !transient(error.status)) throw error;
            const wait = error.retryAfter + 1000 * 2 ** (attempt - 1);
            // No long timers: a long Retry-After ends the event, and the browser retries later.
            if (attempt >= limits.attempts || wait > limits.maxWaitMs || deadline.aborted) throw error;
            await env.sleep(wait, signal);
          }
        }
      },
      now: env.now,
    };
  }

  /** The server's rows for a batch, read once per run (fresh: again), bounded. Null when it could not be read. */
  private serverRows(batch: string, signal: AbortSignal, fresh = false): Promise<ServerRows | null> {
    let cached = fresh ? undefined : this.rowCache.get(batch);
    if (!cached) {
      cached = (async (): Promise<ServerRows | null> => {
        const rows = new Map<number, boolean>();
        let complete = true;
        let total: number | undefined;
        try {
          for (let page = 1; page <= this.limits.statePages; page++) {
            const response = await this.env.fetch(`${this.env.origin}/api/uploads/batches/${encodeURIComponent(batch)}?page=${page}`, {
              method: 'GET', credentials: 'same-origin', redirect: 'manual', cache: 'no-store',
              headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, signal: this.withTimeout(signal),
            });
            if (response.status === 404) return { rows, complete: true, missing: true, ended: false };
            if (response.type === 'opaqueredirect') return null;
            const data = await readUploadResponse<{ batch?: { not_submitted_count: number; discarded?: boolean | null }; data?: { id: number; upload_status?: string }[]; meta?: { last_page: number; total?: number } }>(response);
            if (!Array.isArray(data?.data) || !data.meta) return null;
            if (data.batch?.discarded || data.batch?.not_submitted_count === 0) return { rows: new Map(), complete: true, missing: false, ended: true };
            if (data.batch?.not_submitted_count !== data.meta.total) return null;
            if (total !== undefined && data.meta.total !== total) complete = false;
            total = data.meta.total;
            for (const item of data.data) rows.set(item.id, item.upload_status === 'ready');
            if (page >= data.meta.last_page) break;
            if (page === this.limits.statePages) complete = false;
          }
        } catch {
          return null;
        }
        if (total !== undefined && rows.size !== total) complete = false;
        return { rows, complete, missing: false, ended: false };
      })();
      this.rowCache.set(batch, cached);
    }
    return cached;
  }

  private async send(io: TransferIo, candidate: BackgroundCandidate): Promise<ItemResult> {
    const { env } = this;
    const { queue } = env;
    const { owner, batch, item } = candidate.entry;
    if (!env.locks) return 'skipped';
    // Without waiting: if the page (or another worker) holds the file, it is theirs.
    return env.locks.request(`vora:upload:${candidate.prepared.fileHash}`, { ifAvailable: true }, async (lock): Promise<ItemResult> => {
      if (!lock) return 'skipped';
      const claim = await queue.claim(owner, batch, item);
      if (!claim || !('token' in claim)) return 'skipped';
      this.attempts++;
      const token = claim.token;
      const controller = new AbortController();
      const stopOnDeadline = (): void => controller.abort(abortError());
      this.deadline.signal.addEventListener('abort', stopOnDeadline, { once: true });
      if (this.deadline.signal.aborted) stopOnDeadline();
      this.current = { owner, batch, controller };
      const renewEvery = Math.max(1_000, queue.limits.leaseMs / 3);
      let stopRenewing = (): void => {};
      const keepClaim = (): void => {
        stopRenewing = env.after(renewEvery, () => { void queue.renew(owner, batch, item, token).catch(() => false); keepClaim(); });
      };
      keepClaim();
      let finished = false;
      let reserved: { mediaId: number; mediaUlid: string | null } | null = null;
      let completing = false;
      const checkpoint = async (): Promise<void> => {
        const state = await queue.check(owner, batch, item, token);
        if (state !== 'ok') throw new Stopped(state);
      };
      const defer = async (): Promise<ItemResult> => {
        await queue.unprepare(owner, batch, item).catch(() => undefined);
        env.post({ type: 'deferred', owner, batch, item });
        return 'deferred';
      };
      const done = async (mediaId: number, mediaUlid: string | null): Promise<ItemResult> => {
        finished = await queue.finish(owner, batch, item, token, { mediaId, mediaUlid }).catch(() => false);
        // Even if a page took the claim over, the server finished it: say so.
        env.post({ type: 'uploaded', owner, batch, item, mediaId, mediaUlid });
        return 'uploaded';
      };
      /** Ready on the server already (a lost completion)? undefined: gone; null: unknown. */
      const readyOnServer = async (mediaId: number, fresh = false): Promise<boolean | undefined | null> => {
        const state = await this.serverRows(batch, fresh ? this.deadline.signal : controller.signal, fresh);
        if (!state) return null;
        if (state.missing) return undefined;
        const row = state.rows.get(mediaId);
        return row === undefined && !state.complete ? null : row;
      };
      try {
        await checkpoint();
        const found = await queue.item(owner, batch, item);
        if (!found) return 'skipped';
        if ('finished' in found) return 'skipped';
        const entry = found.entry;
        const prepared = entry.prepared;
        if (!prepared || prepared.requestId !== candidate.prepared.requestId) return 'skipped';
        const state = await this.serverRows(batch, controller.signal);
        if (!state) return 'retry';
        if (state.ended || (state.missing && candidate.serverSeen)) return defer();
        const [files, blobs] = await Promise.all([queue.open(entry), queue.openPrepared(entry)]);
        if (!files || !blobs || (prepared.heif && !blobs.display) || (entry.clip !== null) !== (files.clip !== null)) return defer();
        if (entry.mediaId !== null) {
          // An earlier attempt reserved it. Finished, or gone elsewhere?
          const ready = await readyOnServer(entry.mediaId);
          if (ready === true) return done(entry.mediaId, entry.mediaUlid);
          // Released, removed or discarded elsewhere: never revived here.
          if (ready === undefined) return defer();
          if (ready === null) return 'retry';
        }
        const intent = await queue.beginPrepared(owner, batch, item, token, candidate.destination);
        const destination = asDestination(intent?.destination);
        if (destination === undefined) return 'skipped';
        await checkpoint();
        const payload = privateUploadPayload({
          type: 'photo', filename: prepared.filename, contentType: prepared.contentType, size: entry.size, title: prepared.title,
          thumbnailSize: prepared.thumbnailSize, displaySize: prepared.displaySize, perceptualHash: prepared.perceptualHash, fileHash: prepared.fileHash,
          photo: prepared.inspected ? { width: prepared.width, height: prepared.height, metadata: prepared.metadata === null ? null : {
            has_gps: prepared.metadata.has_gps, has_capture_time: prepared.metadata.has_capture_time, has_camera: prepared.metadata.has_camera,
          } } : null,
          capturedAt: prepared.metadata?.captured_at ?? null,
          uploadBatch: batch, destination, sourcePath: prepared.sourcePath,
          liveClip: entry.clip ? { filename: entry.clip.fileName, size: entry.clip.size, contentId: entry.clip.contentId } : null,
        });
        let expiresAt = Infinity;
        // The same request id every time: a repeat returns the same reservation.
        const reserve = async (): Promise<SignedTargets> => {
          const requestedAt = env.now();
          const response = await io.post<SignedTargets>('/api/uploads', { ...payload, upload_request_id: prepared.requestId }, controller.signal);
          expiresAt = response.upload_url_ttl_seconds ? requestedAt + response.upload_url_ttl_seconds * 1000 : Infinity;
          return response;
        };
        const created = await io.retry(reserve, controller.signal);
        const mediaUlid = typeof created.data.ulid === 'string' ? created.data.ulid : null;
        reserved = { mediaId: created.data.id, mediaUlid };
        if (!await queue.noteReservation(owner, batch, item, { mediaId: created.data.id, mediaUlid, hash: prepared.fileHash }, token)) {
          await checkpoint();
          throw new Stopped('stale');
        }
        await checkpoint();
        env.post({ type: 'sending', owner, batch, item });
        const confirmed = new Set<TransferStep>(entry.sent?.mediaId === created.data.id ? entry.sent.steps : []);
        await sendDirect({
          io, created, renew: reserve, expiresAt: () => expiresAt, file: files.file, clip: files.clip,
          thumbnail: blobs.thumbnail, display: blobs.display, heif: prepared.heif, signal: controller.signal, onProgress: () => {}, done: confirmed,
          onStep: async (step) => {
            // Recorded first, so whoever continues never sends these bytes again.
            if (!await queue.noteSent(owner, batch, item, token, created.data.id, step)) {
              const state = await queue.check(owner, batch, item, token);
              throw new Stopped(state === 'ok' ? 'stale' : state);
            }
            await checkpoint();
          },
          beforeComplete: async () => {
            await checkpoint();
            completing = true;
          },
        });
        return await done(created.data.id, mediaUlid);
      } catch (error) {
        return await this.failed(error, { io, owner, batch, item, token, reserved, completing, readyOnServer, done, defer });
      } finally {
        stopRenewing();
        this.deadline.signal.removeEventListener('abort', stopOnDeadline);
        if (this.current?.controller === controller) this.current = null;
        if (!finished) await queue.unclaim(owner, batch, item, token).catch(() => undefined);
      }
    });
  }

  private async failed(error: unknown, context: {
    io: TransferIo; owner: number; batch: string; item: string; token: string;
    reserved: { mediaId: number; mediaUlid: string | null } | null; completing: boolean;
    readyOnServer: (mediaId: number, fresh?: boolean) => Promise<boolean | undefined | null>;
    done: (mediaId: number, mediaUlid: string | null) => Promise<ItemResult>;
    defer: () => Promise<ItemResult>;
  }): Promise<ItemResult> {
    const { env } = this;
    const { io, owner, batch, item, token, reserved } = context;
    let completing = context.completing;
    let stop = error instanceof Stopped ? error.state : null;
    if (!stop && isAbort(error) && !this.deadline.signal.aborted) {
      // A page asked us to look again: find out why. Nothing changed for
      // this file: it stays for the next event or the page.
      const state = await env.queue.check(owner, batch, item, token).catch((): ItemState => 'gone');
      if (state === 'ok') return 'skipped';
      stop = state;
    }
    if (stop && completing && reserved !== null) {
      const ready = await context.readyOnServer(reserved.mediaId, true).catch(() => null);
      if (ready === true) return context.done(reserved.mediaId, reserved.mediaUlid);
      if (ready === false) completing = false;
    }
    if (stop) {
      // Removed, discarded or cleared: release this worker's own pending
      // reservation, as a Stop on the page would. Held (left or stopped) and
      // taken over keep it for whoever continues.
      if ((stop === 'gone' || stop === 'closed') && reserved !== null && !completing) {
        await io.post(`/api/media/${reserved.mediaId}/cancel-upload`, {}, new AbortController().signal).catch(() => undefined);
      }
      return 'skipped';
    }
    if (isAbort(error)) return 'halted';
    const status = error instanceof UploadHttpError ? error.status : null;
    // Completing may have worked with the answer lost: ask the server.
    if (completing && reserved !== null && status !== 401 && status !== 419) {
      const ready = await context.readyOnServer(reserved.mediaId, true).catch(() => null);
      if (ready === true) return context.done(reserved.mediaId, reserved.mediaUlid);
    }
    if (status === 401 || status === 419) return 'signed-out';
    // The destination's feature was turned off: never send this batch's other
    // files anywhere, here or elsewhere. Its uploaded files stay private
    // drafts. The batch is held for the page, which explains the choices and
    // releases it when the owner retries or picks another destination.
    if (isDestinationUnavailable(error)) {
      this.pausedBatches.add(`${owner}:${batch}`);
      await env.queue.hold(owner, batch, true).catch(() => undefined);
    }
    if (status !== null && transient(status)) return 'retry';
    // Refused (403, a duplicate, a changed destination, a missing derivative):
    // the page shows it and decides. Nothing is retried here.
    return context.defer();
  }
}

/** The minimal service worker global this needs (the DOM lib types the page, not the worker). */
export interface SyncScope {
  addEventListener(type: 'sync', listener: (event: SyncEventLike) => void): void;
}

export interface SyncEventLike {
  tag: string;
  lastChance?: boolean;
  waitUntil(promise: Promise<unknown>): void;
}

export interface ChannelLike {
  postMessage(message: unknown): void;
  addEventListener(type: 'message', listener: (event: { data: unknown }) => void): void;
}

/**
 * Attach the sync handler. Overlapping sync events share one run (a repeated
 * or retried event never starts a second sender), and a run that ends with
 * work left or a transient failure rejects, so the browser schedules the next
 * attempt with its own backoff (never on the last chance). No polling, no
 * silent push, no timer outlives the event.
 */
export function installUploadSync(scope: SyncScope, channel: ChannelLike | null, makeEnv: (post: (message: WorkerMessage) => void) => Promise<BackgroundEnv | null>): { running: () => Promise<RunOutcome> | null } {
  let running: Promise<RunOutcome> | null = null;
  let uploader: BackgroundUploader | null = null;
  const post = (message: WorkerMessage): void => {
    try { channel?.postMessage(message); } catch { /* No page is listening. */ }
  };
  channel?.addEventListener('message', (event) => {
    if (isPageMessage(event.data)) uploader?.interrupt(event.data.owner, event.data.batch);
  });
  const run = (): Promise<RunOutcome> => {
    running ??= (async (): Promise<RunOutcome> => {
      const env = await makeEnv(post).catch(() => null);
      if (!env) return 'unavailable';
      uploader = new BackgroundUploader(env);
      return uploader.run();
    })().catch((): RunOutcome => 'retry').finally(() => {
      running = null;
      uploader = null;
    });
    return running;
  };
  scope.addEventListener('sync', (event) => {
    if (event.tag !== BACKGROUND_SYNC_TAG) return;
    event.waitUntil(run().then((outcome) => {
      if ((outcome === 'retry' || outcome === 'more') && !event.lastChance) throw new Error(t('Background upload continues later.'));
    }));
  });
  return { running: () => running };
}
