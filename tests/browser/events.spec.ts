import { expect, type Page, test } from '@playwright/test';

import { atPath, login, type TestAccount, type TestAccounts } from './helpers';

interface EventFixtures {
  event: { ulid: string; name: string };
  private_event: { ulid: string };
  media: { id: number; ulid: string; title: string }[];
  admin: TestAccount;
}

async function expectFitsViewport(page: Page): Promise<void> {
  await expect.poll(() => page.evaluate(() => {
    const width = document.documentElement.scrollWidth;
    if (width <= window.innerWidth + 1) return null;
    const elements = Array.from(document.querySelectorAll('body *')).flatMap((element) => {
      const rect = element.getBoundingClientRect();
      return rect.width > 0 && rect.right > window.innerWidth + 1
        ? [{ tag: element.tagName, id: element.id, classes: element.getAttribute('class')?.slice(0, 100), left: rect.left, right: rect.right }]
        : [];
    }).slice(0, 8);
    return { viewport: window.innerWidth, width, elements };
  })).toBeNull();
}

test('attendees discover uploads, browse photos and Save privately without an organization step', async ({ page, request }, testInfo) => {
  const suffix = `Events ${testInfo.project.name}`;
  const accounts = await (await request.get('/__browser/fixtures', { headers: { 'x-browser-name-suffix': suffix } })).json() as TestAccounts;
  const response = await request.get('/__browser/event-fixtures', {
    headers: { 'x-browser-owner': String(accounts.alice.id), 'x-browser-saver': String(accounts.bob.id), 'x-browser-name-suffix': suffix },
  });
  expect(response.ok()).toBeTruthy();
  const fixture = await response.json() as EventFixtures;
  await login(page, accounts.bob, `Bob ${suffix}`, '/events');
  await expect(page.getByRole('link', { name: 'Add photos & videos', exact: true })).toBeVisible();
  await expectFitsViewport(page);
  // Every run adds a Welcome party for all attendees. Seeing only this one, Bob
  // gets it named, with no picker, and the upload starts on it.
  const visible = (await (await page.request.get('/api/events')).json() as { data: { ulid: string }[] }).data;
  const sole = visible.length === 1;
  if (sole) {
    await expect(page.getByLabel('Event', { exact: true })).toHaveCount(0);
    await expect(page.getByRole('navigation', { name: 'Event navigation' }).getByRole('link', { name: 'Events', exact: true })).toHaveCount(0);
  }
  await page.getByRole('link', { name: 'Add photos & videos', exact: true }).click();
  await expect(page).toHaveURL(atPath('/upload'));
  if (sole) expect(new URL(page.url()).searchParams.get('event')).toBe(fixture.event.ulid);
  else expect(new URL(page.url()).searchParams.get('to')).toBe('event');
  const upload = page.locator('#media-upload');
  const tiles = upload.getByRole('list', { name: 'Files in this upload' });
  // Opened from Events with no event chosen: files can upload privately before selection.
  if (testInfo.project.name === 'desktop') {
    const viewport = page.viewportSize()!;
    await page.setViewportSize({ width: 980, height: 540 });
    const controls = upload.getByRole('complementary', { name: 'Upload controls' });
    const files = upload.getByRole('region', { name: 'Files', exact: true });
    await expect(controls).toHaveCSS('position', 'sticky');
    await expect.poll(async () => (await controls.boundingBox())!.x).toBeGreaterThan((await files.boundingBox())!.width);
    await page.setViewportSize(viewport);
  }
  await expect(upload.getByLabel('Upload to')).toHaveValue(sole ? `event:${fixture.event.ulid}` : '');
  if (!sole) await expect(upload.getByText(/Upload now and choose an event later/)).toBeVisible();
  await expect(upload.getByRole('option', { name: fixture.event.name, exact: true })).toBeAttached();
  await expect(upload.getByRole('option', { name: 'Private shower', exact: true })).toHaveCount(0);
  if (!sole) await upload.getByLabel('Upload to').selectOption(`event:${fixture.event.ulid}`);
  const longFilename = 'a-photo-with-a-long-original-camera-filename-to-check-the-upload-layout-on-small-screens.png';
  // Exercise the actual tap. Setting the input directly would miss a picker
  // that no longer opens after a wake lock request.
  const [chooser] = await Promise.all([
    page.waitForEvent('filechooser'),
    upload.getByRole('button', { name: /^(Choose files|Choose photos & videos)$/ }).click(),
  ]);
  if (testInfo.project.name !== 'desktop') await expect(upload.getByText(/Waiting for your selection/)).toBeVisible();
  await chooser.setFiles(new URL(`./fixtures/${longFilename}`, import.meta.url).pathname);
  // A file uploads as soon as it is added, so its tile may be at any stage; only its name is stable.
  await expect(tiles.getByRole('button', { name: new RegExp(`^${longFilename.replace(/[.*+?^${}()|[\]\\]/g, '\\$&')}, `) })).toBeVisible();
  await expect(upload.getByText(`Everyone at ${fixture.event.name}`, { exact: false }).first()).toBeVisible();
  await expect.poll(() => tiles.locator('img').first().evaluate((image: HTMLImageElement) => image.naturalWidth)).toBeGreaterThan(0);
  await expect(upload.getByText('To change where these go, start over.')).toHaveCount(0);
  await expectFitsViewport(page);
  await upload.locator('input[type="file"]:not([hidden])').first().setInputFiles(new URL('./fixtures/attendee-photo.png', import.meta.url).pathname);
  await expect(tiles.getByRole('button', { name: /^attendee-photo\.png, / })).toBeVisible();
  await expect(tiles.locator('img')).toHaveCount(2);
  await page.screenshot({ path: testInfo.outputPath('event-upload.png'), fullPage: true });
  if (testInfo.project.name === 'desktop') {
    // A real Chromium directory drop alongside a loose file.
    const root = new URL('./fixtures', import.meta.url).pathname;
    const photo = `${root}/attendee-photo.png`;
    const zone = upload.getByRole('region', { name: 'Files' });
    await zone.scrollIntoViewIfNeeded();
    const box = await zone.boundingBox();
    if (!box) throw new Error('Upload drop zone is missing');
    const session = await page.context().newCDPSession(page);
    for (const type of ['dragEnter', 'dragOver', 'drop'] as const) {
      await session.send('Input.dispatchDragEvent', {
        type, x: box.x + 20, y: box.y + 20, data: { items: [], files: [root, photo], dragOperationsMask: 1 },
      });
    }
    await session.detach();
    // The folder's copies of files already added are skipped as repeats; its non-media file is left out.
    await expect(tiles.getByRole('button', { name: /^fixtures\/synthetic\.heic, / })).toBeVisible();
    await expect(tiles.getByRole('button', { name: /^fixtures\/attendee-photo\.png, skipped/ })).toBeVisible();
    await expect(tiles.getByRole('button', { name: /synthetic-heic\.md/ })).toHaveCount(0);
  }
  await upload.getByRole('link', { name: /Back to Events/ }).click();
  // Leaving with uploads in progress or finished asks first; discard them so the Event stays as the fixture made it.
  const discard = page.getByRole('button', { name: 'Discard and leave', exact: true });
  await Promise.race([page.waitForURL(atPath('/events')), discard.waitFor()]);
  if (await discard.isVisible()) await discard.click();
  await expect(page).toHaveURL(atPath('/events'));
  await expect(page.locator('[data-slot="dialog-portal"]')).toHaveCount(0);

  const first = page.getByRole('link', { name: /^Open Welcome photo / }).first();
  const secondTitle = (await page.getByRole('link', { name: /^Open Welcome photo / }).nth(1).getAttribute('aria-label'))?.replace(/^Open /, '');
  expect(secondTitle).toBeTruthy();
  await first.scrollIntoViewIfNeeded();
  const before = await page.evaluate(() => window.scrollY);
  // The viewer and its neighbour prefetch show display copies, never originals.
  const assetRequests: string[] = [];
  page.on('request', (sent) => {
    if (sent.url().includes('/asset/')) assetRequests.push(new URL(sent.url()).pathname);
  });
  await first.click();
  const viewer = page.getByRole('dialog');
  await expect(viewer.getByRole('img')).toBeVisible();
  await expect(viewer.getByRole('img')).toHaveAttribute('src', /\/asset\/display$/);
  await expect.poll(() => viewer.getByRole('img').evaluate((image: HTMLImageElement) => image.naturalWidth)).toBeGreaterThan(0);
  // The 1×1 fixture already fits at its own size, so it has no full size.
  await expect(viewer.getByRole('button', { name: 'View at full size', exact: true })).toHaveCount(0);
  await expect(viewer.getByTestId('event-media-surface')).not.toHaveCSS('cursor', 'zoom-in');
  const firstTitle = await viewer.getByRole('heading').textContent();
  await viewer.getByRole('button', { name: 'Next item', exact: true }).click();
  await expect(viewer.getByRole('heading')).toHaveText(secondTitle!);
  await expect(viewer.getByRole('img')).toHaveAttribute('src', /\/asset\/display$/);
  await viewer.getByRole('button', { name: 'Previous item', exact: true }).click();
  await expect(viewer.getByRole('heading')).toHaveText(firstTitle ?? '');
  if (!testInfo.project.use.isMobile) {
    // Focus stays in the viewer when the previous item's controls are removed.
    await expect(viewer.getByRole('button', { name: 'Next item', exact: true })).toBeEnabled();
    await expect.poll(() => viewer.evaluate((dialog) => dialog.contains(document.activeElement))).toBe(true);
    await page.keyboard.press('ArrowRight');
    await expect(viewer.getByRole('heading')).toHaveText(secondTitle!);
    await expect(viewer.getByRole('button', { name: 'Previous item', exact: true })).toBeEnabled();
    await expect.poll(() => viewer.evaluate((dialog) => dialog.contains(document.activeElement))).toBe(true);
    await page.keyboard.press('ArrowLeft');
    await expect(viewer.getByRole('heading')).toHaveText(firstTitle ?? '');
  }
  // The grid may already have cached these display copies, so a request for
  // one is not guaranteed; an original must never be fetched.
  expect(assetRequests.filter((path) => path.endsWith('/asset/original'))).toEqual([]);
  // Wide screens show Save and Download in the sidebar. A phone keeps them in
  // its details region, which starts hidden and stays open once opened.
  const details = viewer.getByRole('button', { name: 'Photo details', exact: true });
  if (await details.getAttribute('aria-expanded') === 'false') await details.click();
  await expectFitsViewport(page);
  // Save is a toggle: it shows as pressed at once and stays pressed once the server confirms.
  const save = viewer.getByRole('button', { name: 'Save', exact: true });
  await expect(save).toHaveAttribute('aria-pressed', 'false');
  const saved = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/library/save' && response.request().method() === 'POST');
  await save.click();
  expect((await saved).ok()).toBeTruthy();
  await expect(viewer.getByRole('button', { name: 'Saved', exact: true })).toHaveAttribute('aria-pressed', 'true');
  await expect(viewer.getByRole('heading', { name: 'Organize your saved item' })).toHaveCount(0);
  const download = await viewer.getByRole('link', { name: 'Download', exact: true }).getAttribute('href');
  const downloaded = await page.request.get(download!);
  expect(downloaded.status()).toBe(200);
  expect(downloaded.headers()['content-disposition']).toContain('attachment');
  await page.screenshot({ path: testInfo.outputPath('event-viewer.png'), fullPage: true });
  await viewer.getByRole('button', { name: 'Close', exact: true }).click();
  await expect(page.getByRole('dialog')).toHaveCount(0);
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThanOrEqual(Math.max(0, before - 5));
  expect(new URL(page.url()).searchParams.has('item')).toBe(false);

  await page.getByRole('link', { name: `Bob ${suffix}’s favorites`, exact: true }).click();
  await expect(page.getByRole('link', { name: `Open ${fixture.media[0].title}`, exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: /^Open Welcome photo / })).toHaveCount(1);
  await expect(page.getByText('Private shower', { exact: true })).toHaveCount(0);
  await expectFitsViewport(page);
  await page.screenshot({ path: testInfo.outputPath('event-gallery.png'), fullPage: true });

  await page.goto(`/events?event_ulid=${fixture.event.ulid}&item=${fixture.media[1].ulid}`);
  const strip = viewer.getByRole('region', { name: 'Photo versions' });
  const versions = strip.getByRole('button', { name: /^Show / });
  await expect(versions).toHaveCount(2);
  await expect(versions.first()).toHaveAttribute('aria-current', 'true');
  await expect(versions.last()).toBeInViewport({ ratio: 1 });
  await expect.poll(() => strip.locator('img').evaluateAll((images: HTMLImageElement[]) => images.filter((image) => image.naturalWidth > 0).length)).toBe(2);
  // Two versions fit whole: no +N. Wide screens keep the strip in the top bar.
  await expect(strip.getByRole('button', { name: /^Choose from all / })).toHaveCount(0);
  if (!testInfo.project.use.isMobile) await expect(viewer.getByRole('banner').getByRole('region', { name: 'Photo versions' })).toBeVisible();
  // An attendee may not take another uploader's version out.
  await expect(viewer.getByRole('button', { name: 'Ungroup…', exact: true })).toHaveCount(0);
  await page.screenshot({ path: testInfo.outputPath('event-versions.png') });
  const originalViewer = await viewer.evaluateHandle((dialog) => dialog);
  await versions.last().click();
  await expect(viewer.getByRole('heading')).toHaveText(fixture.media[2].title);
  // A locator alone would also match a new dialog after a flash of the grid.
  expect(await viewer.evaluate((dialog, original) => dialog === original, originalViewer)).toBe(true);
  await originalViewer.dispose();
  await expect(versions.last()).toHaveAttribute('aria-current', 'true');
  await expect(viewer.getByRole('link', { name: 'Download', exact: true })).toHaveAttribute('href', `/api/events/media/${fixture.media[2].ulid}/download`);
  await expectFitsViewport(page);

  if (testInfo.project.name === 'desktop') {
    // Full size. The fixture photos are 1×1, so a display copy larger than
    // the screen stands in for a camera photo here.
    await page.route('**/asset/display', (route) => route.fulfill({
      contentType: 'image/svg+xml',
      body: '<svg xmlns="http://www.w3.org/2000/svg" width="2400" height="1600"><rect width="2400" height="1600" fill="#2a7"/><circle cx="1800" cy="800" r="200" fill="#fff"/></svg>',
    }));
    await page.goto(`/events?event_ulid=${fixture.event.ulid}&item=${fixture.media[1].ulid}`);
    const surface = viewer.getByTestId('event-media-surface');
    const photo = surface.getByRole('img');
    await expect.poll(() => photo.evaluate((image: HTMLImageElement) => image.naturalWidth)).toBe(2400);
    await expect(surface).toHaveCSS('cursor', 'zoom-in');
    const fitted = await photo.evaluate((image: HTMLImageElement) => {
      const box = image.getBoundingClientRect();
      const scale = Math.min(box.width / image.naturalWidth, box.height / image.naturalHeight);
      return { left: box.left + (box.width - image.naturalWidth * scale) / 2, top: box.top + (box.height - image.naturalHeight * scale) / 2, scale };
    });
    // Click three quarters of the way across the picture, at its middle.
    const point = { x: fitted.left + 1800 * fitted.scale, y: fitted.top + 800 * fitted.scale };
    await page.mouse.click(point.x, point.y);
    await expect(viewer.getByText('Full size', { exact: true })).toBeVisible();
    await expect(viewer.getByRole('button', { name: 'Fit the photo to the screen', exact: true })).toBeVisible();
    await expect.poll(() => photo.evaluate((image: HTMLImageElement) => image.getBoundingClientRect().width)).toBe(2400);
    // The clicked point of the picture stays under the pointer.
    const under = await photo.evaluate((image: HTMLImageElement, { x, y }) => {
      const box = image.getBoundingClientRect();
      return { x: x - box.left, y: y - box.top };
    }, point);
    expect(Math.abs(under.x - 1800)).toBeLessThan(3);
    expect(Math.abs(under.y - 800)).toBeLessThan(3);
    await page.screenshot({ path: testInfo.outputPath('event-viewer-full-size.png') });
    // A drag pans the photo and stays at full size.
    const scrolled = (): Promise<number> => surface.evaluate((stage) => stage.scrollLeft);
    const before = await scrolled();
    await page.mouse.move(point.x, point.y);
    await page.mouse.down();
    await page.mouse.move(point.x - 120, point.y, { steps: 4 });
    await page.mouse.up();
    await expect.poll(scrolled).toBeGreaterThan(before + 100);
    await expect(viewer.getByText('Full size', { exact: true })).toBeVisible();
    // Esc fits the photo again and leaves the viewer open; Z switches back.
    await page.keyboard.press('Escape');
    await expect(viewer.getByText('Full size', { exact: true })).toHaveCount(0);
    await expect(viewer).toBeVisible();
    await expect.poll(() => photo.evaluate((image: HTMLImageElement) => image.getBoundingClientRect().width)).toBeLessThan(2400);
    await page.keyboard.press('z');
    await expect(viewer.getByText('Full size', { exact: true })).toBeVisible();
    await viewer.getByRole('button', { name: 'Fit the photo to the screen', exact: true }).click();
    await expect(viewer.getByText('Full size', { exact: true })).toHaveCount(0);
    expect(assetRequests.filter((path) => path.endsWith('/asset/original'))).toEqual([]);
  }
});

