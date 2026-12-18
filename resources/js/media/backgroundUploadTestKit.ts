/**
 * Fakes for background upload tests (#508), for tests only: the upload API
 * and object storage, Web Locks, a manual clock, and helpers that keep a
 * prepared photo in the device queue the way the upload page does.
 */
import type { BackgroundEnv, LockManagerLike, WorkerMessage } from '@/media/backgroundUpload';
import { type EntryInput, type PreparedRecord, UploadQueue } from '@/media/uploadQueueStore';
import type { MemoryQueueBackend } from '@/media/uploadQueueTestBackend';

export const ORIGIN = 'https://vora.example';
export const STORAGE = 'https://storage.example';
export const BATCH = '0b7c4b6e-0d7e-4a4e-9a51-6f1b0f6f0a01';

export interface ServerMedia {
  id: number;
  ulid: string;
  owner: number;
  batch: string;
  requestId: string | null;
  body: string;
  status: 'pending' | 'ready';
  /** PUTs received per target (original, live, display, thumbnail). */
  puts: Record<string, number>;
  completions: number;
  deleted: boolean;
}

type Reply = Response | Promise<Response>;
type Hook = (url: string, init: RequestInit) => Reply | undefined;

function json(body: unknown, status = 200, headers: Record<string, string> = {}): Response {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json', ...headers } });
}

/** A redirect the worker must never follow (to sign in). */
export function opaqueRedirect(): Response {
  return { type: 'opaqueredirect', status: 0, ok: false, redirected: false, headers: new Headers(), text: async () => '' } as unknown as Response;
}

export class FakeClock {
  now = 1_700_000_000_000;
  private timers: { at: number; fn: () => void }[] = [];

  after = (ms: number, fn: () => void): (() => void) => {
    const timer = { at: this.now + ms, fn };
    this.timers.push(timer);
    return () => { this.timers = this.timers.filter((other) => other !== timer); };
  };

  /** Move time forward, firing what falls due. */
  advance(ms: number): void {
    this.now += ms;
    const due = this.timers.filter((timer) => timer.at <= this.now);
    this.timers = this.timers.filter((timer) => timer.at > this.now);
    due.forEach((timer) => timer.fn());
  }
}

/** The upload API and object storage, as far as a private photo upload goes. */
export class FakeServer {
  owner = 1;
  token = 'csrf-one';
  signedIn = true;
  ttlSeconds = 1800;
  media = new Map<number, ServerMedia>();
  calls: { method: string; url: string; body?: unknown; headers?: Record<string, string> }[] = [];
  /** Checked before the default handler; return a Response (or a promise of one) to answer, or throw. */
  hooks: Hook[] = [];
  private nextId = 500;
  private signatures = 0;

  constructor(private readonly clock: FakeClock) {}

  reserves(): number {
    return this.calls.filter((call) => call.method === 'POST' && call.url === `${ORIGIN}/api/uploads`).length;
  }

  completions(): number {
    return [...this.media.values()].reduce((total, media) => total + media.completions, 0);
  }

  puts(target?: string): number {
    return this.calls.filter((call) => call.method === 'PUT' && (!target || call.url.includes(`/${target}?`))).length;
  }

  readonly fetch = async (url: string, init: RequestInit = {}): Promise<Response> => {
    const method = init.method ?? 'GET';
    const headers = Object.fromEntries(Object.entries((init.headers ?? {}) as Record<string, string>));
    const body = typeof init.body === 'string' ? JSON.parse(init.body) as unknown : undefined;
    this.calls.push({ method, url, ...(body === undefined ? {} : { body }), headers });
    init.signal?.throwIfAborted();
    for (const hook of this.hooks) {
      const reply = hook(url, init);
      if (reply) return reply;
    }
    return this.handle(method, url, body, headers);
  };

  /** What the server does with a request, for a hook that delays or loses the answer (not logged again). */
  respond(url: string, init: RequestInit = {}): Response {
    const headers = Object.fromEntries(Object.entries((init.headers ?? {}) as Record<string, string>));
    const body = typeof init.body === 'string' ? JSON.parse(init.body) as unknown : undefined;
    return this.handle(init.method ?? 'GET', url, body, headers);
  }

  private signed(media: ServerMedia, target: string): string {
    this.signatures++;
    return `${STORAGE}/${media.id}/${target}?sig=${this.signatures}&expires=${this.clock.now + this.ttlSeconds * 1000}`;
  }

  private targets(media: ServerMedia, payload: Record<string, unknown>): Record<string, unknown> {
    return {
      success: true, data: { id: media.id, ulid: media.ulid }, upload_url: this.signed(media, 'original'), upload_url_ttl_seconds: this.ttlSeconds,
      upload_headers: { 'Content-Type': String(payload.content_type), 'Content-Length': String(payload.size) },
      thumbnail_upload_url: payload.has_thumbnail ? this.signed(media, 'thumbnail') : null,
      thumbnail_upload_headers: payload.has_thumbnail ? { 'Content-Type': 'image/jpeg' } : null,
      display_upload_url: payload.has_display ? this.signed(media, 'display') : null,
      display_upload_headers: payload.has_display ? { 'Content-Type': 'image/jpeg' } : null,
      live_upload_url: payload.live_clip ? this.signed(media, 'live') : null,
      live_upload_headers: payload.live_clip ? { 'Content-Type': 'video/quicktime' } : null,
      multipart: { enabled: false, threshold_bytes: 0, part_size_bytes: 0 },
    };
  }

