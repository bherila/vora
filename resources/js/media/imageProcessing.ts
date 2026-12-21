/**
 * Client-side derivative generation for media uploads.
 *
 * Thumbnails, display copies and video poster frames are produced in the
 * browser so the app server never decodes images. Downscaling uses a stepped OffscreenCanvas
 * (recursive halving with high-quality smoothing), which avoids the aliasing a
 * single-pass drawImage produces for large reductions — no third-party resize
 * library required. Photos additionally get a perceptual (blockhash) hash for
 * future near-duplicate detection in exploration/search.
 */

import { sha256 } from '@noble/hashes/sha2.js';
import { bytesToHex } from '@noble/hashes/utils.js';
import { bmvbhash } from 'blockhash-core';

import { DISPLAY_MAX_BYTES } from '@/media/derivativeLimits';

/** Longest-edge bound for the generated thumbnail/poster JPEG. */
const THUMBNAIL_MAX_EDGE = 480;
const THUMBNAIL_QUALITY = 0.78;

/**
 * The display copy viewers load instead of the original
 * (docs/media/storage-and-buckets.md#display-copies). The server applies the
 * same rule when it decides whether a photo should have one.
 */
export const DISPLAY_MAX_EDGE = 2048;
const DISPLAY_QUALITY = 0.82;
/** A photo within DISPLAY_MAX_EDGE and under this size is shown as is. */
export const DISPLAY_SKIP_BELOW_BYTES = 1024 * 1024;
export { DISPLAY_MAX_BYTES };

/** Blocks per side for the perceptual hash: 16×16 = 256 bits = 32 bytes. */
const PHASH_BITS = 16;

/**
 * Cap the canvas used for hashing. blockhash is scale-invariant, so bounding to
 * 256px avoids allocating a width×height×4 RGBA buffer for large originals.
 */
const PHASH_MAX_EDGE = 256;

export interface PhotoDerivatives {
  /** JPEG thumbnail. */
  thumbnail: Blob;
  /** JPEG display copy, or null when the original is small enough to show as is. */
  display: Blob | null;
  /** Base64-encoded 32-byte perceptual hash of the normalized image. */
  perceptualHash: string;
  width?: number;
  height?: number;
}

/**
 * Files up to this size are hashed by Web Crypto in one read: fast, but it
 * holds the whole file in memory (its digest can't stream). Larger files are
 * hashed incrementally in HASH_CHUNK_BYTES slices, so a multi-gigabyte video
 * never has to fit in a phone's memory.
 */
const NATIVE_HASH_MAX_BYTES = 64 * 1024 * 1024;
const HASH_CHUNK_BYTES = 8 * 1024 * 1024;

/**
 * Compute a SHA-256 of the file's bytes as a lowercase hex string. It rejects
 * byte-identical re-uploads before any bytes are sent, and identifies a large
 * video's resumable upload session. Returns null if hashing fails; callers
 * then upload without the exact-duplicate check.
 */
export async function computeFileHash(file: File, onProgress?: (fraction: number) => void, signal?: AbortSignal): Promise<string | null> {
  try {
    signal?.throwIfAborted();
    if (file.size <= NATIVE_HASH_MAX_BYTES && typeof crypto !== 'undefined' && crypto.subtle !== undefined) {
      const digest = await crypto.subtle.digest('SHA-256', await file.arrayBuffer());
      signal?.throwIfAborted();
      onProgress?.(1);
      return bytesToHex(new Uint8Array(digest));
    }

    const hasher = sha256.create();
    for (let offset = 0; offset < file.size; offset += HASH_CHUNK_BYTES) {
      signal?.throwIfAborted();
      const chunk = new Uint8Array(await file.slice(offset, offset + HASH_CHUNK_BYTES).arrayBuffer());
      hasher.update(chunk);
      onProgress?.(Math.min(1, (offset + chunk.byteLength) / file.size));
      // Yield between chunks so hashing a long video doesn't freeze the page.
      await new Promise((resolve) => setTimeout(resolve, 0));
    }
    signal?.throwIfAborted();
    return bytesToHex(hasher.digest());
  } catch (error) {
    signal?.throwIfAborted();
    if (error instanceof DOMException && error.name === 'AbortError') throw error;
    return null;
  }
}

/**
 * Whether the browser supports the APIs this module needs. Callers should treat
 * derivative generation as best-effort and upload without a thumbnail when this
 * is false (older Safari lacks OffscreenCanvas.convertToBlob).
 */
export function supportsClientDerivatives(): boolean {
  return (
    typeof createImageBitmap === 'function' &&
    typeof OffscreenCanvas === 'function' &&
    typeof new OffscreenCanvas(1, 1).convertToBlob === 'function'
  );
}

