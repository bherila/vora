import type { Attempt, GuestOutcome, OperationSummary, Options } from '../../scripts/load-rehearsal/rehearsal';
import {
  checkTarget, CookieJar, guestFailures, guestLabel, isSyntheticEmail, MAX_ATTEMPTS, Metrics, overLimits, parseLimits, parseOptions, percentile,
  queueSummary, quotaFailures, readLogins, refuseRealPeople, retryAfterMs, withRetries,
} from '../../scripts/load-rehearsal/rehearsal';

const STAGING = 'https://staging.example.test';

describe('where a rehearsal may run', () => {
  const remote = (changes: Partial<Options> = {}) => ({ target: STAGING, confirmHost: 'staging.example.test', logins: '/private', ...changes });

  it('needs a named target', () => {
    expect(() => parseOptions({})).toThrow('There is no default');
    expect(checkTarget(parseOptions({ target: 'local' }), undefined)).toEqual({ kind: 'local' });
  });

  it('needs the opt-in, the host again and private logins for anything remote', () => {
    expect(checkTarget(remote(), '1')).toEqual({ kind: 'remote', origin: STAGING });
    expect(() => checkTarget(remote(), undefined)).toThrow('VORA_LOAD_REHEARSAL=1');
    expect(() => checkTarget(remote({ confirmHost: null }), '1')).toThrow('--confirm-host staging.example.test');
    expect(() => checkTarget(remote({ confirmHost: 'other.example.test' }), '1')).toThrow('--confirm-host');
    expect(() => checkTarget(remote({ logins: null }), '1')).toThrow('--logins');
  });

  it('refuses plain HTTP except on this computer', () => {
    expect(() => checkTarget(remote({ target: 'http://staging.example.test' }), '1')).toThrow('https');
    expect(checkTarget(remote({ target: 'http://127.0.0.1:8080', confirmHost: '127.0.0.1:8080' }), '1').kind).toBe('remote');
  });

  it.each(['https://user:secret@staging.example.test', `${STAGING}/events`, `${STAGING}/?a=1`, 'staging'])('refuses %s', (target) => {
    expect(() => checkTarget(remote({ target }), '1')).toThrow('--target must be');
  });

  it('refuses an installation with one real address, a missing one, or an unread page', () => {
    const synthetic = [{ email: 'organizer@example.test' }, { email: 'guest@people.example.com' }];
    expect(() => refuseRealPeople(synthetic, 2)).not.toThrow();
    expect(() => refuseRealPeople([...synthetic, { email: 'someone@realmail.fake-tld' }], 3)).toThrow('1 of 3 accounts');
    expect(() => refuseRealPeople([...synthetic, { email: null }], 3)).toThrow('1 of 3 accounts');
    expect(() => refuseRealPeople(synthetic, 40)).toThrow('changed while it was read');
  });

  it.each([
    ['a@example.com', true], ['a@mail.example.org', true], ['a@rehearsal.invalid', true], ['a@x.test', true],
    ['a@notexample.com', false], ['a@example.com.evil.net', false], ['a@test', false], ['a b@example.com', false], ['example.com', false],
  ])('reads %s as synthetic: %s', (email, expected) => {
    expect(isSyntheticEmail(email)).toBe(expected);
  });
});

describe('options', () => {
  it('has the documented defaults', () => {
    expect(parseOptions({ target: 'local' })).toMatchObject({ guests: 20, photos: 10, videos: 20, boundaryFiles: 101, transfers: 2, lost: 0.5 });
  });

  it.each([['guests', '1'], ['guests', '2.5'], ['photos', '0'], ['lost', '2'], ['videos', '30'], ['photo-bytes', 'big']])('refuses --%s %s', (name, value) => {
    expect(() => parseOptions({ target: 'local', [name]: value })).toThrow(`--${name}`);
  });

  it('reads speed limits for one or every operation', () => {
    expect(parseLimits(['1500', 'reserve=800'], 60)).toEqual({ p95: { '*': 1500, reserve: 800 }, drainSeconds: 60 });
    expect(() => parseLimits(['fast'], null)).toThrow('--max-p95');
  });
});

