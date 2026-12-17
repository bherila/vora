import { expect, test } from '@playwright/test';

test('mounted directory changes provider authority and preserves its last administrator', async ({ page }) => {
  await page.goto('/auth/login');
  await page.getByLabel('Email', { exact: true }).fill('admin@example.test');
  await page.getByLabel('Password', { exact: true }).fill('correct horse battery staple');
  await page.locator('#password-login-form').getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page).toHaveURL(/\/auth\/?$/);
  await page.goto('/auth/admin/users');
  await expect(page.getByRole('heading', { name: 'People and groups', exact: true })).toBeVisible();
  await page.getByText('Confirm provider administration', { exact: true }).click();
  await page.getByLabel('Your current password', { exact: true }).fill('correct horse battery staple');
  await page.getByRole('button', { name: 'Confirm', exact: true }).click();
  await expect(page.getByText('Provider administration confirmed for five minutes.', { exact: true })).toBeVisible();

  await page.getByRole('list', { name: 'People', exact: true })
    .getByRole('button', { name: /^Example Person / }).click();
  const person = page.getByRole('article', { name: 'Example Person', exact: true });
  await person.getByRole('tab', { name: 'Administration', exact: true }).click();
  await person.getByRole('button', { name: 'Grant provider administrator', exact: true }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Grant administrator', exact: true }).click();
  await expect(person.getByRole('button', { name: 'Remove provider administrator', exact: true })).toBeVisible();
  await person.getByRole('button', { name: 'Remove provider administrator', exact: true }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Remove administrator', exact: true }).click();
  await expect(person.getByRole('button', { name: 'Grant provider administrator', exact: true })).toBeVisible();

  await page.getByRole('list', { name: 'People', exact: true })
    .getByRole('button', { name: /^Example Administrator / }).click();
  const administrator = page.getByRole('article', { name: 'Example Administrator', exact: true });
  await administrator.getByRole('tab', { name: 'Administration', exact: true }).click();
  await administrator.getByRole('button', { name: 'Remove provider administrator', exact: true }).click();
  await page.getByRole('alertdialog').getByRole('button', { name: 'Remove administrator', exact: true }).click();
  await expect(page.getByText('The last active provider administrator cannot be demoted.', { exact: false })).toBeVisible();
  await expect(administrator.getByRole('button', { name: 'Remove provider administrator', exact: true })).toBeVisible();
});

test('a real provider passkey honors remember-me without creating a host remember cookie', async ({ page, context }) => {
  const devtools = await context.newCDPSession(page);
  await devtools.send('WebAuthn.enable');
  const { authenticatorId } = await devtools.send('WebAuthn.addVirtualAuthenticator', {
    options: {
      protocol: 'ctap2', transport: 'internal', hasResidentKey: true,
      hasUserVerification: true, isUserVerified: true, automaticPresenceSimulation: true,
    },
  });
  try {
    await page.goto('/auth/login');
    await page.getByLabel('Email', { exact: true }).fill('person@example.test');
    await page.getByLabel('Password', { exact: true }).fill('correct horse battery staple');
    await page.locator('#password-login-form').getByRole('button', { name: 'Sign in', exact: true }).click();
    // A member who signs in at the provider's own pages goes on to the host (embedded `home`).
    await expect(page).toHaveURL(/\/(explore|feed)(\?.*)?$/);
    await page.goto('/auth/settings/passkeys');
    await page.getByLabel('Passkey name', { exact: true }).fill('Synthetic browser device');
    await page.getByRole('button', { name: 'Add Passkey', exact: true }).click();
    await expect(page.getByRole('status')).toHaveText('Passkey registered successfully.');

    // Hold presence while the login page starts conditional mediation, so the
    // visible button can start its own ceremony after the choice is checked.
    await devtools.send('WebAuthn.setAutomaticPresenceSimulation', { authenticatorId, enabled: false });
    const loggedOut = await page.evaluate(async () => {
      const csrf = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
      return (await fetch('/auth/logout', { method: 'POST', headers: { 'X-CSRF-TOKEN': csrf } })).ok;
    });
    expect(loggedOut).toBe(true);
    await page.goto('/auth/login');
    await page.getByLabel('Keep me signed in', { exact: true }).check();
    const options = page.waitForResponse((response) => response.url().endsWith('/auth/api/passkeys/auth/options') && response.request().method() === 'POST');
    const authenticated = page.waitForResponse((response) => response.url().endsWith('/auth/api/passkeys/auth') && response.request().method() === 'POST');
    // Enable presence before the fresh explicit ceremony; the button cancels
    // the pending conditional request before starting its own.
    await devtools.send('WebAuthn.setAutomaticPresenceSimulation', { authenticatorId, enabled: true });
    await page.getByRole('button', { name: 'Sign in with a passkey', exact: true }).click();
    expect((await options).ok()).toBe(true);
    expect((await authenticated).ok()).toBe(true);
    // A member who signs in at the provider's own pages goes on to the host (embedded `home`).
    await expect(page).toHaveURL(/\/(explore|feed)(\?.*)?$/);
    const cookies = await context.cookies();
    const remembered = cookies.find((cookie) => cookie.name.startsWith('remember_auth-manager_'));
    expect(remembered?.path).toBe('/auth');
    expect(remembered?.httpOnly).toBe(true);
    expect(remembered?.expires).toBeGreaterThan(Date.now() / 1000);
    expect(cookies.some((cookie) => cookie.name.startsWith('remember_web_'))).toBe(false);
    // Signing in at the provider now continues into vora (embedded `home`), which creates the member's host account once.
    expect((await (await page.request.get('/__embedded/account')).json()).count).toBe(1);
  } finally {
    // Preserve the original assertion failure if Playwright already closed the
    // context while cleaning up a failed ceremony.
    await devtools.send('WebAuthn.removeVirtualAuthenticator', { authenticatorId }).catch(() => {});
    await devtools.detach().catch(() => {});
  }
});

test('mounted provider signs in over OAuth, keeps separate cookies and ends both sessions', async ({ page, context }) => {
  const failures: string[] = [];
  page.on('pageerror', (error) => failures.push(error.message));

  await page.goto('/login');
  await expect(page).toHaveURL(/\/auth\/login$/);
  await page.getByLabel('Email', { exact: true }).fill('person@example.test');
  await page.getByLabel('Password', { exact: true }).fill('correct horse battery staple');
  await page.locator('#password-login-form').getByRole('button', { name: 'Sign in', exact: true }).click();
  // A brand-new account has an empty feed, so it starts in Explore.
  await expect(page).toHaveURL(/\/explore(?:\?|$)/);
  await expect(page.getByRole('link', { name: 'Log in', exact: true })).toHaveCount(0);

  const account = await (await page.request.get('/__embedded/account')).json();
  expect(account.count).toBe(1);
  expect(account.provider).toBe('embedded-test');
  expect(account.subject).toBeTruthy();
  expect(account.last_login_at).toBeTruthy();
  const cookies = await context.cookies();
  expect(cookies.find((cookie) => cookie.name === 'auth_manager_session')?.path).toBe('/auth');
  expect(cookies.some((cookie) => cookie.name !== 'auth_manager_session' && cookie.httpOnly && cookie.path === '/')).toBe(true);

  // Use the actual navbar action, including its JSON logout and provider navigation.
  await page.getByRole('button', { name: /^Account and identity menu/ }).click();
  await page.getByRole('menuitem', { name: 'Log out', exact: true }).click();
  await expect(page).toHaveURL(/\/$/);
  await page.goto('/login');
  await expect(page).toHaveURL(/\/auth\/login$/);
  await expect(page.getByLabel('Password', { exact: true })).toBeVisible();

  // Vora's own disabled/deleted account remains refused even when the provider
  // successfully authenticates the same subject again.
  await page.request.post('/__embedded/disable');
  await page.getByLabel('Email', { exact: true }).fill('person@example.test');
  await page.getByLabel('Password', { exact: true }).fill('correct horse battery staple');
  await page.locator('#password-login-form').getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page).toHaveURL(/\/auth\/applications\?access_denied=1$/);
  await expect(page.getByText('That application is not available to this account.', { exact: false })).toBeVisible();
  await expect(page.getByText(/signed in as/i)).toContainText('person@example.test');
  expect((await page.request.get('/api/account/storage', { headers: { Accept: 'application/json' } })).status()).toBe(401);
  await page.request.post('/__embedded/delete');
  await page.goto('/login');
  await expect(page).toHaveURL(/\/auth\/applications\?access_denied=1$/);
  await expect(page.getByText('That application is not available to this account.', { exact: false })).toBeVisible();
  await expect(page.getByText(/signed in as/i)).toContainText('person@example.test');
  expect((await page.request.get('/api/account/storage', { headers: { Accept: 'application/json' } })).status()).toBe(401);
  expect((await (await page.request.get('/__embedded/account')).json()).count).toBe(1);
  expect(failures).toEqual([]);
});
