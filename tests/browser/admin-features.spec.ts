import { expect, test } from '@playwright/test';

import { atPath, login, peerContext, type TestAccount, type TestAccounts } from './helpers';

test('an admin turns a feature off with its dependency explained, members lose it on their next page, and a stale tab must reload', async ({ page, browser, request }, testInfo) => {
  const suffix = `Features ${testInfo.project.name}`;
  const accounts = await (await request.get('/__browser/fixtures', { headers: { 'x-browser-name-suffix': suffix } })).json() as TestAccounts;
  const fixtures = await request.get('/__browser/site-features-fixtures', {
    headers: { 'x-browser-owner': String(accounts.alice.id), 'x-browser-peer': String(accounts.bob.id) },
  });
  expect(fixtures.ok()).toBeTruthy();
  const { admin } = await fixtures.json() as { admin: TestAccount };
  // The desktop menu is in the page on every viewport; on a phone it is hidden behind a toggle.
  const messagesLink = page.locator('nav a[href="/messages"]');

  await login(page, accounts.alice, `Alice ${suffix}`);
  await expect(messagesLink).toHaveCount(1);

  const adminContext = await peerContext(browser);
  try {
    const adminPage = await adminContext.newPage();
    await login(adminPage, admin, 'Browser Admin');
    // A second tab opened before the save, to be saved after it.
    const staleTab = await adminContext.newPage();
    await staleTab.goto('/admin/features');
    await expect(staleTab.getByRole('checkbox', { name: 'Messaging', exact: true })).toBeChecked();

    await adminPage.goto('/admin/features');
    const messaging = adminPage.getByRole('checkbox', { name: 'Messaging', exact: true });
    const following = adminPage.getByRole('checkbox', { name: 'Following', exact: true });
    await expect(messaging).toHaveAccessibleDescription(/Needs Following\./);
    await expect(following).toHaveAccessibleDescription(/Needed by Messaging\./);
    const save = adminPage.getByRole('button', { name: 'Save changes', exact: true });
    await expect(save).toBeDisabled();

    // Turning off what Messaging needs explains both ways out and turns nothing on.
    await following.click();
    await expect(following).not.toBeChecked();
    const conflicts = adminPage.getByRole('region', { name: 'Resolve before saving' });
    await expect(conflicts.getByText('Messaging needs Following.', { exact: true })).toBeVisible();
    await expect(conflicts.getByRole('button', { name: 'Turn on Following', exact: true })).toBeVisible();
    await expect(save).toBeDisabled();
    await conflicts.getByRole('button', { name: 'Turn off Messaging', exact: true }).click();
    await expect(messaging).not.toBeChecked();
    await expect(conflicts).toHaveCount(0);

    const summary = adminPage.getByRole('region', { name: 'Before you save' });
    for (const line of [/^Messaging turns off\./, /^Following turns off\./, /^Nothing is deleted\./]) {
      await expect(summary.getByRole('listitem').filter({ hasText: line })).toBeVisible();
    }
    await page.screenshot({ path: testInfo.outputPath('member-before.png') });
    await adminPage.screenshot({ path: testInfo.outputPath('admin-features-summary.png'), fullPage: true });
    await save.click();
    await expect(adminPage.getByRole('status').filter({ hasText: 'Saved. Changes apply on everyone’s next page load.' })).toBeVisible();
    const recent = adminPage.getByRole('region', { name: 'Recent changes' });
    await expect(recent.getByText('Browser Admin', { exact: true })).toBeVisible();
    await expect(recent.getByText('Messaging: On → Off', { exact: true })).toBeVisible();

    // The member's open page still links Messages; its API is already closed,
    // and the next page load no longer offers it.
    expect((await page.request.get('/api/chat/conversations')).status()).toBe(404);
    expect((await page.goto('/messages'))?.status()).toBe(404);
    await page.goto('/user/settings');
    await expect(page).toHaveURL(atPath('/user/settings'));
    await expect(messagesLink).toHaveCount(0);

    // The tab opened before the save cannot overwrite it.
    await staleTab.getByRole('checkbox', { name: 'Stories', exact: true }).click();
    await staleTab.getByRole('button', { name: 'Save changes', exact: true }).click();
    const stale = staleTab.getByRole('alert').filter({ hasText: 'Someone changed these settings' });
    await expect(stale).toBeVisible();
    await expect(stale).toContainText('Reload to see the current settings, then make your changes again.');
    await expect(staleTab.getByRole('checkbox', { name: 'Stories', exact: true })).toBeDisabled();
    await stale.getByRole('button', { name: 'Reload settings', exact: true }).click();
    await expect(stale).toHaveCount(0);
    await expect(staleTab.getByRole('checkbox', { name: 'Messaging', exact: true })).not.toBeChecked();
    await expect(staleTab.getByRole('checkbox', { name: 'Stories', exact: true })).toBeChecked();
    await staleTab.screenshot({ path: testInfo.outputPath('admin-features-reloaded.png'), fullPage: true });
  } finally {
    await adminContext.close();
  }
});
