/**
 * The decisions of the guest load rehearsal (rehearse.mjs): options and safety
 * refusals, the retry policy, cookies, measurements and the correctness checks.
 *
 * Plain TypeScript with no imports, so Node runs it directly (type stripping)
 * and Jest tests it. Everything that opens a socket, a file or a process is in
 * the .mjs files beside it.
 */

export const OPT_IN = 'VORA_LOAD_REHEARSAL';

/** Submit's own limit (SubmitUploadsRequest::MAX_MEDIA). */
export const SUBMIT_CHUNK = 100;

/** A problem to show without a stack trace. */
export class RehearsalError extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'RehearsalError';
  }
}

// --- Options ---------------------------------------------------------------

export interface Options {
  target: string;
  confirmHost: string | null;
  logins: string | null;
  guests: number;
  photos: number;
  photoBytes: number;
  videos: number;
  boundaryFiles: number;
  transfers: number;
  lost: number;
  approve: number;
  seed: number;
  drainTimeout: number;
  webWorkers: number;
  storageDelayMs: number;
  limits: Limits;
  json: string | null;
  keep: boolean;
}

export interface Limits {
  /** p95 in milliseconds by operation, or for `*` every operation. */
  p95: Record<string, number>;
  drainSeconds: number | null;
}

type RawOptions = Record<string, string | boolean | string[] | undefined>;

function whole(raw: RawOptions, name: string, fallback: number, min: number, max: number): number {
  const value = raw[name];
  if (value === undefined) return fallback;
  const number = typeof value === 'string' && /^\d+$/.test(value) ? Number(value) : NaN;
  if (!Number.isInteger(number) || number < min || number > max) {
    throw new RehearsalError(`--${name} must be a whole number from ${min} to ${max}.`);
  }
  return number;
}

function text(raw: RawOptions, name: string): string | null {
  const value = raw[name];
  return typeof value === 'string' && value !== '' ? value : null;
}

/** `--max-p95 1500` for every operation, `--max-p95 reserve=800` for one. */
export function parseLimits(entries: readonly string[], drain: number | null): Limits {
  const p95: Record<string, number> = {};
  for (const entry of entries) {
    const match = /^(?:([a-z-]+)=)?(\d+)$/.exec(entry);
    if (!match) throw new RehearsalError(`--max-p95 takes milliseconds or operation=milliseconds, not "${entry}".`);
    p95[match[1] ?? '*'] = Number(match[2]);
  }
  return { p95, drainSeconds: drain };
}

export function parseOptions(raw: RawOptions): Options {
  const target = text(raw, 'target');
  if (target === null) {
    throw new RehearsalError('Name a target: --target local, or --target https://<staging host>. There is no default.');
  }
  const lost = raw.lost === undefined ? 0.5 : Number(raw.lost);
  if (!Number.isFinite(lost) || lost < 0 || lost > 1) throw new RehearsalError('--lost must be a fraction from 0 to 1.');
  const guests = whole(raw, 'guests', 20, 2, 200);
  return {
    target,
    confirmHost: text(raw, 'confirm-host'),
    logins: text(raw, 'logins'),
    guests,
    photos: whole(raw, 'photos', 10, 1, 100),
    photoBytes: whole(raw, 'photo-bytes', 300_000, 100_000, 25_000_000),
    videos: whole(raw, 'videos', guests, 0, guests),
    boundaryFiles: whole(raw, 'boundary-files', SUBMIT_CHUNK + 1, 0, 600),
    transfers: whole(raw, 'transfers', 2, 1, 8),
    lost,
    approve: whole(raw, 'approve', 2, 1, 100),
    seed: whole(raw, 'seed', Date.now() % 1_000_000_000, 0, 0xffff_ffff),
    drainTimeout: whole(raw, 'drain-timeout', 180, 10, 3_600),
    webWorkers: whole(raw, 'web-workers', 8, 2, 64),
    storageDelayMs: whole(raw, 'storage-delay-ms', 0, 0, 5_000),
    limits: parseLimits(Array.isArray(raw['max-p95']) ? raw['max-p95'] : [],
      raw['max-drain'] === undefined ? null : whole(raw, 'max-drain', 0, 1, 3_600)),
    json: text(raw, 'json'),
    keep: raw.keep === true,
  };
}