test('uploaders compare versions in the picker and ungroup several at once', async ({ page, request }, testInfo) => {
  const suffix = `Event versions ${testInfo.project.name}`;
  const accounts = await (await request.get('/__browser/fixtures', { headers: { 'x-browser-name-suffix': suffix } })).json() as TestAccounts;
  const response = await request.get('/__browser/event-fixtures', {
    headers: { 'x-browser-owner': String(accounts.alice.id), 'x-browser-saver': String(accounts.bob.id), 'x-browser-name-suffix': suffix },
  });
  expect(response.ok()).toBeTruthy();
  const fixture = await response.json() as EventFixtures;
  const group = fixture.media.slice(4, 10);
  const phone = !!testInfo.project.use.isMobile;
  await login(page, accounts.alice, `Alice ${suffix}`, '/events');
  await page.goto(`/events?event_ulid=${fixture.event.ulid}&item=${group[0]!.ulid}`);
  const viewer = page.getByRole('dialog');
  const strip = viewer.getByRole('region', { name: 'Photo versions' });
  // Six versions: wide screens show three and +3, phones four and +2. The strip never wraps or scrolls.
  const more = strip.getByRole('button', { name: 'Choose from all 6 versions', exact: true });
  await expect(more).toHaveText(phone ? '+2' : '+3');
  await expect(strip.getByRole('button', { name: /^Show / })).toHaveCount(phone ? 4 : 3);
  if (phone) await expect(viewer.getByRole('group', { name: 'Photo actions' }).getByRole('region', { name: 'Photo versions' })).toBeVisible();
  else await expect(viewer.getByRole('banner').getByRole('region', { name: 'Photo versions' })).toBeVisible();
  await expect(more).toBeInViewport({ ratio: 1 });
  await expectFitsViewport(page);

  await more.click();
  const picker = page.getByRole('dialog', { name: '6 versions' });
  await expect(picker.getByRole('button', { name: /^(Preferred|Version \d)$/ })).toHaveCount(6);
  await expect(picker.getByRole('button', { name: 'Preferred', exact: true })).toHaveAttribute('aria-current', 'true');
  await expect.poll(() => picker.locator('img').evaluateAll((images: HTMLImageElement[]) => images.filter((image) => image.naturalWidth > 0).length)).toBe(6);
  await expect(picker.getByRole('button', { name: 'Ungroup…', exact: true })).toBeVisible();
  // Let the opening animation finish before the screenshot.
  await expect.poll(() => picker.evaluate((element) => element.getAnimations().length)).toBe(0);
  await page.screenshot({ path: testInfo.outputPath('event-version-picker.png') });
  if (!phone) {
    await expect(picker.getByRole('button', { name: 'Preferred', exact: true })).toBeFocused();
    await page.keyboard.press('ArrowRight');
    await expect(picker.getByRole('button', { name: 'Version 2', exact: true })).toBeFocused();
  }
  // A version chosen past the strip's slots takes its last slot, so the ring stays visible.
  await picker.getByRole('button', { name: 'Version 6', exact: true }).click();
  await expect(picker).toHaveCount(0);
  await expect(page).toHaveURL((url) => url.searchParams.get('item') === group[5]!.ulid);
  await expect(viewer.getByRole('heading')).toHaveText(group[5]!.title);
  await expect(strip.getByRole('button', { name: /^Show version 6 / })).toHaveAttribute('aria-current', 'true');
  await expect(strip.getByRole('button', { name: /^Show / })).toHaveCount(phone ? 4 : 3);

  // Ungroup runs where it starts: the sidebar on wide screens, the details region on phones.
  const details = viewer.getByRole('button', { name: 'Photo details', exact: true });
  if (phone && await details.getAttribute('aria-expanded') === 'false') await details.click();
  await viewer.getByRole('button', { name: 'Ungroup…', exact: true }).click();
  const panel = viewer.getByRole('region', { name: 'Ungroup', exact: true });
  await expect(panel).toBeVisible();
  if (phone) await expect(viewer.getByRole('group', { name: 'Photo actions' })).toHaveCount(0);
  else await expect(viewer.getByRole('complementary', { name: 'Photo details' }).getByRole('region', { name: 'Ungroup', exact: true })).toBeVisible();
  // Everything else steps aside until it commits or cancels.
  await expect(viewer.getByRole('button', { name: 'Close', exact: true })).toHaveCount(0);
  await expect(viewer.getByRole('button', { name: 'Next item', exact: true })).toHaveCount(0);
  await expect(strip).toHaveCount(0);
  await expect(panel.getByRole('button', { name: 'Preferred: Stays', exact: true })).toBeVisible();
  const commit = panel.getByRole('button', { name: 'Ungroup', exact: true });
  await expect(commit).toBeDisabled();
  await panel.getByRole('button', { name: 'Version 2: Stays', exact: true }).click();
  // The stage shows the version tapped last.
  await expect(viewer.getByTestId('event-media-surface').getByRole('img')).toHaveAttribute('src', new RegExp(group[1]!.ulid));
  await panel.getByRole('button', { name: 'Version 3: Stays', exact: true }).click();
  await expect(panel.getByRole('button', { name: 'Version 3: Taking out', exact: true })).toHaveAttribute('aria-pressed', 'true');
  await expectFitsViewport(page);
  await page.screenshot({ path: testInfo.outputPath('event-ungroup.png') });
  if (!phone) {
    // Esc cancels Ungroup, not the viewer.
    await page.keyboard.press('Escape');
    await expect(panel).toHaveCount(0);
    await expect(viewer).toBeVisible();
    await viewer.getByRole('button', { name: 'Ungroup…', exact: true }).click();
    await panel.getByRole('button', { name: 'Version 2: Stays', exact: true }).click();
    await panel.getByRole('button', { name: 'Version 3: Stays', exact: true }).click();
  }
  await panel.getByRole('button', { name: 'Ungroup 2 versions', exact: true }).click();
  await expect(page.getByText('Ungrouped 2 versions. They are their own photos now.', { exact: true })).toBeVisible();
  await expect(panel).toHaveCount(0);
  // Four versions are left, which fit the strip whole on both.
  await expect(strip.getByRole('button', { name: /^Show / })).toHaveCount(4);
  await expect(strip.getByRole('button', { name: /^Choose from all / })).toHaveCount(0);
  const left = (await (await page.request.get(`/api/events/media/${group[0]!.ulid}/variants`)).json() as { data: { ulid: string }[] }).data.map(({ ulid }) => ulid);
  expect(left).toEqual([group[0]!.ulid, group[3]!.ulid, group[4]!.ulid, group[5]!.ulid]);
});

