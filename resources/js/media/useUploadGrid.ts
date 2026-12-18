import { useCallback, useEffect, useRef, useState } from 'react';

import { fetchWrapper } from '@/fetchWrapper';
import { folderSourcePath } from '@/media/folderSelection';
import { computeFileHash } from '@/media/imageProcessing';
import { isClipCandidate, isStillCandidate, pairLivePhotos } from '@/media/livePhoto';
import { LocalCopies, type LocalSnapshot, type QueuedFile, type RestoredFile } from '@/media/localUploadQueue';
import { type MediaItem, mediaTypeForFile } from '@/media/types';
import { removeMultipartSession } from '@/media/upload';
import { type BatchState, newUuid, pageOwnerId, readBatchState, readSignedIn } from '@/media/uploadGridApi';
import {
  discardUploadReservation,
  type LiveClipUpload,
  type ServerUploadDestination,
  UploadAttemptError,
  type UploadedMedia,
  uploadMediaFile,
  type UploadReservation,
} from '@/media/uploadMediaFile';
import { type DuplicateMatch, findPrivateUploadDuplicates, UploadHttpError } from '@/media/uploadRequest';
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

/** Why a file stopped: only a transient failure resumes without a click. */
export type FailureKind = 'transient' | 'permanent' | 'stopped' | 'sign-in' | 'account';

export type ReconcileState = 'idle' | 'checking' | 'resuming';

/** Something the owner has to know or do before uploads continue. */
export type UploadNotice = 'sign-in' | 'account' | 'check-failed' | null;

const BLOCKED_MESSAGES = {
  'sign-in': 'Paused until you sign in again.',
  account: 'Not uploaded. This browser is now signed in to a different account.',
} as const;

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

