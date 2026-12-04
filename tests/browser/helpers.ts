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

/**
 * Signs in through vora's real provider round trip: /login issues the
 * authorization request and its state, and /oauth/callback checks that state.
 * The test worker plays the identity provider, so the authorization code just
 * names the account (base64url of its email).
 */
export async function login(page: Page, account: Pick<TestAccount, 'email'>, name: string, destination: RegExp = /\/feed$/): Promise<void> {
  page.on('pageerror', (error) => console.error(error));
  const start = await page.request.get('/login', { maxRedirects: 0 });
  expect(start.status()).toBe(302);
  const authorize = new URL(start.headers()['location'] ?? '');
  expect(authorize.pathname).toBe('/oauth/authorize');
  const state = authorize.searchParams.get('state') ?? '';
  const code = btoa(account.email).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  await page.goto(`/oauth/callback?${new URLSearchParams({ code, state }).toString()}`);
  await expect(page).toHaveURL(destination);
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