describe('short-lived logins', () => {
  const now = Date.parse('2026-12-24T00:00:00Z');
  const login = (name: string, changes: Record<string, unknown> = {}): [string, string] => [`${name}.json`, JSON.stringify({
    subject: name, email: `${name}@example.test`, password: 'generated', expires_at: '2026-12-25T00:00:00Z', ...changes,
  })];
  const files = (...replaced: [string, string][]) => new Map([login('organizer'), login('outsider'), login('guest-001'), login('guest-002'), ...replaced]);

  it('reads one file per person', () => {
    expect(readLogins(files(), 2, now).map((entry) => entry.label)).toEqual(['organizer', 'outsider', guestLabel(0), guestLabel(1)]);
  });

  it.each([
    ['no guest-003.json', files(), 3],
    ['reserved test address', files(login('guest-002', { email: 'person@realmail.fake-tld' })), 2],
    ['repeats another', files(login('guest-002', { email: 'GUEST-001@example.test' })), 2],
    ['short-lived', files(login('guest-002', { expires_at: '2026-12-23T00:00:00Z' })), 2],
    ['short-lived', files(login('guest-002', { expires_at: undefined })), 2],
    ['no email and password', files(login('guest-002', { password: '' })), 2],
    ['not JSON', files(['guest-002.json', '{']), 2],
  ])('refuses files with "%s"', (message, contents, guests) => {
    expect(() => readLogins(contents, guests, now)).toThrow(message);
  });

  it('never repeats a password or address in a refusal', () => {
    expect(() => readLogins(files(login('guest-002', { email: 'person@realmail.fake-tld', password: 'sensitive' })), 2, now))
      .toThrow(/^(?!.*(?:sensitive|person@)).*$/);
  });
});

describe('retries', () => {
  const answers = (...list: Attempt[]) => {
    const waits: number[] = [];
    let sent = 0;
    const result = withRetries({
      send: () => Promise.resolve(list[Math.min(sent++, list.length - 1)]!),
      sleep: (ms) => { waits.push(ms); return Promise.resolve(); },
      random: () => 0, now: () => 0,
    });
    return result.then((last) => ({ last, sent, waits }));
  };

  it('waits at least Retry-After, in seconds or as a date', async () => {
    expect(retryAfterMs('7')).toBe(7000);
    expect(retryAfterMs('Thu, 01 Jan 1970 00:00:09 GMT', 0)).toBe(9000);
    expect(retryAfterMs('soon')).toBe(0);
    expect(retryAfterMs(null)).toBe(0);
    await expect(answers({ status: 429, retryAfter: '30', ms: 1 }, { status: 201, ms: 1 })).resolves.toMatchObject({ sent: 2, waits: [30_500] });
  });

  it('backs off after a lost reply or a server error, and stops at the page\'s limit', async () => {
    const { last, sent, waits } = await answers({ status: 0, ms: null, lost: true }, { status: 503, ms: 1 });
    expect([last.status, sent]).toEqual([503, MAX_ATTEMPTS]);
    expect(waits).toEqual([500, 1000, 2000, 4000, 8000]);
  });

  it.each([200, 404, 409, 422])('does not retry %d', async (status) => {
    await expect(answers({ status, ms: 1 })).resolves.toMatchObject({ sent: 1, waits: [] });
  });
});

describe('cookies', () => {
  it('keeps people and origins apart and honours path and expiry', () => {
    const jar = new CookieJar();
    jar.store('https://a.example.test/login', ['session=one; path=/; httponly', 'XSRF-TOKEN=a%3D; path=/', 'provider=two; path=/auth']);
    expect(jar.header('https://a.example.test/api')).toBe('session=one; XSRF-TOKEN=a%3D');
    expect(jar.header('https://a.example.test/auth/login')).toBe('provider=two; session=one; XSRF-TOKEN=a%3D');
    expect(jar.header('https://a.example.test/authority')).not.toContain('provider');
    expect(jar.header('https://b.example.test/api')).toBe('');
    expect(jar.value('https://a.example.test/', 'XSRF-TOKEN')).toBe('a=');
    jar.store('https://a.example.test/logout', ['session=; Max-Age=0; path=/']);
    expect(jar.value('https://a.example.test/', 'session')).toBeNull();
  });
});

