// The disposable local target: this checkout's application behind several PHP
// processes, one SQLite file they all write to (WAL and IMMEDIATE, as
// docker/local sets them), the real scheduler and queue worker, a stub identity
// provider and stub storage. Everything lives in one new temporary directory
// and on loopback, and none of it reads the checkout's .env or databases.
import { execFile, fork, spawn } from 'node:child_process';
import { randomBytes, randomUUID } from 'node:crypto';
import { existsSync, openSync, readFileSync } from 'node:fs';
import { mkdir, mkdtemp, realpath, rm, writeFile } from 'node:fs/promises';
import http from 'node:http';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { DatabaseSync } from 'node:sqlite';
import { fileURLToPath } from 'node:url';
import { promisify } from 'node:util';

import { RehearsalError } from './rehearsal.ts';

const HERE = dirname(fileURLToPath(import.meta.url));
const REPOSITORY = resolve(HERE, '..', '..');
const APP = join(HERE, 'app.php');
const run = promisify(execFile);

function freePort() {
  return new Promise((done, fail) => {
    const probe = createServer().once('error', fail).listen(0, '127.0.0.1', () => {
      const { port } = probe.address();
      probe.close(() => done(port));
    });
  });
}

/** The provider's two back-channel endpoints. Codes are random and spent once. */
async function startProvider() {
  const subjects = new Map();
  const codes = new Map();
  const tokens = new Map();
  const json = (response, status, data) => response.writeHead(status, { 'Content-Type': 'application/json' }).end(JSON.stringify(data));
  const server = http.createServer(async (request, response) => {
    let body = '';
    for await (const chunk of request) body += chunk;
    if (request.method === 'POST' && request.url === '/oauth/token') {
      const type = request.headers['content-type'] ?? '';
      const code = type.includes('json') ? JSON.parse(body).code : new URLSearchParams(body).get('code');
      const label = codes.get(code);
      codes.delete(code);
      if (!label) return json(response, 400, { error: 'invalid_grant' });
      const token = randomUUID();
      tokens.set(token, label);
      return json(response, 200, { access_token: token, token_type: 'Bearer', expires_in: 3600 });
    }
    if (request.url === '/api/oauth/user') {
      const label = tokens.get((request.headers.authorization ?? '').slice('Bearer '.length));
      if (!label) return json(response, 401, { message: 'Unauthenticated.' });
      if (!subjects.has(label)) subjects.set(label, randomUUID());
      return json(response, 200, { sub: subjects.get(label), name: label, email: `${label}@rehearsal.invalid`, email_verified: true, credential_version: 1 });
    }
    return json(response, 404, { message: 'Not found.' });
  });
  await new Promise((ready) => { server.listen(0, '127.0.0.1', ready); });
  return {
    origin: `http://127.0.0.1:${server.address().port}`,
    issue(label) {
      const code = randomUUID();
      codes.set(code, label);
      return code;
    },
    stop() {
      server.closeAllConnections();
      server.close();
    },
  };
}