test('attendees hide a version and a whole photo for themselves, and bring them back', async ({ page, request }, testInfo) => {
  const suffix = `Event hide ${testInfo.project.name}`;
  const accounts = await (await request.get('/__browser/fixtures', { headers: { 'x-browser-name-suffix': suffix } })).json() as TestAccounts;
  const response = await request.get('/__browser/event-fixtures', {
    headers: { 'x-browser-owner': String(accounts.alice.id), 'x-browser-saver': String(accounts.bob.id), 'x-browser-name-suffix': suffix },
  });
  expect(response.ok()).toBeTruthy();
  const fixture = await response.json() as EventFixtures;
  const [single] = fixture.media;
  const group = fixture.media.slice(4, 10);
  const phone = !!testInfo.project.use.isMobile;
  const gallery = `/events?event_ulid=${fixture.event.ulid}`;
  const listed = async (): Promise<string[]> => (await (await page.request.get(`/api/events/media?event_ulid=${fixture.event.ulid}`)).json() as { data: { ulid: string }[] }).data.map(({ ulid }) => ulid);
  await login(page, accounts.bob, `Bob ${suffix}`, '/events');
  await page.goto(`${gallery}&item=${single!.ulid}`);
  const viewer = page.getByRole('dialog');
  await expect(viewer.getByRole('heading')).toHaveText(single!.title);
  const showDetails = async (): Promise<void> => {
    const details = viewer.getByRole('button', { name: 'Photo details', exact: true });
    if (phone && await details.getAttribute('aria-expanded') === 'false') await details.click();
  };

  // One photo: hidden at once. Undo is a press outside the viewer, and must not close it.
  await showDetails();
  await viewer.getByRole('button', { name: 'Hide', exact: true }).click();
  await expect(viewer.getByRole('heading')).not.toHaveText(single!.title);
  expect(await listed()).not.toContain(single!.ulid);
  await page.screenshot({ path: testInfo.outputPath('event-hide-toast.png') });
  await page.getByRole('button', { name: 'Undo', exact: true }).click();
  await expect(viewer.getByRole('heading')).toHaveText(single!.title);
  expect(await listed()).toContain(single!.ulid);

  // One version: the next best takes its place, and the details say one is hidden.
  await page.goto(`${gallery}&item=${group[0]!.ulid}`);
  await showDetails();
  await viewer.getByRole('button', { name: 'Hide…', exact: true }).click();
  await expect(page.getByRole('menuitem', { name: /^Hide all 6 versions/ })).toBeVisible();
  await page.screenshot({ path: testInfo.outputPath('event-hide-menu.png') });
  await page.getByRole('menuitem', { name: /^Hide this version/ }).click();
  await expect(page).toHaveURL((url) => url.searchParams.get('item') === group[1]!.ulid);
  await showDetails();
  await expect(viewer.getByText('You hid 1 version')).toBeVisible();

  // Then the rest of the photo, which leaves the gallery.
  await viewer.getByRole('button', { name: 'Hide…', exact: true }).click();
  await page.getByRole('menuitem', { name: /^Hide all 5 versions/ }).click();
  await expect(page).not.toHaveURL((url) => url.searchParams.get('item') === group[1]!.ulid);
  const left = await listed();
  expect(group.filter(({ ulid }) => left.includes(ulid))).toEqual([]);

  // Hidden items lists both, blurred, and a card opens the item behind a cover.
  await page.goto('/me/hidden');
  await expect(page.getByRole('listitem').filter({ has: page.getByRole('button', { name: /^Unhide / }) })).toHaveCount(2);
  await expect(page.getByText('One version', { exact: true })).toHaveCount(1);
  await expect(page.getByText('All versions', { exact: true })).toHaveCount(1);
  await expectFitsViewport(page);
  await page.screenshot({ path: testInfo.outputPath('hidden-items.png') });
  await page.getByRole('link', { name: `Open ${group[1]!.title}`, exact: true }).click();
  await expect(viewer.getByRole('heading', { name: 'You hid this photo' })).toBeVisible();
  await expect(viewer.getByTestId('event-media-surface')).toHaveCount(0);
  await page.screenshot({ path: testInfo.outputPath('event-hidden-cover.png') });
  await viewer.getByRole('button', { name: 'Show once', exact: true }).click();
  await expect(viewer.getByTestId('event-media-surface')).toBeVisible();

  await page.goto('/me/hidden');
  for (const title of [group[1]!.title, group[0]!.title]) {
    await page.getByRole('button', { name: `Unhide ${title}`, exact: true }).click();
    await expect(page.getByRole('button', { name: `Unhide ${title}`, exact: true })).toHaveCount(0);
  }
  await expect(page.getByText('Nothing hidden', { exact: true })).toBeVisible();
  expect(await listed()).toContain(group[0]!.ulid);
});

