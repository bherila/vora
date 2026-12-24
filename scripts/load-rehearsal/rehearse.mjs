#!/usr/bin/env node
// Guest load rehearsal: many synthetic guests sending photos and short videos
// to one restricted Event at the same time. See docs/wedding-readiness.md for
// how to run it and what a result does and does not show.
//
//   node scripts/load-rehearsal/rehearse.mjs --target local
//
// Exits 1 when a correctness check fails, 2 when the run could not be done.
// Speed is reported and compared with the limits you pass; it never fails a run.
import { execFile } from 'node:child_process';
import { randomInt, randomUUID } from 'node:crypto';
import { mkdtemp, readdir, readFile, rm, stat, writeFile } from 'node:fs/promises';
import { availableParallelism, loadavg, tmpdir } from 'node:os';
import { dirname, join, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs, promisify } from 'node:util';

import { Person, Run } from './client.mjs';
import { Files } from './files.mjs';
import { Guest, pool } from './guest.mjs';
import { startLocalTarget } from './localTarget.mjs';
import {
  checkTarget, formatReport, guestFailures, guestLabel, Metrics, OPT_IN, overLimits, parseOptions, queueSummary, quotaFailures,
  readLogins, refuseRealPeople, RehearsalError,
} from './rehearsal.ts';
import { passwordSignIn, stubSignIn } from './signIn.mjs';

const REPOSITORY = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const HELP = `Usage: node scripts/load-rehearsal/rehearse.mjs --target local|https://<staging host> [options]

  --guests N            guests uploading at once (20)
  --photos N            photos each in the first burst (10)
  --photo-bytes N       approximate size of each photo (300000)
  --videos N            guests who also send a short video (all)
  --boundary-files N    files one guest sends in one batch (101; 0 skips it)
  --transfers N         files each guest sends at once (2, as the upload page)
  --lost F              share of replies lost in the lost-replies stage (0.5)
  --approve N           photos per guest the organizer approves (2)
  --max-p95 [OP=]MS     report operations slower than this (repeatable)
  --max-drain S         report background work that takes longer to finish
  --drain-timeout S     how long to wait for background work (180)
  --json FILE           also write the report as JSON
  --seed N              repeat a run's generated pictures

  Local target only:
  --web-workers N       PHP processes serving requests (8)
  --storage-delay-ms N  a fixed wait on every storage request (0)
  --keep                leave the temporary directory for inspection

  Any other target needs ${OPT_IN}=1, --confirm-host and --logins <private directory>.`;

const log = (message) => process.stderr.write(`${message}\n`);
const sleep = (ms) => new Promise((done) => { setTimeout(done, ms); });

async function privateLogins(directory, guests) {
  const root = resolve(directory);
  if (root === REPOSITORY || root.startsWith(REPOSITORY + sep)) throw new RehearsalError('Keep --logins outside the repository.');
  const files = new Map();
  for (const name of await readdir(root).catch(() => { throw new RehearsalError('--logins is not a readable directory.'); })) {
    if (!name.endsWith('.json')) continue;
    if (((await stat(join(root, name))).mode & 0o077) !== 0) throw new RehearsalError(`${name} can be read by other users. Run chmod 600 on it.`);
    files.set(name, await readFile(join(root, name), 'utf8'));
  }
  return readLogins(files, guests, Date.now());
}

class Rehearsal {
  constructor(options, target, signIn, emails) {
    this.options = options;
    this.target = target;
    this.signIn = signIn;
    this.emails = emails;
    this.metrics = new Metrics();
    this.run = new Run({ origin: target.origin, metrics: this.metrics, lost: options.lost, random: Math.random });
    this.failures = [];
    this.checks = 0;
    this.cleanup = [];
    this.samples = [];
    this.approved = new Set();
    this.event = null;
    this.organizer = new Person(this.run, 'organizer');
    this.outsider = new Person(this.run, 'outsider');
    this.guests = Array.from({ length: options.guests }, (_, index) => new Guest(new Person(this.run, guestLabel(index)), options.transfers));
  }

  check(held, message) {
    this.checks++;
    if (!held) this.failures.push(message);
  }

  checkAll(count, failures) {
    this.checks += Math.max(count, failures.length);
    this.failures.push(...failures);
  }

