import { useCallback, useEffect, useRef, useState } from 'react';

import { fetchWrapper } from '@/fetchWrapper';
import { askWorkerToCheck, onWorkerMessage, prepareBackgroundSync, requestBackgroundSync, saveDataRequested } from '@/media/backgroundSync';
import { folderSourcePath } from '@/media/folderSelection';
import { heifMimeType, normalizeHeifFile } from '@/media/heifPhoto';
import { computeFileHash } from '@/media/imageProcessing';
import { isClipCandidate, isStillCandidate, pairLivePhotos } from '@/media/livePhoto';
import { type Claim, LocalCopies, type LocalSnapshot, type PreparedForWorker, type QueuedFile, type RestoredFile } from '@/media/localUploadQueue';
import { type MediaItem, mediaTypeForFile } from '@/media/types';
import { removeMultipartSession } from '@/media/upload';
import { OUTSIDE_CAPTURE_WINDOW } from '@/media/uploadDestination';
import { type BatchState, newUuid, pageOwnerId, readBatchState, readSignedIn } from '@/media/uploadGridApi';
import {
  discardUploadReservation,
  type LiveClipUpload,
  preparePhoto,
  type ServerUploadDestination,
  UploadAttemptError,
  type UploadedMedia,
  uploadMediaFile,
  type UploadReservation,
} from '@/media/uploadMediaFile';
import { type DuplicateMatch, findPrivateUploadDuplicates, isDestinationUnavailable, UploadHttpError } from '@/media/uploadRequest';
import { countStalledRequests, expediteStalledRequests, isPaused, pauseReason } from '@/media/uploadWatch';
import { useForegroundReturn } from '@/media/useForegroundReturn';

/** Files uploading at once: one preparing while another sends bytes. */
const UPLOAD_CONCURRENCY = 2;
/** The server checks at most this many hashes per call. */
const CHECK_BATCH = 100;
/** The server deletes at most 500 per call; a few rounds cover any batch. */
const DISCARD_ROUNDS = 20;
/** After returning, how long a live transfer has to report progress. */
const RETURN_GRACE_MS = 3_000;
/** A request silent this long, and since the return, was left behind by a suspension. */
const STALE_AFTER_MS = 15_000;
/** Automatic resumes of one file's transient failure. Returning again never resets it. */
const MAX_AUTO_RESUMES = 3;
/** A failed check is retried a few times; later returns and reconnects try again. */
const RECHECK_MS = 30_000;
const MAX_RECHECKS = 3;
/** Longest the short "Resuming" state shows. */
const RESUMING_MS = 8_000;

/** Why a file stopped: only a transient failure resumes without a click.
 * 'destination': the site turned the destination's feature off. */
export type FailureKind = 'transient' | 'permanent' | 'stopped' | 'sign-in' | 'account' | 'destination';

export type ReconcileState = 'idle' | 'checking' | 'resuming';

/** Something the owner has to know or do before uploads continue. */
export type UploadNotice = 'sign-in' | 'account' | 'destination' | 'check-failed' | null;

type BlockKind = 'sign-in' | 'account' | 'destination';

const BLOCKED_MESSAGES: Record<BlockKind, string> = {
  'sign-in': 'Paused until you sign in again.',
  account: 'Not uploaded. This browser is now signed in to a different account.',
  destination: 'Paused. This destination is turned off on this site.',
};

export function failureKind(status: number | null): FailureKind {
  if (status === 401 || status === 419) return 'sign-in';
  if (status !== null && (status === 0 || status === 408 || status === 429 || status >= 500)) return 'transient';
  return 'permanent';
}

/** One attempt per file across this browser's tabs: a second tab waits, then
 * finds the finished upload as a duplicate instead of sending it again. */
function claimFile<T>(hash: string | null, signal: AbortSignal, run: () => Promise<T>): Promise<T> {
  const locks = typeof navigator !== 'undefined' && 'locks' in navigator ? navigator.locks : undefined;
  if (!hash || !locks) return run();
  return locks.request(`vora:upload:${hash}`, { signal }, run);
}

const NO_CLAIM: Claim = { token: null, release: () => {}, finished: null, reserved: null, prepared: null };

/** A kept original's transfer also holds the device queue's claim, which a worker can see. */
async function withClaim(copies: LocalCopies, item: string | undefined, signal: AbortSignal, target: ServerUploadDestination | null, run: (claim: Claim) => Promise<UploadedMedia>): Promise<UploadedMedia> {
  const claim = item ? await copies.claim(item, signal, target) : NO_CLAIM;
  try {
    signal.throwIfAborted();
    if (claim.finished) return { id: claim.finished.mediaId, ulid: claim.finished.mediaUlid };
    const media = await run(claim);
    // Commit completion while we still own the Web Lock. The worker may
    // acquire it before React has a chance to settle the tile.
    await claim.transfer?.finish(media);
    return media;
  } finally {
    claim.release();
  }
}

function wait(ms: number, signal: AbortSignal): Promise<void> {
  return new Promise((resolve, reject) => {
    const timer = window.setTimeout(() => { signal.removeEventListener('abort', stop); resolve(); }, ms);
    const stop = (): void => { window.clearTimeout(timer); reject(new DOMException('Check canceled.', 'AbortError')); };
    signal.addEventListener('abort', stop, { once: true });
  });
}

export type TileStatus = 'checking' | 'waiting' | 'preparing' | 'uploading' | 'uploaded' | 'failed' | 'skipped';

export type SkipReason =
  /** The owner already has these bytes; a reusable copy still counts toward Submit. */
  | { kind: 'duplicate'; match: DuplicateMatch | null }
  /** The same file twice in this upload. */
  | { kind: 'repeat' }
  | { kind: 'in_event' }
  /** The Event's capture-time rule refuses it; the server's message says when it was taken. */
  | { kind: 'outside_window'; message: string }
  | { kind: 'unsupported' };

export interface GridTile {
  id: number;
  /** The file's name, or its path inside a dropped folder (kept on this device). */
  name: string;
  /** Null for a file uploaded earlier and resumed from the server. */
  file: File | null;
  liveClip: LiveClipUpload | null;
  type: 'photo' | 'video' | null;
  status: TileStatus;
  progress: number;
  error: string | null;
  hash: string | null;
  /** Only an upload reserved in this event has already passed its exact check. */
  reservedEvent?: string | undefined;
  reservation: UploadReservation | null;
  media: UploadedMedia | null;
  skip: SkipReason | null;
  /** A resumed file's server thumbnail. */
  thumbnailUrl: string | null;
  preview?: Blob;
  durationMs: number | null;
  live: boolean;
  /** A video uploaded but still processing on the server. */
  processing: boolean;
  /** Why it failed. Unset for older tiles: they never resume on their own. */
  failure?: FailureKind | undefined;
  /** Automatic resumes so far. */
  autoResumes?: number | undefined;
  /** Its identity in this device's upload queue (localUploadQueue.ts): random, never derived from the file. */
  item?: string | undefined;
  /** Brought back from this device after a reopen. */
  restored?: boolean | undefined;
}