export async function startLocalTarget({ webWorkers, storageDelayMs, log }) {
  if (process.platform === 'win32') throw new RehearsalError('The local target needs PHP worker processes, which Windows does not have.');
  if (!existsSync(join(REPOSITORY, 'vendor/autoload.php'))) throw new RehearsalError('Run composer install first.');
  // The real path: app.php compares path prefixes, and /tmp can be a link.
  const root = await realpath(await mkdtemp(join(tmpdir(), 'vora-load-rehearsal-')));
  const children = [];
  let provider = null;
  let database = null;
  const stop = async (keep = false) => {
    database?.close();
    database = null;
    provider?.stop();
    await Promise.all(children.map((child) => new Promise((done) => {
      if (child.exitCode !== null || child.signalCode !== null) return done();
      child.once('exit', done);
      // Each was started as its own process group: PHP's web workers and the
      // scheduler's commands are children of these.
      try { process.kill(-child.pid, 'SIGTERM'); } catch { child.kill('SIGTERM'); }
      return setTimeout(() => { try { process.kill(-child.pid, 'SIGKILL'); } catch { /* Gone. */ } }, 3_000).unref();
    })));
    if (!keep) await rm(root, { recursive: true, force: true, maxRetries: 5, retryDelay: 200 });
  };

  try {
    await writeFile(join(root, '.vora-load-rehearsal'), '');
    for (const name of ['app/private', 'app/public', 'framework/cache/data', 'framework/sessions', 'framework/views', 'logs']) {
      await mkdir(join(root, 'storage', name), { recursive: true });
    }
    log('Building an empty database from the migrations, in memory...');
    try {
      await run('php', ['vendor/bin/phpunit', '--no-progress', '--colors=never', 'tests/Browser/LoadRehearsalSchemaTest.php'],
        { cwd: REPOSITORY, env: { PATH: process.env.PATH, HOME: root, VORA_REHEARSAL_ROOT: root } });
    } catch (error) {
      throw new RehearsalError(`The empty database could not be built:\n${error.stdout ?? error.message}`);
    }

    provider = await startProvider();
    const storage = fork(join(HERE, 'storageStub.mjs'), [join(root, 'objects'), String(storageDelayMs)], { detached: true, env: { PATH: process.env.PATH } });
    children.push(storage);
    const { port: storagePort } = await new Promise((ready, fail) => { storage.once('message', ready); storage.once('exit', () => fail(new RehearsalError('The storage stub did not start.'))); });
    const port = await freePort();
    const origin = `http://127.0.0.1:${port}`;
    // Only these values reach PHP: nothing is inherited from the shell.
    const env = {
      PATH: process.env.PATH, HOME: root, TMPDIR: root,
      VORA_REHEARSAL_ROOT: root,
      LARAVEL_STORAGE_PATH: join(root, 'storage'),
      APP_CONFIG_CACHE: join(root, 'config.php'), APP_ROUTES_CACHE: join(root, 'routes.php'), APP_EVENTS_CACHE: join(root, 'events.php'),
      APP_NAME: 'Load rehearsal', APP_ENV: 'local', APP_DEBUG: 'false', APP_URL: origin, APP_PROFILE: 'event',
      APP_KEY: `base64:${randomBytes(32).toString('base64')}`,
      DB_CONNECTION: 'sqlite', DB_DATABASE: join(root, 'database.sqlite'), DB_JOURNAL_MODE: 'wal', DB_TRANSACTION_MODE: 'IMMEDIATE',
      SESSION_DRIVER: 'database', CACHE_STORE: 'database', QUEUE_CONNECTION: 'database',
      LOG_CHANNEL: 'single', LOG_LEVEL: 'warning', MAIL_MAILER: 'array', BROADCAST_CONNECTION: 'null',
      AUTH_SIGN_IN: 'provider', OAUTH_PROVIDER: 'rehearsal', OAUTH_PROVIDER_URL: provider.origin,
      OAUTH_CLIENT_ID: 'rehearsal', OAUTH_CLIENT_SECRET: randomUUID(),
      AWS_ACCESS_KEY_ID: 'rehearsal', AWS_SECRET_ACCESS_KEY: 'rehearsal', AWS_DEFAULT_REGION: 'us-east-1',
      AWS_ENDPOINT: `http://127.0.0.1:${storagePort}`, AWS_USE_PATH_STYLE_ENDPOINT: 'true',
      AWS_BUCKET: 'videos', PHOTOS_BUCKET: 'photos', HLS_BUCKET: 'hls',
      PHP_CLI_SERVER_WORKERS: String(webWorkers),
    };
    const settings = ['-d', 'memory_limit=256M', '-d', 'opcache.enable_cli=1'];
    const artisan = (...args) => run('php', [...settings, APP, ...args], { cwd: REPOSITORY, env });
    // As a deployment runs it: configuration and routes cached.
    await artisan('config:cache');
    await artisan('route:cache');
    const start = (name, args, cwd) => {
      const output = openSync(join(root, `${name}.log`), 'a');
      const child = spawn('php', [...settings, ...args], { cwd, env, detached: true, stdio: ['ignore', output, output] });
      children.push(child);
      return child;
    };
    start('web', ['-S', `127.0.0.1:${port}`, APP], join(REPOSITORY, 'public'));
    start('schedule', [APP, 'schedule:work', '--no-interaction'], REPOSITORY);
    const deadline = Date.now() + 20_000;
    for (;;) {
      const answer = await fetch(`${origin}/api/events`, { headers: { Accept: 'application/json' } }).catch(() => null);
      if (answer?.status === 401) break;
      if (Date.now() > deadline) throw new RehearsalError(`The local application did not start (${answer?.status ?? 'no answer'}). Run again with --keep and read its logs.`);
      await new Promise((again) => { setTimeout(again, 200); });
    }

    database = new DatabaseSync(join(root, 'database.sqlite'), { readOnly: true });
    database.exec('PRAGMA busy_timeout = 5000');
    const jobs = database.prepare('SELECT COUNT(*) AS pending, MIN(created_at) AS oldest FROM jobs');
    const failed = database.prepare('SELECT COUNT(*) AS failed FROM failed_jobs');
    return {
      root, origin, provider, stop,
      /** The database queue itself, as ops:queue-health reads it. */
      queue() {
        const row = jobs.get();
        return { pending: Number(row.pending), oldestSeconds: row.oldest === null ? 0 : Math.max(0, Math.floor(Date.now() / 1000) - Number(row.oldest)) };
      },
      failedJobs: () => Number(failed.get().failed),
      storageRequests: () => new Promise((done) => { storage.once('message', ({ counts }) => done(counts)); storage.send('counts'); }),
      /** Exception classes and counts only, so a report never quotes a request. */
      errors() {
        const counts = {};
        const file = join(root, 'storage/logs/laravel.log');
        const log = existsSync(file) ? readFileSync(file, 'utf8') : '';
        for (const [, level, message] of log.matchAll(/^\[[^\]]+\] \w+\.(\w+): ([^\n]*)/gm)) {
          const kind = /database is locked/.test(message) ? 'database is locked' : /\[object\] \(([\w\\]+)/.exec(message)?.[1] ?? 'message';
          counts[`${level} ${kind}`] = (counts[`${level} ${kind}`] ?? 0) + 1;
        }
        return counts;
      },
    };
  } catch (error) {
    await stop();
    throw error;
  }
}
