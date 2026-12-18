#!/usr/bin/env node
// Writes N synthetic JPEGs of an exact size into a new, disposable directory
// for the #510 upload benchmark. Opt-in; never part of CI. See
// docs/media/upload-benchmark.md.
//
//   node scripts/upload-benchmark/fixtures.mjs --count 600 --bytes 1666667
//   node scripts/upload-benchmark/fixtures.mjs --count 50 --bytes 3000000 --seed 7 --out /tmp/vora-fixtures-small
//
// The directory must not exist yet (or be empty) and must be outside this
// repository, so generated files can never be committed.
import { mkdir, mkdtemp, readdir, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, relative, resolve, sep } from 'node:path';
import { fileURLToPath } from 'node:url';
import { parseArgs } from 'node:util';

import { fixtureName, MIN_FIXTURE_BYTES, syntheticJpeg } from './syntheticJpeg.ts';

const REPOSITORY = resolve(dirname(fileURLToPath(import.meta.url)), '..', '..');
const MAX_COUNT = 5_000;
const MAX_BYTES = 200_000_000;

function fail(message) {
  console.error(`fixtures: ${message}`);
  process.exit(1);
}

function wholeNumber(value, name, min, max) {
  const number = Number(value);
  if (!Number.isInteger(number) || number < min || number > max) fail(`--${name} must be a whole number from ${min} to ${max}.`);
  return number;
}

const { values } = parseArgs({
  options: {
    count: { type: 'string', default: '600' },
    bytes: { type: 'string', default: '1666667' },
    seed: { type: 'string', default: '510' },
    out: { type: 'string' },
  },
  strict: true,
});

const count = wholeNumber(values.count, 'count', 1, MAX_COUNT);
const bytes = wholeNumber(values.bytes, 'bytes', MIN_FIXTURE_BYTES, MAX_BYTES);
const seed = wholeNumber(values.seed, 'seed', 0, 0xffff_ffff);

let out;
if (values.out) {
  out = resolve(values.out);
  const inside = relative(REPOSITORY, out);
  if (inside === '' || (!inside.startsWith('..') && !inside.startsWith(sep))) fail('--out must be outside the repository.');
  await mkdir(out, { recursive: true });
  if ((await readdir(out)).length > 0) fail(`${out} is not empty. Use a new directory.`);
} else {
  out = await mkdtemp(join(tmpdir(), 'vora-upload-fixtures-'));
}

const started = performance.now();
for (let index = 0; index < count; index++) {
  await writeFile(join(out, fixtureName(index)), syntheticJpeg(seed, index, bytes), { flag: 'wx' });
}
const seconds = ((performance.now() - started) / 1000).toFixed(1);
console.log(`Wrote ${count} synthetic JPEGs of ${bytes} bytes (${(count * bytes / 1e6).toFixed(1)} MB, seed ${seed}) in ${seconds} s to:`);
console.log(out);
console.log('Delete this directory when the run is recorded.');
