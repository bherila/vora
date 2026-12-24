// The files the synthetic guests send: generated pictures and one short
// generated clip, made unique per guest. Nothing in them is a real photo.
import { execFile } from 'node:child_process';
import { createHash, randomBytes } from 'node:crypto';
import { readFile, writeFile } from 'node:fs/promises';
import { join } from 'node:path';
import { promisify } from 'node:util';

import { fixtureName, syntheticJpeg } from '../upload-benchmark/syntheticJpeg.ts';
import { RehearsalError } from './rehearsal.ts';

const run = promisify(execFile);
const THUMBNAIL_BYTES = 33_000;
// Three generated pictures per upload (original, display copy, thumbnail), so
// every index of the run is used once.
const PICTURES = 3;

export class Files {
  constructor(directory, seed, photoBytes) {
    this.directory = directory;
    this.seed = seed;
    this.photoBytes = photoBytes;
    this.next = 0;
    this.clip = null;
  }

  async #write(name, bytes) {
    const path = join(this.directory, name);
    await writeFile(path, bytes);
    return { path, size: bytes.length, sha256: createHash('sha256').update(bytes).digest('hex') };
  }

  async photo() {
    const index = this.next++;
    // Sizes differ, so wrong quota arithmetic cannot cancel out.
    const size = this.photoBytes + (index % 97) * 101;
    const make = (offset, bytes) => Buffer.from(syntheticJpeg(this.seed, index * PICTURES + offset, bytes));
    return {
      type: 'photo', filename: fixtureName(index), contentType: 'image/jpeg',
      original: await this.#write(`${index}.jpg`, make(0, size)),
      display: await this.#write(`${index}-display.jpg`, make(1, Math.max(40_000, Math.min(Math.round(size / 2), 500_000)))),
      thumbnail: await this.#write(`${index}-thumbnail.jpg`, make(2, THUMBNAIL_BYTES)),
      // 32 random bytes, as unrelated photos have: guests' files must not group as versions of each other.
      perceptualHash: randomBytes(32).toString('base64'),
    };
  }

  async video() {
    if (this.clip === null) {
      const path = join(this.directory, 'clip.mp4');
      try {
        await run('ffmpeg', ['-hide_banner', '-loglevel', 'error', '-y', '-f', 'lavfi', '-i', 'testsrc2=size=320x180:rate=15',
          '-f', 'lavfi', '-i', 'sine=frequency=440:sample_rate=48000', '-t', '4', '-c:v', 'libx264', '-threads', '1',
          '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-movflags', '+faststart', path]);
      } catch {
        throw new RehearsalError('ffmpeg could not make the short video. Install it, or pass --videos 0.');
      }
      this.clip = await readFile(path);
    }
    const index = this.next++;
    // An MP4 "free" box is padding that players skip, so each copy plays and differs.
    const padding = randomBytes(64);
    const header = Buffer.alloc(8);
    header.writeUInt32BE(header.length + padding.length, 0);
    header.write('free', 4, 'latin1');
    return {
      type: 'video', filename: `clip-${index}.mp4`, contentType: 'video/mp4',
      original: await this.#write(`${index}.mp4`, Buffer.concat([this.clip, header, padding])),
      display: null,
      thumbnail: await this.#write(`${index}-thumbnail.jpg`, Buffer.from(syntheticJpeg(this.seed, index * PICTURES + 2, THUMBNAIL_BYTES))),
      perceptualHash: null,
    };
  }
}
