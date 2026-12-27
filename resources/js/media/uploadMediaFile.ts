import { t } from '@/lib/i18n';
import { DISPLAY_MAX_BYTES } from '@/media/derivativeLimits';
import { pendingRequest } from '@/media/directUploadRecovery';
import { normalizeMediaFile } from '@/media/fileTypes';
import { heifMimeType, prepareHeifPhoto } from '@/media/heifPhoto';
import { computeFileHash, generatePhotoDerivatives, generatePhotoThumbnail, generateVideoPoster, supportsClientDerivatives } from '@/media/imageProcessing';
import { type PhotoMetadataSummary, readPhotoMetadata } from '@/media/photoMetadata';
import { LIVE_CLIP_MIME, privateUploadPayload, sendDirect, type ServerUploadDestination, type SignedTargets, type TransferIo, type TransferStep, uploadDerivatives } from '@/media/privateTransfer';
import { type Audience, type MediaItem, mediaTypeForFile } from '@/media/types';
import { type CompletedMultipartPart, type MultipartPartToSign, type MultipartUploadSession, putToSignedUrl, readMultipartSession, removeMultipartSession, saveMultipartSession, uploadMultipartFile, withRetries } from '@/media/upload';
import { type DuplicateMatch, postUpload, UploadHttpError } from '@/media/uploadRequest';
import { isPaused } from '@/media/uploadWatch';
import { readVideoCaptureTime } from '@/media/videoMetadata';

export type { ServerUploadDestination } from '@/media/privateTransfer';

interface StoreResponse extends SignedTargets {
  data: MediaItem;
  multipart: {
    enabled: boolean;
    threshold_bytes: number;
    part_size_bytes: number;
  };
}

interface InitMultipartResponse {
  data: { upload_id: string; part_size_bytes: number; expires_in_minutes: number };
}

interface PresignMultipartPartsResponse {
  data: { part_number: number; url: string; headers: Record<string, string> }[];
}

interface Derivatives {
  thumbnail: Blob | null;
  /** The ≤2048px JPEG viewers load instead of the original; required for HEIC. */
  display: Blob | null;
  perceptualHash: string | null;
  width: number | null;
  height: number | null;
}

const NO_DERIVATIVES: Derivatives = { thumbnail: null, display: null, perceptualHash: null, width: null, height: null };

/** The page's transfer I/O: XHR for upload progress, and its own retry policy. */
const pageIo: TransferIo = {
  put: (url, blob, headers, signal, onProgress) => putToSignedUrl(url, blob, headers, onProgress, { signal }),
  post: (url, body, signal) => postUpload(url, body, signal),
  retry: withRetries,
  now: () => Date.now(),
};

/** Metadata is read from these photo types only: exifr has no WebP or GIF parser. */
const INSPECTED_TYPES = ['image/jpeg', 'image/png', 'image/heic', 'image/heif', 'image/avif'];

/**
 * A photo's derivatives and facts, made once on the page. Kept on this
 * device (localUploadQueue.ts), so the service worker (#508) or a later
 * attempt here can send it without preparing it again.
 */
export interface PreparedPhoto {
  fileHash: string;
  thumbnail: Blob | null;
  display: Blob | null;
  perceptualHash: string | null;
  width: number | null;
  height: number | null;
  /** Its type is one whose metadata is read; metadata is null when there was none. */
  inspected: boolean;
  metadata: PhotoMetadataSummary | null;
}

/** Prepare a photo ahead of sending it. Null for anything else, or when it cannot be hashed. */
export async function preparePhoto(file: File, signal: AbortSignal, checkedHash: string | null): Promise<PreparedPhoto | null> {
  const selectedFile = normalizeMediaFile(file);
  if (mediaTypeForFile(selectedFile) !== 'photo') return null;
  const inspected = INSPECTED_TYPES.includes(selectedFile.type);
  const [derivatives, fileHash, metadata] = await Promise.all([
    buildDerivatives(selectedFile, 'photo', signal),
    checkedHash ?? computeFileHash(selectedFile, undefined, signal),
    inspected ? readPhotoMetadata(selectedFile, signal) : Promise.resolve(null),
  ]);
  signal.throwIfAborted();
  if (!fileHash) return null;
  return { fileHash, thumbnail: derivatives.thumbnail, display: derivatives.display, perceptualHash: derivatives.perceptualHash, width: derivatives.width, height: derivatives.height, inspected, metadata };
}