  async stage(name, work) {
    this.run.stage = name;
    log(`${name}...`);
    const started = performance.now();
    await work();
    this.metrics.stage(name, (performance.now() - started) / 1000);
  }

  // --- Setup ---------------------------------------------------------------

  async accounts() {
    const accounts = [];
    for (let page = 1; ; page++) {
      const json = await this.organizer.expect(200, 'accounts', 'GET', `/api/admin/users?page=${page}`);
      accounts.push(...json.data);
      if (!json.meta.has_more) {
        refuseRealPeople(accounts, json.meta.total);
        return new Map(accounts.map((account) => [String(account.email).toLowerCase(), account]));
      }
    }
  }

  async setUp() {
    // First, because on an empty installation the first account is its administrator.
    await this.signIn(this.organizer);
    await this.accounts();
    await Promise.all([this.outsider, ...this.guests.map((guest) => guest.person)].map((person) => this.signIn(person)));
    const accounts = await this.accounts();
    for (const guest of this.guests) {
      guest.account = accounts.get(this.emails.get(guest.label));
      if (!guest.account || guest.account.is_admin) throw new RehearsalError(`${guest.label} must be an ordinary account.`);
      if (guest.account.event_uploads_auto_approved) throw new RehearsalError(`${guest.label}'s uploads skip review; use a new login.`);
      const usage = await guest.usage();
      if (usage.active_file_count !== 0 || usage.used_bytes !== 0) {
        throw new RehearsalError(`${guest.label} already has uploads, or reservations the host has not pruned yet. Use logins made for this run.`);
      }
    }
    if (accounts.get(this.emails.get('outsider'))?.is_admin !== false) throw new RehearsalError('The outsider must be an ordinary account.');

    const created = await this.organizer.expect(201, 'create event', 'POST', '/api/admin/events', {
      name: `Load rehearsal ${new Date().toISOString().slice(0, 16)}`, visibility: 'specific', timezone: 'UTC',
      member_ids: this.guests.map((guest) => guest.account.id),
    });
    this.event = created.data.ulid;
  }

  /** Each allowance holds exactly the guest's files and one more, from before the first upload. */
  async setQuotas() {
    await pool(this.guests, 4, async (guest) => {
      guest.expectedBytes = guest.files.reduce((total, file) => total + file.original.size, 0);
      guest.quotaSet = true;
      await this.organizer.expect(200, 'set allowance', 'PATCH', `/api/admin/users/${guest.account.id}`,
        { storage_limit_bytes: guest.expectedBytes + guest.extra.original.size, storage_unlimited: false });
    });
  }

  // --- Visibility ----------------------------------------------------------

  /** Item addresses, as someone who was sent one would try them. */
  async refused(person, ulid, when) {
    for (const path of [`/api/events/media/${ulid}`, `/api/events/media/${ulid}/download`, `/api/media/by-ulid/${ulid}`]) {
      const { status } = await person.api('refused view', 'GET', path);
      this.check(status === 404, `${person.label} got ${status} instead of 404 for another guest's file ${when}`);
    }
  }

  async hidden(guestIndex, ulids, when) {
    const neighbour = this.guests[(guestIndex + 1) % this.guests.length].person;
    for (const ulid of ulids) await Promise.all([this.refused(this.outsider, ulid, when), this.refused(neighbour, ulid, when)]);
  }

  /** While everything else runs: the outsider and one guest keep reopening the Event. */
  async watch(signal) {
    const attendee = this.guests[0];
    while (!signal.aborted) {
      const events = await this.outsider.api('watch', 'GET', '/api/events');
      this.check(events.status === 200 && !events.json.data.some((event) => event.ulid === this.event), 'The outsider can see the restricted Event');
      const listed = await this.outsider.api('watch', 'GET', `/api/events/media?event_ulid=${this.event}`);
      this.check(listed.status === 200 && listed.json.data.length === 0, 'The outsider can list files in the restricted Event');
      const seen = await attendee.person.api('watch', 'GET', `/api/events/media?event_ulid=${this.event}&sort=recent`);
      const early = (seen.json?.data ?? []).filter((row) => !attendee.uploads.has(row.ulid) && !this.approved.has(row.ulid));
      this.check(seen.status === 200 && early.length === 0, `A guest's gallery showed ${early.length} files before they were approved`);
      await sleep(500);
    }
  }

