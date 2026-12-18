import { type APIRequestContext, expect, type Page, test } from '@playwright/test';

import { docker } from './admin-review-tools.mjs';

const compose = ['compose', '-f', 'docker/local/compose.yaml'];
interface Fixture { photos: number[]; video: number; ulid: string; control: number; control_ulid: string }
interface Inspection { rejected: boolean; excluded: boolean; original_exists: boolean; marker_exists: boolean; mapping_exists: boolean }
interface Processing { data: { id: number; pending: boolean; video: { status: string } | null }[] }

async function login(page: Page, request: APIRequestContext, mailUrl: string): Promise<void> {
  const summaries = async (): Promise<{ ID: string; To: { Address: string }[] }[]> => {
    const response = await request.get(`${mailUrl}/api/v1/messages?limit=100`);
    expect(response.ok()).toBeTruthy();
    return (await response.json()).messages;
  };
  const before = new Set((await summaries()).map((mail) => mail.ID));
  await page.goto('/login');
  await expect(page).toHaveURL((url) => url.pathname === '/auth/login');
  await page.getByLabel('Email', { exact: true }).fill('admin@staging.invalid');
  await page.getByLabel('Password', { exact: true }).fill('Local-Staging-Only-2026!');
  await page.locator('#password-login-form').getByRole('button', { name: 'Sign in', exact: true }).click();
  let code = '';
  await expect.poll(async () => {
    for (const mail of (await summaries()).filter((mail) => !before.has(mail.ID) && mail.To.some((to) => to.Address === 'admin@staging.invalid'))) {
      const detail = await (await request.get(`${mailUrl}/api/v1/message/${encodeURIComponent(mail.ID)}`)).json() as { Text: string; HTML: string };
      code = (detail.Text || detail.HTML).match(/verification code is[\s\S]{0,400}?\b(\d{6})\b/i)?.[1] ?? '';
      if (code.length === 6) return true;
    }
    return false;
  }, { timeout: 30_000 }).toBeTruthy();
  await page.getByLabel('Verification code', { exact: true }).fill(code);
  await page.getByRole('button', { name: 'Verify and sign in', exact: true }).click();
  // An account starts on its feed, or in Explore while that feed is empty.
  await expect(page).toHaveURL((url) => ['/feed', '/explore'].includes(url.pathname));
}

