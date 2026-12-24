import { type APIRequestContext, type BrowserContext, expect, type Page, type Route, test } from '@playwright/test';

// Chapters, scene suggestions, frame stepping and moments on a real gallery
// video: real uploads to MinIO, real FFmpeg HLS playback, and the local
// transcoder's scene analysis and frame answers (docker/local/transcode.py).
// The fixture is 8 s of red, then 8 s of blue, so the one hard cut is at 8 s.

const PASSWORD = 'Local-Staging-Only-2026!';
const SEEDED = ['admin', 'uploader', 'recipient'].map((role) => `${role}@staging.invalid`);

let mailUrl = 'http://127.0.0.1:18025';

interface MailSummary { ID: string; To: { Address: string }[] }
interface Result<T> { status: number; body: T }
interface MediaPayload { data: { video: { status: string } | null } }
interface MomentPayload { data: { ulid: string; frame_status: string; is_mine: boolean }[] }

async function api<T>(page: Page, method: string, path: string, body?: unknown): Promise<Result<T>> {
  if (!path.startsWith('/api/')) throw new Error('Acceptance API helper only accepts normal application API paths.');
  return page.evaluate(async ({ method, path, body }) => {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
    const response = await fetch(path, {
      method, credentials: 'same-origin',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf },
      ...(body === undefined ? {} : { body: JSON.stringify(body) }),
    });
    return { status: response.status, body: await response.json() };
  }, { method, path, body }) as Promise<Result<T>>;
}

async function success<T>(page: Page, method: string, path: string, body?: unknown): Promise<T> {
  const response = await api<T>(page, method, path, body);
  expect(response.status, `${method} ${path}`).toBeGreaterThanOrEqual(200);
  expect(response.status, `${method} ${path}`).toBeLessThan(300);
  return response.body;
}

/**
 * Approves a video once its review copy exists. The copy is made after the
 * upload completes (the stack's scheduler drains the queue and runs the
 * fallback every minute); until then approval answers 409 review_copy_pending.
 */
async function approveVideo(admin: Page, mediaId: number): Promise<void> {
  const path = `/api/admin/media/${mediaId}/moderate`;
  let response: Result<{ code?: string }> | undefined;
  await expect.poll(async () => {
    response = await api<{ code?: string }>(admin, 'POST', path, { action: 'approve' });
    return response.status === 409 && response.body.code === 'review_copy_pending';
  }, { timeout: 150_000, intervals: [3_000], message: 'The video review copy is made shortly after upload' }).toBe(false);
  expect(response?.status, `POST ${path}`).toBeGreaterThanOrEqual(200);
  expect(response?.status, `POST ${path}`).toBeLessThan(300);
}

async function mailIds(request: APIRequestContext): Promise<MailSummary[]> {
  const response = await request.get(`${mailUrl}/api/v1/messages?limit=100`);
  expect(response.ok(), 'Mailpit must be reachable').toBeTruthy();
  return ((await response.json()) as { messages: MailSummary[] }).messages;
}

/**
 * Signs in the way a person does: vora sends the browser to the embedded
 * provider, which asks for the password and then a code it mails (read here
 * from Mailpit), and returns to vora over OAuth.
 */
async function login(page: Page, request: APIRequestContext, email: string): Promise<void> {
  if (!SEEDED.includes(email)) throw new Error('Acceptance only signs in seeded disposable staging accounts.');
  await page.goto('/login');
  await expect(page).toHaveURL((url) => url.pathname === '/auth/login');
  const before = new Set((await mailIds(request)).map((mail) => mail.ID));
  await page.getByLabel('Email', { exact: true }).fill(email);
  await page.getByLabel('Password', { exact: true }).fill(PASSWORD);
  await page.locator('#password-login-form').getByRole('button', { name: 'Sign in', exact: true }).click();
  await expect(page.getByLabel('Verification code', { exact: true })).toBeVisible();
  let code = '';
  await expect.poll(async () => {
    for (const message of (await mailIds(request)).filter((mail) => !before.has(mail.ID) && mail.To.some((to) => to.Address.toLowerCase() === email))) {
      const response = await request.get(`${mailUrl}/api/v1/message/${encodeURIComponent(message.ID)}`);
      const detail = await response.json() as { Text: string; HTML: string };
      code = (detail.Text || detail.HTML).match(/verification code is[\s\S]{0,400}?\b(\d{6})\b/i)?.[1] ?? '';
      if (code.length === 6) return true;
    }
    return false;
  }, { timeout: 30_000, message: `Real SMTP sign-in code for ${email}` }).toBeTruthy();
  await page.getByLabel('Verification code', { exact: true }).fill(code);
  await page.getByRole('button', { name: 'Verify and sign in', exact: true }).click();
  // An account starts on its feed, or in Explore while that feed is empty.
  await expect(page).toHaveURL((url) => ['/feed', '/explore'].includes(url.pathname));
}

