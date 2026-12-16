/**
 * Pairs the two halves of an Apple Live Photo in one upload selection: a still
 * (HEIC/HEIF/JPEG) and its short QuickTime clip. Both carry the same content
 * identifier, the still in Apple's MakerNote (tag 0x0011) and the clip in its
 * `com.apple.quicktime.content.identifier` metadata key. When the identifier is
 * unreadable, a still and a `.mov` with the same base name pair if the clip is
 * short enough to be a Live clip. Everything else uploads unchanged.
 */

/** Live clips are about 1.5–3 s; anything longer is an ordinary video. */
export const LIVE_CLIP_MAX_SECONDS = 5;
/** Only the `moov` box is read; a Live clip's is a few KB. */
const MAX_MOOV_BYTES = 4 * 1024 * 1024;
const MAX_TOP_LEVEL_BOXES = 32;

const STILL_EXTENSIONS = new Set(['heic', 'heif', 'jpg', 'jpeg']);
const CONTENT_ID_KEY = 'com.apple.quicktime.content.identifier';
const APPLE_MAKER_NOTE = 'Apple iOS\0';
const APPLE_CONTENT_ID_TAG = 0x0011;

export interface LiveClipInfo {
  contentId: string | null;
  durationSeconds: number | null;
}

export interface LivePhotoPair {
  still: File;
  clip: File;
  /** The shared identifier, or null when paired by file name. */
  contentId: string | null;
  clipDurationSeconds: number | null;
}

export interface LivePhotoSelection {
  pairs: LivePhotoPair[];
  /** Files that are not half of a pair, in their original order. */
  rest: File[];
}

function extension(name: string): string {
  const dot = name.lastIndexOf('.');
  return dot < 0 ? '' : name.slice(dot + 1).toLowerCase();
}

function baseName(name: string): string {
  const dot = name.lastIndexOf('.');
  return (dot < 0 ? name : name.slice(0, dot)).toLowerCase();
}

export function isStillCandidate(file: File): boolean {
  return STILL_EXTENSIONS.has(extension(file.name));
}

export function isClipCandidate(file: File): boolean {
  return extension(file.name) === 'mov' || file.type === 'video/quicktime';
}

function normalizeContentId(value: string): string | null {
  const trimmed = value.replace(/\0+$/, '').trim().toUpperCase();
  return /^[0-9A-F]{8}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{4}-[0-9A-F]{12}$/.test(trimmed) ? trimmed : null;
}

const TIFF_TYPE_SIZES: Record<number, number> = { 1: 1, 2: 1, 3: 2, 4: 4, 5: 8, 7: 1, 9: 4, 10: 8, 11: 4, 12: 8 };

/**
 * Apple's MakerNote: "Apple iOS\0", a 2-byte version, a byte-order mark, then
 * one IFD whose value offsets count from the start of the MakerNote.
 */
export function parseAppleMakerNoteContentId(bytes: Uint8Array): string | null {
  if (bytes.length < 16 || new TextDecoder('latin1').decode(bytes.subarray(0, 10)) !== APPLE_MAKER_NOTE) return null;
  const order = String.fromCharCode(bytes[12]!, bytes[13]!);
  if (order !== 'MM' && order !== 'II') return null;
  const little = order === 'II';
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  const count = view.getUint16(14, little);
  for (let i = 0; i < count; i++) {
    const entry = 16 + i * 12;
    if (entry + 12 > bytes.length) return null;
    if (view.getUint16(entry, little) !== APPLE_CONTENT_ID_TAG) continue;
    const type = view.getUint16(entry + 2, little);
    const length = view.getUint32(entry + 4, little) * (TIFF_TYPE_SIZES[type] ?? 0);
    if (type !== 2 || length === 0) return null;
    const start = length <= 4 ? entry + 8 : view.getUint32(entry + 8, little);
    if (start + length > bytes.length) return null;
    return normalizeContentId(new TextDecoder('latin1').decode(bytes.subarray(start, start + length)));
  }
  return null;
}