  private handle(method: string, url: string, body: unknown, headers: Record<string, string>): Response {
    const targetUrl = new URL(url, ORIGIN);
    const path = targetUrl.origin === ORIGIN ? targetUrl.pathname + targetUrl.search : null;
    if (method === 'GET' && path === '/upload') {
      if (!this.signedIn) return opaqueRedirect();
      const data = JSON.stringify({ upload: { ownerId: this.owner, destination: null } });
      return new Response(`<!doctype html><html><head><meta name="csrf-token" content="${this.token}"></head><body>`
        + `<script id="initial-data" type="application/json" nonce="n">${data}</script></body></html>`, { status: 200, headers: { 'Content-Type': 'text/html' } });
    }
    if (method === 'PUT' && targetUrl.origin === STORAGE) {
      const [, id, target] = /^https:\/\/storage\.example\/(\d+)\/(\w+)\?/.exec(url) ?? [];
      const media = this.media.get(Number(id));
      const expires = Number(/expires=(\d+)/.exec(url)?.[1]);
      if (!media || media.deleted || expires <= this.clock.now) return new Response('<Error>AccessDenied</Error>', { status: 403 });
      media.puts[target!] = (media.puts[target!] ?? 0) + 1;
      return new Response('', { status: 200, headers: { ETag: '"etag"' } });
    }
    if (path === null) return json({ message: 'Unknown origin.' }, 404);
    if (!this.signedIn) return opaqueRedirect();
    if (method !== 'GET' && headers['X-CSRF-TOKEN'] !== this.token) return json({ message: 'CSRF token mismatch.' }, 419);
    if (method === 'POST' && path === '/api/uploads') {
      const payload = body as Record<string, unknown>;
      const requestId = typeof payload.upload_request_id === 'string' ? payload.upload_request_id : null;
      const prior = [...this.media.values()].find((media) => requestId !== null && media.requestId === requestId && media.owner === this.owner);
      if (prior) {
        // Replays must match exactly, and only a pending upload is re-signed.
        if (prior.body !== JSON.stringify(payload) || prior.deleted) return json({ message: 'Conflict.' }, 409);
        return json(this.targets(prior, payload), 201);
      }
      const media: ServerMedia = {
        id: this.nextId, ulid: `01HZ${String(this.nextId).padStart(22, '0')}`, owner: this.owner, batch: String(payload.upload_batch), requestId,
        body: JSON.stringify(payload), status: 'pending', puts: {}, completions: 0, deleted: false,
      };
      this.nextId++;
      this.media.set(media.id, media);
      return json(this.targets(media, payload), 201);
    }
    const complete = /^\/api\/media\/(\d+)\/complete$/.exec(path);
    if (method === 'POST' && complete) {
      const media = this.media.get(Number(complete[1]));
      if (!media || media.deleted || media.owner !== this.owner) return json({ message: 'Not found.' }, 404);
      if (media.status === 'ready') return json({ message: 'Already complete.' }, 409);
      if (!media.puts.original) return json({ message: 'The file was not uploaded.' }, 422);
      media.status = 'ready';
      media.completions++;
      return json({ success: true, data: { id: media.id, ulid: media.ulid } });
    }
    const cancel = /^\/api\/media\/(\d+)\/cancel-upload$/.exec(path);
    if (method === 'POST' && cancel) {
      const media = this.media.get(Number(cancel[1]));
      if (!media || media.deleted) return json({ message: 'Not found.' }, 404);
      if (media.status === 'ready') return json({ message: 'Already complete.' }, 409);
      media.deleted = true;
      return json({ success: true });
    }
    const batch = /^\/api\/uploads\/batches\/([0-9a-f-]+)\?page=(\d+)$/.exec(path);
    if (method === 'GET' && batch) {
      const rows = [...this.media.values()].filter((media) => media.batch === batch[1] && media.owner === this.owner && !media.deleted);
      if (rows.length === 0) return json({ message: 'Not found.' }, 404);
      return json({ batch: { upload_batch: batch[1], not_submitted_count: rows.length }, data: rows.map((media) => ({ id: media.id, upload_status: media.status })), meta: { last_page: 1, total: rows.length } });
    }
    return json({ message: 'Not found.' }, 404);
  }
}

/** Web Locks for one origin: shared by the page and the worker, released when a holder ends. */
export class FakeLocks implements LockManagerLike {
  readonly held = new Set<string>();
  private readonly waiting = new Map<string, (() => void)[]>();

