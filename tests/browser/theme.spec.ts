import { expect, type Page, test } from '@playwright/test';

/** Colors from each source: theme tokens, `dark:` utilities, and the browser's own controls. */
async function pageColors(page: Page) {
  return page.evaluate(() => {
    const footer = getComputedStyle(document.querySelector('body > footer')!);
    return {
      page: getComputedStyle(document.body).backgroundColor,
      footerText: footer.color,
      footerLine: footer.borderTopColor,
      nativeControls: getComputedStyle(document.documentElement).colorScheme,
    };
  });
}

test('the theme picked in vora wins over the device theme everywhere', async ({ page }) => {
  const seen: Record<string, Awaited<ReturnType<typeof pageColors>>> = {};
  await page.goto('/');

  for (const theme of ['light', 'dark'] as const) {
    await page.getByRole('button', { name: theme === 'light' ? 'Light' : 'Dark', exact: true }).click();
    await page.emulateMedia({ colorScheme: theme });
    seen[theme] = await pageColors(page);
    await page.emulateMedia({ colorScheme: theme === 'light' ? 'dark' : 'light' });
    expect(await pageColors(page), `${theme} theme on the opposite device`).toEqual(seen[theme]);
  }

  for (const key of ['page', 'footerText', 'footerLine', 'nativeControls'] as const) {
    expect(seen.light![key], key).not.toBe(seen.dark![key]);
  }
});