/** Some file pickers omit the type for a MOV, including an unpaired Live clip. */
function normalizeMovie(file: File): File {
  if ((file.type === '' || file.type === 'application/octet-stream') && /\.mov$/i.test(file.name)) {
    return new File([file], file.name, { type: 'video/quicktime', lastModified: file.lastModified });
  }
  return file;
}

function titleFor(file: File): string {
  const lastDot = file.name.lastIndexOf('.');
  return lastDot > 0 ? file.name.slice(0, lastDot) : file.name;
}

/** A kept file back as a tile. With a server reservation it resumes that row. */
function restoredTile(id: number, restored: RestoredFile): GridTile {
  return {
    id, name: restored.name, file: restored.file, liveClip: restored.clip, type: 'photo', status: 'checking', progress: 0, error: null,
    hash: null, reservation: null, media: null, skip: null, thumbnailUrl: null, durationMs: null, live: restored.clip !== null,
    processing: false, item: restored.item, restored: true,
  };
}

function bestMatch(matches: DuplicateMatch[] | undefined): DuplicateMatch | null {
  return matches?.find((match) => match.reusable) ?? matches?.[0] ?? null;
}

const BUSY: ReadonlySet<TileStatus> = new Set(['checking', 'waiting', 'preparing', 'uploading']);

function resumable(tile: GridTile): boolean {
  return tile.status === 'failed' && tile.file !== null && tile.failure === 'transient' && (tile.autoResumes ?? 0) < MAX_AUTO_RESUMES;
}

/**
 * Delete this batch’s selected drafts in bounded requests. Another
 * tab may have submitted the batch since this page last looked.
 */
async function deleteUnsubmitted(uploadBatch: string, mediaIds: number[]): Promise<void> {
  for (let start = 0; start < mediaIds.length; start += 100) {
    const ids = mediaIds.slice(start, start + 100);
    await fetchWrapper.delete('/api/uploads/unsubmitted', {
      upload_batch: uploadBatch,
      ...(ids.length === 1 ? { media_id: ids[0] } : { media_ids: ids }),
    });
  }
}

/** Background uploads on this page (#508). */
export interface BackgroundState {
  /** The browser may continue a few uploads in the background. */
  available: boolean;
  /** Files the worker finished while this page was open. */
  finished: number;
}

export function isBusy(tile: GridTile): boolean {
  return BUSY.has(tile.status);
}

/** What Submit includes: this upload's finished files and reusable copies of skipped ones. */
export function submittableUlids(tiles: GridTile[]): string[] {
  const ulids = tiles.flatMap((tile) => {
    if (tile.status === 'uploaded' && tile.media?.ulid) return [tile.media.ulid];
    if (tile.status === 'skipped' && tile.skip?.kind === 'duplicate' && tile.skip.match?.reusable) return [tile.skip.match.ulid];
    return [];
  });
  return [...new Set(ulids)];
}

interface UseUploadGridOptions {
  /** Null means upload privately before choosing where to submit. */
  destination: ServerUploadDestination | null;
  /** The profile's "Post as" identity, which decides whether a copy can be reused. */
  characterId: number | null;
}

/**
 * The upload grid's queue: files are checked for duplicates and uploaded as
 * soon as they are added, privately, into one batch. Nothing is shared until
 * the page submits the batch. Stale async results are dropped by generation.
 */