describe('measurements', () => {
  it('takes nearest-rank percentiles', () => {
    const values = Array.from({ length: 100 }, (_, index) => 100 - index);
    expect([50, 95, 99, 100].map((rank) => percentile(values, rank))).toEqual([50, 95, 99, 100]);
    expect(percentile([], 95)).toBeNull();
  });

  it('counts each kind of answer once', () => {
    const metrics = new Metrics();
    metrics.attempt('burst', 'reserve', { status: 429, ms: 5 }, true);
    metrics.attempt('burst', 'reserve', { status: 0, ms: null, lost: true }, false);
    metrics.attempt('burst', 'reserve', { status: 0, ms: null }, false);
    metrics.attempt('burst', 'reserve', { status: 500, ms: 20 }, false);
    metrics.attempt('burst', 'reserve', { status: 201, ms: 10 }, false);
    expect(metrics.summary()).toEqual([expect.objectContaining({
      requests: 1, attempts: 5, retries: 4, throttled: 1, lost: 1, dropped: 1, serverErrors: 1, p50: 10, max: 20,
    })]);
  });

  it('measures the queue from when arrivals stopped', () => {
    const sample = (at: number, pending: number, oldestSeconds: number | null = 0) => ({ at, pending, oldestSeconds });
    expect(queueSummary([sample(0, 0), sample(500, 4, 3), sample(1000, 0), sample(1500, 2, 9), sample(4000, 0)], 1000))
      .toEqual({ maxPending: 4, maxAgeSeconds: 9, drainSeconds: 3 });
    expect(queueSummary([sample(0, 0), sample(500, 1)], 0).drainSeconds).toBeNull();
    expect(queueSummary([sample(0, 0, null)], 0).maxAgeSeconds).toBeNull();
  });

  it('reports speed over the operator\'s limits without judging what has none', () => {
    const row = { stage: 'burst', operation: 'reserve', p95: 900 } as OperationSummary;
    expect(overLimits([row], 10, { p95: { '*': 1000, reserve: 800 }, drainSeconds: 5 })).toHaveLength(2);
    expect(overLimits([row], null, { p95: {}, drainSeconds: null })).toEqual([]);
  });
});

describe('correctness', () => {
  const whole: GuestOutcome = {
    label: 'guest-001', sent: ['a', 'b'], stored: [{ ulid: '1', sha256: 'a' }, { ulid: '2', sha256: 'b' }], confirmed: ['1', '2'],
    expectedBytes: 30, usedBytes: 30, leftOver: 0,
  };

  it('accepts every file stored exactly once', () => {
    expect(guestFailures(whole)).toEqual([]);
  });

  it.each<[string, Partial<GuestOutcome>]>([
    ['1 of 2 submitted files are missing', { stored: [{ ulid: '1', sha256: 'a' }], confirmed: ['1'] }],
    ['missing or changed', { stored: [{ ulid: '1', sha256: 'a' }, { ulid: '2', sha256: null }] }],
    ['contributed more than once', { stored: [...whole.stored, { ulid: '3', sha256: 'b' }] }],
    ['never sent by this guest', { stored: [...whole.stored, { ulid: '3', sha256: 'c' }] }],
    ['lists an item twice', { stored: [...whole.stored, whole.stored[0]!] }],
    ['confirmed are not in the Event', { confirmed: ['1', '2', '9'] }],
    ['storage used is 31 bytes, expected 30', { usedBytes: 31 }],
    ['left unsubmitted', { leftOver: 1 }],
  ])('reports "%s"', (message, changes) => {
    expect(guestFailures({ ...whole, ...changes }).join('\n')).toContain(message);
  });

  it('wants exactly the reservations that fit', () => {
    expect(quotaFailures('guest-001', [422, 201, 422], 1)).toEqual([]);
    expect(quotaFailures('guest-001', [201, 201, 422], 1)).toHaveLength(1);
    expect(quotaFailures('guest-001', [422, 422, 422], 1)).toHaveLength(1);
    expect(quotaFailures('guest-001', [201, 500, 422], 1)).toHaveLength(1);
  });
});