/**
 * Best-effort client-side thumbnail/poster and display copy (and, for photos,
 * a perceptual hash). Ordinary derivative failures are optional; a HEIC photo
 * requires its JPEG preview, which is its display copy, and gets a thumbnail
 * built from that preview.
 */
async function buildDerivatives(file: File, type: 'photo' | 'video', signal: AbortSignal, onDuration?: (ms: number) => void): Promise<Derivatives> {
  if (heifMimeType(file) !== null) {
    const { preview: display, width, height } = await prepareHeifPhoto(file, signal);
    let thumbnail: Blob | null = null;
    let perceptualHash: string | null = null;
    if (supportsClientDerivatives()) {
      try {
        ({ thumbnail, perceptualHash } = await generatePhotoDerivatives(new File([display], 'preview.jpg', { type: 'image/jpeg' }), { display: false }));
      } catch {
        // The hash is best-effort; a thumbnail is still worth a second try on its own.
        try { thumbnail = await generatePhotoThumbnail(display); } catch { /* Grids then fall back to the display copy. */ }
      }
    }
    // The server budgets a HEIC photo's preview and thumbnail together; the
    // thumbnail is optional, so drop it rather than the preview.
    const fits = thumbnail === null || display.size + thumbnail.size <= DISPLAY_MAX_BYTES;
    return { thumbnail: fits ? thumbnail : null, display, perceptualHash, width, height };
  }
  if (!supportsClientDerivatives()) {
    return NO_DERIVATIVES;
  }
  try {
    if (type === 'photo') {
      const { thumbnail, display, perceptualHash, width, height } = await generatePhotoDerivatives(file);
      // A copy no smaller than the original saves viewers nothing, and the
      // server refuses one: derivatives are not charged to storage quotas.
      const smaller = display !== null && display.size < file.size ? display : null;
      return { thumbnail, display: smaller, perceptualHash, width: width ?? null, height: height ?? null };
    }
    const thumbnail = await generateVideoPoster(file, signal, onDuration);
    signal.throwIfAborted();
    return { ...NO_DERIVATIVES, thumbnail };
  } catch {
    return NO_DERIVATIVES;
  }
}

function multipartSessionKey(fileHash: string | null, scope: string): string {
  // Metadata can collide for different files. Never resume without verified bytes.
  return `vora:media:multipart:v2:${scope}:${fileHash ?? crypto.randomUUID()}`;
}

async function beginMultipartSession(
  created: StoreResponse | null,
  sessionKey: string,
  context: string,
  signal: AbortSignal,
): Promise<MultipartUploadSession> {
  if (created === null) {
    throw new Error(t('Upload session is missing.'));
  }

  const init = await withRetries(() => postUpload<InitMultipartResponse>(`/api/media/${created.data.id}/multipart/init`, {}, signal), signal);
  const session = {
    mediaId: created.data.id,
    ...(typeof created.data.ulid === 'string' ? { mediaUlid: created.data.ulid } : {}),
    uploadId: init.data.upload_id,
    partSizeBytes: init.data.part_size_bytes,
    completedParts: [],
    createdAt: new Date().toISOString(),
    context,
  };

  saveMultipartSession(sessionKey, session);

  return session;
}

/** Release only an owned pending reservation; a ready conflict never deletes it. */
async function releaseStoredSession(session: Pick<MultipartUploadSession, 'mediaId'>, key: string): Promise<boolean> {
  let ready = false;
  try {
    await postUpload(`/api/media/${session.mediaId}/cancel-upload`, {});
  } catch (error) {
    if (!(error instanceof UploadHttpError)) throw error;
    if (error.status === 409) ready = true;
    else if (error.status !== 404) throw error;
  }
  // Keep recoverable state if cancellation failed for any other reason.
  removeMultipartSession(key);
  return ready;
}

export type UploadTarget =
  /** Private until Submit: no audience, persona or interests until then. */
  | { kind: 'private'; uploadBatch: string; chatConversation?: string; destination: ServerUploadDestination | null }
  | { kind: 'event'; ulid: string }
  | { kind: 'library'; collectionUlid: string | null }
  | { kind: 'gallery'; characterId: number | null; audience: Audience; audienceUserIds: number[]; discoverable: boolean; announce: boolean; interestIds: number[]; uploadBatch?: string | null };

