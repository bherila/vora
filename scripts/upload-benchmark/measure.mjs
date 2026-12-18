#!/usr/bin/env node
// Container-side synthetic measurement for #510. Opt-in; never part of CI.
// See docs/media/upload-benchmark.md.
//
//   node scripts/upload-benchmark/measure.mjs
//   node scripts/upload-benchmark/measure.mjs --runs 3 --rate 20 --budgets off,25,50,100 --points 0.1,0.5,0.9
//   node scripts/upload-benchmark/measure.mjs --runs 1 --rate 2.5 --budgets 100 --points 0.1 --skip-full
//
// Drives the real UploadQueue, QueueWriter and LocalCopies code against
// IndexedDB in the Playwright Chromium already installed with the repo's
// dependencies (it never installs a browser). Files are synthetic JPEGs
// written to a temporary directory and chosen through a real file input, so
// they are disk-backed like a picker's. Uploads are simulated: each file is
// hashed, then held for as long as it would take on a --rate MB/s link
// shared by two files at a time. No network, no server, no real photos.
// Everything it writes goes to a temporary directory that is deleted at the
// end. These are not phone results.
import { randomUUID } from 'node:crypto';
import { mkdir, mkdtemp, readFile, rm, writeFile } from 'node:fs/promises';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';

import { chromium } from '@playwright/test';
import { build } from 'vite';

import { fixtureName, syntheticJpeg } from './syntheticJpeg.ts';

const REPOSITORY = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const MB = 1_000_000;
const OWNER = 7;

const { values } = parseArgs({
  options: {
    runs: { type: 'string', default: '3' },
    files: { type: 'string', default: '600' },
    bytes: { type: 'string', default: '1666667' },
    rate: { type: 'string', default: '20' },
    budgets: { type: 'string', default: 'off,25,50,100' },
    points: { type: 'string', default: '0.1,0.5,0.9' },
    json: { type: 'string' },
    'skip-full': { type: 'boolean', default: false },
  },
  strict: true,
});

const runs = Number(values.runs);
const fileCount = Number(values.files);
const fileBytes = Number(values.bytes);
const bytesPerSecond = Number(values.rate) * MB;
const budgets = values.budgets.split(',').map((value) => (value === 'off' ? null : Number(value)));
const points = values.points === 'none' ? [] : values.points.split(',').map(Number);
for (const budget of budgets) if (budget !== null && ![25, 50, 100].includes(budget)) throw new Error('Budgets are off, 25, 50 or 100.');
if (!(runs >= 1 && fileCount >= 1 && fileBytes >= 32_768 && bytesPerSecond > 0) || points.some((point) => !(point > 0 && point < 1))) {
  throw new Error('Check --runs, --files, --bytes, --rate and --points.');
}

if (values.json) {
  const inside = relative(REPOSITORY, resolve(values.json));
  if (!inside.startsWith('..') && !inside.startsWith(sep)) throw new Error('--json must be outside the repository.');
}

const work = await mkdtemp(join(tmpdir(), 'vora-upload-measure-'));
const log = (line) => process.stderr.write(`${line}\n`);

async function bundle() {
  const outDir = join(work, 'bundle');
  await build({
    configFile: false,
    root: REPOSITORY,
    logLevel: 'warn',
    resolve: { alias: { '@': join(REPOSITORY, 'resources/js') } },
    build: {
      outDir,
      emptyOutDir: true,
      minify: false,
      lib: { entry: join(REPOSITORY, 'tests-ts/upload-benchmark/page.ts'), formats: ['iife'], name: 'voraBenchPage', fileName: () => 'bench.js' },
    },
  });
  return readFile(join(outDir, 'bench.js'));
}

async function fixtures() {
  const dir = join(work, 'fixtures');
  await mkdir(dir);
  const paths = [];
  for (let index = 0; index < fileCount; index++) {
    const path = join(dir, fixtureName(index));
    await writeFile(path, syntheticJpeg(510, index, fileBytes));
    paths.push(path);
  }
  return paths;
}

function serve(script) {
  const page = '<!doctype html><meta charset="utf-8"><title>upload benchmark</title><input type="file" multiple id="files"><script src="/bench.js"></script>';
  const server = createServer((request, response) => {
    if (request.url === '/bench.js') {
      response.writeHead(200, { 'content-type': 'text/javascript' });
      response.end(script);
    } else {
      response.writeHead(200, { 'content-type': 'text/html' });
      response.end(page);
    }
  });
  return new Promise((resolveServer) => server.listen(0, '127.0.0.1', () => resolveServer(server)));
}

async function withBrowser(profile, run) {
  const context = await chromium.launchPersistentContext(profile);
  try {
    const page = context.pages()[0] ?? await context.newPage();
    return await run(page, context);
  } finally {
    await context.close().catch(() => undefined);
  }
}

/** One run: choose the files, upload until done or interrupted, then measure. */
async function measure(origin, paths, budgetMiB, point) {
  const profile = join(work, `profile-${randomUUID()}`);
  const config = { owner: OWNER, batch: randomUUID(), budgetMiB, bytesPerSecond, stopAfter: point === null ? null : Math.round(point * fileCount) };
  try {
    const report = await withBrowser(profile, async (page) => {
      await page.goto(origin);
      await page.evaluate((armed) => window.voraBench.arm(armed), config);
      await page.setInputFiles('#files', paths, { timeout: 0 });
      const run = await page.evaluate(() => window.voraBench.result());
      if (point !== null) return { run };
      // Submit: the batch's local copies go. Usage can take a moment to fall.
      let cleanup = await page.evaluate((armed) => window.voraBench.cleanup(armed), config);
      for (let wait = 0; wait < 20 && cleanup.usage !== null && run.usageBefore !== null && cleanup.usage - run.usageBefore > MB; wait++) {
        await page.waitForTimeout(250);
        cleanup = await page.evaluate((armed) => window.voraBench.cleanup(armed), config);
      }
      return { run, cleanup };
    });
    if (point === null) return report;
    // The page is gone mid-batch: the browser closes and opens again.
    const recovery = await withBrowser(profile, async (page) => {
      await page.goto(origin);
      return page.evaluate((input) => window.voraBench.recover(input), { ...config, sizes: paths.map(() => fileBytes), confirmed: report.run.confirmed });
    });
    return { ...report, recovery };
  } finally {
    await rm(profile, { recursive: true, force: true });
  }
}

