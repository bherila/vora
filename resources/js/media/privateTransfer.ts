/**
 * The private upload protocol, shared by the upload page and the service
 * worker (#508): the reserve payload for a photo, and the direct transfer
 * that follows a reservation (original, Live Photo clip, derivatives, then
 * completion). Worker-safe: no window, document, XHR, localStorage or timers.
 * Each side passes its own I/O: the page sends with XHR for progress and its
 * own retry policy; the worker sends with fetch inside a bounded sync event.
 */
import { t } from '@/lib/i18n';
import { UploadHttpError } from '@/media/uploadRequest';

/** Where an upload-now, share-on-Submit file is meant to go (POST /api/uploads). */
export type ServerUploadDestination =
  | { kind: 'profile' }
  | { kind: 'event'; ulid: string }
  | { kind: 'collection'; ulid: string | null };

/** A Live Photo clip's presigned PUT is bound to the QuickTime type, whatever the OS reported. */
export const LIVE_CLIP_MIME = 'video/quicktime';

/** What a reservation returns: the media and the URLs to send its bytes to. Never stored. */
export interface SignedTargets {
  data: { id: number; ulid?: string | null };
  upload_url: string;
  upload_url_ttl_seconds?: number;
  upload_headers: Record<string, string>;
  thumbnail_upload_url: string | null;
  thumbnail_upload_headers: Record<string, string> | null;
  /** Present when a display copy was reserved (photos larger than viewers need). */
  display_upload_url?: string | null;
  display_upload_headers?: Record<string, string> | null;
  /** Present when a Live Photo clip was reserved with the still. */
  live_upload_url?: string | null;
  live_upload_headers?: Record<string, string> | null;
}

/** What the browser learned about a photo before reserving it (EXIF reads stay on the device). */
export interface PhotoFacts {
  width: number | null;
  height: number | null;
  /** Null when the photo had no readable metadata; omitted fields are never guessed. */
  metadata: { has_gps: boolean; has_capture_time: boolean; has_camera: boolean } | null;
}

export interface PrivatePayloadInput {
  type: 'photo' | 'video';
  filename: string;
  contentType: string;
  size: number;
  title: string;
  thumbnailSize: number | null;
  /** Photos only: the display copy's size, or null when there is none. */
  displaySize: number | null;
  perceptualHash: string | null;
  fileHash: string | null;
  /** Sent only when the photo's metadata was inspected. */
  photo: PhotoFacts | null;
  capturedAt: string | null;
  uploadBatch: string;
  destination: ServerUploadDestination | null;
  sourcePath: string | null;
  liveClip: { filename: string; size: number; contentId: string | null } | null;
}

/**
 * The body of POST /api/uploads for one file, the same on the page and in
 * the worker. The server keeps it private (only you) until Submit.
 */
export function privateUploadPayload(input: PrivatePayloadInput): Record<string, unknown> {
  return {
    type: input.type,
    filename: input.filename,
    content_type: input.contentType,
    size: input.size,
    title: input.title.trim() || null,
    has_thumbnail: input.thumbnailSize !== null,
    thumbnail_size: input.thumbnailSize,
    // Only a photo has a display copy (the server ignores one for a video).
    ...(input.type === 'photo' ? { has_display: input.displaySize !== null, display_size: input.displaySize } : {}),
    perceptual_hash: input.perceptualHash,
    file_hash: input.fileHash,
    ...(input.photo ? { photo_metadata: { width: input.photo.width, height: input.photo.height, ...(input.photo.metadata ?? {}) } } : {}),
    ...(input.capturedAt ? { captured_at: input.capturedAt } : {}),
    upload_batch: input.uploadBatch,
    destination: input.destination,
    ...(input.sourcePath ? { source_path: input.sourcePath } : {}),
    ...(input.liveClip ? { live_clip: { filename: input.liveClip.filename, content_type: LIVE_CLIP_MIME, size: input.liveClip.size, content_id: input.liveClip.contentId } } : {}),
  };
}

/** How one side sends requests. Errors are UploadHttpError (status 0 for a dropped connection) or an AbortError. */
export interface TransferIo {
  put(url: string, blob: Blob, headers: Record<string, string>, signal: AbortSignal, onProgress: (fraction: number) => void): Promise<void>;
  post<T>(url: string, body: unknown, signal: AbortSignal): Promise<T>;
  /** This side's retry policy for transient failures. */
  retry<T>(operation: () => Promise<T>, signal: AbortSignal): Promise<T>;
  now(): number;
}

const HEIF_PREVIEW_FAILED = t('The HEIC/HEIF JPEG preview could not be uploaded. Please retry this photo.');

function isAbort(error: unknown): boolean {
  return typeof error === 'object' && error !== null && (error as { name?: unknown }).name === 'AbortError';
}

