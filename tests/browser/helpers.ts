import { type Browser, type BrowserContext, expect, type Page, test } from '@playwright/test';

export interface TestAccount {
  id: number;
  email: string;
}

export interface TestAccounts {
  alice: TestAccount;
  bob: TestAccount;
}

interface ContentRecord {
  id: number;
  ulid: string;
}

export interface ContentFixtures {
  admin: TestAccount;
  stories: { longForm: ContentRecord; adventure: ContentRecord };
  media: Record<'pending' | 'rejected' | 'uploading' | 'processing' | 'broken', ContentRecord & { title: string }>;
}

export async function contentFixtures(page: Page, owner: TestAccount): Promise<ContentFixtures> {
  const response = await page.request.get('/__browser/content-fixtures', {
    headers: { 'x-browser-owner': String(owner.id) },
  });
  expect(response.ok()).toBeTruthy();
  return response.json() as Promise<ContentFixtures>;
}

/** The identity provider the test worker plays (BrowserServerTest). */
export const PROVIDER_ORIGIN = 'https://id.example.test';

const stubbedContexts = new WeakSet<BrowserContext>();

/**
 * The provider's own pages are not part of this harness: a browser sent to the
 * provider (sign-in, sign-out) lands on a stub page there instead of a host
 * that does not resolve, so a test can assert where it was sent.
 */
export async function stubProvider(context: BrowserContext): Promise<void> {
  if (stubbedContexts.has(context)) return;
  stubbedContexts.add(context);
  await context.route(`${PROVIDER_ORIGIN}/**`, (route) => route.fulfill({
    status: 200,
    contentType: 'text/html',
    body: '<!doctype html><title>Identity provider</title><p>Identity provider</p>',
  }));
}

/** Matches a page whose path (ignoring any query string or fragment) is `path`. */
export function atPath(path: string | RegExp): (url: URL) => boolean {
  return (url) => url.origin !== PROVIDER_ORIGIN && (typeof path === 'string' ? url.pathname === path : path.test(url.pathname));
}

/**
 * Asserts that a signed-out request for `path` is sent to the provider's
 * `providerPath`. Playwright routes only the first URL of a redirect chain, so
 * a navigation that redirects to the provider would not reach the stub; this
 * follows vora's redirects by hand instead and checks where they end.
 */
export async function expectSentToProvider(page: Page, path: string, providerPath: string): Promise<void> {
  let next = path;
  for (let hop = 0; hop < 5 && !next.startsWith(`${PROVIDER_ORIGIN}/`); hop++) {
    const response = await page.request.get(next, { maxRedirects: 0 });
    expect(response.status(), `${next} should redirect`).toBeGreaterThanOrEqual(300);
    expect(response.status(), `${next} should redirect`).toBeLessThan(400);
    next = new URL(response.headers()['location'] ?? '', response.url()).toString();
  }
  const destination = new URL(next);
  expect(`${destination.origin}${destination.pathname}`).toBe(`${PROVIDER_ORIGIN}${providerPath}`);
}

/**
 * Signs in through vora's real provider round trip: /login issues the
 * authorization request and its state, and /oauth/callback checks that state.
 * The test worker plays the identity provider, so the authorization code just
 * names the account (base64url of its email). `destination` is the path the
 * sign-in should land on; its query string is not compared. By default that is
 * the account's home: its feed, or Explore while the feed is empty.
 */
export async function login(page: Page, account: Pick<TestAccount, 'email'>, name: string, destination: string | RegExp = /^\/(?:feed|explore)$/): Promise<void> {
  page.on('pageerror', (error) => console.error(error));
  await stubProvider(page.context());
  const start = await page.request.get('/login', { maxRedirects: 0 });
  expect(start.status()).toBe(302);
  const authorize = new URL(start.headers()['location'] ?? '');
  expect(`${authorize.origin}${authorize.pathname}`).toBe(`${PROVIDER_ORIGIN}/oauth/authorize`);
  const state = authorize.searchParams.get('state') ?? '';
  const code = btoa(account.email).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  await page.goto(`/oauth/callback?${new URLSearchParams({ code, state }).toString()}`);
  await expect(page).toHaveURL(atPath(destination));
  await expect(page.getByRole('button', { name: `Account and identity menu (currently ${name})` })).toBeVisible();
}

export async function acceptFollow(page: Page): Promise<void> {
  await page.goto('/users/follow-requests');
  await page.getByRole('button', { name: 'Accept', exact: true }).click();
  await expect(page.getByText('Follow request accepted.', { exact: false })).toBeVisible();
}

export async function peerContext(browser: Browser): Promise<BrowserContext> {
  const { baseURL, viewport, userAgent, deviceScaleFactor, isMobile, hasTouch } = test.info().project.use;
  return browser.newContext({ baseURL, viewport, userAgent, deviceScaleFactor, isMobile, hasTouch });
}