export interface UploadReservation {
  mediaId: number;
  sessionKey: string | null;
  mediaUlid?: string | null;
}

/** The media an upload completed, or found already complete. */
export interface UploadedMedia {
  id: number;
  /** Unknown only when an earlier attempt completed and its ulid was never seen. */
  ulid: string | null;
}

export class UploadAttemptError extends Error {
  constructor(
    message: string, readonly canceled: boolean, readonly reservation: UploadReservation | null, readonly duplicate = false, readonly duplicateMatch: DuplicateMatch | null = null,
    /** The HTTP status behind the failure: 0 for a dropped connection, null when it was not a request. */
    readonly status: number | null = null,
    /** Retry-After from the last response when the request retry budget ran out. */
    readonly retryAfter = 0,
    /** The server's machine-readable reason (UploadHttpError.code). */
    readonly code: string | null = null,
  ) {
    super(message);
  }
}

/** Discard only pending owned uploads; a ready conflict preserves completed media. */
export async function discardUploadReservation(reservation: UploadReservation): Promise<void> {
  try {
    await postUpload(`/api/media/${reservation.mediaId}/cancel-upload`, {});
  } catch (error) {
    if (!(error instanceof UploadHttpError) || ![404, 409].includes(error.status)) throw error;
  }
  if (reservation.sessionKey !== null) removeMultipartSession(reservation.sessionKey);
}

/** A prepared private photo has one durable request across the page and worker. */
export interface PreparedTransfer {
  requestId: string;
  destination: ServerUploadDestination | null;
  mediaId: number | null;
  confirmed: readonly TransferStep[];
  noteSent: (mediaId: number, step: TransferStep) => Promise<void>;
  finish: (media: UploadedMedia) => Promise<void>;
  abandon: () => Promise<void>;
}

interface UploadMediaFileOptions {
  file: File;
  title: string;
  destination: UploadTarget;
  signal: AbortSignal;
  reservation?: UploadReservation | null;
  /** SHA-256 already computed for this exact File during selection. */
  checkedHash?: string | null | undefined;
  /** A Live Photo's clip, paired with this still (see livePhoto.ts). */
  liveClip?: LiveClipUpload | null;
  /**
   * Where the file sat in the folder its owner chose (folderSourcePath()).
   * Sent only with a private reservation; the server keeps it for the
   * uploader alone.
   */
  sourcePath?: string | null;
  onDuration?: (ms: number) => void;
  onThumbnail?: (thumbnail: Blob) => void;
  /** A private reservation exists on the server (no URL or token is passed on). */
  onReserved?: (reserved: { mediaId: number; mediaUlid: string | null; hash: string | null }) => void | Promise<void>;
  /** A photo prepared earlier (preparePhoto): its derivatives and facts are used as they are. */
  prepared?: PreparedPhoto | null;
  transfer?: PreparedTransfer | undefined;
  onProgress: (phase: 'preparing' | 'uploading', percent: number) => void;
}

export interface LiveClipUpload {
  file: File;
  contentId: string | null;
}

