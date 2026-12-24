// One synthetic person's HTTP session: cookies, CSRF, retries that wait for
// Retry-After, timings, and responses lost on purpose.
import http from 'node:http';
import https from 'node:https';

import { CookieJar, RehearsalError, withRetries } from './rehearsal.ts';

const REQUEST_TIMEOUT_MS = 60_000; // as postUpload in uploadRequest.ts

const sleep = (ms) => new Promise((resolve) => { setTimeout(resolve, ms); });

/** One request. Never rejects: a connection that drops is status 0. */
function exchange(url, { method, headers, body, agent, loss, dropAfterMs }) {
  const started = performance.now();
  return new Promise((resolve) => {
    let settled = false;
    const finish = (result) => {
      if (settled) return;
      settled = true;
      clearTimeout(timer);
      resolve(result);
    };
    const transport = url.startsWith('https:') ? https : http;
    const request = transport.request(url, { method, headers, agent }, (response) => {
      const chunks = [];
      response.on('data', (chunk) => chunks.push(chunk));
      response.on('error', () => finish({ status: 0, ms: null, headers: {}, body: Buffer.alloc(0) }));
      response.on('end', () => {
        const ms = performance.now() - started;
        // The server has answered, and this phone never hears it.
        if (loss === 'after') finish({ status: 0, ms, headers: {}, body: Buffer.alloc(0), lost: true });
        else finish({ status: response.statusCode, ms, headers: response.headers, body: Buffer.concat(chunks) });
      });
    });
    const timer = setTimeout(() => request.destroy(new Error('timeout')), REQUEST_TIMEOUT_MS);
    request.on('error', () => finish({ status: 0, ms: null, headers: {}, body: Buffer.alloc(0) }));
    if (loss === 'during') {
      // The whole request is on its way; hang up while the server works on it.
      request.on('finish', () => setTimeout(() => {
        finish({ status: 0, ms: null, headers: {}, body: Buffer.alloc(0), lost: true });
        request.destroy();
      }, dropAfterMs));
    }
    request.end(body);
  });
}

/** Shared by everyone in one run. */
export class Run {
  constructor({ origin, metrics, lost, random }) {
    this.origin = origin;
    this.metrics = metrics;
    this.lost = lost;
    this.random = random;
    this.stage = 'prepare';
    /** Once set, only cleanup may send. */
    this.stopped = false;
    this.inFlight = 0;
  }

  /** Nothing new is sent, and what was already sent has been answered. */
  async quiet() {
    this.stopped = true;
    while (this.inFlight > 0) await sleep(100);
  }
}

export class Person {
  constructor(run, label) {
    this.run = run;
    this.label = label;
    /** Set while this person does something other than everyone else's stage. */
    this.stage = null;
    this.jar = new CookieJar();
    this.agent = new (run.origin.startsWith('https:') ? https : http).Agent({ keepAlive: true, maxSockets: 6 });
  }

  /** A request with this person's cookies, retried as the upload page retries. */
  async send(operation, method, url, { headers = {}, body = null, loseable = false, cookies = true, cleanup = false } = {}) {
    const { run } = this;
    const stage = this.stage ?? run.stage;
    let first = true;
    const once = async (attempt) => {
      if (run.stopped && !cleanup) throw new RehearsalError('Stopped.');
      let loss = null;
      // Never more than twice in a row, so losses alone cannot use up the retries.
      if (loseable && attempt <= 2 && run.random() < run.lost) loss = run.random() < 0.5 ? 'after' : 'during';
      const sent = { ...headers };
      if (cookies) {
        const cookie = this.jar.header(url);
        if (cookie !== '') sent.Cookie = cookie;
      }
      if (body !== null) sent['Content-Length'] = String(body.length);
      run.inFlight++;
      const result = await exchange(url, { method, headers: sent, body, agent: this.agent, loss, dropAfterMs: 5 + run.random() * 60 });
      run.inFlight--;
      if (cookies && result.headers['set-cookie']) this.jar.store(url, result.headers['set-cookie']);
      result.retryAfter = result.headers['retry-after'] ?? null;
      return result;
    };
    const record = (result) => {
      run.metrics.attempt(stage, operation, result, first);
      first = false;
    };
    return withRetries({ send: once, sleep, record });
  }

  /** A JSON call to the application. `json` is null when the answer was not JSON. */
  async api(operation, method, path, payload = null, options = {}) {
    const url = this.run.origin + path;
    const headers = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };
    if (method !== 'GET') headers['X-XSRF-TOKEN'] = this.jar.value(url, 'XSRF-TOKEN') ?? '';
    const body = payload === null ? null : Buffer.from(JSON.stringify(payload));
    if (body !== null) headers['Content-Type'] = 'application/json';
    const result = await this.send(operation, method, url, { headers, body, ...options });
    let json = null;
    try {
      json = JSON.parse(result.body.toString('utf8'));
    } catch { /* An error page: the status says enough. */ }
    return { status: result.status, json, body: result.body };
  }

  /**
   * The same, where any other status means the run cannot go on. The refusal's
   * sentence is shown: every account it could name is synthetic by then
   * (refuseRealPeople), and it carries no token or address.
   */
  async expect(status, operation, method, path, payload = null, options = {}) {
    const result = await this.api(operation, method, path, payload, options);
    if (result.status !== status) {
      const said = result.status === 422 && result.json?.message ? ` ("${result.json.message}")` : '';
      throw new RehearsalError(`${this.label}: ${operation} answered ${result.status}${said}, expected ${status}.`);
    }
    return result.json;
  }

  close() {
    this.agent.destroy();
  }
}