  async sampleQueue(signal) {
    const started = performance.now();
    this.clock = () => Math.round(performance.now() - started);
    while (!signal.aborted) {
      this.samples.push({ at: this.clock(), ...(await this.queue()) });
      await sleep(this.target.queue ? 500 : 5_000);
    }
  }

  /** The queue itself on the local target; elsewhere, only what the review page reports. */
  async queue() {
    if (this.target.queue) return this.target.queue();
    const { status, json } = await this.organizer.api('watch', 'GET', '/api/admin/media?status=pending');
    return { pending: status === 200 ? json.preparing_videos : 1, oldestSeconds: null };
  }

  // --- Stages --------------------------------------------------------------

  /** Everyone uploads at once; each guest submits as soon as their own files are up. */
  async together(plan, { loss = {}, probe = false } = {}) {
    await Promise.all(this.guests.map(async (guest, index) => {
      const files = plan(guest, index);
      if (files.length === 0) return;
      const batch = randomUUID();
      const ulids = await guest.uploadAll(files, batch, this.event, loss);
      await guest.draftStatus(batch, ulids.length);
      if (probe) await this.hidden(index, ulids.slice(0, 1), 'before Submit');
      await guest.submit(ulids, batch, this.event, loss);
      if (probe) await this.hidden(index, ulids.slice(0, 1), 'while awaiting review');
    }));
  }

  /** One photo sent from two tabs at the same moment, with nothing shared but the account. */
  async twoTabs() {
    await Promise.all(this.guests.map(async (guest) => {
      const file = guest.twice;
      const { person } = guest;
      await Promise.all([0, 1].map(async () => {
        const batch = randomUUID();
        // Either tab may be told at any step that the file is already there,
        // or have no allowance left for a second copy.
        const reserved = await person.api('reserve', 'POST', '/api/uploads', guest.reserveBody(file, batch, this.event));
        this.check([201, 409, 422].includes(reserved.status), `${guest.label}: a second tab's reserve answered ${reserved.status}`);
        if (reserved.status !== 201) return;
        const { id, ulid } = reserved.json.data;
        guest.uploads.set(ulid, id);
        for (const [part, url, headers] of [
          [file.original, reserved.json.upload_url, reserved.json.upload_headers],
          [file.thumbnail, reserved.json.thumbnail_upload_url, reserved.json.thumbnail_upload_headers],
          [file.display, reserved.json.display_upload_url, reserved.json.display_upload_headers],
        ]) await person.send('transfer', 'PUT', url, { headers, body: await readFile(part.path), cookies: false });
        const completed = await person.api('complete', 'POST', `/api/media/${id}/complete`);
        this.check([200, 422].includes(completed.status), `${guest.label}: a second tab's complete answered ${completed.status}`);
        const submitted = await person.api('submit', 'POST', '/api/uploads/commit', {
          request_id: randomUUID(), upload_batch: batch, destination: { kind: 'event', ulid: this.event }, media_ulids: [ulid],
        });
        this.check([200, 409, 422].includes(submitted.status), `${guest.label}: a second tab's Submit answered ${submitted.status}`);
        if (submitted.status === 200) guest.confirmed.push(ulid);
        else await person.api('discard', 'DELETE', '/api/uploads/unsubmitted', { upload_batch: batch });
      }));
    }));
  }

  /** Three reservations at the same moment, with room for one. */
  async quotaRace() {
    await Promise.all(this.guests.map(async (guest) => {
      const before = await guest.usage();
      this.check(before.used_bytes === guest.expectedBytes, `${guest.label}: storage used is ${before.used_bytes} bytes before the race, expected ${guest.expectedBytes}`);
      const batch = randomUUID();
      const body = () => ({ ...guest.reserveBody(guest.extra, batch, this.event), file_hash: null });
      const answers = await Promise.all([0, 1, 2].map(() => guest.person.api('reserve', 'POST', '/api/uploads', body())));
      this.checkAll(1, quotaFailures(guest.label, answers.map((answer) => answer.status), 1));
      const during = await guest.usage();
      this.check(during.used_bytes === during.limit_bytes, `${guest.label}: a full allowance shows ${during.used_bytes} of ${during.limit_bytes} bytes`);
      for (const { status, json } of answers) {
        if (status === 201) await guest.person.expect(200, 'cancel', 'POST', `/api/media/${json.data.id}/cancel-upload`);
      }
      // A late transfer could still land, so the allowance stays reserved
      // until the host prunes the cancelled upload (cancelPendingUpload).
      guest.expectedBytes += guest.extra.original.size;
    }));
  }