/**
 * Whether a photo gets a display copy: any photo larger than DISPLAY_MAX_EDGE
 * on its longest edge or at least DISPLAY_SKIP_BELOW_BYTES, except a GIF or
 * an animated WebP/AVIF, whose animation a JPEG would lose.
 */
export function needsDisplayCopy(width: number, height: number, sizeBytes: number, mimeType: string, animated = false): boolean {
  if (animated || mimeType.toLowerCase() === 'image/gif') return false;
  return Math.max(width, height) > DISPLAY_MAX_EDGE || sizeBytes >= DISPLAY_SKIP_BELOW_BYTES;
}

/** Enough of the file to reach a WebP's VP8X/ANIM chunk or an AVIF's ftyp box. */
const ANIMATION_SNIFF_BYTES = 64 * 1024;

function fourcc(bytes: Uint8Array, offset: number): string {
  return String.fromCharCode(...bytes.subarray(offset, offset + 4));
}

/** A RIFF/WEBP file whose VP8X chunk sets the animation flag, or that has ANIM/ANMF chunks. */
function isAnimatedWebp(bytes: Uint8Array): boolean {
  if (bytes.length < 12 || fourcc(bytes, 0) !== 'RIFF' || fourcc(bytes, 8) !== 'WEBP') return false;
  const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
  for (let offset = 12; offset + 8 <= bytes.length;) {
    const chunk = fourcc(bytes, offset);
    if (chunk === 'ANIM' || chunk === 'ANMF') return true;
    if (chunk === 'VP8X') return offset + 8 < bytes.length && (bytes[offset + 8]! & 0x02) !== 0;
    const size = view.getUint32(offset + 4, true);
    // Chunks are padded to an even length.
    offset += 8 + size + (size % 2);
  }
  return false;
}

/** An AVIF image sequence: its ftyp box names the `avis` brand. */
function isAvifSequence(bytes: Uint8Array): boolean {
  if (bytes.length < 16 || fourcc(bytes, 4) !== 'ftyp') return false;
  const size = Math.min(new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength).getUint32(0), bytes.length);
  if (fourcc(bytes, 8) === 'avis') return true;
  for (let offset = 16; offset + 4 <= size; offset += 4) if (fourcc(bytes, offset) === 'avis') return true;
  return false;
}

/**
 * Whether a WebP or AVIF file is animated, read from its header. Anything
 * else, or a header that cannot be read, counts as a still image.
 */
export async function isAnimatedImage(file: Blob): Promise<boolean> {
  const type = file.type.toLowerCase();
  if (type !== 'image/webp' && type !== 'image/avif') return false;
  try {
    const bytes = new Uint8Array(await file.slice(0, ANIMATION_SNIFF_BYTES).arrayBuffer());
    return type === 'image/webp' ? isAnimatedWebp(bytes) : isAvifSequence(bytes);
  } catch {
    return false;
  }
}

interface PhotoDerivativeOptions {
  /** False when the caller already has a display copy (a HEIC preview). */
  display?: boolean;
}

/**
 * Generate a thumbnail, a display copy when the photo needs one, and a
 * perceptual hash for an image file, all from a single decode of the source
 * bitmap. A display copy over the server's limit is left out: viewers then
 * fall back to the original.
 */
export async function generatePhotoDerivatives(file: File, options: PhotoDerivativeOptions = {}): Promise<PhotoDerivatives> {
  // Never rejects: an unreadable header counts as a still image.
  const animated = (options.display ?? true) ? isAnimatedImage(file) : Promise.resolve(false);
  const bitmap = await createImageBitmap(file);
  try {
    const wantsDisplay = (options.display ?? true) && needsDisplayCopy(bitmap.width, bitmap.height, file.size, file.type, await animated);
    const [thumbnail, display, perceptualHash] = await Promise.all([
      resizeToMaxEdge(bitmap, THUMBNAIL_MAX_EDGE, THUMBNAIL_QUALITY),
      wantsDisplay ? resizeToMaxEdge(bitmap, DISPLAY_MAX_EDGE, DISPLAY_QUALITY, true) : Promise.resolve(null),
      computePerceptualHash(bitmap),
    ]);
    return {
      thumbnail,
      display: display !== null && display.size <= DISPLAY_MAX_BYTES ? display : null,
      perceptualHash,
      width: bitmap.width,
      height: bitmap.height,
    };
  } finally {
    bitmap.close();
  }
}

/**
 * Generate only the JPEG display copy of an image, exactly as an upload does,
 * for the admin rebuild tool.
 */