test('attendees hide several photos at once from Select mode, with one Undo', async ({ page, request }, testInfo) => {
  const suffix = `Event hide several ${testInfo.project.name}`;
  const accounts = await (await request.get('/__browser/fixtures', { headers: { 'x-browser-name-suffix': suffix } })).json() as TestAccounts;
  const response = await request.get('/__browser/event-fixtures', {
    headers: { 'x-browser-owner': String(accounts.alice.id), 'x-browser-saver': String(accounts.bob.id), 'x-browser-name-suffix': suffix },
  });
  expect(response.ok()).toBeTruthy();
  const fixture = await response.json() as EventFixtures;
  const [single] = fixture.media;
  // Photos five to ten are versions of one photo, and share a card.
  const group = fixture.media.slice(4, 10);
  const last = fixture.media[11]!;
  const phone = !!testInfo.project.use.isMobile;
  const gallery = `/events?event_ulid=${fixture.event.ulid}`;
  const listed = async (): Promise<string[]> => (await (await page.request.get(`/api/events/media?event_ulid=${fixture.event.ulid}`)).json() as { data: { ulid: string }[] }).data.map(({ ulid }) => ulid);
  await login(page, accounts.bob, `Bob ${suffix}`, '/events');
  const before = await listed();
  const card = group.find(({ ulid }) => before.includes(ulid))!;
  await page.goto(gallery);
  await page.getByRole('button', { name: 'Select', exact: true }).click();
  for (const { title } of [single!, card]) await page.getByRole('checkbox', { name: `Select ${title}`, exact: true }).check({ force: true });
  await expect(page.getByText('2 selected', { exact: true })).toBeVisible();
  const hide = page.getByRole('button', { name: 'Hide selected', exact: true });
  await expect(hide).toBeInViewport();
  if (phone) expect((await hide.boundingBox())!.width).toBeLessThan(100);
  await expectFitsViewport(page);
  await page.screenshot({ path: testInfo.outputPath('event-hide-selection.png') });
  await hide.click();

  // Both cards leave together, with every version, and one toast speaks for them.
  await expect(page.getByText('2 photos hidden from your view.', { exact: true })).toBeVisible();
  await expect(page.getByRole('link', { name: `Open ${last.title}`, exact: true })).toBeVisible();
  for (const { title } of [single!, card]) await expect(page.getByRole('link', { name: `Open ${title}`, exact: true })).toHaveCount(0);
  const left = await listed();
  expect(left).toEqual(before.filter((ulid) => ulid !== single!.ulid && ulid !== card.ulid));
  await expectFitsViewport(page);
  await page.screenshot({ path: testInfo.outputPath('event-hide-selection-toast.png') });

  await page.getByRole('button', { name: 'Undo', exact: true }).click();
  for (const { title } of [single!, card]) await expect(page.getByRole('link', { name: `Open ${title}`, exact: true })).toBeVisible();
  expect(await listed()).toEqual(before);
  await page.goto('/me/hidden');
  await expect(page.getByText('Nothing hidden', { exact: true })).toBeVisible();

  // Without Undo, Hidden items keeps one card for each, and either comes back alone.
  await page.goto(gallery);
  await page.getByRole('button', { name: 'Select', exact: true }).click();
  for (const { title } of [single!, card]) await page.getByRole('checkbox', { name: `Select ${title}`, exact: true }).check({ force: true });
  await hide.click();
  await expect(page.getByRole('button', { name: 'Undo', exact: true })).toBeVisible();
  await page.goto('/me/hidden');
  await expect(page.getByRole('button', { name: /^Unhide / })).toHaveCount(2);
  await page.getByRole('button', { name: `Unhide ${single!.title}`, exact: true }).click();
  await expect(page.getByRole('button', { name: /^Unhide / })).toHaveCount(1);
  expect(await listed()).toEqual(before.filter((ulid) => ulid !== card.ulid));
});

