import { DISPLAY_MAX_BYTES, generatePhotoDerivatives, generatePhotoDisplay, isAnimatedImage, needsDisplayCopy } from './imageProcessing';

jest.mock('blockhash-core', () => ({ bmvbhash: () => '0'.repeat(64) }));

interface Drawn { width: number; height: number; fills: number }
const canvases: Drawn[] = [];
let encodedBytes = 100;

class FakeOffscreenCanvas {
  readonly drawn: Drawn;
  constructor(readonly width: number, readonly height: number) {
    this.drawn = { width, height, fills: 0 };
    canvases.push(this.drawn);
  }
  getContext(): unknown {
    const drawn = this.drawn;
    return {
      set fillStyle(_value: string) { /* recorded through fillRect */ },
      fillRect: () => { drawn.fills += 1; },
      drawImage: () => {}, translate: () => {}, scale: () => {}, rotate: () => {},
      getImageData: () => ({ data: new Uint8ClampedArray(4), width: 1, height: 1 }),
    };
  }
  async convertToBlob({ type }: { type: string }): Promise<Blob> {
    return new Blob([new Uint8Array(encodedBytes)], { type });
  }
}

function bitmap(width: number, height: number): ImageBitmap {
  return { width, height, close: jest.fn() } as unknown as ImageBitmap;
}

beforeEach(() => {
  canvases.length = 0;
  encodedBytes = 100;
  Object.assign(globalThis, { OffscreenCanvas: FakeOffscreenCanvas });
});

test('only photos larger than viewers need, and never a GIF, get a display copy', () => {
  expect(needsDisplayCopy(2048, 1536, 900_000, 'image/jpeg')).toBe(false);
  expect(needsDisplayCopy(2049, 1536, 900_000, 'image/jpeg')).toBe(true);
  expect(needsDisplayCopy(1536, 2049, 900_000, 'image/png')).toBe(true);
  expect(needsDisplayCopy(1200, 900, 1024 * 1024, 'image/jpeg')).toBe(true);
  expect(needsDisplayCopy(4000, 3000, 9_000_000, 'image/GIF')).toBe(false);
  expect(needsDisplayCopy(4000, 3000, 9_000_000, 'image/webp', true)).toBe(false);
  expect(needsDisplayCopy(4000, 3000, 9_000_000, 'image/avif', true)).toBe(false);
  expect(needsDisplayCopy(4000, 3000, 9_000_000, 'image/webp')).toBe(true);
});

/** A file of these bytes; jsdom's Blob cannot read itself back. */
function header(bytes: Uint8Array<ArrayBuffer>, name: string, type: string): File {
  const file = new File([bytes], name, { type });
  Object.defineProperty(file, 'slice', { configurable: true, value: (start = 0, end = bytes.length) => ({ arrayBuffer: () => Promise.resolve(bytes.slice(start, end).buffer) }) });
  return file;
}

function ascii(text: string): number[] {
  return Array.from(text, (character) => character.charCodeAt(0));
}

function le32(value: number): number[] {
  return [value & 0xff, (value >> 8) & 0xff, (value >> 16) & 0xff, (value >> 24) & 0xff];
}

/** RIFF/WEBP with the given chunks, each [fourcc, payload]. */
function webp(...chunks: [string, number[]][]): File {
  const body = chunks.flatMap(([kind, data]) => [...ascii(kind), ...le32(data.length), ...data, ...(data.length % 2 ? [0] : [])]);
  return header(new Uint8Array([...ascii('RIFF'), ...le32(4 + body.length), ...ascii('WEBP'), ...body]), 'x.webp', 'image/webp');
}

function avif(major: string, ...compatible: string[]): File {
  const size = 16 + 4 * compatible.length;
  const box = [0, 0, 0, size, ...ascii('ftyp'), ...ascii(major), 0, 0, 0, 0, ...compatible.flatMap(ascii)];
  return header(new Uint8Array([...box, 0, 0, 0, 8, ...ascii('meta')]), 'x.avif', 'image/avif');
}