/** The still's content identifier, read from its EXIF MakerNote. */
export async function readStillContentId(file: File): Promise<string | null> {
  if (!isStillCandidate(file)) return null;
  try {
    const { parse } = await import('exifr');
    // Exifr's published Options omits its supported chunked-reader controls.
    const options = {
      chunked: true, firstChunkSize: 128 * 1024, chunkSize: 128 * 1024, chunkLimit: 8,
      tiff: true, exif: true, gps: false, interop: false,
      makerNote: true, userComment: false, xmp: false, icc: false, iptc: false, jfif: false, ihdr: false,
      translateKeys: false, translateValues: false, reviveValues: false, mergeOutput: false,
    };
    // Exifr returns the raw MakerNote at the top level, whatever the output layout.
    const tiff = ['heic', 'heif'].includes(extension(file.name)) ? await libheifTiff(file) : null;
    const parsed = await parse(tiff ?? file, options) as { makerNote?: unknown; exif?: Record<number, unknown> } | undefined;
    const note = parsed?.makerNote ?? parsed?.exif?.[0x927c];
    return note instanceof Uint8Array ? parseAppleMakerNoteContentId(note) : null;
  } catch {
    return null;
  }
}

interface Box { type: string; start: number; end: number }

function* boxes(view: DataView, start: number, end: number): Generator<Box> {
  let at = start;
  while (at + 8 <= end) {
    let size = view.getUint32(at);
    const type = String.fromCharCode(view.getUint8(at + 4), view.getUint8(at + 5), view.getUint8(at + 6), view.getUint8(at + 7));
    let header = 8;
    if (size === 1) {
      if (at + 16 > end) return;
      size = Number(view.getBigUint64(at + 8));
      header = 16;
    } else if (size === 0) {
      size = end - at;
    }
    if (size < header || at + size > end) return;
    yield { type, start: at + header, end: at + size };
    at += size;
  }
}

function child(view: DataView, parent: Box, type: string): Box | null {
  for (const box of boxes(view, parent.start, parent.end)) if (box.type === type) return box;
  return null;
}

/**
 * exifr reads the extent offset alone. libheif also uses a nonzero base
 * offset. For that single-extent layout, hand exifr just the TIFF payload.
 * Leave other layouts to the normal file reader.
 */
async function libheifTiff(file: File): Promise<ArrayBuffer | null> {
  const view = new DataView(await file.slice(0, 128 * 1024).arrayBuffer());
  const meta = child(view, { type: 'file', start: 0, end: view.byteLength }, 'meta');
  if (!meta || meta.start + 4 > meta.end) return null;
  const inner = { ...meta, start: meta.start + 4 };
  const info = child(view, inner, 'iinf');
  const locations = child(view, inner, 'iloc');
  if (!info || !locations || info.start + 6 > info.end || locations.start + 8 > locations.end) return null;
  // Both iloc versions use 16-bit item IDs and here have 32-bit offsets and lengths.
  const version = view.getUint8(locations.start);
  if (view.getUint8(info.start) !== 0 || version > 1
    || view.getUint16(locations.start + 4) !== 0x4440) return null;

  let exifId: number | undefined;
  for (const entry of boxes(view, info.start + 6, info.end)) {
    if (entry.type !== 'infe' || entry.start + 12 > entry.end || view.getUint8(entry.start) !== 2) continue;
    if (view.getUint32(entry.start + 8) === 0x45786966) { // Exif
      exifId = view.getUint16(entry.start + 4);
      break;
    }
  }
  if (exifId === undefined) return null;

  const count = view.getUint16(locations.start + 6);
  let at = locations.start + 8;
  for (let i = 0; i < count; i++) {
    // Version 1 inserts a construction method before the data reference index.
    const reference = at + (version === 1 ? 4 : 2);
    const extent = reference + 8;
    if (extent > locations.end) return null;
    const extents = view.getUint16(reference + 6);
    if (view.getUint16(at) === exifId) {
      if (version === 1 && view.getUint16(at + 2) !== 0) return null;
      if (extents !== 1 || extent + 8 > locations.end || view.getUint16(reference) !== 0) return null;
      const base = view.getUint32(reference + 2);
      const start = base + view.getUint32(extent);
      const length = view.getUint32(extent + 4);
      if (!base || length < 12 || length > 1024 * 1024 || start + length > file.size) return null;
      const data = await file.slice(start, start + length).arrayBuffer();
      const tiff = 4 + new DataView(data).getUint32(0);
      return tiff + 8 <= data.byteLength ? data.slice(tiff) : null;
    }
    at = extent + extents * 8;
  }
  return null;
}