test('organizers create and edit an Event on its own page, and return to the Event', async ({ page, request }, testInfo) => {
  const suffix = `Event form ${testInfo.project.name}`;
  const accounts = await (await request.get('/__browser/fixtures', { headers: { 'x-browser-name-suffix': suffix } })).json() as TestAccounts;
  const response = await request.get('/__browser/event-fixtures', {
    headers: { 'x-browser-owner': String(accounts.alice.id), 'x-browser-saver': String(accounts.bob.id), 'x-browser-name-suffix': suffix },
  });
  expect(response.ok()).toBeTruthy();
  const { admin } = await response.json() as EventFixtures;
  await login(page, admin, 'Browser Admin', '/events');

  const manage = page.getByRole('button', { name: 'Manage events', exact: true });
  await expect(manage).toBeInViewport();
  await manage.click();
  await page.getByRole('link', { name: 'Create event', exact: true }).click();
  await expect(page).toHaveURL(atPath('/events/new'));
  await expect(page.getByRole('heading', { level: 1, name: 'Create event' })).toBeVisible();
  await expectFitsViewport(page);
  const name = `Rehearsal dinner ${suffix}`;
  await page.getByLabel('Name', { exact: true }).fill(name);
  await page.getByLabel('Who can access this event?').selectOption('specific');
  await page.getByRole('group', { name: 'Selected attendees', exact: true }).getByRole('checkbox', { name: `Alice ${suffix}`, exact: true }).check();

  // Leaving with unsaved changes asks first; declining stays on the form.
  page.once('dialog', (dialog) => {
    expect(dialog.message()).toBe('Discard your unsaved event changes?');
    void dialog.dismiss();
  });
  await page.getByRole('link', { name: '← Back to Events', exact: true }).click();
  await expect(page).toHaveURL(atPath('/events/new'));
  await expect(page.getByLabel('Name', { exact: true })).toHaveValue(name);

  // A new Event opens once saved.
  await page.getByRole('button', { name: 'Save event', exact: true }).click();
  await expect(page).toHaveURL((url) => url.pathname === '/events' && url.searchParams.has('event_ulid'));
  const ulid = new URL(page.url()).searchParams.get('event_ulid') ?? '';
  await expect(page.getByLabel('Event', { exact: true })).toHaveValue(ulid);
  await expect(page.getByText('Selected attendees only', { exact: true })).toBeVisible();

  // Editing returns to the Event it was opened from.
  await page.getByRole('link', { name: 'Edit event', exact: true }).click();
  await expect(page).toHaveURL(atPath(`/events/${ulid}/edit`));
  await expect(page.getByRole('heading', { level: 1, name: 'Edit event' })).toBeVisible();
  await expect(page.getByLabel('Name', { exact: true })).toHaveValue(name);
  await expect(page.getByRole('group', { name: 'Selected attendees', exact: true }).getByRole('checkbox', { name: `Alice ${suffix}`, exact: true })).toBeChecked();
  await page.getByLabel('Name', { exact: true }).fill(`${name} (moved)`);
  await page.getByRole('button', { name: 'Save event', exact: true }).click();
  await expect(page).toHaveURL((url) => url.pathname === '/events' && url.searchParams.get('event_ulid') === ulid);
  await expect(page.getByRole('option', { name: `${name} (moved)`, exact: true })).toBeAttached();
});

