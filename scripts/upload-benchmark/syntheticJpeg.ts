/**
 * Synthetic JPEGs for the #510 upload benchmark: decodable, exactly the
 * requested size, different in pixels and bytes for every index, and
 * reproducible from a seed. No camera, person or place is in them, so they are
 * safe to put in benchmark artifacts.
 *
 * The picture is a 640×480 grayscale baseline JPEG of flat 80×80 tiles whose
 * shades come from the seed and index, so perceptual hashes differ too. Every
 * 8×8 block carries only its DC coefficient. The rest of the size is
 * pseudo-random bytes in comment (COM) segments, which decoders skip and
 * storage cannot compress.
 *
 * Plain TypeScript with no imports, so Node runs it directly (type stripping)
 * and Jest tests it.
 */

export const FIXTURE_WIDTH = 640;
export const FIXTURE_HEIGHT = 480;
const TILE = 80;
const COM_MAX_PAYLOAD = 65_533;
const SEGMENT_OVERHEAD = 4;

/** Standard luminance DC table (ITU T.81 K.3): code counts by length, then categories. */
const DC_BITS = [0, 1, 5, 1, 1, 1, 1, 1, 1, 0, 0, 0, 0, 0, 0, 0];
const DC_VALUES = [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11];
/** A one-symbol AC table: every block ends at once (EOB, code "0"). */
const AC_BITS = [1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
const AC_VALUES = [0x00];
/** DC quantizer 8 makes each quantized DC equal to the block's level-shifted mean. */
const DC_QUANT = 8;

/** mulberry32: small, fast and deterministic. Not for secrets. */
export function prng(seed: number): () => number {
  let state = seed >>> 0;
  return () => {
    state = (state + 0x6d2b79f5) >>> 0;
    let t = state;
    t = Math.imul(t ^ (t >>> 15), t | 1);
    t ^= t + Math.imul(t ^ (t >>> 7), t | 61);
    return (t ^ (t >>> 14)) >>> 0;
  };
}

/** A 32-bit seed for one file of a run. */
export function fileSeed(runSeed: number, index: number): number {
  return (Math.imul(runSeed >>> 0, 0x9e3779b1) ^ Math.imul(index + 1, 0x85ebca77)) >>> 0;
}

class BitWriter {
  private readonly bytes: number[] = [];
  private current = 0;
  private count = 0;

  write(code: number, length: number): void {
    for (let bit = length - 1; bit >= 0; bit--) {
      this.current = (this.current << 1) | ((code >>> bit) & 1);
      if (++this.count === 8) this.flushByte();
    }
  }

  private flushByte(): void {
    this.bytes.push(this.current);
    // Byte stuffing: a 0xFF in entropy-coded data is followed by 0x00.
    if (this.current === 0xff) this.bytes.push(0x00);
    this.current = 0;
    this.count = 0;
  }

  finish(): number[] {
    // Pad the last byte with 1 bits, as the standard requires.
    if (this.count > 0) this.write((1 << (8 - this.count)) - 1, 8 - this.count);
    return this.bytes;
  }
}

/** Canonical Huffman codes for a table, by symbol. */
function huffmanCodes(bits: readonly number[], values: readonly number[]): Map<number, { code: number; length: number }> {
  const codes = new Map<number, { code: number; length: number }>();
  let code = 0;
  let index = 0;
  for (let length = 1; length <= 16; length++) {
    for (let n = 0; n < bits[length - 1]!; n++) codes.set(values[index++]!, { code: code++, length });
    code <<= 1;
  }
  return codes;
}

const DC_CODES = huffmanCodes(DC_BITS, DC_VALUES);
const EOB = huffmanCodes(AC_BITS, AC_VALUES).get(0x00)!;

function segment(marker: number, body: readonly number[]): number[] {
  const length = body.length + 2;
  return [0xff, marker, length >> 8, length & 0xff, ...body];
}

/** Tile shades for one file: 48 tiles, each 16–239. */
function tileShades(seed: number): number[] {
  const next = prng(seed);
  const across = FIXTURE_WIDTH / TILE;
  const down = FIXTURE_HEIGHT / TILE;
  return Array.from({ length: across * down }, () => 16 + (next() % 224));
}

/** The decodable picture, without padding. */
export function baseJpeg(seed: number): Uint8Array {
  const shades = tileShades(seed);
  const blocksAcross = FIXTURE_WIDTH / 8;
  const blocksDown = FIXTURE_HEIGHT / 8;
  const tilesAcross = FIXTURE_WIDTH / TILE;
  const writer = new BitWriter();
  let previous = 0;
  for (let by = 0; by < blocksDown; by++) {
    for (let bx = 0; bx < blocksAcross; bx++) {
      const shade = shades[Math.floor((by * 8) / TILE) * tilesAcross + Math.floor((bx * 8) / TILE)]!;
      // An 8×8 block of one value v has DC = 8·(v − 128); quantized by 8 that is v − 128.
      const dc = Math.round((8 * (shade - 128)) / DC_QUANT);
      const diff = dc - previous;
      previous = dc;
      const magnitude = Math.abs(diff);
      const category = magnitude === 0 ? 0 : Math.floor(Math.log2(magnitude)) + 1;
      const code = DC_CODES.get(category)!;
      writer.write(code.code, code.length);
      if (category > 0) writer.write(diff > 0 ? diff : diff + (1 << category) - 1, category);
      writer.write(EOB.code, EOB.length);
    }
  }
  const quant = [0x00, DC_QUANT, ...new Array<number>(63).fill(1)];
  const bytes = [
    0xff, 0xd8,
    ...segment(0xe0, [0x4a, 0x46, 0x49, 0x46, 0x00, 0x01, 0x01, 0x00, 0x00, 0x01, 0x00, 0x01, 0x00, 0x00]),
    ...segment(0xdb, quant),
    ...segment(0xc0, [0x08, FIXTURE_HEIGHT >> 8, FIXTURE_HEIGHT & 0xff, FIXTURE_WIDTH >> 8, FIXTURE_WIDTH & 0xff, 0x01, 0x01, 0x11, 0x00]),
    ...segment(0xc4, [0x00, ...DC_BITS, ...DC_VALUES]),
    ...segment(0xc4, [0x10, ...AC_BITS, ...AC_VALUES]),
    ...segment(0xda, [0x01, 0x01, 0x00, 0x00, 0x3f, 0x00]),
    ...writer.finish(),
    0xff, 0xd9,
  ];
  return Uint8Array.from(bytes);
}

/** Where the padding goes: right after SOI and APP0 (2 + 18 bytes). */
const PADDING_OFFSET = 20;

/**
 * Smallest size accepted. The picture is at most 4,800 blocks of 15 bits,
 * about 9 KB, or 18 KB if every byte were stuffed, plus 170 bytes of headers.
 */
export const MIN_FIXTURE_BYTES = 32_768;

const MARK = 'vora synthetic upload fixture ';

function hex(value: number): string {
  return (value >>> 0).toString(16).padStart(8, '0');
}

/** Payload sizes of the comment segments that add exactly `padding` bytes. */
export function paddingSegments(padding: number): number[] {
  if (padding < SEGMENT_OVERHEAD) throw new RangeError('Padding must be at least 4 bytes.');
  const sizes: number[] = [];
  let left = padding;
  while (left > 0) {
    let take = Math.min(left, COM_MAX_PAYLOAD + SEGMENT_OVERHEAD);
    // Never leave 1–3 bytes: a segment needs at least 4.
    if (left - take > 0 && left - take < SEGMENT_OVERHEAD) take -= SEGMENT_OVERHEAD;
    sizes.push(take - SEGMENT_OVERHEAD);
    left -= take;
  }
  return sizes;
}

/**
 * One fixture of exactly `bytes` bytes. The same run seed and index always
 * give the same bytes; any other index gives different pixels and bytes.
 */
export function syntheticJpeg(runSeed: number, index: number, bytes: number): Uint8Array {
  const seed = fileSeed(runSeed, index);
  const base = baseJpeg(seed);
  if (!Number.isInteger(bytes) || bytes < MIN_FIXTURE_BYTES) throw new RangeError(`A fixture needs at least ${MIN_FIXTURE_BYTES} bytes.`);
  const padding = bytes - base.length;
  const out = new Uint8Array(bytes);
  out.set(base.subarray(0, PADDING_OFFSET), 0);
  let at = PADDING_OFFSET;
  const fill = prng(seed ^ 0x5bd1e995);
  let first = true;
  for (const size of paddingSegments(padding)) {
    const length = size + 2;
    out[at++] = 0xff;
    out[at++] = 0xfe;
    out[at++] = length >> 8;
    out[at++] = length & 0xff;
    let written = 0;
    if (first) {
      const mark = `${MARK}${hex(runSeed)}-${hex(index)}`;
      for (let i = 0; i < mark.length; i++) out[at + i] = mark.charCodeAt(i);
      written = mark.length;
      first = false;
    }
    for (; written + 4 <= size; written += 4) {
      const word = fill();
      out[at + written] = word & 0xff;
      out[at + written + 1] = (word >>> 8) & 0xff;
      out[at + written + 2] = (word >>> 16) & 0xff;
      out[at + written + 3] = word >>> 24;
    }
    for (; written < size; written++) out[at + written] = fill() & 0xff;
    at += size;
  }
  out.set(base.subarray(PADDING_OFFSET), at);
  return out;
}

/** The file name for an index: sortable, and no information beyond the index. */
export function fixtureName(index: number): string {
  return `fixture-${String(index + 1).padStart(4, '0')}.jpg`;
}