export async function generatePhotoDisplay(source: Blob): Promise<Blob> {
  const bitmap = await createImageBitmap(source);
  try {
    return await resizeToMaxEdge(bitmap, DISPLAY_MAX_EDGE, DISPLAY_QUALITY, true);
  } finally {
    bitmap.close();
  }
}

/**
 * Generate only the JPEG thumbnail of an image, exactly as an upload does, for
 * the admin rebuild tool: it replaces a derivative and must never produce a new
 * perceptual hash (that belongs to the original).
 */
export async function generatePhotoThumbnail(source: Blob): Promise<Blob> {
  const bitmap = await createImageBitmap(source);
  try {
    return await resizeToMaxEdge(bitmap, THUMBNAIL_MAX_EDGE, THUMBNAIL_QUALITY);
  } finally {
    bitmap.close();
  }
}

/**
 * iOS Safari may never load an off-screen video (codec, power or memory
 * limits), so each step gives up rather than stalling a whole upload batch.
 */
export const VIDEO_POSTER_STEP_TIMEOUT_MS = 8_000;

/**
 * Capture a poster frame from a video file as a JPEG thumbnail. Seeks a little
 * past the start to skip black leader frames. Resolves null if the video can't
 * be decoded/drawn (e.g. an unsupported codec) or doesn't respond in time, so
 * the caller falls back to a posterless upload.
 */
export async function generateVideoPoster(file: File, signal?: AbortSignal, onDuration?: (ms: number) => void): Promise<Blob | null> {
  const url = URL.createObjectURL(file);
  const video = document.createElement('video');
  video.muted = true;
  video.playsInline = true;
  video.preload = 'auto';
  video.src = url;

  try {
    await waitForEvent(video, 'loadedmetadata', signal);
    if (Number.isFinite(video.duration) && video.duration > 0) onDuration?.(Math.round(video.duration * 1000));
    // A short offset avoids an all-black first frame; clamp to the duration.
    const target = Number.isFinite(video.duration) ? Math.min(0.5, video.duration / 2) : 0;
    video.currentTime = target;
    await waitForEvent(video, 'seeked', signal);

    const { videoWidth: w, videoHeight: h } = video;
    if (w === 0 || h === 0) {
      return null;
    }

    const [targetWidth, targetHeight] = fitWithin(w, h, THUMBNAIL_MAX_EDGE);
    const canvas = new OffscreenCanvas(targetWidth, targetHeight);
    const ctx = canvas.getContext('2d');
    if (!ctx) {
      return null;
    }
    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(video, 0, 0, targetWidth, targetHeight);

    return await canvas.convertToBlob({ type: 'image/jpeg', quality: THUMBNAIL_QUALITY });
  } catch {
    return null;
  } finally {
    video.removeAttribute('src');
    video.load();
    URL.revokeObjectURL(url);
  }
}

/**
 * Compute a 256-bit perceptual hash from an ImageBitmap, returned as a
 * base64-encoded 32-byte string. The bitmap is downscaled to PHASH_MAX_EDGE
 * first to cap memory.
 *
 * The hash is canonicalized over the eight dihedral orientations (four 90°
 * rotations × a mirror): the blockhash of those orientations forms an orbit that
 * is identical for an image and any 90°-rotated/mirrored copy, so taking the
 * lexicographically smallest as canonical makes the hash invariant to those
 * transforms. Combined with blockhash's built-in scale invariance, a re-upload
 * that was rotated, flipped, and/or resized produces the same (or a near-equal)
 * hash. (Arbitrary-angle rotation and large crops still need feature matching.)
 */
export async function computePerceptualHash(bitmap: ImageBitmap): Promise<string> {
  const [w, h] = fitWithin(bitmap.width, bitmap.height, PHASH_MAX_EDGE);

  let canonicalHex: string | null = null;
  for (let orientation = 0; orientation < 8; orientation++) {
    const hex = blockhashForOrientation(bitmap, w, h, orientation);
    if (canonicalHex === null || hex < canonicalHex) {
      canonicalHex = hex;
    }
  }

  return hexToBase64(canonicalHex ?? '');
}

/**
 * Blockhash (64-char hex) of one dihedral orientation of the bitmap: rotation =
 * orientation % 4 (×90°), with a horizontal mirror when orientation >= 4. The
 * source is drawn into a canvas sized for the rotation (width/height swap on the
 * 90°/270° cases) so nothing is clipped.
 */