/** Upload the two-shot fixture to the uploader's gallery through the profile's upload page. */
async function uploadGalleryVideo(page: Page, title: string): Promise<{ id: number; ulid: string }> {
  await page.goto('/me');
  await page.getByRole('link', { name: 'Upload media', exact: true }).click();
  await expect(page).toHaveURL((url) => url.pathname === '/upload');
  const form = page.locator('#media-upload');
  // An account that has not set up its profile is asked once, before its first upload.
  const setup = form.getByRole('region', { name: 'How people will see you' });
  await expect(setup.or(form.getByRole('region', { name: 'Sharing' }))).toBeVisible();
  if (await setup.isVisible()) {
    await setup.getByRole('button', { name: 'Continue to upload', exact: true }).click();
    await expect(form.getByRole('region', { name: 'Sharing' })).toBeVisible();
  }
  // The grid titles a file after its name; give the reservation the journey's title instead.
  const isReserve = (url: URL): boolean => url.pathname === '/api/uploads';
  const retitle = async (route: Route): Promise<void> => {
    if (route.request().method() !== 'POST') return route.fallback();
    await route.continue({ postData: JSON.stringify({ ...route.request().postDataJSON() as Record<string, unknown>, title }) });
  };
  await page.route(isReserve, retitle);
  const created = page.waitForResponse((response) => isReserve(new URL(response.url())) && response.request().method() === 'POST');
  const completed = page.waitForResponse((response) => /\/api\/media\/[0-9]+\/(?:multipart\/)?complete$/.test(response.url()) && response.request().method() === 'POST');
  // A file uploads privately as soon as it is chosen; it is shared on Submit.
  await form.locator('input[type="file"]:not([hidden])').first().setInputFiles(new URL('./.fixtures/scenes.mp4', import.meta.url).pathname);
  const reservation = await created;
  await page.unroute(isReserve, retitle);
  expect(reservation.ok(), 'Gallery upload reservation').toBeTruthy();
  expect((await completed).ok(), 'Gallery upload completion').toBeTruthy();
  const submit = form.getByRole('button', { name: 'Post 1 file', exact: true });
  await expect(submit).toBeEnabled({ timeout: 30_000 });
  const committed = page.waitForResponse((response) => new URL(response.url()).pathname === '/api/uploads/commit' && response.request().method() === 'POST');
  await submit.click();
  expect((await committed).ok(), 'Gallery upload Submit').toBeTruthy();
  await expect(form.getByRole('status').filter({ hasText: 'Added 1 file to' })).toBeVisible();
  return ((await reservation.json()) as { data: { id: number; ulid: string } }).data;
}

async function waitUntilPlayable(page: Page, ulid: string): Promise<void> {
  await expect.poll(async () => {
    const response = await api<MediaPayload>(page, 'GET', `/api/media/by-ulid/${ulid}`);
    return response.body.data?.video?.status;
  }, { timeout: 200_000, intervals: [2_000, 5_000, 10_000], message: 'Real local FFmpeg HLS output resolves through the normal playback API' }).toBe('ready');
}

/** Open the video at a time and wait until the player is showing a frame there. */
async function openAt(page: Page, ulid: string, seconds: number): Promise<void> {
  await page.goto(`/m/${ulid}#t=${seconds}`);
  // Changing only the fragment of the open page is a same-document
  // navigation; reload so the page fetches its chapters and moments again.
  await page.reload();
  await expect(page.getByRole('toolbar', { name: 'Video controls' })).toBeVisible({ timeout: 30_000 });
  const video = page.locator('video');
  await expect.poll(() => video.evaluate((element: HTMLVideoElement) => element.readyState), { timeout: 30_000 }).toBeGreaterThanOrEqual(2);
  await expect.poll(() => currentTime(page), { timeout: 15_000 }).toBeCloseTo(seconds, 1);
}

