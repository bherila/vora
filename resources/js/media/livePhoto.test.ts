import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import { TextDecoder as NodeTextDecoder, TextEncoder as NodeTextEncoder } from 'node:util';

import {
type LiveClipInfo,
  pairLivePhotos, parseAppleMakerNoteContentId, parseQuickTime, readClipInfo, readStillContentId, } from '@/media/livePhoto';

// jsdom lacks these; every browser that uploads here has them.
beforeAll(() => {
  Object.assign(globalThis, { TextEncoder: globalThis.TextEncoder ?? NodeTextEncoder, TextDecoder: globalThis.TextDecoder ?? NodeTextDecoder });
  if (typeof Blob.prototype.arrayBuffer === 'function') return;
  Object.defineProperty(Blob.prototype, 'arrayBuffer', {
    configurable: true,
    value(this: Blob): Promise<ArrayBuffer> {
      return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => resolve(reader.result as ArrayBuffer);
        reader.onerror = () => reject(reader.error);
        reader.readAsArrayBuffer(this);
      });
    },
  });
});

const ID = '0A1B2C3D-1111-2222-3333-444455556666';
const OTHER = 'FFFFFFFF-1111-2222-3333-444455556666';

function bytes(...parts: (number[] | Uint8Array | string)[]): Uint8Array {
  const chunks = parts.map((part) => typeof part === 'string' ? new TextEncoder().encode(part) : Uint8Array.from(part));
  const out = new Uint8Array(chunks.reduce((sum, chunk) => sum + chunk.length, 0));
  let at = 0;
  for (const chunk of chunks) { out.set(chunk, at); at += chunk.length; }
  return out;
}
const u16 = (value: number): number[] => [value >> 8 & 0xff, value & 0xff];
const u32 = (value: number): number[] => [value >>> 24 & 0xff, value >> 16 & 0xff, value >> 8 & 0xff, value & 0xff];

/** Apple MakerNote: header, version, byte order, an IFD; offsets from the note start. */
function makerNote(contentId: string, extraEntryFirst = true): Uint8Array {
  const value = contentId + '\0';
  const entries = extraEntryFirst ? 2 : 1;
  const valueOffset = 16 + entries * 12 + 4;
  const extra = [...u16(0x0001), ...u16(9), ...u32(1), ...u32(14)];
  const id = [...u16(0x0011), ...u16(2), ...u32(value.length), ...u32(valueOffset)];
  return bytes('Apple iOS\0', u16(1), 'MM', u16(entries), extraEntryFirst ? extra : [], id, u32(0), value);
}

/** A minimal big-endian JPEG whose Exif IFD carries a MakerNote (0x927C). */
function jpegWithMakerNote(note: Uint8Array): Uint8Array {
  const exifIfdOffset = 8 + 2 + 12 + 4;
  const noteOffset = exifIfdOffset + 2 + 12 + 4;
  const tiff = bytes(
    'MM', u16(42), u32(8),
    u16(1), u16(0x8769), u16(4), u32(1), u32(exifIfdOffset), u32(0),
    u16(1), u16(0x927c), u16(7), u32(note.length), u32(noteOffset), u32(0),
    note,
  );
  const app1 = bytes('Exif\0\0', tiff);
  return bytes([0xff, 0xd8, 0xff, 0xe1], u16(app1.length + 2), app1, [0xff, 0xd9]);
}

function box(type: string, ...content: Uint8Array[]): Uint8Array {
  const body = bytes(...content);
  return bytes(u32(body.length + 8), type, body);
}

/** moov with an mvhd duration and a keys/ilst content identifier, iPhone layout by default. */
function quickTime(contentId: string | null, seconds: number, layout: 'iphone' | 'udta' = 'iphone'): ArrayBuffer {
  const mvhd = box('mvhd', bytes([0, 0, 0, 0], u32(0), u32(0), u32(600), u32(Math.round(seconds * 600)), new Uint8Array(80)));
  const children = [mvhd];
  if (contentId !== null) {
    const key = (name: string): Uint8Array => bytes(u32(name.length + 8), 'mdta', name);
    const keys = box('keys', bytes(u32(0), u32(2)), key('com.apple.quicktime.make'), key('com.apple.quicktime.content.identifier'));
    const item = (index: number, text: string): Uint8Array => bytes(u32(8 + 16 + text.length), u32(index), box('data', bytes(u32(1), u32(0), text)));
    const ilst = box('ilst', item(1, 'Apple'), item(2, contentId));
    const meta = box('meta', box('hdlr', new Uint8Array(25)), keys, ilst);
    children.push(layout === 'iphone' ? meta : box('udta', meta));
  }
  const file = bytes(box('ftyp', bytes('qt  ', u32(0))), box('mdat', new Uint8Array(32)), box('moov', ...children));
  return file.buffer.slice(file.byteOffset, file.byteOffset + file.byteLength) as ArrayBuffer;
}