// --- Safety ----------------------------------------------------------------

export type Target = { kind: 'local' } | { kind: 'remote'; origin: string };

/**
 * Where the run may go. Anything but the disposable local target needs the
 * opt-in variable and the host typed a second time, and HTTPS off loopback.
 */
export function checkTarget(options: Pick<Options, 'target' | 'confirmHost' | 'logins'>, optIn: string | undefined): Target {
  if (options.target === 'local') {
    if (options.logins !== null || options.confirmHost !== null) {
      throw new RehearsalError('--logins and --confirm-host are for a remote target; --target local makes its own accounts.');
    }
    return { kind: 'local' };
  }
  let url: URL;
  try {
    url = new URL(options.target);
  } catch {
    throw new RehearsalError('--target must be "local" or an origin such as https://staging.example.test.');
  }
  if (url.username !== '' || url.password !== '' || url.pathname !== '/' || url.search !== '' || url.hash !== '') {
    throw new RehearsalError('--target must be an origin only, with no path, query or credentials.');
  }
  const loopback = ['127.0.0.1', 'localhost', '[::1]'].includes(url.hostname);
  if (url.protocol !== 'https:' && !(url.protocol === 'http:' && loopback)) {
    throw new RehearsalError('--target must use https, except on this computer.');
  }
  if (optIn !== '1') {
    throw new RehearsalError(`This writes accounts, an Event and uploads to the target. Set ${OPT_IN}=1 to allow it.`);
  }
  if (options.confirmHost !== url.host) {
    throw new RehearsalError(`Type the target's host again to confirm it: --confirm-host ${url.host}`);
  }
  if (options.logins === null) {
    throw new RehearsalError('A remote target needs --logins, a private directory of files made by auth-manager:test-logins.');
  }
  return { kind: 'remote', origin: url.origin };
}

/** The reserved names the provider accepts for synthetic logins; nobody can receive mail at them. */
export function isSyntheticEmail(email: string): boolean {
  const match = /^[^@\s]+@([a-z0-9.-]+)$/i.exec(email.trim());
  if (!match) return false;
  const domain = match[1]!.toLowerCase();
  return /(?:^|\.)example\.(?:com|net|org)$/.test(domain) || /\.(?:test|example|invalid|localhost)$/.test(domain);
}

/**
 * An installation with one real person is not a rehearsal target, whatever its
 * host is called. This is how production is refused: the check reads the
 * target's own account list rather than trusting the operator's description.
 */
export function refuseRealPeople(accounts: readonly { email?: unknown }[], total: number): void {
  if (accounts.length !== total) throw new RehearsalError('The account list changed while it was read. Nothing was uploaded; try again.');
  const real = accounts.filter((account) => typeof account.email !== 'string' || !isSyntheticEmail(account.email)).length;
  if (real > 0) {
    throw new RehearsalError(`Refusing: ${real} of ${total} accounts there do not use a reserved test address, so this is not an isolated rehearsal instance. Nothing was uploaded.`);
  }
}

export interface Login {
  label: string;
  email: string;
  password: string;
}

