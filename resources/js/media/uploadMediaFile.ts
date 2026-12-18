import { DISPLAY_MAX_BYTES } from '@/media/derivativeLimits';
import { pendingRequest } from '@/media/directUploadRecovery';
import { heifMimeType, normalizeHeifFile, prepareHeifPhoto } from '@/media/heifPhoto';
import { computeFileHash, generatePhotoDerivatives, generatePhotoThumbnail, generateVideoPoster, supportsClientDerivatives } from '@/media/imageProcessing';
import { readPhotoMetadata } from '@/media/photoMetadata';
import { type Audience, type MediaItem, mediaTypeForFile } from '@/media/types';
import { type CompletedMultipartPart, type MultipartPartToSign, type MultipartUploadSession, putToSignedUrl, readMultipartSession, removeMultipartSession, saveMultipartSession, uploadMultipartFile, withRetries } from '@/media/upload';
import { type DuplicateMatch, postUpload, UploadHttpError } from '@/media/uploadRequest';
import { isPaused } from '@/media/uploadWatch';
import { readVideoCaptureTime } from '@/media/videoMetadata';

const LIVE_CLIP_MIME = 'video/quicktime';

interface StoreResponse {
  data: MediaItem;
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
    throw new Error('Upload session is missing.');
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

const HEIF_PREVIEW_FAILED = 'The HEIC/HEIF JPEG preview could not be uploaded. Please retry this photo.';

async function uploadDerivativeBestEffort(
  url: string | null | undefined,
  headers: Record<string, string> | null | undefined,
  derivative: Blob | null,
  signal: AbortSignal,
  required = false,
): Promise<void> {
  if (!derivative || !url || !headers) {
    if (required) throw new Error(HEIF_PREVIEW_FAILED);
    return;
  }

  try {
    await withRetries(() => putToSignedUrl(url, derivative, headers, () => {}, { signal }), signal);
  } catch (err) {
    if (err instanceof DOMException && err.name === 'AbortError') {
      throw err;
    }
    if (required) throw new Error(HEIF_PREVIEW_FAILED);
    /* Other derivatives are optional: viewers fall back to the original. */
  }
}

/** The display copy goes first: a HEIC photo cannot complete without it. */
async function uploadDerivatives(created: StoreResponse, derivatives: Pick<Derivatives, 'thumbnail' | 'display'>, signal: AbortSignal, heif: boolean): Promise<void> {
  await uploadDerivativeBestEffort(created.display_upload_url, created.display_upload_headers, derivatives.display, signal, heif);
  await uploadDerivativeBestEffort(created.thumbnail_upload_url, created.thumbnail_upload_headers, derivatives.thumbnail, signal);
}

/** Where an upload-now, share-on-Submit file is meant to go (POST /api/uploads). */
export type ServerUploadDestination =
  | { kind: 'profile' }
  | { kind: 'event'; ulid: string }
  | { kind: 'collection'; ulid: string | null };

export type UploadTarget =
  /** Private until Submit: no audience, persona or interests until then. */
  | { kind: 'private'; uploadBatch: string; destination: ServerUploadDestination | null }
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
  onReserved?: (reserved: { mediaId: number; mediaUlid: string | null; hash: string | null }) => void;
  onProgress: (phase: 'preparing' | 'uploading', percent: number) => void;
}

export interface LiveClipUpload {
  file: File;
  contentId: string | null;
}