/** QuickTime `meta` has no version field; ISO `meta` does. Skip it when present. */
function metaChildren(view: DataView, meta: Box): Box {
  const peek = meta.start + 4 <= meta.end ? String.fromCharCode(...new Uint8Array(view.buffer, view.byteOffset + meta.start + 4, 4)) : '';
  return peek === 'hdlr' ? meta : { ...meta, start: meta.start + 4 };
}

function metadataValue(view: DataView, meta: Box, wanted: string): string | null {
  const inner = metaChildren(view, meta);
  const keys = child(view, inner, 'keys');
  const ilst = child(view, inner, 'ilst');
  if (!keys || !ilst || keys.start + 8 > keys.end) return null;
  const decoder = new TextDecoder();
  let index = 0;
  let wantedIndex = 0;
  let at = keys.start + 8;
  const count = view.getUint32(keys.start + 4);
  while (index < count && at + 8 <= keys.end) {
    const size = view.getUint32(at);
    if (size < 8 || at + size > keys.end) return null;
    index++;
    if (decoder.decode(new Uint8Array(view.buffer, view.byteOffset + at + 8, size - 8)) === wanted) {
      wantedIndex = index;
      break;
    }
    at += size;
  }
  if (wantedIndex === 0) return null;
  for (const item of boxes(view, ilst.start, ilst.end)) {
    if (view.getUint32(item.start - 4) !== wantedIndex) continue;
    const data = child(view, item, 'data');
    if (!data || data.start + 8 > data.end || view.getUint32(data.start) !== 1) return null;
    return decoder.decode(new Uint8Array(view.buffer, view.byteOffset + data.start + 8, data.end - data.start - 8));
  }
  return null;
}

/** The movie's content identifier and duration, from its `moov` box. */
export function parseQuickTime(buffer: ArrayBuffer): LiveClipInfo {
  const view = new DataView(buffer);
  let contentId: string | null = null;
  let durationSeconds: number | null = null;
  for (const top of boxes(view, 0, view.byteLength)) {
    if (top.type !== 'moov') continue;
    const mvhd = child(view, top, 'mvhd');
    if (mvhd && mvhd.start + 4 <= mvhd.end) {
      const version = view.getUint8(mvhd.start);
      const scaleAt = mvhd.start + (version === 1 ? 20 : 12);
      if (scaleAt + (version === 1 ? 12 : 8) <= mvhd.end) {
        const timescale = view.getUint32(scaleAt);
        const duration = version === 1 ? Number(view.getBigUint64(scaleAt + 4)) : view.getUint32(scaleAt + 4);
        if (timescale > 0) durationSeconds = duration / timescale;
      }
    }
    // iPhones write moov/meta; other writers use moov/udta/meta.
    const metas = [child(view, top, 'meta'), (() => { const udta = child(view, top, 'udta'); return udta ? child(view, udta, 'meta') : null; })()];
    for (const meta of metas) {
      const value = meta ? metadataValue(view, meta, CONTENT_ID_KEY) : null;
      if (value !== null) {
        contentId = normalizeContentId(value);
        break;
      }
    }
  }
  return { contentId, durationSeconds };
}