function summary(numbers, digits = 1) {
  const sorted = numbers.filter((number) => number !== null && Number.isFinite(number)).sort((a, b) => a - b);
  if (sorted.length === 0) return 'n/a';
  const median = sorted.length % 2 ? sorted[(sorted.length - 1) / 2] : (sorted[sorted.length / 2 - 1] + sorted[sorted.length / 2]) / 2;
  const fmt = (number) => number.toFixed(digits);
  return sorted.length === 1 || sorted[0] === sorted[sorted.length - 1] ? fmt(median) : `${fmt(median)} (${fmt(sorted[0])}–${fmt(sorted[sorted.length - 1])})`;
}

const label = (budget) => (budget === null ? 'off' : `${budget} MiB`);

try {
  log(`Working in ${work}`);
  const script = await bundle();
  const paths = await fixtures();
  const server = await serve(script);
  const origin = `http://127.0.0.1:${server.address().port}/`;
  const probe = await chromium.launch();
  const browserVersion = probe.version();
  await probe.close();
  const results = [];
  for (let rep = 1; rep <= runs; rep++) {
    for (const budget of budgets) {
      for (const point of values['skip-full'] ? points : [null, ...points]) {
        const started = Date.now();
        const result = await measure(origin, paths, budget, point);
        results.push({ rep, budget, point, ...result });
        log(`run ${rep} ${label(budget)} ${point === null ? 'full' : `stop at ${point * 100}%`}: ${((Date.now() - started) / 1000).toFixed(0)} s`);
      }
    }
  }
  server.close();

  const lines = [];
  lines.push(`Headless Chromium ${browserVersion} on Linux, ${fileCount} synthetic files of ${fileBytes} bytes, simulated upload link ${values.rate} MB/s shared by 2 files, ${runs} runs. No network. Not phone results.`);
  lines.push('Median (min–max) across runs.');
  lines.push('');
  if (!values['skip-full']) {
    lines.push('| Budget | Attempted writes (MB) | Peak kept (MB) | Peak staged, counter (MB) | Peak usage rise (MB) | Usage after cleanup (MB) | First upload starts (ms) | First file kept (ms) | Last file kept (ms) | Frame stalls > 50 ms | Longest frame (ms) | Timer late, max (ms) | All uploaded (s) |');
    lines.push('| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |');
    for (const budget of budgets) {
      const full = results.filter((result) => result.budget === budget && result.point === null);
      const pick = (map) => full.map(map);
      lines.push(`| ${label(budget)} | ${summary(pick((r) => (r.run.stats?.attemptedBytes ?? 0) / MB))} | ${summary(pick((r) => r.run.peakKeptBytes / MB))} | ${summary(pick((r) => (r.run.stats?.peakStagedBytes ?? 0) / MB))}`
        + ` | ${summary(pick((r) => (r.run.peakUsage ?? NaN) / MB - (r.run.usageBefore ?? NaN) / MB))} | ${summary(pick((r) => (r.cleanup.usage ?? NaN) / MB - (r.run.usageBefore ?? NaN) / MB))}`
        + ` | ${summary(pick((r) => r.run.firstUploadStartMs), 0)} | ${summary(pick((r) => r.run.firstStoredMs), 0)} | ${summary(pick((r) => r.run.lastStoredMs), 0)}`
        + ` | ${summary(pick((r) => r.run.frames.stalls), 0)} | ${summary(pick((r) => r.run.frames.longestMs), 0)} | ${summary(pick((r) => r.run.timerLateMs.max), 0)} | ${summary(pick((r) => r.run.elapsedMs / 1000))} |`);
    }
    lines.push('');
  }
  if (points.length > 0) {
    lines.push('| Budget | Interrupted at | Unconfirmed files | Kept when interrupted | Recoverable without picker | Reselect | Reselected bytes (MB) | Reopen check (ms) |');
    lines.push('| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: |');
    for (const budget of budgets) {
      for (const point of points) {
        const cut = results.filter((result) => result.budget === budget && result.point === point);
        const pick = (map) => cut.map(map);
        lines.push(`| ${label(budget)} | ${point * 100}% | ${summary(pick((r) => fileCount - r.run.confirmed.length), 0)} | ${summary(pick((r) => r.run.keptAtEnd.files), 0)}`
          + ` | ${summary(pick((r) => r.recovery.recoverable), 0)} | ${summary(pick((r) => r.recovery.reselect), 0)} | ${summary(pick((r) => r.recovery.reselectBytes / MB))} | ${summary(pick((r) => r.recovery.restoreMs), 0)} |`);
      }
    }
  }
  process.stdout.write(`${lines.join('\n')}\n`);
  if (values.json) {
    // Counters and timings only: no file names or bytes.
    const plain = results.map(({ run, ...rest }) => ({ ...rest, run: { ...run, items: undefined, confirmed: run.confirmed.length } }));
    await writeFile(resolve(values.json), JSON.stringify({ browserVersion, fileCount, fileBytes, rate: values.rate, results: plain }, null, 2));
  }
} finally {
  await rm(work, { recursive: true, force: true });
}