/** The private files `auth-manager:test-logins create --output` writes, by name. */
export function readLogins(files: ReadonlyMap<string, string>, guests: number, now: number): Login[] {
  const wanted = ['organizer', 'outsider', ...Array.from({ length: guests }, (_, index) => guestLabel(index))];
  const emails = new Set<string>();
  return wanted.map((label) => {
    const file = `${label}.json`;
    const contents = files.get(file);
    if (contents === undefined) throw new RehearsalError(`--logins has no ${file}.`);
    let data: Record<string, unknown>;
    try {
      data = JSON.parse(contents) as Record<string, unknown>;
    } catch {
      throw new RehearsalError(`${file} is not JSON.`);
    }
    const { email, password } = data;
    if (typeof email !== 'string' || typeof password !== 'string' || password === '') throw new RehearsalError(`${file} has no email and password.`);
    if (!isSyntheticEmail(email)) throw new RehearsalError(`${file} does not use a reserved test address.`);
    if (emails.has(email.toLowerCase())) throw new RehearsalError(`${file} repeats another file's account.`);
    emails.add(email.toLowerCase());
    if (typeof data.expires_at !== 'string' || !(Date.parse(data.expires_at) > now)) {
      throw new RehearsalError(`${file} is not a live short-lived test login (expires_at is missing or past).`);
    }
    return { label, email, password };
  });
}

export function guestLabel(index: number): string {
  return `guest-${String(index + 1).padStart(3, '0')}`;
}

// --- Cookies ---------------------------------------------------------------

/** One person's browser session, per origin. Enough of RFC 6265 for vora and its provider. */
export class CookieJar {
  private readonly cookies = new Map<string, { origin: string; path: string; name: string; value: string }>();

  store(url: string, headers: readonly string[]): void {
    const { origin } = new URL(url);
    for (const header of headers) {
      const [pair = '', ...attributes] = header.split(';');
      const at = pair.indexOf('=');
      if (at < 1) continue;
      const name = pair.slice(0, at).trim();
      const attribute = (wanted: string): string | null => {
        for (const entry of attributes) {
          const [key = '', ...rest] = entry.split('=');
          if (key.trim().toLowerCase() === wanted) return rest.join('=').trim();
        }
        return null;
      };
      const path = attribute('path')?.startsWith('/') ? attribute('path')! : '/';
      const key = `${origin} ${path} ${name}`;
      const age = attribute('max-age');
      const expires = attribute('expires');
      const gone = age !== null ? Number(age) <= 0 : expires !== null && Date.parse(expires) <= Date.now();
      if (gone) this.cookies.delete(key);
      else this.cookies.set(key, { origin, path, name, value: pair.slice(at + 1).trim() });
    }
  }

  header(url: string): string {
    return this.matching(url).map(({ name, value }) => `${name}=${value}`).join('; ');
  }

  value(url: string, name: string): string | null {
    const found = this.matching(url).find((cookie) => cookie.name === name);
    return found ? decodeURIComponent(found.value) : null;
  }

  private matching(url: string): { path: string; name: string; value: string }[] {
    const { origin, pathname } = new URL(url);
    return [...this.cookies.values()]
      .filter((cookie) => cookie.origin === origin
        && (pathname === cookie.path || pathname.startsWith(cookie.path.endsWith('/') ? cookie.path : `${cookie.path}/`)))
      .sort((a, b) => b.path.length - a.path.length);
  }
}

// --- Requests and retries --------------------------------------------------

/** Seconds or an HTTP date, as uploadRequest.ts reads it. */
export function retryAfterMs(value: string | null | undefined, now = Date.now()): number {
  if (!value) return 0;
  const ms = /^\d+$/.test(value) ? Number(value) * 1000 : Date.parse(value) - now;
  return Number.isFinite(ms) && ms > 0 ? ms : 0;
}

/**
 * How a response is lost. `after`: the server answered and the phone never saw
 * it. `during`: the connection drops while the server is still working, so the
 * retry can arrive while the first request is running.
 */
export type Loss = 'after' | 'during';

export interface Attempt {
  /** 0 when no response was seen. */
  status: number;
  retryAfter?: string | null;
  /** Null when no response arrived, so there is nothing to time. */
  ms: number | null;
  /** The rehearsal threw this response away. */
  lost?: boolean;
}

/** As upload.ts. */
export const MAX_ATTEMPTS = 6;
const MAX_BACKOFF_MS = 20_000;