const file = (name: string, content: Uint8Array | ArrayBuffer = new Uint8Array(4), type = ''): File => new File([content as BlobPart], name, { type });

describe('Live Photo metadata', () => {
  it('reads the content identifier from Apple\'s MakerNote', () => {
    expect(parseAppleMakerNoteContentId(makerNote(ID.toLowerCase()))).toBe(ID);
    expect(parseAppleMakerNoteContentId(makerNote(ID, false))).toBe(ID);
    expect(parseAppleMakerNoteContentId(bytes('Canon', new Uint8Array(20)))).toBeNull();
    expect(parseAppleMakerNoteContentId(makerNote('not-a-uuid'))).toBeNull();
    expect(parseAppleMakerNoteContentId(makerNote(ID).subarray(0, 40))).toBeNull();
  });

  it('reads the still\'s identifier through exifr from a JPEG', async () => {
    await expect(readStillContentId(file('IMG_0001.JPG', jpegWithMakerNote(makerNote(ID)), 'image/jpeg'))).resolves.toBe(ID);
    await expect(readStillContentId(file('IMG_0001.JPG', new Uint8Array([0xff, 0xd8, 0xff, 0xd9])))).resolves.toBeNull();
    await expect(readStillContentId(file('notes.txt', jpegWithMakerNote(makerNote(ID))))).resolves.toBeNull();
  });

  // Synthetic gradient encoded by libheif with the Apple MakerNote ID above.
  // Its iloc stores the Exif position as a base offset and a zero extent offset.
  it('uses HEIC identifiers ahead of file names for libheif exports', async () => {
    const heic = readFileSync(join(__dirname, '../../../tests/Fixtures/media/libheif-live-still.heic'));
    const photo = file('renamed.heic', heic, 'image/heic');
    const matching = file('original.mov', quickTime(ID, 2), 'video/quicktime');
    const conflicting = file('renamed.mov', quickTime(OTHER, 2), 'video/quicktime');

    await expect(readStillContentId(photo)).resolves.toBe(ID);
    const { pairs, rest } = await pairLivePhotos([photo, conflicting, matching]);
    expect(pairs).toHaveLength(1);
    expect(pairs[0]?.clip).toBe(matching);
    expect(rest).toEqual([conflicting]);
    await expect(readStillContentId(file('partial.heif', heic.subarray(0, -1)))).resolves.toBeNull();
  });

  it('reads file-relative Exif after the item-relative grid in a tiled HEIF', async () => {
    // Two by two synthetic gradient tiles. Version 1 adds a construction method per item.
    const grid = readFileSync(join(__dirname, '../../../tests/Fixtures/media/libheif-live-grid.heif'));
    await expect(readStillContentId(file('grid.heif', grid, 'image/heif'))).resolves.toBe(ID);

    // Exif is the sixth item. An idat-relative offset must not be treated as a file position.
    const exif = grid.indexOf('iloc') + 4 + 8 + 5 * 20;
    grid.writeUInt16BE(1, exif + 2);
    await expect(readStillContentId(file('relative.heif', grid, 'image/heif'))).resolves.toBeNull();
  });

  it('adds the HEIF extent offset to the base and skips the TIFF preamble', async () => {
    const heic = readFileSync(join(__dirname, '../../../tests/Fixtures/media/libheif-live-still.heic'));
    // Split the Exif position between base and extent, then add the optional Exif prefix.
    const location = heic.indexOf('iloc') + 4 + 8 + 18;
    const start = heic.readUInt32BE(location + 4);
    heic.writeUInt32BE(start - 16, location + 4);
    heic.writeUInt32BE(16, location + 10);
    heic.writeUInt32BE(heic.readUInt32BE(location + 14) + 6, location + 14);
    const prefixed = bytes(heic.subarray(0, start), u32(6), 'Exif\0\0', heic.subarray(start + 4));
    await expect(readStillContentId(file('photo.heif', prefixed, 'image/heif'))).resolves.toBe(ID);
  });

  it('reads the clip\'s identifier and duration in both metadata layouts', () => {
    expect(parseQuickTime(quickTime(ID, 2.5))).toEqual({ contentId: ID, durationSeconds: 2.5 });
    expect(parseQuickTime(quickTime(ID, 1.5, 'udta'))).toEqual({ contentId: ID, durationSeconds: 1.5 });
    expect(parseQuickTime(quickTime(null, 30))).toEqual({ contentId: null, durationSeconds: 30 });
    expect(parseQuickTime(new ArrayBuffer(3))).toEqual({ contentId: null, durationSeconds: null });
  });

  it('reads a MOV written by ffmpeg with the QuickTime content identifier key', async () => {
    const mov = readFileSync(join(__dirname, '../../../tests/Fixtures/media/ffmpeg-live-clip.mov'));
    await expect(readClipInfo(file('IMG_0001.MOV', mov, 'video/quicktime'))).resolves.toEqual({ contentId: ID, durationSeconds: 2 });
  });

  it('reads only the moov box, after media data of any size', async () => {
    const big = new Uint8Array(new ArrayBuffer(quickTime(ID, 2).byteLength + 0));
    big.set(new Uint8Array(quickTime(ID, 2)));
    await expect(readClipInfo(file('IMG_0001.MOV', big))).resolves.toEqual({ contentId: ID, durationSeconds: 2 });
    await expect(readClipInfo(file('IMG_0001.MOV', new Uint8Array(3)))).resolves.toBeNull();
    await expect(readClipInfo(file('IMG_0001.HEIC', big))).resolves.toBeNull();
  });
});