function blockhashForOrientation(bitmap: ImageBitmap, w: number, h: number, orientation: number): string {
  const rotation = orientation % 4;
  const mirror = orientation >= 4;
  const swap = rotation === 1 || rotation === 3;
  const cw = swap ? h : w;
  const ch = swap ? w : h;

  const canvas = new OffscreenCanvas(cw, ch);
  const ctx = canvas.getContext('2d');
  if (!ctx) {
    throw new Error('Could not get 2d context from OffscreenCanvas');
  }
  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = 'high';

  // Canvas transforms post-multiply, so the mirror (set first) is applied last —
  // i.e. the source is rotated, then mirrored — which keeps the draw inside the
  // canvas bounds for every orientation.
  if (mirror) {
    ctx.translate(cw, 0);
    ctx.scale(-1, 1);
  }
  if (rotation === 1) {
    ctx.translate(cw, 0);
    ctx.rotate(Math.PI / 2);
  } else if (rotation === 2) {
    ctx.translate(cw, ch);
    ctx.rotate(Math.PI);
  } else if (rotation === 3) {
    ctx.translate(0, ch);
    ctx.rotate(-Math.PI / 2);
  }
  ctx.drawImage(bitmap, 0, 0, w, h);

  // bmvbhash returns a 64-char hex string (256 bits for bits=16).
  return bmvbhash(ctx.getImageData(0, 0, cw, ch), PHASH_BITS);
}

function hexToBase64(hex: string): string {
  const bytes = new Uint8Array(32);
  for (let i = 0; i < 32; i++) {
    bytes[i] = parseInt(hex.substring(i * 2, i * 2 + 2), 16);
  }
  return btoa(Array.from(bytes, (b) => String.fromCharCode(b)).join(''));
}

/**
 * Compute target dimensions that fit `width`×`height` within `maxEdge` on the
 * longest side, preserving aspect ratio and never upscaling.
 */
function fitWithin(width: number, height: number, maxEdge: number): [number, number] {
  if (width <= maxEdge && height <= maxEdge) {
    return [width, height];
  }
  if (width >= height) {
    return [maxEdge, Math.max(1, Math.round((height / width) * maxEdge))];
  }
  return [Math.max(1, Math.round((width / height) * maxEdge)), maxEdge];
}

/**
 * Resize an ImageBitmap to fit within `maxEdge`, downscaling in steps of at most
 * 50% per pass for quality, then encode as JPEG. With `flatten`, transparent
 * areas become white (as a HEIC preview's do) instead of the encoder's black.
 */
async function resizeToMaxEdge(source: ImageBitmap, maxEdge: number, quality: number, flatten = false): Promise<Blob> {
  const [targetWidth, targetHeight] = fitWithin(source.width, source.height, maxEdge);

  let currentWidth = source.width;
  let currentHeight = source.height;
  let current: ImageBitmap | OffscreenCanvas = source;

  while (currentWidth > targetWidth * 2 || currentHeight > targetHeight * 2) {
    const nextWidth = Math.max(targetWidth, Math.floor(currentWidth / 2));
    const nextHeight = Math.max(targetHeight, Math.floor(currentHeight / 2));
    current = drawTo(current, nextWidth, nextHeight);
    currentWidth = nextWidth;
    currentHeight = nextHeight;
  }

  const finalCanvas = drawTo(current, targetWidth, targetHeight, flatten);
  return await finalCanvas.convertToBlob({ type: 'image/jpeg', quality });
}

function drawTo(source: ImageBitmap | OffscreenCanvas, width: number, height: number, flatten = false): OffscreenCanvas {
  const canvas = new OffscreenCanvas(width, height);
  const ctx = canvas.getContext('2d');
  if (!ctx) {
    throw new Error('Could not get 2d context from OffscreenCanvas');
  }
  if (flatten) {
    ctx.fillStyle = '#fff';
    ctx.fillRect(0, 0, width, height);
  }
  ctx.imageSmoothingEnabled = true;
  ctx.imageSmoothingQuality = 'high';
  ctx.drawImage(source, 0, 0, width, height);
  return canvas;
}

function waitForEvent(target: HTMLMediaElement, event: string, signal?: AbortSignal): Promise<void> {
  return new Promise<void>((resolve, reject) => {
    const onDone = (): void => {
      cleanup();
      resolve();
    };
    const onError = (): void => {
      cleanup();
      reject(new Error(`Video failed to ${event}.`));
    };
    const timer = setTimeout(() => {
      cleanup();
      reject(new Error(`Video did not ${event} in time.`));
    }, VIDEO_POSTER_STEP_TIMEOUT_MS);
    const cleanup = (): void => {
      clearTimeout(timer);
      target.removeEventListener(event, onDone);
      target.removeEventListener('error', onError);
      signal?.removeEventListener('abort', onError);
    };
    if (signal?.aborted) { onError(); return; }
    target.addEventListener(event, onDone, { once: true });
    target.addEventListener('error', onError, { once: true });
    signal?.addEventListener('abort', onError, { once: true });
  });
}