async function uploadDerivativeBestEffort(
  io: TransferIo,
  url: string | null | undefined,
  headers: Record<string, string> | null | undefined,
  derivative: Blob | null,
  signal: AbortSignal,
  required = false,
): Promise<boolean> {
  if (!derivative || !url || !headers) {
    if (required) throw new Error(HEIF_PREVIEW_FAILED);
    return false;
  }

  try {
    await io.retry(() => io.put(url, derivative, headers, signal, () => {}), signal);
    return true;
  } catch (err) {
    if (isAbort(err)) throw err;
    if (required) throw new Error(HEIF_PREVIEW_FAILED);
    /* Other derivatives are optional: viewers fall back to the original. */
    return false;
  }
}

export type TransferStep = 'original' | 'clip' | 'display' | 'thumbnail';

export interface Derivatives {
  thumbnail: Blob | null;
  /** The ≤2048px JPEG viewers load instead of the original; required for HEIC. */
  display: Blob | null;
}

/**
 * The display copy goes first: a HEIC photo cannot complete without it.
 * Steps already confirmed are not sent again.
 */
export async function uploadDerivatives(
  io: TransferIo,
  targets: SignedTargets,
  derivatives: Derivatives,
  signal: AbortSignal,
  heif: boolean,
  done: ReadonlySet<TransferStep> = new Set(),
  onStep?: (step: TransferStep) => Promise<void>,
): Promise<void> {
  if (!done.has('display') && await uploadDerivativeBestEffort(io, targets.display_upload_url, targets.display_upload_headers, derivatives.display, signal, heif)) {
    await onStep?.('display');
  }
  if (!done.has('thumbnail') && await uploadDerivativeBestEffort(io, targets.thumbnail_upload_url, targets.thumbnail_upload_headers, derivatives.thumbnail, signal)) {
    await onStep?.('thumbnail');
  }
}

export interface DirectTransferOptions extends Derivatives {
  io: TransferIo;
  created: SignedTargets;
  /** A fresh reservation for the same request (same media), when the URLs expired. */
  renew: () => Promise<SignedTargets>;
  /** When the current URLs expire (wall clock). */
  expiresAt: () => number;
  file: Blob;
  clip: Blob | null;
  heif: boolean;
  signal: AbortSignal;
  onProgress: (percent: number) => void;
  /** Steps already confirmed for this reservation. */
  done?: ReadonlySet<TransferStep>;
  /** After each confirmed step; the worker records it before going on. */
  onStep?: (step: TransferStep) => Promise<void>;
  /** The last moment to stop before the server is told the upload is complete. */
  beforeComplete?: () => Promise<void>;
}

/**
 * Send a reserved file's bytes with a single PUT each, then complete it.
 * A long wait may outlive a PUT URL: it is refreshed under the same request
 * before more bytes go. Never retries a permission error.
 */
export async function sendDirect(options: DirectTransferOptions): Promise<void> {
  const { io, created, file, clip, signal } = options;
  const done = options.done ?? new Set<TransferStep>();
  const totalBytes = file.size + (clip?.size ?? 0);
  let target = created;
  const transfer = (blob: Blob, offset: number): Promise<void> => io.retry(async () => {
    if (io.now() >= options.expiresAt()) {
      const renewed = await options.renew();
      if (renewed.data.id !== created.data.id) throw new UploadHttpError(409, t('The original upload expired.'));
      target = renewed;
    }
    const url = offset === 0 ? target.upload_url : target.live_upload_url;
    const headers = offset === 0 ? target.upload_headers : target.live_upload_headers;
    if (!url) throw new UploadHttpError(422, t('Missing upload URL.'));
    await io.put(url, blob, headers ?? {}, signal, (fraction) => {
      options.onProgress((offset + fraction * blob.size) / totalBytes * 100);
    });
  }, signal);
  if (!done.has('original')) {
    await transfer(file, 0);
    await options.onStep?.('original');
  }
  if (clip && !done.has('clip')) {
    await transfer(clip, file.size);
    await options.onStep?.('clip');
  }
  if (io.now() >= options.expiresAt() && (!done.has('display') || !done.has('thumbnail'))) {
    // Derivatives use the same reservation's URLs.
    const renewed = await options.renew();
    if (renewed.data.id !== created.data.id) throw new UploadHttpError(409, t('The original upload expired.'));
    target = renewed;
  }
  await uploadDerivatives(io, target, { thumbnail: options.thumbnail, display: options.display }, signal, options.heif, done, options.onStep);
  await options.beforeComplete?.();
  await io.retry(() => io.post(`/api/media/${created.data.id}/complete`, {}, signal), signal);
}