export function useUploadGrid({ destination, characterId }: UseUploadGridOptions) {
  const [tiles, setTiles] = useState<GridTile[]>([]);
  const tilesRef = useRef<GridTile[]>([]);
  const [batch, setBatch] = useState(newUuid);
  const batchRef = useRef(batch);
  // A started batch can change events, but cannot change destination types.
  const [started, setStarted] = useState(false);
  const [choiceError, setChoiceError] = useState(false);
  const [pairing, setPairing] = useState(0);
  const [wake, setWake] = useState(0);
  const nextId = useRef(0);
  const generation = useRef(0);
  // Set while the batch is being stopped or discarded: nothing new starts.
  const halted = useRef(false);
  const checkJob = useRef<AbortController | null>(null);
  const uploads = useRef(new Map<number, { controller: AbortController; done: Promise<void> }>());
  const destinationKey = destination === null ? null : JSON.stringify(destination);
  const destinationRef = useRef(destination);
  const characterRef = useRef(characterId);
  const checkedIdentity = useRef(characterId);
  const checkedDestination = useRef(destinationKey);
  const saveChoice = useRef(false);
  const pendingChoice = useRef(Promise.resolve());
  // Foreground recovery (reconcile below). One pass at a time per page.
  const [reconciling, setReconciling] = useState<ReconcileState>('idle');
  const [notice, setNotice] = useState<UploadNotice>(null);
  const [alreadySubmitted, setAlreadySubmitted] = useState(0);
  const knownSubmitted = useRef(0);
  const frozen = useRef(false);
  const blocked = useRef<BlockKind | null>(null);
  /** The server's explanation while a destination is unavailable. */
  const [destinationNotice, setDestinationNotice] = useState<string | null>(null);
  const passJob = useRef<AbortController | null>(null);
  const checkAgain = useRef(false);
  const rechecks = useRef(0);
  const resumeAfter = useRef(0);
  const recheckTimer = useRef<number | undefined>(undefined);
  const settleTimer = useRef<number | undefined>(undefined);
  const resuming = useRef(false);
  const reconcileRef = useRef<(returnedAt: number, resume?: boolean) => Promise<void>>(async () => {});
  // Originals kept on this device for a reopen. Best effort: no upload waits for it.
  const [local, setLocal] = useState<LocalSnapshot>({ enabled: false, stored: 0, bytes: 0 });
  const localRef = useRef<LocalCopies | null>(null);
  const copies = useCallback((): LocalCopies => {
    if (localRef.current === null) {
      localRef.current = new LocalCopies(pageOwnerId(), (skip) => {
        // Keep the files furthest back in the queue first: they are the ones
        // still unsent when an interruption comes. Only checked photos, never
        // a confirmed duplicate, a video, a file already on its way or one
        // about to start.
        const items = tilesRef.current;
        const front = new Set(items.filter((tile) => tile.status === 'waiting').slice(0, UPLOAD_CONCURRENCY).map((tile) => tile.id));
        for (let index = items.length - 1; index >= 0; index--) {
          const tile = items[index]!;
          if (tile.item && !skip.has(tile.item) && tile.file && tile.type === 'photo' && tile.status === 'waiting' && !front.has(tile.id) && !uploads.current.has(tile.id)) {
            return { item: tile.item, file: tile.file, clip: tile.liveClip?.file ?? null };
          }
        }
        return null;
      }, setLocal);
      localRef.current.bind(batchRef.current);
    }
    return localRef.current;
  }, []);
  // Declared first, so the effects below see the current destination.
  useEffect(() => {
    destinationRef.current = destination;
    characterRef.current = characterId;
  });
  // Background uploads (#508): where the browser supports Background Sync, a
  // few kept and prepared photos may continue in the service worker while
  // this page is hidden. Best effort; the page never waits for it.
  const [background, setBackground] = useState<BackgroundState>({ available: false, finished: 0 });
  const backgroundOn = useRef(false);
  const backgroundTried = useRef(false);
  /** Items removed here: a late completion by the worker deletes its draft. */
  const removedItems = useRef(new Set<string>());

  const update = useCallback((change: (items: GridTile[]) => GridTile[]) => {
    tilesRef.current = change(tilesRef.current);
    setTiles(tilesRef.current);
  }, []);
  const patch = useCallback((id: number, changes: Partial<GridTile>) => {
    update((items) => items.map((tile) => tile.id === id ? { ...tile, ...changes } : tile));
  }, [update]);
  const poke = useCallback(() => setWake((count) => count + 1), []);
  const showResuming = useCallback((on: boolean) => {
    window.clearTimeout(settleTimer.current);
    resuming.current = on;
    setReconciling(on ? 'resuming' : 'idle');
    if (on) settleTimer.current = window.setTimeout(() => { resuming.current = false; setReconciling('idle'); }, RESUMING_MS);
  }, []);

  /** Stop transfers that cannot succeed now, keeping each reservation and
   * confirmed part. Files not yet sent stay on the page. A destination the
   * site turned off waits for the owner: nothing is sent anywhere else. */
  const block = useCallback((kind: BlockKind, explanation: string | null = null) => {
    if (blocked.current === 'account') return;
    blocked.current = kind;
    setNotice(kind);
    if (kind === 'destination') setDestinationNotice(explanation);
    checkJob.current?.abort();
    checkJob.current = null;
    for (const { controller } of uploads.current.values()) controller.abort(pauseReason());
    update((items) => items.map((tile) => tile.status === 'checking' || tile.status === 'waiting'
      ? { ...tile, status: 'failed', progress: 0, error: BLOCKED_MESSAGES[kind], failure: kind } : tile));
    // Another account on this device must never get this one's files.
    if (kind === 'account') copies().forgetOwner();
    const owner = pageOwnerId();
    if (owner !== null) askWorkerToCheck(owner, batchRef.current);
  }, [update, copies]);

  const runCheck = useCallback(async (target: ServerUploadDestination | null) => {
    const generationAtStart = generation.current;
    const key = JSON.stringify(target);
    const controller = new AbortController();
    checkJob.current = controller;
    const stale = () => controller.signal.aborted || generation.current !== generationAtStart || JSON.stringify(destinationRef.current) !== key;
    const hashed = new Map<number, string | null>();
    let idleLimit = 4;
    const flush = async (): Promise<void> => {
      const round = new Map(hashed);
      hashed.clear();
      const hashes = [...new Set([...round.values()].filter((hash): hash is string => hash !== null))];
      const result = hashes.length === 0 ? null : await findPrivateUploadDuplicates({
        hashes, destination: target, ...(target?.kind === 'profile' ? { character_id: characterRef.current } : {}),
      }, controller.signal);
      if (stale()) return;
      update((items) => {
        const seen = new Set(items.filter((tile) => tile.status !== 'checking' && tile.status !== 'skipped' && tile.hash !== null).map((tile) => tile.hash));
        const ours = new Set(items.flatMap((tile) => tile.media?.ulid ? [tile.media.ulid] : []));
        return items.map((tile) => {
          const hash = round.get(tile.id);
          if (hash === undefined || tile.status !== 'checking') return tile;
          if (hash !== null && seen.has(hash)) return { ...tile, hash, status: 'skipped', skip: { kind: 'repeat' } };
          if (hash !== null) seen.add(hash);
          if (hash !== null && result?.duplicates.has(hash)) {
            const matches = result.matches.get(hash);
            const match = (target?.kind === 'event' ? matches?.find((row) => row.where === 'event' && row.reusable) : null) ?? bestMatch(matches);
            return { ...tile, hash, status: 'skipped', skip: match && ours.has(match.ulid) ? { kind: 'repeat' } : { kind: 'duplicate', match } };
          }
          return { ...tile, hash, status: 'waiting' };
        });
      });
    };
    try {
      for (;;) {
        if (stale()) return;
        // Start small, then fill the next request even if every photo so
        // far was a duplicate. Never turn a folder of repeats into one
        // network round trip per file. Large files still hash one at a time.
        const pending = tilesRef.current.filter((tile) => tile.status === 'checking').slice(0, CHECK_BATCH);
        if (!pending.length) break;
        for (const tile of pending) {
          const hash = tile.hash ?? (tile.file ? await computeFileHash(tile.file, undefined, controller.signal).catch(() => null) : null);
          if (stale()) return;
          hashed.set(tile.id, hash);
          const idle = uploads.current.size === 0 && !tilesRef.current.some((item) => item.status === 'waiting');
          if (idle && (tile.type === 'video' || (tile.file?.size ?? 0) > 8 * 1024 * 1024 || hashed.size >= idleLimit)) break;
        }
        await flush();
        idleLimit = Math.min(CHECK_BATCH, idleLimit * 4);
      }
    } finally {
      if (checkJob.current === controller) checkJob.current = null;
      poke();
    }
  }, [update, poke]);

  const startUpload = useCallback((tile: GridTile, target: ServerUploadDestination | null) => {
    if (!tile.file) return;
    const file = tile.file;
    const generationAtStart = generation.current;
    const controller = new AbortController();
    if (target === null) saveChoice.current = true;
    setStarted(true);
    patch(tile.id, { status: 'preparing', progress: 0, error: null });
    let lastProgress = -1;
    let lastPhase = '';
    const done = (async () => {
      try {
        let reservedEvent: string | undefined;
        const media = await claimFile(tile.hash, controller.signal, () => withClaim(copies(), tile.item, controller.signal, target, (claim) => {
          const original = claim.transfer ? claim.transfer.destination : target;
          if (tile.type === 'photo' && !tile.reservation && original?.kind === 'event') reservedEvent = original.ulid;
          return uploadMediaFile({
            file, title: titleFor(file), liveClip: tile.liveClip, checkedHash: tile.hash,
            // A prepared photo resumes the worker's reservation and confirmed steps.
            reservation: tile.reservation ?? (claim.reserved ? { mediaId: claim.reserved.mediaId, sessionKey: null, mediaUlid: claim.reserved.mediaUlid } : null),
            prepared: claim.prepared, transfer: claim.transfer,
            // A tile's name is its folder path when it came from a folder.
            sourcePath: folderSourcePath(tile.name),
            destination: { kind: 'private', uploadBatch: batchRef.current, destination: target },
            signal: controller.signal,
            onThumbnail: (preview) => { if (generation.current === generationAtStart) patch(tile.id, { preview }); },
            onDuration: (durationMs) => { if (generation.current === generationAtStart) patch(tile.id, { durationMs }); },
            onReserved: (reserved) => tile.item && generation.current === generationAtStart ? copies().noteReservation(tile.item, reserved, claim.token) : undefined,
            onProgress: (phase, percent) => {
              const progress = Math.round(percent);
              if (generation.current !== generationAtStart) return;
              if (resuming.current && phase === 'uploading' && percent > 0) showResuming(false);
              if (progress === lastProgress && phase === lastPhase) return;
              lastPhase = phase;
              lastProgress = progress;
              patch(tile.id, { status: phase, progress });
            },
          });
        }));
        if (generation.current !== generationAtStart) return;
        if (!tilesRef.current.some((other) => other.id === tile.id)) {
          // Removed while it finished: it was never submitted, so delete it.
          await deleteUnsubmitted(batchRef.current, [media.id]).catch(() => {});
          return;
        }
        // A resumed file chosen again completes the same media: keep one tile.
        update((items) => items.filter((other) => other.id === tile.id || other.media?.id !== media.id).map((other) => other.id === tile.id
          ? { ...other, status: 'uploaded', progress: 100, error: null, reservation: null,
            // A video may have resumed parts reserved before switching events.
            reservedEvent, media, processing: other.type === 'video' }
          : other));
      } catch (error) {
        if (generation.current !== generationAtStart) return;
        if (error instanceof UploadAttemptError && error.duplicate) {
          // A reserve for the previous event may finish after the picker changed.
          if (JSON.stringify(target) !== JSON.stringify(destinationRef.current)) {
            patch(tile.id, { status: 'checking', reservation: null, skip: null });
          } else {
            patch(tile.id, { status: 'skipped', reservation: null, skip: { kind: 'duplicate', match: error.duplicateMatch } });
          }
          return;
        }
        if (error instanceof UploadAttemptError && error.code === OUTSIDE_CAPTURE_WINDOW) {
          // Refused before any bytes were sent. Another destination checks it again.
          if (JSON.stringify(target) !== JSON.stringify(destinationRef.current)) {
            patch(tile.id, { status: 'checking', reservation: null, skip: null });
          } else {
            patch(tile.id, { status: 'skipped', reservation: null, skip: { kind: 'outside_window', message: error.message } });
          }
          return;
        }
        const canceled = error instanceof UploadAttemptError ? error.canceled : error instanceof DOMException && error.name === 'AbortError';
        // A pause (sign-in or account change) is not the owner's Stop.
        const pausedAs = isPaused(controller.signal) ? blocked.current : null;
        const status = error instanceof UploadAttemptError ? error.status : null;
        const unavailable = !canceled && isDestinationUnavailable(error);
        const failure: FailureKind = pausedAs ?? (canceled ? 'stopped' : unavailable ? 'destination' : failureKind(status));
        const reservation = error instanceof UploadAttemptError ? error.reservation : null;
        if (failure === 'transient' && error instanceof UploadAttemptError && error.retryAfter > 0) {
          resumeAfter.current = Math.max(resumeAfter.current, Date.now() + error.retryAfter);
        }
        patch(tile.id, {
          status: 'failed', progress: 0,
          error: pausedAs ? BLOCKED_MESSAGES[pausedAs] : canceled ? 'Stopped before it finished.' : unavailable ? BLOCKED_MESSAGES.destination : error instanceof Error ? error.message : 'Upload failed.',
          reservation, failure,
        });
        if (failure === 'sign-in' && !pausedAs) block('sign-in');
        else if (unavailable && !pausedAs) block('destination', error instanceof Error ? error.message : null);
        // Completing an upload that already finished is refused: a lost
        // response. Reading the batch confirms it without sending it again.
        else if (reservation && !canceled && (status === 404 || status === 409 || status === 422)) void reconcileRef.current(Date.now(), false);
      } finally {
        uploads.current.delete(tile.id);
        poke();
      }
    })();
    uploads.current.set(tile.id, { controller, done });
  }, [patch, update, poke, block, showResuming, copies]);

  // Switching personas can change whether a skipped upload is reusable.
  useEffect(() => {
    if (checkedIdentity.current === characterId && checkedDestination.current === destinationKey) return;
    if (checkedDestination.current !== destinationKey && started) saveChoice.current = true;
    // The owner chose another destination for files paused by a turned-off one.
    if (checkedDestination.current !== destinationKey && blocked.current === 'destination') {
      blocked.current = null;
      setNotice(null);
      setDestinationNotice(null);
      void copies().hold(false);
      update((items) => items.map((tile) => tile.failure === 'destination' && tile.file
        ? { ...tile, status: tile.reservation ? 'waiting' : 'checking', error: null, progress: 0, failure: undefined } : tile));
    }
    checkedDestination.current = destinationKey;
    checkedIdentity.current = characterId;
    checkJob.current?.abort();
    checkJob.current = null;
    update((items) => items.map((tile) => tile.status === 'waiting' || (tile.status === 'skipped' && tile.skip?.kind !== 'unsupported')
      ? { ...tile, status: 'checking', skip: null } : tile));
  }, [destinationKey, characterId, started, update, copies]);

  // Check and upload whatever is ready, whenever the queue or destination changes.
  useEffect(() => {
    // A fast completion can immediately free a slot. Start the next pair
    // outside the effect so marking tiles as preparing doesn't chain a
    // synchronous React update for every pair in a large batch.
    let cancelled = false;
    void Promise.resolve().then(() => {
      if (cancelled || halted.current || blocked.current) return;
      const target = destinationRef.current;
      if (checkJob.current === null && tilesRef.current.some((tile) => tile.status === 'checking')) void runCheck(target);
      for (const tile of tilesRef.current) {
        if (uploads.current.size >= UPLOAD_CONCURRENCY) break;
        if (tile.status === 'waiting' && !uploads.current.has(tile.id)) startUpload(tile, target);
      }
      copies().kick();
    });
    return () => { cancelled = true; };
  }, [tiles, wake, destinationKey, runCheck, startUpload, copies]);

  // A local original goes as soon as its file is settled: uploaded or a
  // definitive duplicate. A kept file that turns out to be this upload's own
  // repeat after a reopen leaves the grid too.
  useEffect(() => {
    const settled = tiles.flatMap((tile) => tile.item && (tile.status === 'uploaded' || (tile.status === 'skipped' && tile.skip?.kind !== 'unsupported')) ? [tile.item] : []);
    if (settled.length > 0) void copies().forget(settled);
    if (tiles.some((tile) => tile.restored && tile.status === 'skipped' && tile.skip?.kind === 'repeat')) {
      update((items) => items.filter((tile) => !(tile.restored && tile.status === 'skipped' && tile.skip?.kind === 'repeat')));
    }
  }, [tiles, copies, update]);

  // The first completed upload guarantees the batch exists, even when the
  // owner chose the destination while the reservation was still in flight.
  const hasUpload = tiles.some((tile) => tile.status === 'uploaded');
  useEffect(() => {
    const choice = destinationRef.current;
    if (!hasUpload || !saveChoice.current || choice === null) return;
    saveChoice.current = false;
    // Preserve click order across quick changes. Submit independently
    // authorizes its explicit target, even when saving for resume fails.
    pendingChoice.current = pendingChoice.current.then(async () => {
      const current = () => batch === batchRef.current && JSON.stringify(destinationRef.current) === destinationKey;
      if (!current()) return;
      try {
        await fetchWrapper.patch('/api/uploads/batches/' + encodeURIComponent(batch) + '/destination', { destination: choice });
        if (current()) setChoiceError(false);
      } catch {
        if (current()) setChoiceError(true);
      }
    });
  }, [batch, destinationKey, hasUpload]);

  // Abort everything when the page goes away.
  useEffect(() => () => {
    generation.current++;
    checkJob.current?.abort();
    passJob.current?.abort();
    window.clearTimeout(recheckTimer.current);
    window.clearTimeout(settleTimer.current);
    for (const { controller } of uploads.current.values()) controller.abort();
  }, []);

  /** The worker finished these files privately: show them uploaded, never send them again. */
  const applyFinished = useCallback((finished: ReadonlyMap<string, { mediaId: number; mediaUlid: string | null }>): number => {
    let applied = 0;
    update((items) => {
      const ids = new Map<number, { mediaId: number; mediaUlid: string | null }>();
      for (const tile of items) {
        const done = tile.item ? finished.get(tile.item) : undefined;
        if (done && !uploads.current.has(tile.id) && (tile.status === 'waiting' || tile.status === 'checking' || tile.status === 'failed')) ids.set(tile.id, done);
      }
      applied = ids.size;
      if (ids.size === 0) return items;
      const mediaIds = new Set([...ids.values()].map((done) => done.mediaId));
      // A resumed server tile for the same media becomes this one.
      return items.filter((tile) => ids.has(tile.id) || !tile.media || !mediaIds.has(tile.media.id)).map((tile) => {
        const done = ids.get(tile.id);
        return done ? { ...tile, status: 'uploaded', progress: 100, error: null, failure: undefined, reservation: null, media: { id: done.mediaId, ulid: done.mediaUlid }, processing: false } : tile;
      });
    });
    for (const item of finished.keys()) copies().markFinished(item);
    if (applied > 0) setBackground((state) => ({ ...state, finished: state.finished + applied }));
    return applied;
  }, [update, copies]);

  // Turn background uploads on once there is something to upload, where supported.
  const hasTiles = tiles.length > 0;
  useEffect(() => {
    if (!hasTiles || backgroundTried.current || pageOwnerId() === null) return;
    backgroundTried.current = true;
    let live = true;
    void prepareBackgroundSync().then((ok) => {
      if (!live) {
        backgroundTried.current = false;
        return;
      }
      if (!ok) return;
      backgroundOn.current = true;
      setBackground((state) => ({ ...state, available: true }));
      copies().noteIntent(destinationRef.current);
      copies().enableBackground({
        // Furthest back first, never a file the page is about to start or
        // sending, and never while the page is preparing one of its own.
        next: (skip) => {
          const items = tilesRef.current;
          if (halted.current || blocked.current || frozen.current || items.some((tile) => tile.status === 'preparing')) return null;
          const front = new Set(items.filter((tile) => tile.status === 'waiting').slice(0, UPLOAD_CONCURRENCY).map((tile) => tile.id));
          for (let index = items.length - 1; index >= 0; index--) {
            const tile = items[index]!;
            if (tile.item && !skip.has(tile.item) && tile.file && tile.type === 'photo' && tile.status === 'waiting' && tile.hash
              && !tile.reservation && !front.has(tile.id) && !uploads.current.has(tile.id)) return tile.item;
          }
          return null;
        },
        prepare: async (item, signal): Promise<PreparedForWorker | null> => {
          const tile = tilesRef.current.find((candidate) => candidate.item === item);
          if (!tile?.file || tile.type !== 'photo') return null;
          const photo = await preparePhoto(tile.file, signal, tile.hash);
          if (!photo) return null;
          const selected = normalizeHeifFile(tile.file);
          return {
            record: {
              requestId: newUuid(), fileHash: photo.fileHash, filename: selected.name, contentType: selected.type, title: titleFor(tile.file),
              sourcePath: folderSourcePath(tile.name), heif: heifMimeType(selected) !== null, perceptualHash: photo.perceptualHash,
              width: photo.width, height: photo.height, inspected: photo.inspected, metadata: photo.metadata,
              thumbnailSize: photo.thumbnail?.size ?? null, displaySize: photo.display?.size ?? null,
            },
            blobs: { thumbnail: photo.thumbnail, display: photo.display },
          };
        },
      });
    });
    return () => { live = false; };
  }, [hasTiles, copies]);

  // The worker reserves with the destination chosen here, and only once one is recorded.
  useEffect(() => {
    if (background.available) copies().noteIntent(destinationRef.current);
  }, [background.available, destinationKey, batch, copies]);

  // Hidden: ask the browser to continue the prepared files in the background
  // (at once when online, otherwise when connectivity returns). One tag, so
  // repeated hides coalesce. Data saver, Stop, a sign-in or account notice and
  // Submit all keep it off.
  useEffect(() => {
    if (!background.available) return;
    const hidden = (event: Event): void => {
      if (event.type !== 'pagehide' && document.visibilityState !== 'hidden') return;
      if (halted.current || blocked.current || frozen.current || saveDataRequested() || copies().backgroundReady() === 0) return;
      copies().noteIntent(destinationRef.current);
      void requestBackgroundSync().then((ok) => {
        if (!ok) setBackground((state) => ({ ...state, available: false }));
      });
    };
    document.addEventListener('visibilitychange', hidden);
    window.addEventListener('pagehide', hidden);
    return () => {
      document.removeEventListener('visibilitychange', hidden);
      window.removeEventListener('pagehide', hidden);
    };
  }, [background.available, copies]);

  // Progress from the worker: a file it finished shows as uploaded at once.
  useEffect(() => onWorkerMessage((message) => {
    if (message.type !== 'uploaded' || message.owner !== pageOwnerId() || message.batch !== batchRef.current) return;
    const tile = tilesRef.current.find((candidate) => candidate.item === message.item);
    if (!tile && removedItems.current.has(message.item)) {
      // Removed here while the worker finished it: it was never submitted, so
      // delete it, once the queue confirms the worker's marker for that media.
      const batchId = batchRef.current;
      void copies().finishedElsewhere().then((finished) => {
        if (finished.get(message.item)?.mediaId === message.mediaId) return deleteUnsubmitted(batchId, [message.mediaId]);
        return undefined;
      }).catch(() => {});
      return;
    }
    applyFinished(new Map([[message.item, { mediaId: message.mediaId, mediaUlid: message.mediaUlid }]]));
  }), [applyFinished, copies]);

  /** Tell the worker this batch changed (Stop, remove, discard, leave). */
  const nudgeWorker = useCallback((batchId = batchRef.current) => {
    const owner = pageOwnerId();
    if (backgroundOn.current && owner !== null) askWorkerToCheck(owner, batchId);
  }, []);

  /**
   * After the page returns (visible, restored, reconnected or woken), check
   * once with the server before resuming: one bounded read of the batch, not
   * a request per file. Files the server finished become uploaded without
   * sending them again. Live transfers are left alone; requests a suspension
   * left silent take their usual retry with a fresh signed URL; files that
   * failed transiently are retried a bounded number of times. Stop, Submit,
   * discard, removal and an account change all win: every step rechecks the
   * generation. Never submits, and never changes destination or privacy.
   */
  const reconcile = useCallback(async (returnedAt: number, resume = true): Promise<void> => {
    if (passJob.current) {
      if (!resume) checkAgain.current = true;
      return;
    }
    if (halted.current || frozen.current || blocked.current === 'account' || tilesRef.current.length === 0) return;
    // Offline, the online event starts the next pass.
    if (navigator.onLine === false) return;
    // A foreground event must not bypass the last Retry-After once a
    // request has exhausted its own retries. Coalesce events at the deadline.
    const deferResume = (): boolean => {
      const waitMs = resumeAfter.current - Date.now();
      if (waitMs <= 0) return false;
      window.clearTimeout(recheckTimer.current);
      recheckTimer.current = window.setTimeout(() => { void reconcileRef.current(Date.now()); }, Math.min(waitMs, 2_147_483_647));
      return true;
    };
    if (resume && deferResume()) return;
    const gen = generation.current;
    const batch = batchRef.current;
    const controller = new AbortController();
    passJob.current = controller;
    const current = (): boolean => !controller.signal.aborted && generation.current === gen && batchRef.current === batch
      && !halted.current && !frozen.current && blocked.current !== 'account';
    let resumed = 0;
    if (resume) {
      window.clearTimeout(settleTimer.current);
      resuming.current = false;
      setReconciling('checking');
    }
    try {
      // Live transfers get a moment to show they are alive; events arriving
      // meanwhile (show, online, pageshow) join this pass.
      if (resume) await wait(RETURN_GRACE_MS, controller.signal);
      if (!current() || document.visibilityState === 'hidden') return;

      // Files the worker finished while this page was away (#508).
      if (backgroundOn.current) {
        const elsewhere = await copies().finishedElsewhere();
        if (!current()) return;
        if (elsewhere.size > 0) applyFinished(elsewhere);
      }

      let signedBackIn = false;
      if (blocked.current === 'sign-in') {
        const session = await readSignedIn(controller.signal);
        if (!current() || session.ownerId === null) return;
        if (session.ownerId !== pageOwnerId() || !session.token) {
          block('account');
          return;
        }
        document.querySelector('meta[name="csrf-token"]')?.setAttribute('content', session.token);
        signedBackIn = true;
      }

      const signals = new Set([...uploads.current.values()].map(({ controller: upload }) => upload.signal));
      const stall = { signals, since: returnedAt, quietMs: STALE_AFTER_MS };
      const unresolved = tilesRef.current.some((tile) => tile.status === 'failed' && tile.reservation !== null);
      // An upload can finish while the read is in flight. Absence only means
      // anything for rows we already knew about when the read began.
      const known = new Set(tilesRef.current.flatMap((tile) => tile.media ? [tile.media.id]
        : tile.reservation ? [tile.reservation.mediaId] : []));
      const pending = signedBackIn || (resume && (countStalledRequests(stall) > 0 || tilesRef.current.some(resumable)));
      if (!known.size && !pending) return;

      let state: BatchState | null = null;
      if (known.size) {
        try {
          state = await readBatchState(batch, (summary) => unresolved || (summary?.submitted_count ?? 0) > knownSubmitted.current
            || (summary !== null && summary.not_submitted_count < known.size), controller.signal);
        } catch (error) {
          if (!current()) return;
          const status = error instanceof UploadHttpError ? error.status : null;
          if (status === 401 || status === 419) block('sign-in');
          // This batch exists for the owner who made it, and only for them.
          else if (status === 404) block('account');
          else {
            setNotice('check-failed');
            if (error instanceof UploadHttpError && error.retryAfter > 0) {
              resumeAfter.current = Math.max(resumeAfter.current, Date.now() + error.retryAfter);
            }
            if (rechecks.current < MAX_RECHECKS) {
              rechecks.current++;
              window.clearTimeout(recheckTimer.current);
              recheckTimer.current = window.setTimeout(() => { void reconcileRef.current(Date.now()); }, RECHECK_MS);
            }
          }
          return;
        }
        if (!current()) return;
        rechecks.current = 0;
        settle(state, known);
      }

      // Incomplete snapshots can prove a reservation is pending, never that
      // it is safe to retry a missing one.
      const canResume = (tile: GridTile): boolean => !tile.reservation || state?.rows?.get(tile.reservation.mediaId) === false;
      if (signedBackIn) {
        blocked.current = null;
        setNotice(null);
        update((items) => items.map((tile) => {
          if (tile.failure !== 'sign-in') return tile;
          if (!canResume(tile)) return { ...tile, failure: 'transient', error: 'Could not confirm this upload.' };
          return { ...tile, status: tile.reservation || tile.hash !== null ? 'waiting' : 'checking', error: null, failure: undefined };
        }));
        resumed++;
      } else {
        setNotice((previous) => previous === 'check-failed' ? null : previous);
      }
      // Another transfer could have been throttled while we read the batch.
      if (resume && !deferResume()) {
        resumed += expediteStalledRequests(stall);
        const ids = new Set(tilesRef.current.filter((tile) => resumable(tile) && canResume(tile)).map((tile) => tile.id));
        if (ids.size > 0) {
          update((items) => items.map((tile) => ids.has(tile.id)
            ? { ...tile, status: 'waiting', error: null, progress: 0, failure: undefined, autoResumes: (tile.autoResumes ?? 0) + 1 } : tile));
          resumed += ids.size;
        }
      }
    } catch {
      // Canceled by Stop, Submit, a new batch or leaving the page.
    } finally {
      if (passJob.current === controller) passJob.current = null;
      if (resume || resumed > 0) showResuming(resumed > 0 && generation.current === gen);
      poke();
      if (checkAgain.current) {
        checkAgain.current = false;
        void reconcileRef.current(Date.now(), false);
      }
    }

    /** Apply what the server holds, trusting only rows it returned. */
    function settle({ summary, rows, complete }: BatchState, known: ReadonlySet<number>): void {
      if (!rows) return;
      const finished: string[] = [];
      let gone = 0;
      update((items) => items.filter((tile) => {
        // Submitted or discarded elsewhere. Never create a fresh reservation.
        const id = tile.media?.id ?? (tile.status === 'failed' ? tile.reservation?.mediaId : undefined);
        if (!complete || id === undefined || !known.has(id) || rows.has(id)) return true;
        if (tile.reservation?.sessionKey) finished.push(tile.reservation.sessionKey);
        gone++;
        return false;
      }).map((tile) => {
        if (tile.status !== 'failed' || !tile.reservation || !rows.get(tile.reservation.mediaId)) return tile;
        // The server finished it; the response was lost.
        if (tile.reservation.sessionKey) finished.push(tile.reservation.sessionKey);
        return { ...tile, status: 'uploaded', progress: 100, error: null, failure: undefined, reservation: null,
          media: { id: tile.reservation.mediaId, ulid: tile.reservation.mediaUlid ?? null }, processing: tile.type === 'video' };
      }));
      finished.forEach(removeMultipartSession);
      if (summary && complete && summary.submitted_count > knownSubmitted.current) {
        const submitted = Math.min(gone, summary.submitted_count - knownSubmitted.current);
        knownSubmitted.current = summary.submitted_count;
        if (submitted) setAlreadySubmitted((count) => count + submitted);
      }
    }
  }, [update, poke, block, showResuming, copies, applyFinished]);
  useEffect(() => {
    reconcileRef.current = reconcile;
  });
  useForegroundReturn(tiles.length > 0, (returnedAt) => { void reconcile(returnedAt); });

  /** Hold recovery while Submit runs, and after it succeeds. */
  const freeze = useCallback((on: boolean) => {
    frozen.current = on;
    if (on) passJob.current?.abort();
  }, []);

  /** Check now: after a sign-in or a failed check, or (resume false, reading
   * only) after an interrupted Submit. */
  const recheck = useCallback((resume = true) => { void reconcile(Date.now(), resume); }, [reconcile]);

  const queue = useCallback((files: File[], paths: Map<File, string> | undefined, pairs: Map<File, LiveClipUpload>) => {
    const added = files.map((original): GridTile => {
      const file = normalizeMovie(original);
      const type = mediaTypeForFile(file);
      const clip = pairs.get(original) ?? null;
      return {
        id: nextId.current++, name: paths?.get(original) ?? original.name, file, liveClip: clip, type,
        status: type === null ? 'skipped' : 'checking', progress: 0, error: null, hash: null, reservation: null, media: null,
        skip: type === null ? { kind: 'unsupported' } : null, thumbnailUrl: null, durationMs: null, live: clip !== null, processing: false,
        item: type === null ? undefined : newUuid(),
      };
    });
    update((items) => [...items, ...added]);
    // Name them on this device, so a reopen can say which to choose again.
    copies().register(added.flatMap((tile): QueuedFile[] => tile.item && tile.file && tile.type
      ? [{ item: tile.item, name: tile.name, file: tile.file, clip: tile.liveClip, kind: tile.type }] : []));
  }, [update, copies]);

  /** Add files, keeping each Live Photo's still and clip as one tile. Pairing reads only file headers. */
  const addFiles = useCallback(async (files: File[], paths?: Map<File, string>): Promise<void> => {
    if (files.length === 0) return;
    if (!files.some(isStillCandidate) || !files.some(isClipCandidate)) {
      queue(files, paths, new Map());
      return;
    }
    const current = generation.current;
    setPairing((count) => count + 1);
    try {
      const { pairs, rest } = paths ? await pairLivePhotos(files, undefined, paths) : await pairLivePhotos(files);
      if (generation.current !== current || halted.current) return;
      const kept = new Set([...rest, ...pairs.map((pair) => pair.still)]);
      queue(files.filter((file) => kept.has(file)), paths, new Map(pairs.map((pair) => [pair.still, { file: pair.clip, contentId: pair.contentId }])));
    } finally {
      setPairing((count) => count - 1);
    }
  }, [queue]);

  /** Take a file out of this upload; an uploaded one is deleted (it was never submitted). */
  const remove = useCallback(async (ids: number[]): Promise<void> => {
    const removed = tilesRef.current.filter((tile) => ids.includes(tile.id));
    update((items) => items.filter((tile) => !ids.includes(tile.id)));
    for (const tile of removed) uploads.current.get(tile.id)?.controller.abort();
    const items = removed.flatMap((tile) => tile.item ? [tile.item] : []);
    items.forEach((item) => removedItems.current.add(item));
    const batchId = batchRef.current;
    await copies().forget(items);
    nudgeWorker(batchId);
    const mediaIds = removed.flatMap((tile) => tile.media && (tile.status === 'uploaded' || (tile.status === 'failed' && !tile.file)) ? [tile.media.id] : []);
    // A file the worker finished before the removal reached it is deleted too.
    if (backgroundOn.current && items.length > 0) {
      const elsewhere = await copies().finishedElsewhere();
      for (const item of items) {
        const done = elsewhere.get(item);
        if (!done) continue;
        // Deleted here; a late message from the worker deletes nothing more.
        removedItems.current.delete(item);
        if (!mediaIds.includes(done.mediaId)) mediaIds.push(done.mediaId);
      }
    }
    await deleteUnsubmitted(batchId, mediaIds);
    for (const tile of removed) {
      if (!tile.media && tile.reservation) await discardUploadReservation(tile.reservation);
    }
  }, [update, copies, nudgeWorker]);

  const retry = useCallback((ids?: number[]) => {
    if (blocked.current === 'account') return;
    // Try the same destination again, in case the site turned it back on;
    // the server refuses again if not.
    if (blocked.current === 'destination') {
      blocked.current = null;
      setNotice(null);
      setDestinationNotice(null);
      void copies().hold(false);
    }
    // Signed out: check the sign-in first, which resumes these files.
    if (blocked.current === 'sign-in') {
      void reconcileRef.current(Date.now());
      return;
    }
    update((items) => items.map((tile) => tile.status === 'failed' && tile.file && (!ids || ids.includes(tile.id))
      ? { ...tile, status: 'waiting', error: null, progress: 0, failure: undefined } : tile));
  }, [update, copies]);

  /** Stop every check and upload, and wait for each to settle. */
  const halt = useCallback(async (): Promise<void> => {
    halted.current = true;
    generation.current++;
    // The owner stopped or is leaving: the worker leaves this batch alone too.
    const batchId = batchRef.current;
    const held = copies().hold(true).then(() => nudgeWorker(batchId));
    checkJob.current?.abort();
    checkJob.current = null;
    passJob.current?.abort();
    window.clearTimeout(recheckTimer.current);
    const running = [...uploads.current.values()];
    for (const { controller } of running) controller.abort();
    await Promise.allSettled([held, ...running.map(({ done }) => done)]);
    uploads.current.clear();
  }, [copies, nudgeWorker]);

  const reset = useCallback((nextBatch = newUuid()) => {
    halted.current = false;
    if (blocked.current === 'destination') {
      blocked.current = null;
      setNotice(null);
      setDestinationNotice(null);
    }
    frozen.current = false;
    generation.current++;
    passJob.current?.abort();
    resumeAfter.current = 0;
    knownSubmitted.current = 0;
    setAlreadySubmitted(0);
    // Starting over (after a discard or with nothing uploaded) ends the old batch here too.
    copies().closeBatch(batchRef.current);
    copies().bind(nextBatch);
    removedItems.current.clear();
    batchRef.current = nextBatch;
    setBatch(nextBatch);
    setChoiceError(false);
    saveChoice.current = false;
    setStarted(false);
    update(() => []);
  }, [update, copies]);

  /** Delete this batch's files that were not submitted, then start a new batch. */
  const discard = useCallback(async (): Promise<void> => {
    await halt();
    copies().closeBatch(batchRef.current);
    nudgeWorker();
    for (let round = 0; round < DISCARD_ROUNDS; round++) {
      const response = await fetchWrapper.delete('/api/uploads/unsubmitted', { upload_batch: batchRef.current }) as { deleted_count?: number; remaining?: number };
      if (response?.remaining === 0) break;
      if (!response?.deleted_count || round === DISCARD_ROUNDS - 1) throw new Error('Some uploads remain private. Try discarding again.');
    }
    reset();
  }, [halt, reset, copies, nudgeWorker]);

  /** Continue a batch uploaded earlier: its files become tiles, and new files join it. */
  const adopt = useCallback((uploadBatch: string, items: MediaItem[], needsDestination = false, submitted = 0) => {
    halted.current = false;
    frozen.current = false;
    generation.current++;
    passJob.current?.abort();
    resumeAfter.current = 0;
    knownSubmitted.current = submitted;
    setAlreadySubmitted(0);
    copies().bind(uploadBatch);
    // Continuing: the worker may help with this batch again.
    void copies().hold(false, uploadBatch);
    removedItems.current.clear();
    batchRef.current = uploadBatch;
    setBatch(uploadBatch);
    setChoiceError(false);
    saveChoice.current = needsDestination;
    setStarted(true);
    update(() => items.map((media): GridTile => {
      const ready = media.upload_status === 'ready';
      return {
        id: nextId.current++, name: media.uploader_only?.source_path ?? media.original_filename ?? media.title ?? 'Upload', file: null, liveClip: null, type: media.type,
        status: ready ? 'uploaded' : 'failed', progress: ready ? 100 : 0,
        error: ready ? null : 'This file did not finish uploading. Add it again to finish, or remove it.',
        hash: null, reservation: null, media: { id: media.id, ulid: media.ulid }, skip: null,
        thumbnailUrl: media.thumbnail_url, durationMs: media.video_duration_ms ?? null, live: !!media.live,
        processing: media.type === 'video' && media.video?.status === 'processing',
      };
    }));
  }, [update, copies]);

  /**
   * After adopt(): bring back this batch's files kept on this device. Rows
   * are the server's unsubmitted media (id to ready), or null for a batch
   * that never reached the server. A kept file with an unfinished row takes
   * that row's tile and resumes it; one never reserved is checked like a
   * new selection. Returns the names that have to be selected again.
   */
  const restoreLocal = useCallback(async (rows: ReadonlyMap<number, boolean> | null): Promise<string[]> => {
    const gen = generation.current;
    const { files, reselect } = await copies().restore(rows);
    if (gen !== generation.current) return [];
    if (files.length > 0) {
      update((items) => {
        const byMedia = new Map(files.flatMap((restored) => restored.mediaId === null ? [] : [[restored.mediaId, restored] as const]));
        const merged = new Set<string>();
        const next = items.map((tile): GridTile => {
          const restored = tile.media && tile.status === 'failed' && tile.file === null ? byMedia.get(tile.media.id) : undefined;
          if (!restored || !tile.media) return tile;
          merged.add(restored.item);
          return {
            ...tile, name: restored.name, file: restored.file, liveClip: restored.clip, live: restored.clip !== null, hash: restored.hash,
            status: 'waiting', error: null, failure: undefined, media: null, item: restored.item, restored: true,
            // Release the unfinished row first; a finished one counts as uploaded.
            reservation: { mediaId: tile.media.id, sessionKey: null, mediaUlid: tile.media.ulid },
          };
        });
        return [...next, ...files.filter((restored) => !merged.has(restored.item)).map((restored) => restoredTile(nextId.current++, restored))];
      });
    }
    return reselect;
  }, [update, copies]);

  /** Submitted: the local copies of this batch are no longer needed. */
  const closeLocal = useCallback(() => { copies().closeBatch(batchRef.current); }, [copies]);

  /** The owner's "Clear local copies". Uploads and drafts are untouched. */
  const clearLocal = useCallback(() => copies().clear(), [copies]);
  /** Submit was refused because the destination's feature is off. */
  const pauseForDestination = useCallback((explanation: string | null) => block('destination', explanation), [block]);

  /** The device queue's in-memory counters, for the opt-in #510 readout only. */
  const localStats = useCallback(() => copies().stats(), [copies]);

  /** Undo a halt that did not end in a reset (a failed discard). */
  const resume = useCallback(() => {
    halted.current = false;
    void copies().hold(false);
    // halt() invalidated the old workers, so their abort handlers cannot
    // clear an in-flight tile. Leave those files available for explicit retry.
    update((items) => items.map((tile) => tile.status === 'preparing' || tile.status === 'uploading'
      ? { ...tile, status: 'failed', progress: 0, error: 'Stopped before it finished.', failure: 'stopped' }
      : tile));
  }, [update, copies]);

  return {
    tiles, batch, started, choiceError, pairing: pairing > 0, reconciling, notice, destinationNotice, alreadySubmitted, local, background,
    addFiles, remove, retry, halt, discard, reset, adopt, resume, freeze, recheck, restoreLocal, closeLocal, clearLocal, pauseForDestination, localStats,
  };
}
