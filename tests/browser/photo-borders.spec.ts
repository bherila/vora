import { type BrowserContext, expect, type Locator, type Page, test } from '@playwright/test';

import { login, peerContext, type TestAccount, type TestAccounts } from './helpers';

interface BorderFixtures {
  admin: TestAccount;
  sharePath: string;
  photo: { id: number; ulid: string; title: string };
}

/**
 * Counts the pixels of `target` (as drawn on screen) that are the fixture's
 * magenta border. The screenshot is decoded in a blank page, which has no
 * content security policy, rather than in vora's.
 */
async function magentaPixels(context: BrowserContext, target: Locator): Promise<{ total: number; magenta: number }> {
  return countMagenta(context, `data:image/png;base64,${(await target.screenshot()).toString('base64')}`);
}

async function countMagenta(context: BrowserContext, src: string): Promise<{ total: number; magenta: number }> {
  const scratch = await context.newPage();
  try {
    return await scratch.evaluate(async (data) => {
      const image = new Image();
      image.src = data;
      await image.decode();
      const canvas = document.createElement('canvas');
      canvas.width = image.naturalWidth;
      canvas.height = image.naturalHeight;
      const context2d = canvas.getContext('2d');
      if (!context2d) throw new Error('No 2D canvas.');
      context2d.drawImage(image, 0, 0);
      const { data: pixels } = context2d.getImageData(0, 0, canvas.width, canvas.height);
      let magenta = 0;
      for (let i = 0; i < pixels.length; i += 4) {
        // Pure magenta, or blended toward it at an edge.
        if (pixels[i]! > 120 && pixels[i + 2]! > 120 && pixels[i + 1]! < 120) magenta++;
      }
      return { total: pixels.length / 4, magenta };
    }, src);
  } finally {
    await scratch.close();
  }
}

/** Waits for the photo inside `box` to load. */
async function loaded(box: Locator, title: string): Promise<void> {
  const image = box.getByRole('img', { name: title, exact: true });
  await expect.poll(() => image.evaluate((element: HTMLImageElement) => element.complete && element.naturalWidth)).toBe(400);
}

function trackPolicyViolations(page: Page): string[] {
  const violations: string[] = [];
  page.on('console', (message) => {
    // A violation: Chromium reports one (report-only) as "… violates the
    // following Content Security Policy directive", WebKit as "Refused to …".
    // WebKit also logs on every page that a report-only policy without
    // report-to has no effect: a notice about the policy, not a violation.
    if (/violates the following Content Security Policy|Refused to /i.test(message.text())) violations.push(message.text());
  });
  return violations;
}

test('a photo with a solid border is shown without it, and an admin can show it whole', async ({ browser, page, request }) => {
  const accounts = await (await request.get('/__browser/fixtures')).json() as TestAccounts;
  const response = await page.request.get('/__browser/border-fixtures', { headers: { 'x-browser-owner': String(accounts.alice.id) } });
  expect(response.ok()).toBeTruthy();
  const { admin, photo, sharePath } = await response.json() as BorderFixtures;
  // A messaging app sees the server-rendered metadata and the actual image
  // bytes, without running the gallery's JavaScript or CSS.
  const share = await request.get(sharePath);
  expect(share.ok()).toBeTruthy();
  const imageUrl = (await share.text()).match(/<meta property="og:image" content="([^"]+)"/)?.[1];
  expect(imageUrl).toBe(new URL(sharePath + '/image/preview', response.url()).href);
  const jpeg = await request.get(imageUrl!);
  expect(jpeg.headers()['content-type']).toBe('image/jpeg');
  const pixels = await countMagenta(page.context(), `data:image/jpeg;base64,${(await jpeg.body()).toString('base64')}`);
  expect(pixels).toEqual({ total: 300 * 220, magenta: 0 });

  const violations = trackPolicyViolations(page);

  await login(page, accounts.alice, 'Alice');
  // Pages log no style-src reports (toast styles ship in the bundled
  // stylesheet), and a cropped photo must add none of its own.
  await page.goto('/explore');
  await expect(page.getByRole('heading', { name: 'Explore', exact: true })).toBeVisible();
  expect(violations).toEqual([]);
  await page.goto(`/m/${photo.ulid}`);
  await expect(page.getByRole('heading', { name: photo.title, exact: true })).toBeVisible();
  const box = page.getByTestId('cropped-image');
  await expect(box).toBeVisible();
  await loaded(box, photo.title);

  // The page sizes the box; the visible window inside it has the picture's own
  // shape (300×220), and none of the border shows anywhere in the box.
  const window = await box.locator('> div').boundingBox();
  expect(window).not.toBeNull();
  expect(window!.width / window!.height).toBeCloseTo(300 / 220, 1);
  // The geometry is set through the CSSOM, which the style-src policy allows.
  // (Checked before the screenshot below, which injects a style of its own.)
  expect(violations).toEqual([]);
  const shown = await magentaPixels(page.context(), box);
  expect(shown.total).toBeGreaterThan(1000);
  expect(shown.magenta).toBe(0);

  // An admin overrules the crop in review: the photo is then shown whole.
  const adminContext = await peerContext(browser);
  const adminPage = await adminContext.newPage();
  try {
    await login(adminPage, admin, 'Browser Admin');
    await adminPage.goto('/admin/media');
    // Let the pending queue finish loading before switching lists.
    await expect(adminPage.getByText(/Select all on page|Nothing to review here/).first()).toBeVisible();
    // The borders list: photos with a solid border, boldest crop first.
    await adminPage.getByRole('button', { name: /^borders$/i }).click();
    // Each project run adds its own fixture photo: pick this one.
    const preview = adminPage.locator(`[data-testid="border-preview"][data-media-id="${photo.id}"]`);
    await expect(preview).toContainText('Solid border detected: keeps 75% × 73% of the image.');
    await preview.getByRole('button', { name: 'Show the whole image' }).click();
    await expect(preview).toContainText('Shown whole, as chosen by an admin.');
  } finally {
    await adminContext.close();
  }

  await page.reload();
  await expect(page.getByRole('heading', { name: photo.title, exact: true })).toBeVisible();
  await expect(page.getByTestId('cropped-image')).toHaveCount(0);
  const whole = page.getByRole('img', { name: photo.title, exact: true });
  await expect.poll(() => whole.evaluate((element: HTMLImageElement) => element.complete && element.naturalWidth)).toBe(400);
  expect((await magentaPixels(page.context(), whole)).magenta).toBeGreaterThan(0);
});
