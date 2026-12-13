import { DISPLAY_MAX_BYTES, generatePhotoDerivatives, generatePhotoDisplay, needsDisplayCopy } from './imageProcessing';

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
