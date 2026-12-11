import { expect, test } from '@playwright/test';

import { login, type TestAccounts } from './helpers';

test('toasts are styled from the bundled stylesheet without an inline <style>', async ({ page, request }) => {
  const accounts = await (await request.get('/__browser/fixtures')).json() as TestAccounts;
  const violations: string[] = [];
  page.on('console', (message) => {
    // A violation: Chromium reports one (report-only) as "… violates the
    // following Content Security Policy directive", WebKit as "Refused to …".
    // WebKit also logs on every page that a report-only policy without
    // report-to has no effect: a notice about the policy, not a violation.
    if (/violates the following Content Security Policy|Refused to /i.test(message.text())) violations.push(message.text());
  });

  await login(page, accounts.alice, 'Alice');
  await page.goto('/explore');
  await expect(page.getByRole('heading', { name: 'Explore', exact: true })).toBeVisible();

  // Failing the preference save is a reliable way to raise a toast.
  await page.route('**/api/account', (route) => route.request().method() === 'PATCH'
    ? route.fulfill({ status: 500, contentType: 'application/json', body: JSON.stringify({ message: 'Toast check failure.' }) })
    : route.fallback());
  await page.getByRole('checkbox', { name: 'Show my media' }).click();

  const toast = page.locator('[data-sonner-toast]').filter({ hasText: 'Toast check failure.' });
  await expect(toast).toBeVisible();
  // These rules come only from sonner's stylesheet: unstyled, the toaster is a
  // static list and the toast has no padding or rounded corners.
  const toaster = page.locator('[data-sonner-toaster]');
  await expect(toaster).toHaveCSS('position', 'fixed');
  await expect(toast).toHaveCSS('position', 'absolute');
  await expect(toast).toHaveCSS('padding-top', '16px');
  await expect(toast).toHaveCSS('border-top-left-radius', '8px');
  // richColors: the error palette is applied.
  await expect(toast).toHaveCSS('background-color', 'rgb(255, 240, 240)');

  // The rules arrive in the same-origin stylesheet, not an injected <style>.
  expect(await page.evaluate(() => [...document.querySelectorAll('style')].some((style) => style.textContent?.includes('data-sonner-toaster')))).toBe(false);
  expect(violations).toEqual([]);
});