test('moderation during pagination loses no rows and scheduled rejection excludes the pending original', async ({ page, request }, testInfo) => {
  test.skip(testInfo.config.metadata.profile === 'event', 'Primary gallery acceptance; shared queue logic also has component coverage.');
  test.setTimeout(540_000);
  const suffix = String(Date.now());
  docker(...compose, 'cp', 'tests/staging/.fixtures/photo.png', 'app:/tmp/review-acceptance.png');
  docker(...compose, 'cp', 'tests/staging/.fixtures/video.mp4', 'app:/tmp/review-acceptance.mp4');
  const fixture = JSON.parse(docker(...compose, 'exec', '-T', 'app', 'php', 'docker/local/admin-review-fixture.php', 'seed', suffix)) as Fixture;
  const inspect = (): Inspection => JSON.parse(docker(...compose, 'exec', '-T', 'app', 'php', 'docker/local/admin-review-fixture.php', 'inspect', String(fixture.video))) as Inspection;
  await login(page, request, String(testInfo.config.metadata.mailUrl));

  let releasePage = (): void => {};
  let pageStarted = (): void => {};
  const gate = new Promise<void>((resolve) => { releasePage = resolve; });
  const started = new Promise<void>((resolve) => { pageStarted = resolve; });
  let delayed = false;
  await page.route('**/api/admin/media?**', async (route) => {
    if (!delayed && new URL(route.request().url()).searchParams.has('offset')) {
      delayed = true;
      // Hold a real response captured BEFORE moderation: the client must discard/retry it.
      const response = await route.fetch();
      pageStarted();
      await gate;
      await route.fulfill({ response });
    } else await route.continue();
  });
  try {
    await page.goto('/admin/media');
    await expect(page.locator(`#media-${fixture.video}`)).toBeVisible();
    await page.getByRole('button', { name: 'Load more', exact: true }).click();
    await started;
    await expect(page.getByRole('button', { name: 'Loading…', exact: true })).toBeVisible();
    for (const [id, action] of [[fixture.photos[24], 'Approve'], [fixture.video, 'Reject']] as const) {
      const moderated = page.waitForResponse((response) => new URL(response.url()).pathname === `/api/admin/media/${id}/moderate` && response.request().method() === 'POST');
      await page.locator(`#media-${id}`).getByRole('button', { name: action, exact: true }).click();
      expect((await moderated).ok()).toBeTruthy();
      await expect(page.locator(`#media-${id}`)).toHaveCount(0);
      await expect(page.getByRole('button', { name: 'Loading…', exact: true })).toBeVisible();
    }
    releasePage();
    const expected = fixture.photos.slice(0, 24).sort((a, b) => a - b);
    await expect.poll(async () => (await page.locator('[id^="media-"]').evaluateAll((cards) => cards.map((card) => Number(card.id.slice(6))))).filter((id) => expected.includes(id)).sort((a, b) => a - b)).toEqual(expected);
    await expect(page.locator('[id^="media-"]')).toHaveCount(expected.length);
    const state = await page.request.get(`/api/admin/media/processing-state?ids[]=${fixture.video}`);
    expect(state.ok()).toBeTruthy();
    const processing = (await state.json() as Processing).data[0];
    expect(processing.pending).toBe(false);
    // The signed-in administrator retains inspection access to rejected rows.
    expect(inspect().rejected).toBe(true);

    // Exercise the scheduler's own registration, never media:exclude-rejected
    // directly. The stack's scheduler lists it every five minutes (PHPUnit's
    // test_marking_is_scheduled pins that cadence too). Rather than wait for the
    // next five-minute mark, run that registered event now with schedule:test,
    // in the scheduler container and as its user. If the scheduler's own run
    // holds the overlap lock, that run marks it instead.
    const schedule = JSON.parse(docker(...compose, 'exec', '-T', 'scheduler', 'su', '-s', '/bin/sh', 'www-data', '-c', 'php artisan schedule:list --json --no-interaction')) as { expression: string; command: string }[];
    expect(schedule.filter((event) => /\bmedia:exclude-rejected$/.test(event.command)).map((event) => event.expression)).toEqual(['*/5 * * * *']);
    const rejectedAt = Date.now();
    const ran = docker(...compose, 'exec', '-T', 'scheduler', 'su', '-s', '/bin/sh', 'www-data', '-c', 'php artisan schedule:test --name=media:exclude-rejected --no-interaction');
    expect(ran, 'schedule:test found the registered event').toContain('media:exclude-rejected');
    await expect.poll(() => inspect().excluded, { timeout: 60_000, intervals: [2_000], message: 'The scheduled job marks the rejected original' }).toBe(true);
    const result = inspect();
    expect(result).toMatchObject({ rejected: true, excluded: true, marker_exists: true, original_exists: true, mapping_exists: false });
    await testInfo.attach('scheduled-rejection', { body: JSON.stringify({ ...result, elapsedMilliseconds: Date.now() - rejectedAt }), contentType: 'application/json' });

    const image = String(testInfo.config.metadata.transcoderImage ?? '');
    if (image !== '') {
      if (!/^[a-z0-9./_-]+@sha256:[0-9a-f]{64}$/.test(image)) throw new Error('Acceptance requires an immutable, digest-pinned worker image.');
      docker(...compose, 'stop', 'transcoder');
      const app = docker(...compose, 'ps', '-q', 'app');
      const worker = `review-exclusion-${suffix}`;
      try {
        docker('pull', image);
        docker('run', '-d', '--name', worker, '--network', `container:${app}`, '--cpus', '1', '--memory', '1g',
          '-e', 'SOURCE_BUCKET=vora-staging-videos', '-e', 'SOURCE_ENDPOINT=http://127.0.0.1:19000',
          '-e', 'SOURCE_ACCESS_KEY_ID=vora-local-staging', '-e', 'SOURCE_SECRET_ACCESS_KEY=disposable-storage-password', '-e', 'SOURCE_REGION=us-east-1',
          '-e', 'SOURCE_EXCLUDE_PREFIX=transcode-exclusions', '-e', 'DEST_BUCKET=vora-staging-hls', '-e', 'DEST_ENDPOINT=http://127.0.0.1:19000',
          '-e', 'DEST_ACCESS_KEY_ID=vora-local-staging', '-e', 'DEST_SECRET_ACCESS_KEY=disposable-storage-password', '-e', 'DEST_REGION=us-east-1',
          '-e', 'CLEANUP_DELETED_SOURCES=true', '-e', 'MAX_RUNTIME_SECONDS=120', image);
        await expect.poll(() => docker('inspect', worker, '--format', '{{.State.Status}}'), { timeout: 150_000, intervals: [2_000] }).toBe('exited');
        expect(docker('inspect', worker, '--format', '{{.State.ExitCode}}')).toBe('0');
        const log = docker('logs', worker).split('\n').flatMap((line): { msg?: string; excluded?: number; failed?: number }[] => {
          try { return [JSON.parse(line)]; } catch { return []; }
        });
        expect(log.some((row) => row.msg === 'run complete' && (row.excluded ?? 0) >= 1 && row.failed === 0)).toBe(true);
        expect(inspect()).toMatchObject({ original_exists: true, marker_exists: true, mapping_exists: false });
        await expect.poll(async () => {
          const response = await page.request.get(`/api/media/by-ulid/${fixture.control_ulid}`);
          return (await response.json()).data?.video?.status;
        }, { timeout: 30_000 }).toBe('ready');
        await testInfo.attach('worker-exclusion', { body: JSON.stringify({ image, excluded: true, controlPlayable: true, originalRetained: true }), contentType: 'application/json' });
      } finally {
        docker('rm', '-f', worker);
        docker(...compose, 'start', 'transcoder');
      }
    }
  } finally {
    releasePage();
    await page.unrouteAll({ behavior: 'wait' });
    const cleanup = JSON.parse(docker(...compose, 'exec', '-T', 'app', 'php', 'docker/local/admin-review-fixture.php', 'cleanup', suffix)) as { remaining: number };
    expect(cleanup.remaining).toBe(0);
  }
});