  async approve() {
    const chosen = this.guests.flatMap((guest, index) => guest.confirmed
      .filter((ulid) => guest.photoUlids.has(ulid)).slice(0, this.options.approve).map((ulid) => ({ ulid, index })));
    await pool(chosen, 4, async ({ ulid, index }) => {
      // Known before the request, because the watcher may see it before the reply arrives.
      this.approved.add(ulid);
      await this.organizer.expect(200, 'approve', 'POST', `/api/admin/media/${this.guests[index].uploads.get(ulid)}/moderate`, { action: 'approve' });
      const neighbour = this.guests[(index + 1) % this.guests.length].person;
      const { status } = await neighbour.api('approved view', 'GET', `/api/events/media/${ulid}`);
      this.check(status === 200, `${neighbour.label} got ${status} for an approved photo`);
      await this.refused(this.outsider, ulid, 'after approval');
    });
  }

  async drain() {
    const from = this.clock();
    const deadline = Date.now() + this.options.drainTimeout * 1000;
    // Two empty samples in a row: a job can queue another as it finishes.
    while (Date.now() < deadline) {
      const last = this.samples.slice(-2);
      if (last.length === 2 && last[0].at >= from && last.every((sample) => sample.pending === 0)) break;
      await sleep(500);
    }
    return from;
  }

  async verify() {
    await pool(this.guests, this.guests.length, async (guest) => {
      const rows = (await guest.gallery(this.event, guest.account.id)).map((row) => row.ulid);
      const stored = [];
      await pool(rows, 2, async (ulid) => { stored.push({ ulid, sha256: await guest.originalHash(ulid) }); });
      const batches = await guest.person.expect(200, 'status', 'GET', '/api/uploads/batches');
      const outcome = {
        label: guest.label, sent: guest.files.map((file) => file.original.sha256), stored, confirmed: guest.confirmed,
        expectedBytes: guest.expectedBytes, usedBytes: (await guest.usage()).used_bytes,
        leftOver: batches.data.reduce((total, batch) => total + batch.not_submitted_count, 0),
      };
      guest.storedCount = stored.length;
      this.checkAll(8, guestFailures(outcome));
      this.checkAll(1, guest.problems);
    });
  }

  // --- Everything ----------------------------------------------------------

  async prepare(files) {
    const { options } = this;
    for (const [index, guest] of this.guests.entries()) {
      const photos = async (count) => {
        const made = [];
        for (let number = 0; number < count; number++) made.push(await files.photo());
        return made;
      };
      guest.burst = await photos(options.photos);
      guest.mix = [...(index < options.videos ? [await files.video()] : []), ...await photos(2)];
      guest.boundary = index === 0 ? await photos(options.boundaryFiles) : [];
      guest.lossy = await photos(options.lost > 0 ? 3 : 0);
      [guest.twice] = await photos(1);
      // Never sent: it only competes for the last of the allowance.
      [guest.extra] = await photos(1);
      guest.files = [...guest.burst, ...guest.mix, ...guest.boundary, ...guest.lossy, guest.twice];
    }
  }