test('an animated WebP or an AVIF sequence is recognised from its header', async () => {
  // VP8X flags byte 0x02 is the animation flag (0x10 alone is alpha).
  expect(await isAnimatedImage(webp(['VP8X', [0x02, 0, 0, 0, 0, 0, 0, 0, 0, 0]]))).toBe(true);
  expect(await isAnimatedImage(webp(['VP8X', [0x10, 0, 0, 0, 0, 0, 0, 0, 0, 0]]))).toBe(false);
  expect(await isAnimatedImage(webp(['VP8 ', [1, 2, 3]], ['ANIM', [0, 0, 0, 0, 0, 0]]))).toBe(true);
  expect(await isAnimatedImage(webp(['VP8L', [1, 2, 3, 4, 5]]))).toBe(false);
  expect(await isAnimatedImage(avif('avis', 'avif', 'msf1'))).toBe(true);
  expect(await isAnimatedImage(avif('avif', 'mif1', 'avis'))).toBe(true);
  expect(await isAnimatedImage(avif('avif', 'mif1', 'miaf'))).toBe(false);
});

test('other types and unreadable headers count as still images', async () => {
  const riff = new Uint8Array([...ascii('RIFF'), ...le32(14), ...ascii('WEBP'), ...ascii('ANIM'), ...le32(0)]);
  expect(await isAnimatedImage(header(riff, 'x.gif', 'image/gif'))).toBe(false);
  expect(await isAnimatedImage(header(riff, 'x.jpg', 'image/jpeg'))).toBe(false);
  expect(await isAnimatedImage(header(new Uint8Array([1, 2, 3]), 'x.webp', 'image/webp'))).toBe(false);
  expect(await isAnimatedImage(header(riff, 'x.avif', 'image/avif'))).toBe(false);
  expect(await isAnimatedImage(new File(['x'], 'x.webp', { type: 'image/webp' }))).toBe(false);
});

test('a large animated WebP keeps its animation: a thumbnail but no still display copy', async () => {
  Object.assign(globalThis, { createImageBitmap: jest.fn().mockResolvedValue(bitmap(4000, 3000)) });
  const animated = await generatePhotoDerivatives(webp(['VP8X', [0x02, 0, 0, 0, 0, 0, 0, 0, 0, 0]]));
  expect(animated.display).toBeNull();
  expect(animated.thumbnail).toBeInstanceOf(Blob);
  const still = await generatePhotoDerivatives(webp(['VP8X', [0x00, 0, 0, 0, 0, 0, 0, 0, 0, 0]]));
  expect(still.display).toBeInstanceOf(Blob);
});

test('a large photo gets a 2048px display copy on white beside its 480px thumbnail', async () => {
  Object.assign(globalThis, { createImageBitmap: jest.fn().mockResolvedValue(bitmap(4000, 3000)) });
  const result = await generatePhotoDerivatives(new File(['x'], 'big.png', { type: 'image/png' }));
  expect(result.display).toBeInstanceOf(Blob);
  expect(result.display?.type).toBe('image/jpeg');
  const finals = canvases.filter((canvas) => [2048, 480].includes(canvas.width));
  expect(finals.find((canvas) => canvas.width === 2048)).toEqual({ width: 2048, height: 1536, fills: 1 });
  expect(finals.find((canvas) => canvas.width === 480)).toEqual({ width: 480, height: 360, fills: 0 });
  expect([result.width, result.height]).toEqual([4000, 3000]);
});

test('a small photo, a caller that has its own display copy, and an oversized copy get none', async () => {
  Object.assign(globalThis, { createImageBitmap: jest.fn().mockResolvedValue(bitmap(1600, 1200)) });
  expect((await generatePhotoDerivatives(new File(['x'], 'small.jpg', { type: 'image/jpeg' }))).display).toBeNull();

  Object.assign(globalThis, { createImageBitmap: jest.fn().mockResolvedValue(bitmap(4000, 3000)) });
  expect((await generatePhotoDerivatives(new File(['x'], 'preview.jpg', { type: 'image/jpeg' }), { display: false })).display).toBeNull();
  expect(canvases.some((canvas) => canvas.width === 2048)).toBe(false);

  encodedBytes = DISPLAY_MAX_BYTES + 1;
  expect((await generatePhotoDerivatives(new File(['x'], 'noisy.jpg', { type: 'image/jpeg' }))).display).toBeNull();
});

test('the rebuild tool builds the same display copy', async () => {
  const source = bitmap(3000, 6000);
  Object.assign(globalThis, { createImageBitmap: jest.fn().mockResolvedValue(source) });
  const display = await generatePhotoDisplay(new Blob(['x'], { type: 'image/jpeg' }));
  expect(display.type).toBe('image/jpeg');
  expect(canvases.at(-1)).toEqual({ width: 1024, height: 2048, fills: 1 });
  expect(source.close).toHaveBeenCalled();
});