/** One immutable destination and file; batch state belongs to the uploader. */
export async function uploadMediaFile({ file, title, destination, signal, reservation, checkedHash, liveClip, sourcePath, onDuration, onThumbnail, onReserved, onProgress }: UploadMediaFileOptions): Promise<UploadedMedia> {
  const isPrivate = destination.kind === 'private';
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
    if (reservation !== undefined && reservation !== null && reservation.sessionKey === null) {
      try {
        await postUpload(`/api/media/${reservation.mediaId}/cancel-upload`, {});
      } catch (error) {
        if (error instanceof UploadHttpError && error.status === 409) return uploaded(reservation.mediaId);
        if (!(error instanceof UploadHttpError) || error.status !== 404) throw error;
      }
      pendingMediaId = null;
    }
    const selectedFile = normalizeHeifFile(file);
    const type = mediaTypeForFile(selectedFile);
    if (type === null) {
      throw new Error('Only image and video files can be uploaded.');
    }
    const inspectMetadata = capturesMoment && type === 'photo' && ['image/jpeg', 'image/png', 'image/heic', 'image/heif'].includes(selectedFile.type);
    phase = 'preparing';
    setProgress(0);
    const [{ thumbnail, display, perceptualHash, width, height }, fileHash, metadata, videoCapturedAt] = await Promise.all([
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
    const uploadPayload = {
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
      // The server keeps it private (only you) until Submit; it decides the rest.
      ...(destination.kind === 'private' ? { upload_batch: destination.uploadBatch, destination: destination.destination } : {}),
      ...(destination.kind === 'private' && sourcePath ? { source_path: sourcePath } : {}),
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
    const context = destination.kind === 'private' ? JSON.stringify({ private: mutableEvent ? null : destination.destination, title: uploadPayload.title }) : JSON.stringify({
      audience: 'audience' in uploadPayload ? uploadPayload.audience : null,
      audience_user_ids: [...new Set('audience_user_ids' in uploadPayload ? uploadPayload.audience_user_ids : [])].sort((a, b) => a - b),
      discoverable: 'discoverable' in uploadPayload ? uploadPayload.discoverable : null,
      announce: 'announce' in uploadPayload ? uploadPayload.announce : false,
      character_id: 'character_id' in uploadPayload ? uploadPayload.character_id : null,
      title: uploadPayload.title,
      interest_ids: [...new Set('interest_ids' in uploadPayload ? uploadPayload.interest_ids : [])].sort((a, b) => a - b),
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
        throw new Error('This upload already completed with different or unverified settings. Update the existing item’s settings before trying again.');
      }
    }
    // Only the still is hashed for a Live Photo. Keep retries of the
    // pair within this attempt, where we have both original files.
    if (isPrivate) {
      request = fileHash && !liveFile && !existingSession
        ? pendingRequest(uploadPayload) : { id: crypto.randomUUID(), clear: () => {} };
    }
    let expiresAt = Infinity;
    const reserve = async (): Promise<StoreResponse> => {
      const requestedAt = Date.now();
      const response = await postUpload<StoreResponse>(
        isPrivate ? '/api/uploads' : isEvent ? `/api/events/${encodeURIComponent(destination.kind === 'event' ? destination.ulid : '')}/uploads` : isLibrary ? '/api/library/uploads' : '/api/media',
        request ? { ...uploadPayload, upload_request_id: request.id } : uploadPayload, signal,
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
      if (isPrivate) onReserved?.({ mediaId: result.data.id, mediaUlid, hash: fileHash });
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
            await uploadDerivatives(target, { thumbnail, display }, signal, heifMimeType(selectedFile) !== null);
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
      const totalBytes = selectedFile.size + (liveFile?.size ?? 0);
      // A long offline wait may outlive a PUT URL. Refresh under the same
      // request id before sending more bytes. Never retry a permission error.
      let target = created;
      const transfer = (blob: Blob, offset: number): Promise<void> => withRetries(async () => {
        if (Date.now() >= expiresAt) {
          const renewed = await reserve();
          if (renewed.data.id !== created.data.id) throw new UploadHttpError(409, 'The original upload expired.');
          target = renewed;
        }
        const url = offset === 0 ? target.upload_url : target.live_upload_url;
        const headers = offset === 0 ? target.upload_headers : target.live_upload_headers;
        if (!url) throw new UploadHttpError(422, 'Missing upload URL.');
        await putToSignedUrl(url, blob, headers ?? {}, (fraction) => {
          setProgress((offset + fraction * blob.size) / totalBytes * 100);
        }, { signal });
      }, signal);
      await transfer(selectedFile, 0);
      if (liveFile && created.live_upload_url) await transfer(liveFile, selectedFile.size);

      await uploadDerivatives(target, { thumbnail, display }, signal, heifMimeType(selectedFile) !== null);
      await withRetries(() => postUpload(`/api/media/${created.data.id}/complete`, {}, signal), signal);
      completedId = created.data.id;
    }

    pendingMediaId = null;
    return uploaded(completedId ?? created?.data.id ?? existingSession?.mediaId ?? 0);
  } catch (error) {
    const canceled = error instanceof DOMException && error.name === 'AbortError';
    // The page paused this attempt to restart it: keep the reservation and
    // any confirmed parts. Only an explicit Stop releases them.
    const paused = canceled && isPaused(signal);
    const cleanupId = paused ? null : disposableUploadId ?? (canceled ? pendingMediaId : null);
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
    const message = typeof error === 'string' ? error : error instanceof Error ? error.message : 'Request failed.';
    const duplicate = pendingMediaId === null && error instanceof UploadHttpError && error.duplicate;
    throw new UploadAttemptError(message, canceled,
      pendingMediaId === null ? null : { mediaId: pendingMediaId, sessionKey, mediaUlid },
      duplicate, duplicate && error instanceof UploadHttpError ? error.duplicateMatch : null,
      error instanceof UploadHttpError ? error.status : null, error instanceof UploadHttpError ? error.retryAfter : 0);
  } finally {
    // A closed tab never reaches finally. Ordinary retries have their own
    // reservation cleanup, and multipart sessions keep their own part list.
    request?.clear();
  }
}