  async execute(files) {
    const { options } = this;
    log('Making pictures and clips...');
    await this.prepare(files);
    await this.stage('sign in and set up', async () => {
      await this.setUp();
      await this.setQuotas();
    });
    const background = new AbortController();
    const watching = Promise.all([this.watch(background.signal), this.sampleQueue(background.signal)]);
    // Seen again below; this only stops Node reporting it as unhandled meanwhile.
    watching.catch(() => {});
    try {
      await this.stage('burst', () => this.together((guest) => guest.burst, { probe: true }));
      await this.stage(options.videos > 0 ? 'video mix' : 'second burst', async () => {
        const [first] = this.guests;
        await Promise.all([
          this.together((guest) => guest.mix),
          this.together((guest) => (guest === first ? guest.boundary : [])),
        ]);
      });
      if (options.lost > 0) await this.stage('lost replies', () => this.together((guest) => guest.lossy, { loss: { loseable: true } }));
      await this.stage('two tabs', () => this.twoTabs());
      let submittedAt = 0;
      await this.stage('full allowance', async () => {
        submittedAt = this.clock();
        await this.quotaRace();
      });
      for (const guest of this.guests) {
        const videos = new Set((await guest.gallery(this.event, guest.account.id)).filter((row) => row.type === 'video').map((row) => row.ulid));
        guest.photoUlids = new Set([...guest.uploads.keys()].filter((ulid) => !videos.has(ulid)));
      }
      await this.stage('review', () => this.approve());
      await this.stage('background work', () => this.drain());
      this.queueResult = { ...queueSummary(this.samples, submittedAt), source: this.target.queue ? 'database queue' : 'videos being prepared for review' };
      this.check(this.queueResult.drainSeconds !== null, `Background work had not finished ${options.drainTimeout} s after the last Submit`);
      await this.stage('verify', () => this.verify());
    } finally {
      background.abort();
      await watching;
    }
  }

  /** Undo only what this run did: its uploads, allowances and Event membership. */
  async cleanUp() {
    if (this.target.kind === 'local') return;
    // A dropped reservation may have been made without this run learning its
    // id. The accounts were empty when it started, so every draft is its own.
    this.run.stage = 'cleanup';
    const cleanup = { cleanup: true };
    let deleted = 0;
    let left = 0;
    for (const guest of this.guests) {
      if (!guest.quotaSet) continue;
      for (let remaining = 1, tries = 0; remaining > 0 && tries < 20; tries++) {
        const { json } = await guest.person.api('discard', 'DELETE', '/api/uploads/unsubmitted', {}, cleanup);
        remaining = json?.remaining ?? json?.data?.remaining ?? 0;
      }
      for (const id of guest.uploads.values()) {
        const { status } = await guest.person.api('delete', 'DELETE', `/api/media/${id}`, null, cleanup);
        // 404: it was a draft, deleted just above.
        if (status === 200 || status === 404) deleted++;
        else left++;
      }
      const { status } = await this.organizer.api('restore allowance', 'PATCH', `/api/admin/users/${guest.account.id}`,
        { storage_limit_bytes: guest.account.storage_limit_bytes, storage_unlimited: guest.account.storage_unlimited }, cleanup);
      if (status !== 200) this.cleanup.push(`${guest.label}'s allowance was not restored (${status}).`);
    }
    this.cleanup.push(`Deleted ${deleted} uploads${left > 0 ? `; ${left} could not be deleted` : ''}. The host keeps deleted files for its usual retention time.`);
    if (this.event !== null) {
      const { status } = await this.organizer.api('close event', 'PATCH', `/api/admin/events/${this.event}`, { member_ids: [] }, cleanup);
      this.cleanup.push(status === 200 ? 'The rehearsal Event is empty and has no guests. The application has no way to delete an Event.' : `The rehearsal Event still has its guest list (${status}).`);
    }
    this.cleanup.push("Now retire the logins on the provider: php artisan auth-manager:test-logins retire '<subject>'.");
  }

  close() {
    for (const person of [this.organizer, this.outsider, ...this.guests.map((guest) => guest.person)]) person.close();
  }
}