/** The statuses the upload page retries (withRetries in upload.ts). */
export function isTransient(status: number): boolean {
  return status === 0 || status === 408 || status === 429 || status >= 500;
}

export interface RetryIo<T extends Attempt> {
  send: (attempt: number) => Promise<T>;
  sleep: (ms: number) => Promise<void>;
  random?: () => number;
  /** Told about every attempt and the wait that follows it (0 for the last). */
  record?: (attempt: T, waitMs: number) => void;
  now?: () => number;
}

/**
 * The upload page's policy (withRetries in upload.ts): six attempts, 429s
 * included, each no sooner than Retry-After. Returns the last answer, whatever
 * it was.
 */
export async function withRetries<T extends Attempt>({ send, sleep, random = Math.random, record, now = Date.now }: RetryIo<T>): Promise<T> {
  for (let attempt = 1; ; attempt++) {
    const result = await send(attempt);
    if (!isTransient(result.status) || attempt === MAX_ATTEMPTS) {
      record?.(result, 0);
      return result;
    }
    const cap = Math.min(1_000 * 2 ** (attempt - 1), MAX_BACKOFF_MS);
    const wait = retryAfterMs(result.retryAfter, now()) + Math.round(cap * (0.5 + random() / 2));
    record?.(result, wait);
    await sleep(wait);
  }
}

// --- Measurements ----------------------------------------------------------

/** Nearest-rank percentile of unsorted values; null when there are none. */
export function percentile(values: readonly number[], rank: number): number | null {
  if (values.length === 0) return null;
  const sorted = [...values].sort((a, b) => a - b);
  return sorted[Math.max(0, Math.ceil((rank / 100) * sorted.length) - 1)]!;
}

export interface OperationSummary {
  stage: string;
  operation: string;
  requests: number;
  attempts: number;
  retries: number;
  lost: number;
  throttled: number;
  serverErrors: number;
  dropped: number;
  p50: number | null;
  p95: number | null;
  p99: number | null;
  max: number | null;
}

interface Bucket {
  requests: number;
  attempts: number;
  lost: number;
  throttled: number;
  serverErrors: number;
  dropped: number;
  ms: number[];
}

/** Counts and timings only: never a URL, an account, a token or a file name. */
export class Metrics {
  private readonly buckets = new Map<string, Bucket>();
  private readonly stages: { name: string; seconds: number }[] = [];

  attempt(stage: string, operation: string, attempt: Attempt, first: boolean): void {
    const key = `${stage}\n${operation}`;
    let bucket = this.buckets.get(key);
    if (!bucket) this.buckets.set(key, bucket = { requests: 0, attempts: 0, lost: 0, throttled: 0, serverErrors: 0, dropped: 0, ms: [] });
    if (first) bucket.requests++;
    bucket.attempts++;
    if (attempt.lost) bucket.lost++;
    else if (attempt.status === 429) bucket.throttled++;
    else if (attempt.status >= 500) bucket.serverErrors++;
    else if (attempt.status === 0) bucket.dropped++;
    if (attempt.ms !== null) bucket.ms.push(attempt.ms);
  }

  stage(name: string, seconds: number): void {
    this.stages.push({ name, seconds: Math.round(seconds * 10) / 10 });
  }

  stageTimes(): { name: string; seconds: number }[] {
    return [...this.stages];
  }

  summary(): OperationSummary[] {
    return [...this.buckets].map(([key, bucket]) => {
      const [stage = '', operation = ''] = key.split('\n');
      const rank = (value: number): number | null => {
        const found = percentile(bucket.ms, value);
        return found === null ? null : Math.round(found);
      };
      return {
        stage, operation, requests: bucket.requests, attempts: bucket.attempts, retries: bucket.attempts - bucket.requests,
        lost: bucket.lost, throttled: bucket.throttled, serverErrors: bucket.serverErrors, dropped: bucket.dropped,
        p50: rank(50), p95: rank(95), p99: rank(99), max: rank(100),
      };
    });
  }
}