/** Walks top-level box headers by range and reads only `moov`, so media data is never loaded. */
export async function readClipInfo(file: File): Promise<LiveClipInfo | null> {
  if (!isClipCandidate(file)) return null;
  try {
    let at = 0;
    for (let index = 0; index < MAX_TOP_LEVEL_BOXES && at + 8 <= file.size; index++) {
      const header = new DataView(await file.slice(at, at + 16).arrayBuffer());
      let size = header.getUint32(0);
      const type = String.fromCharCode(header.getUint8(4), header.getUint8(5), header.getUint8(6), header.getUint8(7));
      if (size === 1 && header.byteLength >= 16) size = Number(header.getBigUint64(8));
      else if (size === 0) size = file.size - at;
      if (size < 8) return null;
      if (type === 'moov') {
        if (size > MAX_MOOV_BYTES) return null;
        return parseQuickTime(await file.slice(at, at + size).arrayBuffer());
      }
      at += size;
    }
    return null;
  } catch {
    return null;
  }
}

/**
 * Splits a selection into Live Photo pairs and everything else. A clip pairs
 * with at most one still; identifier matches win over name matches.
 */
export async function pairLivePhotos(
  files: File[],
  read: { still: (file: File) => Promise<string | null>; clip: (file: File) => Promise<LiveClipInfo | null> } = { still: readStillContentId, clip: readClipInfo },
  paths?: ReadonlyMap<File, string>,
): Promise<LivePhotoSelection> {
  const stills = files.filter(isStillCandidate);
  const clips = files.filter(isClipCandidate);
  if (stills.length === 0 || clips.length === 0) return { pairs: [], rest: files };

  const [stillIds, clipInfos] = await Promise.all([
    Promise.all(stills.map((file) => read.still(file))),
    Promise.all(clips.map((file) => read.clip(file))),
  ]);
  const paired = new Set<File>();
  const pairs: LivePhotoPair[] = [];
  const short = (info: LiveClipInfo | null): boolean => info?.durationSeconds != null && info.durationSeconds <= LIVE_CLIP_MAX_SECONDS;

  const clipById = new Map<string, number>();
  clipInfos.forEach((info, index) => {
    if (info?.contentId && short(info) && !clipById.has(info.contentId)) clipById.set(info.contentId, index);
  });
  stills.forEach((still, index) => {
    const id = stillIds[index];
    const clipIndex = id ? clipById.get(id) : undefined;
    if (clipIndex === undefined) return;
    const clip = clips[clipIndex]!;
    if (paired.has(clip)) return;
    paired.add(still).add(clip);
    pairs.push({ still, clip, contentId: id!, clipDurationSeconds: clipInfos[clipIndex]!.durationSeconds });
  });

  // Fallback: same base name, when neither half carries a conflicting identifier.
  const nameKey = (file: File): string => {
    const path = paths?.get(file) ?? file.name;
    return path.slice(0, path.lastIndexOf('/') + 1) + baseName(file.name);
  };
  const clipByName = new Map<string, number>();
  clips.forEach((clip, index) => {
    if (!paired.has(clip) && short(clipInfos[index]!) && !clipByName.has(nameKey(clip))) clipByName.set(nameKey(clip), index);
  });
  stills.forEach((still, index) => {
    if (paired.has(still)) return;
    const clipIndex = clipByName.get(nameKey(still));
    if (clipIndex === undefined) return;
    const clip = clips[clipIndex]!;
    const stillId = stillIds[index];
    const clipId = clipInfos[clipIndex]!.contentId;
    if (paired.has(clip) || (stillId && clipId && stillId !== clipId)) return;
    paired.add(still).add(clip);
    pairs.push({ still, clip, contentId: stillId ?? clipId ?? null, clipDurationSeconds: clipInfos[clipIndex]!.durationSeconds });
  });

  return { pairs, rest: files.filter((file) => !paired.has(file)) };
}