  async request<T>(name: string, options: { ifAvailable?: true; signal?: AbortSignal }, callback: (lock: unknown) => Promise<T>): Promise<T> {
    if (options.ifAvailable && this.held.has(name)) return callback(null);
    while (this.held.has(name)) await new Promise<void>((resolve) => this.waiting.set(name, [...(this.waiting.get(name) ?? []), resolve]));
    this.held.add(name);
    try {
      return await callback({ name });
    } finally {
      this.held.delete(name);
      const next = this.waiting.get(name)?.shift();
      next?.();
    }
  }
}

export function hashFor(item: string): string {
  return Array.from(item, (c) => c.charCodeAt(0).toString(16)).join('').padEnd(64, 'a').slice(0, 64);
}

let uuid = 0;
/** A fresh upload request id, as the page makes with each prepared file. */
export function newRequestId(): string {
  uuid++;
  return `00000000-0000-4000-8000-${String(uuid).padStart(12, '0')}`;
}

export interface KeepOptions {
  owner?: number;
  batch?: string;
  size?: number;
  clip?: number;
  heif?: boolean;
  display?: boolean;
  thumbnail?: boolean;
  /** Record the page's destination (the worker needs one). */
  destination?: unknown;
  prepare?: boolean;
  seq?: number;
}

/** Keep a photo on the device and prepare it, as the upload page does. */
export async function keepPrepared(backend: MemoryQueueBackend, clock: FakeClock, item: string, options: KeepOptions = {}): Promise<{ record: PreparedRecord; entry: EntryInput }> {
  const owner = options.owner ?? 1;
  const batch = options.batch ?? BATCH;
  const size = options.size ?? 1000;
  const page = new UploadQueue(backend, { now: () => clock.now, estimate: async () => ({ quota: 10 * 1024 ** 3, usage: 0 }), holder: 'page-setup' });
  const name = `${item}.${options.heif ? 'heic' : 'jpg'}`;
  const mime = options.heif ? 'image/heic' : 'image/jpeg';
  const entry: EntryInput = {
    item, seq: options.seq ?? item.charCodeAt(0), name, fileName: name, mime, lastModified: 1, size, kind: 'photo',
    clip: options.clip ? { fileName: `${item}.mov`, mime: 'video/quicktime', lastModified: 1, size: options.clip, contentId: 'live-id' } : null,
  };
  await page.register(owner, batch, [entry]);
  const reservation = await page.reserve(owner, batch, item);
  if (!reservation.ok) throw new Error(`could not keep ${item}`);
  const file = new File([new Uint8Array(size)], name, { type: mime, lastModified: 1 });
  const clip = options.clip ? new File([new Uint8Array(options.clip)], `${item}.mov`, { type: 'video/quicktime', lastModified: 1 }) : null;
  if (await page.store(owner, batch, item, reservation.token, file, clip) !== 'stored') throw new Error(`could not store ${item}`);
  const thumbnail = options.thumbnail === false ? null : new Blob([new Uint8Array(10)], { type: 'image/jpeg' });
  const display = options.display === false ? null : new Blob([new Uint8Array(20)], { type: 'image/jpeg' });
  const record: PreparedRecord = {
    requestId: newRequestId(), fileHash: hashFor(item), filename: name, contentType: mime, title: item, sourcePath: null,
    heif: options.heif ?? false, perceptualHash: 'ffff0000ffff0000', width: 4000, height: 3000, inspected: true,
    metadata: { has_gps: false, has_capture_time: true, has_camera: true, captured_at: '2026-12-01T10:00:00' },
    thumbnailSize: thumbnail?.size ?? null, displaySize: display?.size ?? null,
  };
  if (options.prepare !== false) {
    const prepared = await page.prepare(owner, batch, item, record, { thumbnail, display });
    if (prepared !== 'prepared') throw new Error(`could not prepare ${item}: ${prepared}`);
  }
  if (options.destination !== undefined) await page.noteIntent(owner, batch, options.destination);
  return { record, entry };
}

export interface WorkerHarness {
  env: BackgroundEnv;
  messages: WorkerMessage[];
  queue: UploadQueue;
}

/** One worker instance: its own queue holder (a restarted worker is a new holder). */
export function workerEnv(backend: MemoryQueueBackend, clock: FakeClock, server: FakeServer, locks: LockManagerLike | null, overrides: Partial<BackgroundEnv> = {}): WorkerHarness {
  const messages: WorkerMessage[] = [];
  const queue = new UploadQueue(backend, { now: () => clock.now, holder: `worker-${Math.random()}` });
  const env: BackgroundEnv = {
    queue,
    fetch: server.fetch,
    locks,
    origin: ORIGIN,
    now: () => clock.now,
    sleep: async (ms) => { clock.advance(ms); },
    after: clock.after,
    post: (message) => messages.push(message),
    online: () => true,
    saveData: () => false,
    ...overrides,
  };
  return { env, messages, queue };
}

/** A promise the test settles. */
export function gate<T = void>(): { promise: Promise<T>; open: (value: T) => void } {
  let open!: (value: T) => void;
  const promise = new Promise<T>((resolve) => { open = resolve; });
  return { promise, open };
}