export interface QueueSample {
  /** Milliseconds since the first sample. */
  at: number;
  pending: number;
  /** Null when the target does not say. */
  oldestSeconds: number | null;
}

export interface QueueSummary {
  maxPending: number;
  maxAgeSeconds: number | null;
  /** From the last upload's Submit until nothing was waiting; null when that never happened. */
  drainSeconds: number | null;
}

/** `from` is when arrivals stopped, on the samples' clock. */
export function queueSummary(samples: readonly QueueSample[], from: number): QueueSummary {
  let lastBusy = -1;
  samples.forEach((sample, index) => { if (sample.pending > 0) lastBusy = index; });
  const empty = samples.slice(lastBusy + 1).find((sample) => sample.at >= from);
  return {
    maxPending: Math.max(0, ...samples.map((sample) => sample.pending)),
    maxAgeSeconds: samples.some((sample) => sample.oldestSeconds === null) ? null : Math.max(0, ...samples.map((sample) => sample.oldestSeconds ?? 0)),
    drainSeconds: empty ? Math.round((empty.at - from) / 100) / 10 : null,
  };
}

/** Speed is compared and reported; it never decides the exit status. */
export function overLimits(operations: readonly OperationSummary[], drainSeconds: number | null, limits: Limits): string[] {
  const over: string[] = [];
  for (const row of operations) {
    const limit = limits.p95[row.operation] ?? limits.p95['*'];
    if (limit !== undefined && row.p95 !== null && row.p95 > limit) over.push(`${row.stage} / ${row.operation}: p95 ${row.p95} ms is over ${limit} ms`);
  }
  if (limits.drainSeconds !== null && (drainSeconds === null || drainSeconds > limits.drainSeconds)) {
    over.push(`background work: ${drainSeconds === null ? 'not finished' : `${drainSeconds} s`}, over ${limits.drainSeconds} s`);
  }
  return over;
}

// --- Correctness -----------------------------------------------------------

/** What one guest sent, and what the Event holds for them afterwards. */
export interface GuestOutcome {
  label: string;
  /** SHA-256 of every file the guest submitted. */
  sent: readonly string[];
  /** Every row the guest's own gallery lists, by ULID, with the hash of its downloaded original. */
  stored: readonly { ulid: string; sha256: string | null }[];
  /** ULIDs the server confirmed to the guest. */
  confirmed: readonly string[];
  expectedBytes: number;
  usedBytes: number;
  /** Files still not submitted. */
  leftOver: number;
}

/** One sentence per broken promise; empty when every file arrived exactly once. */
export function guestFailures(guest: GuestOutcome): string[] {
  const failures: string[] = [];
  const count = (values: readonly string[]): Map<string, number> => {
    const counts = new Map<string, number>();
    for (const value of values) counts.set(value, (counts.get(value) ?? 0) + 1);
    return counts;
  };
  const byHash = count(guest.stored.map((row) => row.sha256 ?? ''));
  const missing = guest.sent.filter((hash) => !byHash.has(hash)).length;
  if (missing > 0) failures.push(`${guest.label}: ${missing} of ${guest.sent.length} submitted files are missing or changed`);
  const repeated = [...byHash].filter(([hash, times]) => hash !== '' && times > 1).length;
  if (repeated > 0) failures.push(`${guest.label}: ${repeated} files were contributed more than once`);
  const expected = new Set(guest.sent);
  const extra = guest.stored.filter((row) => row.sha256 !== null && !expected.has(row.sha256)).length;
  if (extra > 0) failures.push(`${guest.label}: ${extra} files in the Event were never sent by this guest`);
  const listed = count(guest.stored.map((row) => row.ulid));
  if ([...listed.values()].some((times) => times > 1)) failures.push(`${guest.label}: the gallery lists an item twice`);
  if (guest.stored.length !== guest.sent.length) failures.push(`${guest.label}: ${guest.stored.length} items stored for ${guest.sent.length} files`);
  const unlisted = guest.confirmed.filter((ulid) => !listed.has(ulid)).length;
  if (unlisted > 0) failures.push(`${guest.label}: ${unlisted} files the server confirmed are not in the Event`);
  if (guest.usedBytes !== guest.expectedBytes) failures.push(`${guest.label}: storage used is ${guest.usedBytes} bytes, expected ${guest.expectedBytes}`);
  if (guest.leftOver !== 0) failures.push(`${guest.label}: ${guest.leftOver} files were left unsubmitted`);
  return failures;
}