test('organizers pin media to the top of an Event, and attendees only see it', async ({ browser, page, request }, testInfo) => {
  const suffix = `Pins ${testInfo.project.name}`;
  const accounts = await (await request.get('/__browser/fixtures', { headers: { 'x-browser-name-suffix': suffix } })).json() as TestAccounts;
  const response = await request.get('/__browser/event-fixtures', {
    headers: { 'x-browser-owner': String(accounts.alice.id), 'x-browser-saver': String(accounts.bob.id), 'x-browser-name-suffix': suffix },
  });
  expect(response.ok()).toBeTruthy();
  const { event, media, admin } = await response.json() as EventFixtures;
  const first = media[0]!;
  const twelfth = media[11]!;
  const gallery = `/events?event_ulid=${event.ulid}`;
  await login(page, admin, 'Browser Admin', '/events');
  await page.goto(gallery);

  // From a selection.
  const pinned = page.getByRole('region', { name: 'Pinned', exact: true });
  await expect(page.getByRole('link', { name: `Open ${twelfth.title}`, exact: true })).toBeVisible();
  await expect(pinned).toHaveCount(0);
  await page.getByRole('button', { name: 'Select', exact: true }).click();
  await page.getByRole('checkbox', { name: `Select ${twelfth.title}`, exact: true }).check();
  await page.getByRole('button', { name: 'Pin to top', exact: true }).click();
  await expect(pinned.getByRole('link')).toHaveCount(1);
  const notice = page.getByText(`Pinned to the top of ${event.name}.`, { exact: true });
  await expect(notice).toBeVisible();
  // It opens under the pointer, which keeps it there, and on a phone it covers
  // the viewer's details button.
  await page.mouse.move(0, 0);
  await expect(notice).toHaveCount(0);

  // From the viewer, where the button is a toggle.
  await page.getByRole('link', { name: `Open ${first.title}`, exact: true }).click();
  const viewer = page.getByRole('dialog');
  if (testInfo.project.name !== 'desktop') await viewer.getByRole('button', { name: 'Photo details', exact: true }).click();
  const saved = page.waitForResponse((answer) => answer.url().endsWith(`/api/events/${event.ulid}/pins`));
  await viewer.getByRole('button', { name: 'Pin to top', exact: true }).click();
  await expect(viewer.getByRole('button', { name: 'Pinned', exact: true })).toHaveAttribute('aria-pressed', 'true');
  expect((await saved).ok()).toBeTruthy();
  await viewer.getByRole('button', { name: 'Close', exact: true }).click();
  await expect(pinned.getByRole('link')).toHaveCount(2);

  await pinned.getByRole('button', { name: 'Arrange', exact: true }).click();
  await pinned.getByRole('button', { name: `Move ${first.title} earlier`, exact: true }).click();
  await expect(pinned.getByRole('link').first()).toHaveAccessibleName(`Open ${first.title}`);
  await expect(pinned.getByRole('status')).toHaveText(`${first.title} is now 1 of 2.`);
  await pinned.getByRole('button', { name: 'Done', exact: true }).click();
  await expectFitsViewport(page);
  await page.screenshot({ path: testInfo.outputPath('event-pinned.png') });

  // The order holds for an attendee, who has no controls and is refused by the API.
  const context = await browser.newContext(testInfo.project.use);
  const attendee = await context.newPage();
  await login(attendee, accounts.bob, `Bob ${suffix}`, '/events');
  await attendee.goto(gallery);
  const shown = attendee.getByRole('region', { name: 'Pinned', exact: true });
  await expect(shown.getByRole('link')).toHaveCount(2);
  await expect(shown.getByRole('link').first()).toHaveAccessibleName(`Open ${first.title}`);
  await expect(shown.getByRole('button')).toHaveCount(0);
  await expect(attendee.getByRole('link', { name: `Open ${first.title}`, exact: true })).toHaveCount(2);
  const refused = await attendee.evaluate(async ({ url, files }) => {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const answer = await fetch(url, {
      method: 'POST', body: JSON.stringify({ action: 'unpin', files }),
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': token },
    });
    return answer.status;
  }, { url: `/api/events/${event.ulid}/pins`, files: [first.ulid] });
  expect(refused).toBe(403);
  await context.close();
});

