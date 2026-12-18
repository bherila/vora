import { defineConfig, devices } from '@playwright/test';

if (process.env.LOCAL_STAGING_ACCEPTANCE !== '1' || process.env.ALLOW_DISPOSABLE_ACCOUNT_PURGE !== '1') {
  throw new Error('Set LOCAL_STAGING_ACCEPTANCE=1 and ALLOW_DISPOSABLE_ACCOUNT_PURGE=1 only for the disposable Docker staging stack.');
}
// The app is served over HTTPS (docker/local/Caddyfile) and Mailpit over HTTP.
const appUrl = process.env.STAGING_APP_URL ?? 'https://127.0.0.1:18080';
for (const [address, protocol] of [[appUrl, 'https:'], [process.env.STAGING_MAIL_URL ?? 'http://127.0.0.1:18025', 'http:']]) {
  const url = new URL(address);
  if (url.protocol !== protocol || !['127.0.0.1', 'localhost', '[::1]'].includes(url.hostname) || url.username || url.password) {
    throw new Error('Staging acceptance refuses non-loopback or authenticated service URLs.');
  }
}

// Local runs and Event runs keep normal discovery. The two Vora jobs
// partition the same suite by file so new specs run by default.
const moderation = '**/admin-review.spec.ts';
const suite = process.env.STAGING_SUITE;
export default defineConfig({
  testDir: '.',
  testMatch: suite === 'moderation' ? moderation : '*.spec.ts',
  testIgnore: suite === 'gallery' ? [moderation] : [],
  workers: 1, retries: 0, timeout: 360_000,
  outputDir: './artifacts/results',
  metadata: {
    profile: process.env.LOCAL_STAGING_APP_PROFILE ?? 'vora',
    mailUrl: process.env.STAGING_MAIL_URL ?? 'http://127.0.0.1:18025',
    encryptedHls: !!process.env.LOCAL_STAGING_HLS_KEKS,
    expectMultipartVideo: process.env.LOCAL_STAGING_MULTIPART_THRESHOLD_BYTES === '1024',
    transcoderImage: process.env.STAGING_TRANSCODER_IMAGE ?? '',
  },
  globalSetup: './generate-fixtures.mjs',
  reporter: [['list'], ['html', { outputFolder: './artifacts/report', open: 'never' }]],
  use: {
    ...devices['Desktop Chrome'], baseURL: appUrl,
    actionTimeout: 20_000, trace: 'retain-on-failure', screenshot: 'only-on-failure',
  },
});
