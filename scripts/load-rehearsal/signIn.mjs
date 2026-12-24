// Sign-in goes through the application's real /login redirect, state check and
// /oauth/callback. Only the provider's half differs between targets.
import { RehearsalError } from './rehearsal.ts';

const MAX_HOPS = 12;

async function get(person, url) {
  return person.send('sign in', 'GET', url, { headers: { Accept: 'text/html' } });
}

function location(url, result) {
  const header = result.headers.location;
  return result.status >= 300 && result.status < 400 && header ? new URL(header, url).toString() : null;
}

async function authorizeUrl(person) {
  const login = `${person.run.origin}/login`;
  const start = await get(person, login);
  const next = location(login, start);
  if (next === null) throw new RehearsalError(`${person.label}: /login answered ${start.status} instead of redirecting to the provider.`);
  return next;
}

async function finish(person, callback) {
  const result = await get(person, callback);
  if (location(callback, result) === null) throw new RehearsalError(`${person.label}: the sign-in callback answered ${result.status}.`);
  await person.expect(200, 'sign in', 'GET', '/api/account/storage');
  // The step a new guest meets when the installation has a minimum age. A
  // login used before already has a date, and is refused a second one.
  const born = await person.api('sign in', 'POST', '/age-eligibility/birth-date', { birth_date: '1980-01-01' });
  if (![302, 403].includes(born.status)) throw new RehearsalError(`${person.label}: the birth date step answered ${born.status}.`);
}

/** The local target: this process plays the provider, as tests/Browser/BrowserServerTest does. */
export function stubSignIn(provider) {
  return async (person) => {
    const state = new URL(await authorizeUrl(person)).searchParams.get('state') ?? '';
    await finish(person, `${person.run.origin}/oauth/callback?${new URLSearchParams({ code: provider.issue(person.label), state })}`);
  };
}

/**
 * A real auth-manager, embedded or separate, with a short-lived login made by
 * `auth-manager:test-logins`: the provider's own form, over HTTP.
 */
export function passwordSignIn(logins) {
  const byLabel = new Map(logins.map((login) => [login.label, login]));
  return async (person) => {
    const { origin } = person.run;
    const { email, password } = byLabel.get(person.label);
    let url = await authorizeUrl(person);
    let submitted = false;
    for (let hop = 0; hop < MAX_HOPS; hop++) {
      if (new URL(url).origin === origin && new URL(url).pathname === '/oauth/callback') return finish(person, url);
      let result = await get(person, url);
      const next = location(url, result);
      if (next !== null) {
        url = next;
        continue;
      }
      const token = /<meta name="csrf-token" content="([^"]+)"/.exec(result.body.toString('utf8'))?.[1];
      if (result.status !== 200 || !token || !new URL(url).pathname.endsWith('/login')) {
        throw new RehearsalError(`${person.label}: the provider answered ${result.status} at ${new URL(url).pathname}. Check that the login is granted this application.`);
      }
      if (submitted) throw new RehearsalError(`${person.label}: the provider did not accept the password. Only auth-manager:test-logins accounts sign in without an emailed code.`);
      const form = Buffer.from(new URLSearchParams({ _token: token, email, password }).toString());
      for (;;) {
        result = await person.send('sign in', 'POST', url, { headers: { Accept: 'text/html', 'Content-Type': 'application/x-www-form-urlencoded', Origin: new URL(url).origin }, body: form });
        // The provider's limiter answers a form with a redirect that carries Retry-After.
        const wait = Number(result.headers['retry-after'] ?? 0);
        if (!(wait > 0)) break;
        await new Promise((resolve) => { setTimeout(resolve, wait * 1000 + 500); });
      }
      submitted = true;
      url = location(url, result);
      if (url === null) throw new RehearsalError(`${person.label}: the provider's sign-in form answered ${result.status}.`);
    }
    throw new RehearsalError(`${person.label}: sign-in redirected too many times.`);
  };
}