test('an Event slideshow fills the screen and drops a photo its uploader deletes', async ({ browser, page, request }, testInfo) => {
  const suffix = `Slideshow ${testInfo.project.name}`;
  const accounts = await (await request.get('/__browser/fixtures', { headers: { 'x-browser-name-suffix': suffix } })).json() as TestAccounts;
  const { event, media } = await (await request.get('/__browser/event-fixtures', {
    headers: { 'x-browser-owner': String(accounts.alice.id), 'x-browser-saver': String(accounts.bob.id), 'x-browser-name-suffix': suffix },
  })).json() as EventFixtures;
  await login(page, accounts.bob, `Bob ${suffix}`, '/events');
  await page.goto(`/events?event_ulid=${event.ulid}`);
  await page.getByRole('link', { name: 'Show slideshow', exact: true }).click();
  await expect(page).toHaveURL(atPath(`/events/${event.ulid}/slideshow`));

  // Twelve uploads are six photos: the versions of one show once.
  await expect(page.getByText('6 photos', { exact: true })).toBeVisible();
  const photo = page.getByRole('img', { name: `Photo by Alice ${suffix}`, exact: true });
  await expect(photo).toHaveCount(1);
  await expect.poll(() => photo.evaluate((image: HTMLImageElement) => image.naturalWidth)).toBeGreaterThan(0);
  const box = (await photo.boundingBox())!;
  expect([box.width, box.height]).toEqual([page.viewportSize()!.width, page.viewportSize()!.height]);
  await expectFitsViewport(page);

  // Held by its viewer, it stays put; the arrows still step.
  await page.getByRole('button', { name: 'Pause', exact: true }).click();
  const first = await photo.getAttribute('src');
  await page.keyboard.press('ArrowRight');
  await expect.poll(() => photo.last().getAttribute('src')).not.toBe(first);
  await expect(photo).toHaveCount(1);
  await page.keyboard.press('ArrowLeft');
  await expect.poll(() => photo.last().getAttribute('src')).toBe(first);

  // The uploader deletes the photo on the screen. It leaves with the next poll.
  const shown = media.find((item) => first!.includes(item.ulid))!;
  const context = await browser.newContext(testInfo.project.use);
  const owner = await context.newPage();
  await login(owner, accounts.alice, `Alice ${suffix}`, '/events');
  const deleted = await owner.evaluate(async (id) => {
    const token = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    return (await fetch(`/api/media/${id}`, { method: 'DELETE', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token } })).status;
  }, shown.id);
  expect(deleted).toBe(200);
  await context.close();
  await expect(page.locator(`img[src="${first}"]`)).toHaveCount(0, { timeout: 20_000 });

  await page.getByRole('link', { name: 'Close slideshow', exact: true }).click();
  await expect(page).toHaveURL(atPath('/events'));
});
