import { baseJpeg, fixtureName, MIN_FIXTURE_BYTES, paddingSegments, syntheticJpeg } from '../../scripts/upload-benchmark/syntheticJpeg';

interface Segment {
  marker: number;
  length: number;
}

/** Walk the marker segments up to the scan; the scan must run to EOI at the very end. */
function segments(bytes: Uint8Array): Segment[] {
  expect([bytes[0], bytes[1]]).toEqual([0xff, 0xd8]);
  expect([bytes[bytes.length - 2], bytes[bytes.length - 1]]).toEqual([0xff, 0xd9]);
  const found: Segment[] = [];
  let at = 2;
  for (;;) {
    expect(bytes[at]).toBe(0xff);
    const marker = bytes[at + 1]!;
    const length = (bytes[at + 2]! << 8) | bytes[at + 3]!;
    found.push({ marker, length });
    at += 2 + length;
    if (marker === 0xda) break;
  }
  // Entropy-coded data: any 0xFF is stuffed (0xFF00) until the final EOI.
  for (; at < bytes.length - 2; at++) if (bytes[at] === 0xff) expect(bytes[++at]).toBe(0x00);
  expect(at).toBe(bytes.length - 2);
  return found;
}

const text = (bytes: Uint8Array): string => Array.from(bytes, (byte) => String.fromCharCode(byte)).join('');
const differs = (a: Uint8Array, b: Uint8Array): boolean => a.length !== b.length || a.some((byte, index) => byte !== b[index]);

describe('syntheticJpeg', () => {
  it('fits the worst-case picture under the minimum size', () => {
    for (let seed = 0; seed < 200; seed++) expect(baseJpeg(seed).length).toBeLessThan(MIN_FIXTURE_BYTES / 2);
  });

  it('is a baseline JPEG of exactly the requested size, padded only with comments', () => {
    for (const size of [MIN_FIXTURE_BYTES, 65_537 + 2_600, 65_537 + 2_603, 131_074 + 2_502, 1_666_667]) {
      const file = syntheticJpeg(510, 3, size);
      expect(file.length).toBe(size);
      const found = segments(file);
      expect(found.map((segment) => segment.marker).filter((marker) => marker !== 0xfe)).toEqual([0xe0, 0xdb, 0xc0, 0xc4, 0xc4, 0xda]);
      const comments = found.filter((segment) => segment.marker === 0xfe);
      expect(comments.length).toBeGreaterThan(0);
      for (const comment of comments) expect(comment.length).toBeLessThanOrEqual(65_535);
    }
  });

  it('declares 640×480 grayscale in its frame header', () => {
    const base = baseJpeg(1);
    const sof = base.findIndex((byte, index) => byte === 0xff && base[index + 1] === 0xc0);
    expect([...base.subarray(sof + 4, sof + 12)]).toEqual([8, 0x01, 0xe0, 0x02, 0x80, 1, 1, 0x11]);
  });

  it('is reproducible from the seed and different for every index and seed', () => {
    expect(differs(syntheticJpeg(510, 0, 50_000), syntheticJpeg(510, 0, 50_000))).toBe(false);
    const files = Array.from({ length: 20 }, (_, index) => syntheticJpeg(510, index, 50_000));
    const keys = new Set(files.map((file) => text(file.subarray(0, 4_096))));
    expect(keys.size).toBe(20);
    expect(differs(syntheticJpeg(510, 0, 50_000), syntheticJpeg(511, 0, 50_000))).toBe(true);
    // The pictures differ too, not just the padding.
    const pictures = new Set(Array.from({ length: 20 }, (_, index) => text(baseJpeg(index))));
    expect(pictures.size).toBe(20);
  });

  it('marks itself as synthetic and carries nothing else readable', () => {
    const content = text(syntheticJpeg(510, 41, 40_000));
    expect(content).toContain('vora synthetic upload fixture 000001fe-00000029');
    expect(content).not.toMatch(/Exif|GPS|XMP/);
  });

  it('refuses sizes too small for the picture', () => {
    expect(() => syntheticJpeg(1, 0, MIN_FIXTURE_BYTES - 1)).toThrow(RangeError);
    expect(() => syntheticJpeg(1, 0, 40_000.5)).toThrow(RangeError);
  });

  it('splits padding without ever leaving a segment too short', () => {
    for (const padding of [4, 5, 65_537, 65_538, 65_540, 65_541, 131_074, 131_077, 1_000_000]) {
      const sizes = paddingSegments(padding);
      expect(sizes.reduce((total, size) => total + size + 4, 0)).toBe(padding);
      for (const size of sizes) {
        expect(size).toBeGreaterThanOrEqual(0);
        expect(size).toBeLessThanOrEqual(65_533);
      }
    }
    expect(() => paddingSegments(3)).toThrow(RangeError);
  });

  it('names files by index only', () => {
    expect(fixtureName(0)).toBe('fixture-0001.jpg');
    expect(fixtureName(599)).toBe('fixture-0600.jpg');
  });
});