/** Simultaneous reservations against room for `fits` files. */
export function quotaFailures(label: string, statuses: readonly number[], fits: number): string[] {
  const accepted = statuses.filter((status) => status === 201).length;
  const refused = statuses.filter((status) => status === 422).length;
  return accepted === fits && accepted + refused === statuses.length ? []
    : [`${label}: ${accepted} reservations accepted and ${refused} refused of ${statuses.length}, with room for ${fits}`];
}

// --- Report ----------------------------------------------------------------

export interface Report {
  format: 1;
  target: 'local' | 'remote';
  startedAt: string;
  build: string;
  shape: Record<string, number>;
  host: Record<string, number | string>;
  stages: { name: string; seconds: number }[];
  operations: OperationSummary[];
  queue: QueueSummary & { source: string };
  totals: Record<string, number>;
  checks: number;
  failures: string[];
  overLimits: string[];
  cleanup: string[];
}

function table(rows: readonly (readonly string[])[]): string {
  const widths = rows[0]!.map((_, column) => Math.max(...rows.map((row) => row[column]!.length)));
  return rows.map((row) => row.map((cell, column) => (column < 2 ? cell.padEnd(widths[column]!) : cell.padStart(widths[column]!))).join('  ').trimEnd()).join('\n');
}

export function formatReport(report: Report): string {
  const ms = (value: number | null): string => (value === null ? '-' : String(value));
  const lines = [
    `Guest load rehearsal: ${report.target} target, build ${report.build}, ${report.startedAt}`,
    Object.entries(report.shape).map(([key, value]) => `${key} ${value}`).join(', '),
    Object.entries(report.host).map(([key, value]) => `${key} ${value}`).join(', '),
    '',
    `Stages: ${report.stages.map((stage) => `${stage.name} ${stage.seconds} s`).join(', ')}`,
    '',
    table([
      ['stage', 'operation', 'requests', 'retries', 'lost', '429', '5xx', 'dropped', 'p50 ms', 'p95 ms', 'p99 ms', 'max ms'],
      ...report.operations.map((row) => [row.stage, row.operation, String(row.requests), String(row.retries), String(row.lost), String(row.throttled),
        String(row.serverErrors), String(row.dropped), ms(row.p50), ms(row.p95), ms(row.p99), ms(row.max)]),
    ]),
    '',
    `Background work (${report.queue.source}): at most ${report.queue.maxPending} waiting, oldest ${report.queue.maxAgeSeconds === null ? 'unknown' : `${report.queue.maxAgeSeconds} s`}, `
      + (report.queue.drainSeconds === null ? 'never finished' : `finished ${report.queue.drainSeconds} s after the last Submit`),
    `Totals: ${Object.entries(report.totals).map(([key, value]) => `${key} ${value}`).join(', ')}`,
    ...(report.overLimits.length > 0 ? ['', 'Over the limits you passed (reported only):', ...report.overLimits.map((line) => `  ${line}`)] : []),
    ...(report.cleanup.length > 0 ? ['', 'Cleanup:', ...report.cleanup.map((line) => `  ${line}`)] : []),
    '',
    report.failures.length === 0 ? `PASS: all ${report.checks} correctness checks held.` : `FAIL: ${report.failures.length} of ${report.checks} correctness checks failed.`,
    ...report.failures.map((line) => `  ${line}`),
  ];
  return lines.join('\n');
}