/** One immutable destination and file; batch state belongs to the uploader. */
export async function uploadMediaFile({ file, title, destination, signal, reservation, checkedHash, liveClip, sourcePath, onDuration, onThumbnail, onReserved, prepared, transfer, onProgress }: UploadMediaFileOptions): Promise<UploadedMedia> {
  const isPrivate = destination.kind === 'private';
  const shared = isPrivate && prepared && transfer && (!reservation || reservation.mediaId === transfer.mediaId) ? transfer : null;
  const isEvent = destination.kind === 'event';
  // Capture facts order an Event gallery. A private upload sends them for
  // every destination: the server keeps the time as read until Submit, reads
  // it in the Event's time zone only for an Event, and otherwise shows it to
  // the uploader alone.
  const capturesMoment = isEvent || isPrivate;
  const isLibrary = destination.kind === 'library';
  const eventUlid = destination.kind === 'event' ? destination.ulid : undefined;
  const libraryCollectionUlid = destination.kind === 'library' ? destination.collectionUlid : undefined;
  const selectedCharacterId = destination.kind === 'gallery' ? destination.characterId : null;
  const audience = destination.kind === 'gallery' ? destination.audience : 'everyone';
  const audienceUserIds = destination.kind === 'gallery' ? destination.audienceUserIds : [];
  const discoverable = destination.kind === 'gallery' && destination.discoverable;
  const announce = destination.kind === 'gallery' && destination.announce;
  const uploadInterestIds = destination.kind === 'gallery' ? destination.interestIds : [];
  let phase: 'preparing' | 'uploading' = 'preparing';
  const setProgress = (percent: number): void => onProgress(phase, percent);
  let disposableUploadId: number | null = null;
  let pendingMediaId: number | null = reservation?.mediaId ?? null;
  let sessionKey: string | null = reservation?.sessionKey ?? null;
  let mediaUlid: string | null = reservation?.mediaUlid ?? null;
  const uploaded = (id: number): UploadedMedia => ({ id, ulid: mediaUlid });
  let completedId: number | null = null;
  let request: ReturnType<typeof pendingRequest> | null = null;
  try {
    // A failed direct-upload cleanup must succeed before another reservation.
    if (!shared && reservation !== undefined && reservation !== null && reservation.sessionKey === null) {
      try {
        await postUpload(`/api/media/${reservation.mediaId}/cancel-upload`, {});
      } catch (error) {
        if (error instanceof UploadHttpError && error.status === 409) return uploaded(reservation.mediaId);
        if (!(error instanceof UploadHttpError) || error.status !== 404) throw error;
      }
      pendingMediaId = null;
    }
    const selectedFile = normalizeMediaFile(file);
    const type = mediaTypeForFile(selectedFile);
    if (type === null) {
      throw new Error(t('Only image and video files can be uploaded.'));
    }
    const inspectMetadata = capturesMoment && type === 'photo' && INSPECTED_TYPES.includes(selectedFile.type);
    phase = 'preparing';
    setProgress(0);
    const ready = prepared && type === 'photo' ? prepared : null;
    const [{ thumbnail, display, perceptualHash, width, height }, fileHash, metadata, videoCapturedAt] = ready ? [
      { thumbnail: ready.thumbnail, display: ready.display, perceptualHash: ready.perceptualHash, width: ready.width, height: ready.height },
      ready.fileHash, inspectMetadata ? ready.metadata : null, null,
    ] as const : await Promise.all([
      buildDerivatives(selectedFile, type, signal, onDuration),
      checkedHash ?? computeFileHash(selectedFile, (fraction) => setProgress(fraction * 100), signal),
      inspectMetadata ? readPhotoMetadata(selectedFile, signal) : Promise.resolve(null),
      capturesMoment && type === 'video' ? readVideoCaptureTime(selectedFile, signal) : Promise.resolve(null),
    ]);
    // Orders the Event gallery by when the moment happened rather than when it was shared.
    const capturedAt = metadata?.captured_at ?? videoCapturedAt;

    signal.throwIfAborted();
    if (thumbnail) onThumbnail?.(thumbnail);
    phase = 'uploading';
    setProgress(0);
    // The clip's presigned PUT is bound to the QuickTime type, whatever the OS reported.
    const liveFile = type === 'photo' && liveClip
      ? (liveClip.file.type === LIVE_CLIP_MIME ? liveClip.file : new File([liveClip.file], liveClip.file.name, { type: LIVE_CLIP_MIME, lastModified: liveClip.file.lastModified }))
      : null;
    const scope = destination.kind === 'private'
      ? `private:${destination.uploadBatch}:${destination.destination?.kind ?? 'unassigned'}:${destination.destination?.kind === 'profile' ? 'account' : destination.destination?.ulid ?? 'none'}`
      : isEvent ? `event:${eventUlid}` : isLibrary ? `library:${libraryCollectionUlid ?? 'all'}` : `gallery:${selectedCharacterId ?? 'account'}`;
    // Event choice is a mutable hint for a private batch. A video started
    // before choosing, or before switching events, still has the same bytes
    // and owner. Honor an older event-specific session when one exists.
    const scopedKey = multipartSessionKey(fileHash, scope);
    const mutableEvent = destination.kind === 'private' && destination.destination?.kind === 'event'
      && fileHash !== null && !readMultipartSession(scopedKey);
    const currentSessionKey = mutableEvent
      ? multipartSessionKey(fileHash, `private:${destination.uploadBatch}:unassigned:none`)
      : scopedKey;
    sessionKey = currentSessionKey;
    // A private upload's body is built the same way in the service worker.
    const privatePayload = destination.kind === 'private' ? privateUploadPayload({
      type, filename: selectedFile.name, contentType: selectedFile.type, size: selectedFile.size, title,
      thumbnailSize: thumbnail?.size ?? null, displaySize: display?.size ?? null, perceptualHash, fileHash,
      photo: inspectMetadata ? { width, height, metadata: metadata === null ? null : { has_gps: metadata.has_gps, has_capture_time: metadata.has_capture_time, has_camera: metadata.has_camera } } : null,
      capturedAt: capturesMoment ? capturedAt ?? null : null,
      // The server binds the request id to the exact original body, including a null destination.
      uploadBatch: destination.uploadBatch, destination: shared ? shared.destination : destination.destination, sourcePath: sourcePath ?? null,
      liveClip: liveFile ? { filename: liveFile.name, size: liveFile.size, contentId: liveClip?.contentId ?? null } : null,
    }) : null;
    const directPayload = {
      type,
      filename: selectedFile.name,
      content_type: selectedFile.type,
      size: selectedFile.size,
      title: title.trim() || null,
      has_thumbnail: thumbnail !== null,
      thumbnail_size: thumbnail?.size ?? null,
      // Only a photo has a display copy (the server ignores one for a video).
      ...(type === 'photo' ? { has_display: display !== null, display_size: display?.size ?? null } : {}),
      perceptual_hash: perceptualHash,
      file_hash: fileHash,
      ...(inspectMetadata ? { photo_metadata: { width, height, ...(metadata === null ? {} : {
        has_gps: metadata.has_gps, has_capture_time: metadata.has_capture_time, has_camera: metadata.has_camera,
      }) } } : {}),
      ...(capturesMoment && capturedAt ? { captured_at: capturedAt } : {}),
      ...(!isEvent && !isPrivate ? { interest_ids: uploadInterestIds, announce } : {}),
      // Groups the batch into one feed update; not part of the resume context.
      ...(destination.kind === 'gallery' && destination.uploadBatch ? { upload_batch: destination.uploadBatch } : {}),
      ...(liveFile ? { live_clip: { filename: liveFile.name, content_type: LIVE_CLIP_MIME, size: liveFile.size, content_id: liveClip?.contentId ?? null } } : {}),
      ...(isEvent || isPrivate ? {} : isLibrary ? {
        audience: 'specific', audience_user_ids: [], discoverable: false, announce: false,
        collection_ulid: libraryCollectionUlid,
      } : selectedCharacterId === null ? {
        audience,
        audience_user_ids: audience === 'specific' ? audienceUserIds : [],
        discoverable,
      } : {
        character_id: selectedCharacterId,
      }),
    };
    const uploadPayload = privatePayload ?? directPayload;
    const context = destination.kind === 'private' ? JSON.stringify({ private: mutableEvent ? null : destination.destination, title: directPayload.title }) : JSON.stringify({
      audience: 'audience' in directPayload ? directPayload.audience : null,
      audience_user_ids: [...new Set('audience_user_ids' in directPayload ? directPayload.audience_user_ids : [])].sort((a, b) => a - b),
      discoverable: 'discoverable' in directPayload ? directPayload.discoverable : null,
      announce: 'announce' in directPayload ? directPayload.announce : false,
      character_id: 'character_id' in directPayload ? directPayload.character_id : null,
      title: directPayload.title,
      interest_ids: [...new Set('interest_ids' in directPayload ? directPayload.interest_ids : [])].sort((a, b) => a - b),
      collection_ulid: isLibrary ? libraryCollectionUlid : null,
      ...(isEvent ? { event_ulid: eventUlid } : {}),
    });
    // Metadata-only keys cannot establish matching bytes, but their old
    // reservations must be released before a replacement can consume quota.
    const legacyKey = `${isEvent ? `event:${eventUlid}:` : isLibrary ? `library:${libraryCollectionUlid ?? 'all'}:` : ''}vora:media:multipart:${selectedFile.name}:${selectedFile.size}:${selectedFile.lastModified}:${selectedFile.type}`;
    const legacySession = isPrivate ? null : readMultipartSession(legacyKey);
    if (legacySession !== null) {
      pendingMediaId = legacySession.mediaId;
      sessionKey = legacyKey;
      await releaseStoredSession(legacySession, legacyKey);
      pendingMediaId = null;
      sessionKey = currentSessionKey;
    }

    let existingSession = fileHash === null ? null : readMultipartSession(currentSessionKey);
    if (existingSession !== null && existingSession.context !== context) {
      pendingMediaId = existingSession.mediaId;
      const ready = await releaseStoredSession(existingSession, currentSessionKey);
      existingSession = null;
      pendingMediaId = null;
      if (ready) {
        throw new Error(t('This upload already completed with different or unverified settings. Update the existing item’s settings before trying again.'));
      }
    }
    // Only the still is hashed for a Live Photo. Reuse its request only
    // when the prepared transfer also keeps the exact clip.
    if (isPrivate) {
      request = shared ? { id: shared.requestId, clear: () => {} } : fileHash && !liveFile && !existingSession
        ? pendingRequest(uploadPayload) : { id: crypto.randomUUID(), clear: () => {} };
    }
    let expiresAt = Infinity;
    const reserve = async (): Promise<StoreResponse> => {
      const requestedAt = Date.now();
      const response = await postUpload<StoreResponse>(
        isPrivate ? '/api/uploads' : isEvent ? `/api/events/${encodeURIComponent(destination.kind === 'event' ? destination.ulid : '')}/uploads` : isLibrary ? '/api/library/uploads' : '/api/media',
        request ? { ...uploadPayload, upload_request_id: request.id, ...(destination.kind === 'private' && destination.chatConversation ? { chat_conversation: destination.chatConversation } : {}) } : uploadPayload, signal,
      );
      if (isPrivate && response.upload_url_ttl_seconds) expiresAt = requestedAt + response.upload_url_ttl_seconds * 1000;
      return response;
    };
    const createUpload = async (): Promise<StoreResponse> => {
      // Only the private endpoint binds retries to the original reservation.
      const result = await (isPrivate ? withRetries(reserve, signal) : reserve());
      disposableUploadId = result.data.id;
      pendingMediaId = result.data.id;
      mediaUlid = typeof result.data.ulid === 'string' ? result.data.ulid : null;
      if (isPrivate) {
        const recorded = onReserved?.({ mediaId: result.data.id, mediaUlid, hash: fileHash });
        // Confirmed PUTs are recorded against this media id. Other uploads
        // continue without waiting for the device queue.
        if (shared) await recorded;
      }
      return result;
    };
    if (existingSession === null && pendingMediaId !== null && reservation?.sessionKey) {
      const ready = await releaseStoredSession(reservation, reservation.sessionKey);
      pendingMediaId = null;
      if (ready) return uploaded(reservation.mediaId);
    }
    if (existingSession !== null) {
      pendingMediaId = existingSession.mediaId;
      mediaUlid = existingSession.mediaUlid ?? null;
    }
    const created = existingSession === null ? await createUpload() : null;

    const shouldMultipart = existingSession !== null
      || (created?.multipart.enabled === true && selectedFile.size >= created.multipart.threshold_bytes);

    if (shouldMultipart) {
      const runMultipart = (session: MultipartUploadSession, target: StoreResponse | null): Promise<void> => uploadMultipartFile(selectedFile, {
        sessionKey: currentSessionKey,
        session,
        signal: signal,
        onProgress: (fraction) => setProgress(fraction * 100),
        presignParts: async (parts: MultipartPartToSign[]) => {
          const response = await postUpload<PresignMultipartPartsResponse>(`/api/media/${session.mediaId}/multipart/parts`, {
            upload_id: session.uploadId,
            part_numbers: parts.map((part) => part.partNumber),
            part_sizes: Object.fromEntries(parts.map((part) => [part.partNumber, part.sizeBytes])),
          }, signal);

          return response.data;
        },
        complete: async (parts: CompletedMultipartPart[]) => {
          if (target !== null) {
            await uploadDerivatives(pageIo, target, { thumbnail, display }, signal, heifMimeType(selectedFile) !== null);
          }

          await withRetries(() => postUpload(`/api/media/${session.mediaId}/multipart/complete`, {
            upload_id: session.uploadId,
            parts,
          }, signal), signal);
        },
        abort: async () => {
          // Explicit cancellation also removes the incomplete Library item
          // and prevents a late direct PUT from completing this upload.
          await postUpload(`/api/media/${session.mediaId}/cancel-upload`, {});
          pendingMediaId = null;
          disposableUploadId = null;
        },
      });
      try {
        const session = existingSession ?? await beginMultipartSession(created, currentSessionKey, context, signal);
        // Retain failed sessions only when their content hash makes them resumable.
        if (fileHash !== null) disposableUploadId = null;
        await runMultipart(session, created);
        completedId = session.mediaId;
      } catch (err) {
        if (existingSession === null || !(err instanceof UploadHttpError) || ![404, 422].includes(err.status)) throw err;
        // Matching bytes and settings plus an owner-only ready conflict
        // recover a lost completion response without allocating new media.
        const alreadyComplete = await releaseStoredSession(existingSession, currentSessionKey);
        pendingMediaId = null;
        if (alreadyComplete) completedId = existingSession.mediaId;
        if (!alreadyComplete) {
          signal.throwIfAborted();
          const replacement = await createUpload();
          const session = await beginMultipartSession(replacement, currentSessionKey, context, signal);
          disposableUploadId = null;
          await runMultipart(session, replacement);
          completedId = session.mediaId;
        }
      } finally {
        if (fileHash === null) removeMultipartSession(currentSessionKey);
      }
    } else if (created !== null) {
      // A long offline wait may outlive a PUT URL: it is refreshed under the
      // same request id before more bytes go. Never retry a permission error.
      await sendDirect({
        io: pageIo, created, renew: reserve, expiresAt: () => expiresAt, file: selectedFile, clip: liveFile,
        thumbnail, display, heif: heifMimeType(selectedFile) !== null, signal, onProgress: setProgress,
        ...(shared ? {
          done: new Set(shared.mediaId === created.data.id ? shared.confirmed : []),
          onStep: (step: TransferStep) => shared.noteSent(created.data.id, step),
        } : {}),
      });
      completedId = created.data.id;
    }

    pendingMediaId = null;
    return uploaded(completedId ?? created?.data.id ?? existingSession?.mediaId ?? 0);
  } catch (error) {
    const canceled = error instanceof DOMException && error.name === 'AbortError';
    // The page paused this attempt to restart it: keep the reservation and
    // any confirmed parts. Only an explicit Stop releases them.
    const paused = canceled && isPaused(signal);
    // A suspended or interrupted prepared transfer can continue from its
    // last confirmed PUT. A canceled request id must never be replayed.
    const keep = shared && error instanceof UploadHttpError && (error.status >= 500 || [0, 401, 408, 419, 429].includes(error.status));
    if (shared && !paused && !keep) await shared.abandon();
    if (shared) sessionKey = null;
    const cleanupId = paused || keep ? null : disposableUploadId ?? (canceled ? pendingMediaId : null);
    if (cleanupId !== null) {
      try {
        await postUpload(`/api/media/${cleanupId}/cancel-upload`, {});
        pendingMediaId = null;
      } catch (cleanupError) {
        if (cleanupError instanceof UploadHttpError && cleanupError.status === 409) return uploaded(cleanupId);
        if (cleanupError instanceof UploadHttpError && cleanupError.status === 404) pendingMediaId = null;
      }
      if (pendingMediaId === null && sessionKey !== null) removeMultipartSession(sessionKey);
      // A failed cleanup can be retried before another allocation.
      if (disposableUploadId !== null || pendingMediaId === null) sessionKey = null;
    }
    const message = typeof error === 'string' ? error : error instanceof Error ? error.message : t('Request failed.');
    const duplicate = pendingMediaId === null && error instanceof UploadHttpError && error.duplicate;
    throw new UploadAttemptError(message, canceled,
      pendingMediaId === null ? null : { mediaId: pendingMediaId, sessionKey, mediaUlid },
      duplicate, duplicate && error instanceof UploadHttpError ? error.duplicateMatch : null,
      error instanceof UploadHttpError ? error.status : null, error instanceof UploadHttpError ? error.retryAfter : 0,
      error instanceof UploadHttpError ? error.code : null);
  } finally {
    // A closed tab never reaches finally. Ordinary retries have their own
    // reservation cleanup, and multipart sessions keep their own part list.
    request?.clear();
  }
}