/** A kept original's transfer also holds the device queue's claim, which a worker can see. */
async function withClaim<T>(copies: LocalCopies, item: string | undefined, signal: AbortSignal, run: (claim: string | null) => Promise<T>): Promise<T> {
  const claim = item ? await copies.claim(item, signal) : null;
  try {
    return await run(claim?.token ?? null);
  } finally {
    claim?.release();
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
  const blocked = useRef<'sign-in' | 'account' | null>(null);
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
   * confirmed part. Files not yet sent stay on the page. */
  const block = useCallback((kind: 'sign-in' | 'account') => {
    if (blocked.current === 'account') return;
    blocked.current = kind;
    setNotice(kind);
    checkJob.current?.abort();
    checkJob.current = null;
    for (const { controller } of uploads.current.values()) controller.abort(pauseReason());
    update((items) => items.map((tile) => tile.status === 'checking' || tile.status === 'waiting'
      ? { ...tile, status: 'failed', progress: 0, error: BLOCKED_MESSAGES[kind], failure: kind } : tile));
    // Another account on this device must never get this one's files.
    if (kind === 'account') copies().forgetOwner();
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
        const media = await claimFile(tile.hash, controller.signal, () => withClaim(copies(), tile.item, controller.signal, (claim) => uploadMediaFile({
          file, title: titleFor(file), liveClip: tile.liveClip, checkedHash: tile.hash, reservation: tile.reservation,
          // A tile's name is its folder path when it came from a folder.
          sourcePath: folderSourcePath(tile.name),
          destination: { kind: 'private', uploadBatch: batchRef.current, destination: target },
          signal: controller.signal,
          onThumbnail: (preview) => { if (generation.current === generationAtStart) patch(tile.id, { preview }); },
          onDuration: (durationMs) => { if (generation.current === generationAtStart) patch(tile.id, { durationMs }); },
          onReserved: (reserved) => { if (tile.item && generation.current === generationAtStart) copies().noteReservation(tile.item, reserved, claim); },
          onProgress: (phase, percent) => {
            const progress = Math.round(percent);
            if (generation.current !== generationAtStart) return;
            if (resuming.current && phase === 'uploading' && percent > 0) showResuming(false);
            if (progress === lastProgress && phase === lastPhase) return;
            lastPhase = phase;
            lastProgress = progress;
            patch(tile.id, { status: phase, progress });
          },
        })));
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
            reservedEvent: tile.type === 'photo' && !tile.reservation && target?.kind === 'event' ? target.ulid : undefined, media, processing: other.type === 'video' }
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
        const canceled = error instanceof UploadAttemptError ? error.canceled : error instanceof DOMException && error.name === 'AbortError';
        // A pause (sign-in or account change) is not the owner's Stop.
        const pausedAs = isPaused(controller.signal) ? blocked.current : null;
        const status = error instanceof UploadAttemptError ? error.status : null;
        const failure: FailureKind = pausedAs ?? (canceled ? 'stopped' : failureKind(status));
        const reservation = error instanceof UploadAttemptError ? error.reservation : null;
        if (failure === 'transient' && error instanceof UploadAttemptError && error.retryAfter > 0) {
          resumeAfter.current = Math.max(resumeAfter.current, Date.now() + error.retryAfter);
        }
        patch(tile.id, {
          status: 'failed', progress: 0,
          error: pausedAs ? BLOCKED_MESSAGES[pausedAs] : canceled ? 'Stopped before it finished.' : error instanceof Error ? error.message : 'Upload failed.',
          reservation, failure,
        });
        if (failure === 'sign-in' && !pausedAs) block('sign-in');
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
    checkedDestination.current = destinationKey;
    checkedIdentity.current = characterId;
    checkJob.current?.abort();
    checkJob.current = null;
    update((items) => items.map((tile) => tile.status === 'waiting' || (tile.status === 'skipped' && tile.skip?.kind !== 'unsupported')
      ? { ...tile, status: 'checking', skip: null } : tile));
  }, [destinationKey, characterId, started, update]);

  // Check and upload whatever is ready, whenever the queue or destination changes.
  useEffect(() => {
    const target = destinationRef.current;
    if (halted.current || blocked.current) return;
    if (checkJob.current === null && tilesRef.current.some((tile) => tile.status === 'checking')) void runCheck(target);
    for (const tile of tilesRef.current) {
      if (uploads.current.size >= UPLOAD_CONCURRENCY) break;
      if (tile.status === 'waiting' && !uploads.current.has(tile.id)) startUpload(tile, target);
    }
    copies().kick();
  }, [tiles, wake, destinationKey, runCheck, startUpload, copies]);

  // A local original goes as soon as its file is settled: uploaded or a
  // definitive duplicate. A kept file that turns out to be this upload's own
  // repeat after a reopen leaves the grid too.
  useEffect(() => {
    const settled = tiles.flatMap((tile) => tile.item && (tile.status === 'uploaded' || (tile.status === 'skipped' && tile.skip?.kind !== 'unsupported')) ? [tile.item] : []);
    if (settled.length > 0) copies().forget(settled);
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
  }, [update, poke, block, showResuming]);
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
    copies().forget(removed.flatMap((tile) => tile.item ? [tile.item] : []));
    const mediaIds = removed.flatMap((tile) => tile.media && (tile.status === 'uploaded' || (tile.status === 'failed' && !tile.file)) ? [tile.media.id] : []);
    await deleteUnsubmitted(batchRef.current, mediaIds);
    for (const tile of removed) {
      if (!tile.media && tile.reservation) await discardUploadReservation(tile.reservation);
    }
  }, [update, copies]);

  const retry = useCallback((ids?: number[]) => {
    if (blocked.current === 'account') return;
    // Signed out: check the sign-in first, which resumes these files.
    if (blocked.current === 'sign-in') {
      void reconcileRef.current(Date.now());
      return;
    }
    update((items) => items.map((tile) => tile.status === 'failed' && tile.file && (!ids || ids.includes(tile.id))
      ? { ...tile, status: 'waiting', error: null, progress: 0, failure: undefined } : tile));
  }, [update]);

  /** Stop every check and upload, and wait for each to settle. */
  const halt = useCallback(async (): Promise<void> => {
    halted.current = true;
    generation.current++;
    checkJob.current?.abort();
    checkJob.current = null;
    passJob.current?.abort();
    window.clearTimeout(recheckTimer.current);
    const running = [...uploads.current.values()];
    for (const { controller } of running) controller.abort();
    await Promise.allSettled(running.map(({ done }) => done));
    uploads.current.clear();
  }, []);

  const reset = useCallback((nextBatch = newUuid()) => {
    halted.current = false;
    frozen.current = false;
    generation.current++;
    passJob.current?.abort();
    resumeAfter.current = 0;
    knownSubmitted.current = 0;
    setAlreadySubmitted(0);
    // Starting over (after a discard or with nothing uploaded) ends the old batch here too.
    copies().closeBatch(batchRef.current);
    copies().bind(nextBatch);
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
    for (let round = 0; round < DISCARD_ROUNDS; round++) {
      const response = await fetchWrapper.delete('/api/uploads/unsubmitted', { upload_batch: batchRef.current }) as { deleted_count?: number; remaining?: number };
      if (response?.remaining === 0) break;
      if (!response?.deleted_count || round === DISCARD_ROUNDS - 1) throw new Error('Some uploads remain private. Try discarding again.');
    }
    reset();
  }, [halt, reset, copies]);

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

  /** Undo a halt that did not end in a reset (a failed discard). */
  const resume = useCallback(() => {
    halted.current = false;
    // halt() invalidated the old workers, so their abort handlers cannot
    // clear an in-flight tile. Leave those files available for explicit retry.
    update((items) => items.map((tile) => tile.status === 'preparing' || tile.status === 'uploading'
      ? { ...tile, status: 'failed', progress: 0, error: 'Stopped before it finished.', failure: 'stopped' }
      : tile));
  }, [update]);

  return {
    tiles, batch, started, choiceError, pairing: pairing > 0, reconciling, notice, alreadySubmitted, local,
    addFiles, remove, retry, halt, discard, reset, adopt, resume, freeze, recheck, restoreLocal, closeLocal, clearLocal,
  };
}
