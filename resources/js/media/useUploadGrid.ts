import { useCallback, useEffect, useRef, useState } from 'react';

import { fetchWrapper } from '@/fetchWrapper';
import { folderSourcePath } from '@/media/folderSelection';
import { computeFileHash } from '@/media/imageProcessing';
import { isClipCandidate, isStillCandidate, pairLivePhotos } from '@/media/livePhoto';
import { type MediaItem, mediaTypeForFile } from '@/media/types';
import { newUuid } from '@/media/uploadGridApi';
import {
  discardUploadReservation,
  type LiveClipUpload,
  type ServerUploadDestination,
  UploadAttemptError,
  type UploadedMedia,
  uploadMediaFile,
  type UploadReservation,
} from '@/media/uploadMediaFile';
import { type DuplicateMatch, findPrivateUploadDuplicates } from '@/media/uploadRequest';

/** Files uploading at once: one preparing while another sends bytes. */
const UPLOAD_CONCURRENCY = 2;
/** The server checks at most this many hashes per call. */
const CHECK_BATCH = 100;
/** The server deletes at most 500 per call; a few rounds cover any batch. */
const DISCARD_ROUNDS = 20;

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

function bestMatch(matches: DuplicateMatch[] | undefined): DuplicateMatch | null {
  return matches?.find((match) => match.reusable) ?? matches?.[0] ?? null;
}

const BUSY: ReadonlySet<TileStatus> = new Set(['checking', 'waiting', 'preparing', 'uploading']);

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
        const media = await uploadMediaFile({
          file, title: titleFor(file), liveClip: tile.liveClip, checkedHash: tile.hash, reservation: tile.reservation,
          // A tile's name is its folder path when it came from a folder.
          sourcePath: folderSourcePath(tile.name),
          destination: { kind: 'private', uploadBatch: batchRef.current, destination: target },
          signal: controller.signal,
          onThumbnail: (preview) => { if (generation.current === generationAtStart) patch(tile.id, { preview }); },
          onDuration: (durationMs) => { if (generation.current === generationAtStart) patch(tile.id, { durationMs }); },
          onProgress: (phase, percent) => {
            const progress = Math.round(percent);
            if (generation.current !== generationAtStart || (progress === lastProgress && phase === lastPhase)) return;
            lastPhase = phase;
            lastProgress = progress;
            patch(tile.id, { status: phase, progress });
          },
        });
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
        patch(tile.id, {
          status: 'failed', progress: 0,
          error: canceled ? 'Stopped before it finished.' : error instanceof Error ? error.message : 'Upload failed.',
          reservation: error instanceof UploadAttemptError ? error.reservation : null,
        });
      } finally {
        uploads.current.delete(tile.id);
        poke();
      }
    })();
    uploads.current.set(tile.id, { controller, done });
  }, [patch, update, poke]);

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
    if (halted.current) return;
    if (checkJob.current === null && tilesRef.current.some((tile) => tile.status === 'checking')) void runCheck(target);
    for (const tile of tilesRef.current) {
      if (uploads.current.size >= UPLOAD_CONCURRENCY) break;
      if (tile.status === 'waiting' && !uploads.current.has(tile.id)) startUpload(tile, target);
    }
  }, [tiles, wake, destinationKey, runCheck, startUpload]);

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
    for (const { controller } of uploads.current.values()) controller.abort();
  }, []);

  const queue = useCallback((files: File[], paths: Map<File, string> | undefined, pairs: Map<File, LiveClipUpload>) => {
    update((items) => [...items, ...files.map((original): GridTile => {
      const file = normalizeMovie(original);
      const type = mediaTypeForFile(file);
      const clip = pairs.get(original) ?? null;
      return {
        id: nextId.current++, name: paths?.get(original) ?? original.name, file, liveClip: clip, type,
        status: type === null ? 'skipped' : 'checking', progress: 0, error: null, hash: null, reservation: null, media: null,
        skip: type === null ? { kind: 'unsupported' } : null, thumbnailUrl: null, durationMs: null, live: clip !== null, processing: false,
      };
    })]);
  }, [update]);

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
    const mediaIds = removed.flatMap((tile) => tile.media && (tile.status === 'uploaded' || (tile.status === 'failed' && !tile.file)) ? [tile.media.id] : []);
    await deleteUnsubmitted(batchRef.current, mediaIds);
    for (const tile of removed) {
      if (!tile.media && tile.reservation) await discardUploadReservation(tile.reservation);
    }
  }, [update]);

  const retry = useCallback((ids?: number[]) => {
    update((items) => items.map((tile) => tile.status === 'failed' && tile.file && (!ids || ids.includes(tile.id))
      ? { ...tile, status: 'waiting', error: null, progress: 0 } : tile));
  }, [update]);

  /** Stop every check and upload, and wait for each to settle. */
  const halt = useCallback(async (): Promise<void> => {
    halted.current = true;
    generation.current++;
    checkJob.current?.abort();
    checkJob.current = null;
    const running = [...uploads.current.values()];
    for (const { controller } of running) controller.abort();
    await Promise.allSettled(running.map(({ done }) => done));
    uploads.current.clear();
  }, []);

  const reset = useCallback((nextBatch = newUuid()) => {
    halted.current = false;
    generation.current++;
    batchRef.current = nextBatch;
    setBatch(nextBatch);
    setChoiceError(false);
    saveChoice.current = false;
    setStarted(false);
    update(() => []);
  }, [update]);

  /** Delete this batch's files that were not submitted, then start a new batch. */
  const discard = useCallback(async (): Promise<void> => {
    await halt();
    for (let round = 0; round < DISCARD_ROUNDS; round++) {
      const response = await fetchWrapper.delete('/api/uploads/unsubmitted', { upload_batch: batchRef.current }) as { deleted_count?: number; remaining?: number };
      if (response?.remaining === 0) break;
      if (!response?.deleted_count || round === DISCARD_ROUNDS - 1) throw new Error('Some uploads remain private. Try discarding again.');
    }
    reset();
  }, [halt, reset]);

  /** Continue a batch uploaded earlier: its files become tiles, and new files join it. */
  const adopt = useCallback((uploadBatch: string, items: MediaItem[], needsDestination = false) => {
    halted.current = false;
    generation.current++;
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
  }, [update]);

  /** Undo a halt that did not end in a reset (a failed discard). */
  const resume = useCallback(() => {
    halted.current = false;
    // halt() invalidated the old workers, so their abort handlers cannot
    // clear an in-flight tile. Leave those files available for explicit retry.
    update((items) => items.map((tile) => tile.status === 'preparing' || tile.status === 'uploading'
      ? { ...tile, status: 'failed', progress: 0, error: 'Stopped before it finished.' }
      : tile));
  }, [update]);

  return { tiles, batch, started, choiceError, pairing: pairing > 0, addFiles, remove, retry, halt, discard, reset, adopt, resume };
}
