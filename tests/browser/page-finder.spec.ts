import { type ConsoleMessage, expect, test } from '@playwright/test';

import { atPath, login, peerContext, type TestAccount, type TestAccounts } from './helpers';

test('the page finder opens a page by name, and offers admin pages only to an administrator', async ({ page, browser, request }, testInfo) => {
  const suffix = `Finder ${testInfo.project.name}`;
  const accounts = await (await request.get('/__browser/fixtures', { headers: { 'x-browser-name-suffix': suffix } })).json() as TestAccounts;
  const fixtures = await request.get('/__browser/site-features-fixtures', {
    headers: { 'x-browser-owner': String(accounts.alice.id), 'x-browser-peer': String(accounts.bob.id) },
  });
  expect(fixtures.ok()).toBeTruthy();
  const { admin } = await fixtures.json() as { admin: TestAccount };
  const violations: string[] = [];
  const noteViolation = (message: ConsoleMessage) => {
    if (message.text().includes('Content Security Policy')) violations.push(message.text());
  };
  page.on('console', noteViolation);
  const dialog = page.getByRole('dialog', { name: 'Go to a page' });
  const field = dialog.getByRole('combobox');

  await login(page, accounts.alice, `Alice ${suffix}`);
  await page.getByRole('button', { name: 'Go to a page' }).click();
  await expect(field).toBeFocused();
  await expect(dialog.getByRole('option', { name: 'Privacy check' })).toBeVisible();
  await expect(dialog.getByRole('option', { name: 'Media review' })).toHaveCount(0);
  await page.screenshot({ path: testInfo.outputPath('member.png'), animations: 'disabled' });
  await page.keyboard.press('Escape');
  await expect(dialog).toHaveCount(0);

  // Typed straight after the shortcut, as someone who knows where they are going does.
  await page.keyboard.press('ControlOrMeta+k');
  await expect(field).toBeFocused();
  await page.keyboard.type('hidden');
  await expect(dialog.getByRole('option')).toHaveText(['Hidden items']);
  await page.keyboard.press('Enter');
  await page.waitForURL(atPath('/me/hidden'));

  const adminContext = await peerContext(browser);
  try {
    const adminPage = await adminContext.newPage();
    adminPage.on('console', noteViolation);
    await login(adminPage, admin, 'Browser Admin');
    await adminPage.goto('/admin');
    const adminDialog = adminPage.getByRole('dialog', { name: 'Go to a page' });
    const adminField = adminDialog.getByRole('combobox');
    await expect(adminPage.getByRole('button', { name: 'Go to a page' })).toBeVisible();
    await adminPage.keyboard.press('ControlOrMeta+k');
    await expect(adminField).toBeFocused();
    await adminPage.screenshot({ path: testInfo.outputPath('admin.png'), animations: 'disabled' });
    await adminPage.keyboard.type('audit');
    await expect(adminDialog.getByText('No page has that name.')).toBeVisible();
    await adminField.fill('email');
    await adminPage.screenshot({ path: testInfo.outputPath('admin-search.png'), animations: 'disabled' });
    await adminPage.keyboard.press('Enter');
    await adminPage.waitForURL(atPath('/admin/mail-deliveries'));
  } finally {
    await adminContext.close();
  }

  expect(violations).toEqual([]);
});