async function main() {
  const { values } = parseArgs({
    options: {
      ...Object.fromEntries(['target', 'confirm-host', 'logins', 'guests', 'photos', 'photo-bytes', 'videos', 'boundary-files', 'transfers', 'lost', 'approve',
        'max-drain', 'drain-timeout', 'json', 'seed', 'web-workers', 'storage-delay-ms'].map((name) => [name, { type: 'string' }])),
      'max-p95': { type: 'string', multiple: true },
      keep: { type: 'boolean' },
      help: { type: 'boolean', short: 'h' },
    },
  });
  if (values.help) {
    process.stdout.write(`${HELP}\n`);
    return 0;
  }
  const options = parseOptions({ seed: String(randomInt(2 ** 31)), ...values });
  const kind = checkTarget(options, process.env[OPT_IN]);
  const labels = ['organizer', 'outsider', ...Array.from({ length: options.guests }, (_, index) => guestLabel(index))];
  const loadBefore = loadavg()[0].toFixed(2);
  const pictures = await mkdtemp(join(tmpdir(), 'vora-load-pictures-'));
  let target = null;
  let rehearsal = null;
  try {
    if (kind.kind === 'local') {
      target = { kind: 'local', ...await startLocalTarget({ ...options, log }) };
      rehearsal = new Rehearsal(options, target, stubSignIn(target.provider), new Map(labels.map((label) => [label, `${label}@rehearsal.invalid`])));
    } else {
      const logins = await privateLogins(options.logins, options.guests);
      target = { kind: 'remote', origin: kind.origin };
      rehearsal = new Rehearsal(options, target, passwordSignIn(logins), new Map(logins.map((login) => [login.label, login.email.toLowerCase()])));
    }
    const interrupt = () => {
      log('Stopping and cleaning up...');
      rehearsal.run.stopped = true;
    };
    process.once('SIGINT', interrupt).once('SIGTERM', interrupt);
    const startedAt = new Date().toISOString();
    try {
      await rehearsal.execute(new Files(pictures, options.seed, options.photoBytes));
    } finally {
      await rehearsal.run.quiet();
      await rehearsal.cleanUp();
      for (const line of rehearsal.cleanup) log(line);
    }

    const errors = target.errors?.() ?? {};
    const failedJobs = target.failedJobs?.() ?? 0;
    rehearsal.check(failedJobs === 0, `${failedJobs} background jobs failed`);
    const operations = rehearsal.metrics.summary();
    const sent = rehearsal.guests.flatMap((guest) => guest.files);
    const report = {
      format: 1, target: kind.kind, startedAt,
      build: kind.kind === 'local' ? (await promisify(execFile)('git', ['rev-parse', '--short', 'HEAD'], { cwd: REPOSITORY }).catch(() => ({ stdout: 'unknown' }))).stdout.trim() : 'see the host',
      shape: { guests: options.guests, transfers: options.transfers, 'photo bytes': options.photoBytes, 'boundary files': options.boundaryFiles, seed: options.seed },
      host: {
        cores: availableParallelism(), 'load before': loadBefore, 'load after': loadavg()[0].toFixed(2),
        ...(kind.kind === 'local' ? { 'web workers': options.webWorkers, 'storage delay ms': options.storageDelayMs } : {}),
      },
      stages: rehearsal.metrics.stageTimes(), operations, queue: rehearsal.queueResult,
      totals: {
        'files sent': sent.length, 'files stored': rehearsal.guests.reduce((total, guest) => total + guest.storedCount, 0),
        MB: Math.round(sent.reduce((total, file) => total + file.original.size, 0) / 1e6),
        '429s': operations.reduce((total, row) => total + row.throttled, 0), '5xx': operations.reduce((total, row) => total + row.serverErrors, 0),
        'dropped connections': operations.reduce((total, row) => total + row.dropped, 0), 'failed jobs': failedJobs, ...errors,
      },
      checks: rehearsal.checks, failures: [...new Set(rehearsal.failures)],
      overLimits: overLimits(operations, rehearsal.queueResult.drainSeconds, options.limits), cleanup: rehearsal.cleanup,
    };
    process.stdout.write(`${formatReport(report)}\n`);
    if (options.json) await writeFile(options.json, `${JSON.stringify(report, null, 2)}\n`);
    return report.failures.length === 0 ? 0 : 1;
  } finally {
    rehearsal?.close();
    await target?.stop?.(options.keep);
    if (options.keep && target?.root) log(`Kept ${target.root}`);
    await rm(pictures, { recursive: true, force: true });
  }
}

try {
  process.exitCode = await main();
} catch (error) {
  const expected = error instanceof RehearsalError || error.code?.startsWith?.('ERR_PARSE_ARGS');
  // An unexpected error's message can quote a response, so only its place is shown.
  log(expected ? error.message : [`The rehearsal stopped on an unexpected ${error.name}:`, ...(error.stack ?? '').split('\n').filter((line) => /^\s+at /.test(line)).slice(0, 4)].join('\n'));
  process.exitCode = 2;
}