describe('pairing a selection', () => {
  const ids = new Map<File, string | null>();
  const infos = new Map<File, LiveClipInfo | null>();
  const read = { still: async (f: File) => ids.get(f) ?? null, clip: async (f: File) => infos.get(f) ?? null };
  const still = (name: string, id: string | null) => { const f = file(name); ids.set(f, id); return f; };
  const clip = (name: string, id: string | null, seconds: number | null) => { const f = file(name); infos.set(f, { contentId: id, durationSeconds: seconds }); return f; };

  it('pairs by identifier even when the names differ, and leaves everything else alone', async () => {
    const a = still('Wedding-1.heic', ID);
    const b = clip('IMG_0042.MOV', ID, 2.1);
    const lone = clip('IMG_0050.MOV', null, 40);
    const photo = still('IMG_0060.JPG', null);
    const result = await pairLivePhotos([photo, b, lone, a], read);
    expect(result.pairs).toEqual([{ still: a, clip: b, contentId: ID, clipDurationSeconds: 2.1 }]);
    expect(result.rest).toEqual([photo, lone]);
  });

  it('falls back to the same base name only for short clips without a conflicting identifier', async () => {
    const a = still('IMG_0001.HEIC', null);
    const aClip = clip('IMG_0001.mov', ID, 2);
    const b = still('IMG_0002.JPG', ID);
    const bClip = clip('IMG_0002.MOV', OTHER, 2);
    const c = still('IMG_0003.JPG', null);
    const cLong = clip('IMG_0003.MOV', null, 12);
    const d = still('IMG_0004.JPG', null);
    const dUnknown = clip('IMG_0004.MOV', null, null);
    const result = await pairLivePhotos([a, aClip, b, bClip, c, cLong, d, dUnknown], read);
    expect(result.pairs).toEqual([{ still: a, clip: aClip, contentId: ID, clipDurationSeconds: 2 }]);
    expect(result.rest).toEqual([b, bClip, c, cLong, d, dUnknown]);
  });

  it('keeps name-based matches inside the same folder', async () => {
    const photo = still('IMG_0001.HEIC', null);
    const other = clip('IMG_0001.mov', null, 2);
    const own = clip('IMG_0001.mov', null, 2);
    const paths = new Map([[photo, 'Trip/A/IMG_0001.HEIC'], [other, 'Trip/a/IMG_0001.mov'], [own, 'Trip/A/IMG_0001.mov']]);
    const result = await pairLivePhotos([photo, other, own], read, paths);
    expect(result.rest).toEqual([other]);
    expect(result.pairs[0]?.clip).toBe(own);
  });

  it('gives each clip to one still', async () => {
    const heic = still('IMG_0001.HEIC', ID);
    const jpeg = still('IMG_0001.JPG', ID);
    const mov = clip('IMG_0001.MOV', ID, 2);
    const result = await pairLivePhotos([heic, jpeg, mov], read);
    expect(result.pairs).toHaveLength(1);
    expect(result.pairs[0]!.still).toBe(heic);
    expect(result.rest).toEqual([jpeg]);
  });

  it('skips reading when the selection cannot contain a pair', async () => {
    const spy = { still: jest.fn(read.still), clip: jest.fn(read.clip) };
    const only = [still('a.jpg', ID), still('b.jpg', null)];
    expect(await pairLivePhotos(only, spy)).toEqual({ pairs: [], rest: only });
    expect(spy.still).not.toHaveBeenCalled();
  });
});