/** m:ss of a moment's frame as the strip labels it (a millisecond into the frame). */
function clock(ms: number): string {
  const seconds = Math.floor((ms + 1) / 1000);
  return `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
}

function currentTime(page: Page): Promise<number> {
  return page.locator('video').evaluate((element: HTMLVideoElement) => element.currentTime);
}

test('chapters, scene suggestions, frame stepping, and moments with reports on a real gallery video', async ({ browser, request }, testInfo) => {
  test.skip(testInfo.config.metadata.profile === 'event', 'The event profile has no personal galleries.');
  mailUrl = String(testInfo.config.metadata.mailUrl);
  const contexts: BrowserContext[] = [];
  const pages: Page[] = [];
  let mediaId: number | undefined;
  try {
    for (const email of SEEDED) {
      const context = await browser.newContext({ baseURL: testInfo.project.use.baseURL });
      contexts.push(context);
      const page = await context.newPage();
      await login(page, request, email);
      pages.push(page);
    }
    const [admin, uploader, recipient] = pages as [Page, Page, Page];

    // Upload, approve, and wait for real HLS output.
    const title = `Annotations run ${Date.now()}`;
    const media = await uploadGalleryVideo(uploader, title);
    mediaId = media.id;
    await approveVideo(admin, media.id);
    await waitUntilPlayable(uploader, media.ulid);

    // Deep link and frame stepping: #t= opens at that time, and "." moves
    // one frame (1/15 s for this fixture) forward.
    await openAt(uploader, media.ulid, 3);
    const before = await currentTime(uploader);
    await uploader.keyboard.press('.');
    await expect.poll(async () => (await currentTime(uploader)) - before, { timeout: 10_000 }).toBeGreaterThan(0.03);
    expect((await currentTime(uploader)) - before, 'one frame, not a second').toBeLessThan(0.15);

    // Chapters from the scene analysis: the cut at 8 s is suggested once the
    // spacing allows it, and accepting it adds a Beginning chapter too.
    await uploader.getByRole('button', { name: 'Add chapters', exact: true }).click();
    await expect(uploader.getByRole('heading', { name: 'Suggested starts', exact: true })).toBeVisible();
    await uploader.getByLabel('Least time apart').selectOption('5');
    const accept = uploader.getByRole('button', { name: 'Accept the suggestion at 0:08', exact: true });
    await expect(accept).toBeVisible({ timeout: 30_000 });
    await expect(uploader.getByRole('img', { name: 'Frame at 0:08', exact: true })).toBeVisible();
    await accept.click();
    await expect(uploader.getByLabel('Chapter 1 title')).toHaveValue('Beginning');
    await expect(uploader.getByLabel('Chapter 2 title')).toHaveValue('Scene at 0:08');
    await uploader.getByLabel('Chapter 2 title').fill('Blue');
    await uploader.getByRole('button', { name: 'Save chapters', exact: true }).click();
    await expect(uploader.getByRole('heading', { name: 'Suggested starts', exact: true })).toHaveCount(0);

    // Another viewer sees the chapters and moves between them.
    await openAt(recipient, media.ulid, 2);
    const chapters = recipient.getByRole('navigation', { name: 'Chapters' });
    await expect(chapters.getByRole('button')).toHaveCount(2);
    await expect(chapters.getByRole('button', { name: /Blue/ })).toBeVisible();
    await recipient.getByRole('button', { name: 'Next chapter', exact: true }).click();
    await expect.poll(() => currentTime(recipient), { timeout: 10_000 }).toBeGreaterThanOrEqual(8);
    expect(await currentTime(recipient)).toBeLessThan(8.5);

    // The recipient saves a shared moment in the red shot and sees their own
    // capture straight away.
    // Mid-second, so the saved frame is in the red shot even when the player
    // lands a frame either side of the requested time.
    await openAt(recipient, media.ulid, 3.5);
    await recipient.getByRole('button', { name: 'Save moment', exact: true }).click();
    await recipient.getByLabel('Caption (optional)').fill('Red shot');
    const saved = recipient.waitForResponse((response) => new URL(response.url()).pathname === `/api/media/by-ulid/${media.ulid}/moments` && response.request().method() === 'POST');
    const capture = recipient.waitForResponse((response) => /\/api\/moments\/[0-9a-z]+\/provisional\/complete$/.test(response.url()));
    await recipient.getByRole('region', { name: 'Save a moment' }).getByRole('button', { name: 'Save moment', exact: true }).click();
    const savedResponse = await saved;
    expect(savedResponse.ok(), 'Saving the moment').toBeTruthy();
    // Name the moment by the frame the server saved, as the strip does.
    const savedMs = ((await savedResponse.json()) as { data: { time_ms: number } }).data.time_ms;
    expect(savedMs, 'a frame in the red shot').toBeLessThan(8_000);
    const at = clock(savedMs);
    expect((await capture).ok(), 'The browser capture passes the server check').toBeTruthy();
    const strip = recipient.getByRole('region', { name: 'Moments' });
    const own = strip.getByRole('button', { name: `Open the moment at ${at}`, exact: true }).locator('img');
    await expect.poll(() => own.evaluate((image: HTMLImageElement) => image.naturalWidth), { timeout: 15_000 }).toBeGreaterThan(0);

    // The uploader never sees that capture: a placeholder until the server's
    // frame exists, then the frame (the view polls for it).
    await openAt(uploader, media.ulid, 1);
    const listed = (await success<MomentPayload>(uploader, 'GET', `/api/media/by-ulid/${media.ulid}/moments`)).data;
    expect(listed).toHaveLength(1);
    const uploaderStrip = uploader.getByRole('region', { name: 'Moments' });
    if (listed[0]!.frame_status === 'pending') {
      await expect(uploaderStrip.getByText('Frame being prepared', { exact: true })).toBeVisible();
    }
    const frame = uploaderStrip.getByRole('button', { name: `Open the moment at ${at}`, exact: true }).locator('img');
    await expect(frame).toBeVisible({ timeout: 180_000 });
    await expect.poll(() => frame.evaluate((image: HTMLImageElement) => image.naturalWidth), { timeout: 15_000 }).toBeGreaterThan(0);
    expect(await frame.getAttribute('src'), 'the server frame, not a capture').toContain('v=frame');

    // The uploader uses it as the cover, then reports it.
    await uploaderStrip.getByRole('button', { name: `Open the moment at ${at}`, exact: true }).click();
    const momentDialog = uploader.getByRole('dialog');
    await expect(momentDialog.getByText('Red shot', { exact: true })).toBeVisible();
    await momentDialog.getByRole('button', { name: 'Use as cover', exact: true }).click();
    await expect(uploader.getByText('Cover updated.', { exact: true })).toBeVisible();
    await momentDialog.getByRole('button', { name: 'Report', exact: true }).click();
    const report = uploader.getByRole('dialog', { name: 'Report this content' });
    await report.getByRole('combobox').selectOption('spam');
    await report.getByRole('button', { name: 'Submit report', exact: true }).click();
    await expect(uploader.getByText('Thanks — our team will review this report.', { exact: true })).toBeVisible();

    // The admin queue shows the server frame and removes the moment.
    await admin.goto('/admin/reports');
    const card = admin.locator('[data-slot="card"]').filter({ hasText: `Moment at ${clock(savedMs - 1)} in ${title}` });
    const evidence = card.getByRole('region', { name: 'Reported moment evidence' });
    await expect(evidence.getByText('Red shot', { exact: true })).toBeVisible();
    const reported = evidence.getByRole('img', { name: 'Reported frame', exact: true });
    await expect.poll(() => reported.evaluate((image: HTMLImageElement) => image.naturalWidth), { timeout: 15_000 }).toBeGreaterThan(0);
    const removed = admin.waitForResponse((response) => /\/api\/admin\/reports\/[0-9]+\/act$/.test(response.url()));
    await card.getByRole('button', { name: 'Remove content', exact: true }).click();
    const confirm = admin.getByRole('alertdialog', { name: 'Remove this content?' });
    await expect(confirm.getByText('The reported item is removed.', { exact: true })).toBeVisible();
    await confirm.getByRole('button', { name: 'Remove', exact: true }).click();
    expect((await removed).ok(), 'Removing the reported moment').toBeTruthy();
    expect((await success<MomentPayload>(recipient, 'GET', `/api/media/by-ulid/${media.ulid}/moments`)).data).toHaveLength(0);
  } finally {
    // Remove the run's video; unique titles keep reruns independent anyway.
    const uploader = pages[1];
    if (mediaId !== undefined && uploader !== undefined) {
      await api(uploader, 'DELETE', `/api/media/${mediaId}`).catch(() => undefined);
    }
    for (const context of contexts) await context.close();
  }
});
