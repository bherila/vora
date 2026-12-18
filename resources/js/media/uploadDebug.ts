import { type QueueLimits, type QueueStats } from '@/media/uploadQueueStore';

/**
 * An opt-in, local-only switch for the #510 upload measurements. Off unless
 * someone sets it on this browser: `?upload-debug=1` (readout only),
 * `?upload-debug=off` (no local copies, the baseline) or
 * `?upload-debug=25|50|100` (a smaller or default byte budget, in MiB). The
 * query is kept in localStorage so a reopened page measures the same thing;
 * `?upload-debug=clear` removes it. Nothing is sent anywhere or logged: the
 * readout only shows counters and the storage estimate to the person holding
 * the phone.
 */
export const UPLOAD_DEBUG_KEY = 'vora:upload-debug';
export const UPLOAD_DEBUG_PARAM = 'upload-debug';

/** The only budgets an experiment may choose. Larger never; the default is 100. */
export const UPLOAD_DEBUG_BUDGETS_MIB = [25, 50, 100] as const;
export type UploadDebugBudget = (typeof UPLOAD_DEBUG_BUDGETS_MIB)[number];

export type UploadDebugMode =
  | { persistence: 'off' }
  | { persistence: 'on'; budgetMiB: UploadDebugBudget | null };

const MIB = 1024 * 1024;

/** A flag value, or null for anything not exactly one of the accepted values. */
export function parseUploadDebug(value: string | null | undefined): UploadDebugMode | null {
  const flag = value?.trim().toLowerCase();
  switch (flag) {
    case '1':
    case 'on':
      return { persistence: 'on', budgetMiB: null };
    case 'off':
      return { persistence: 'off' };
    case '25':
    case '50':
    case '100':
      return { persistence: 'on', budgetMiB: Number(flag) as UploadDebugBudget };
    default:
      return null;
  }
}

/** The value to store for a mode, so a reopened page reads the same one. */
function serialize(mode: UploadDebugMode): string {
  return mode.persistence === 'off' ? 'off' : mode.budgetMiB === null ? '1' : String(mode.budgetMiB);
}

interface DebugSources {
  search: string;
  storage: Pick<Storage, 'getItem' | 'setItem' | 'removeItem'> | null;
}

function browserSources(): DebugSources | null {
  if (typeof window === 'undefined') return null;
  let storage: Storage | null = null;
  try {
    storage = window.localStorage;
  } catch { /* Blocked storage: the query still works for this load. */ }
  return { search: window.location?.search ?? '', storage };
}

/**
 * This page's mode, or null (the normal app). A query sets or clears the
 * stored flag; otherwise the stored flag applies. Never throws.
 */
export function readUploadDebug(sources: DebugSources | null = browserSources()): UploadDebugMode | null {
  if (!sources) return null;
  const { storage } = sources;
  const param = new URLSearchParams(sources.search).get(UPLOAD_DEBUG_PARAM);
  try {
    if (param !== null && param.trim().toLowerCase() === 'clear') {
      storage?.removeItem(UPLOAD_DEBUG_KEY);
      return null;
    }
    const fromQuery = parseUploadDebug(param);
    if (fromQuery) {
      storage?.setItem(UPLOAD_DEBUG_KEY, serialize(fromQuery));
      return fromQuery;
    }
    return parseUploadDebug(storage?.getItem(UPLOAD_DEBUG_KEY));
  } catch {
    return parseUploadDebug(param);
  }
}

/** The queue limits an experiment overrides: both byte budgets, nothing else. */
export function debugQueueLimits(mode: UploadDebugMode | null): Partial<QueueLimits> | undefined {
  if (mode?.persistence !== 'on' || mode.budgetMiB === null) return undefined;
  const bytes = mode.budgetMiB * MIB;
  return { originBytes: bytes, batchAttemptBytes: bytes };
}

export function describeUploadDebug(mode: UploadDebugMode): string {
  if (mode.persistence === 'off') return 'local copies off (baseline)';
  return mode.budgetMiB === null ? 'local copies on, default budget' : `local copies on, ${mode.budgetMiB} MiB budget`;
}

export interface TileCounts {
  total: number;
  uploading: number;
  uploaded: number;
  failed: number;
}

/** Timestamps (ms since the readout opened) of the first time each was seen. */
export interface DebugMarks {
  selected: number | null;
  firstUpload: number | null;
  firstStored: number | null;
  allUploaded: number | null;
}

export interface DebugReading {
  mode: UploadDebugMode;
  tiles: TileCounts;
  /** Files and bytes this batch keeps on the device now. */
  kept: { files: number; bytes: number };
  stats: QueueStats | null;
  estimate: { usage: number | null; quota: number | null; peakUsage: number | null };
  frames: { stalls: number; longestMs: number };
  marks: DebugMarks;
}

/** Record each mark once, the first time its condition is seen. */
export function nextMarks(marks: DebugMarks, tiles: TileCounts, keptFiles: number, now: number): DebugMarks {
  return {
    selected: marks.selected ?? (tiles.total > 0 ? now : null),
    firstUpload: marks.firstUpload ?? (tiles.uploading + tiles.uploaded > 0 ? now : null),
    firstStored: marks.firstStored ?? (keptFiles > 0 ? now : null),
    allUploaded: marks.allUploaded ?? (tiles.total > 0 && tiles.uploaded === tiles.total ? now : null),
  };
}

function mb(bytes: number | null | undefined): string {
  return bytes === null || bytes === undefined ? 'n/a' : `${(bytes / 1_000_000).toFixed(1)} MB`;
}

function since(marks: DebugMarks, mark: keyof DebugMarks): string {
  const at = marks[mark];
  return at === null || marks.selected === null ? 'n/a' : `${((at - marks.selected) / 1000).toFixed(1)} s`;
}

/**
 * The readout as plain lines, for the screen and the copy button. Counts,
 * byte totals and times only: never a file name, type, hash, id or URL.
 */
export function formatDebugReading(reading: DebugReading): string[] {
  const { stats, estimate, tiles, kept, frames } = reading;
  const refused = stats ? Object.entries(stats.refused).map(([reason, count]) => `${reason} ${count}`).join(', ') : '';
  return [
    `Mode: ${describeUploadDebug(reading.mode)}`,
    `Files: ${tiles.total} selected, ${tiles.uploading} uploading, ${tiles.uploaded} uploaded, ${tiles.failed} failed`,
    `Kept now: ${kept.files} files, ${mb(kept.bytes)}`,
    `Attempted writes: ${stats ? mb(stats.attemptedBytes) : 'n/a'}; stored ${stats ? mb(stats.storedBytes) : 'n/a'}; peak staged ${stats ? mb(stats.peakStagedBytes) : 'n/a'}`,
    `Quota errors: ${stats?.quotaErrors ?? 'n/a'}; refusals: ${refused || 'none'}`,
    `Storage estimate: ${mb(estimate.usage)} used of ${mb(estimate.quota)}; peak ${mb(estimate.peakUsage)}`,
    `Frame stalls over 50 ms: ${frames.stalls}; longest ${Math.round(frames.longestMs)} ms`,
    `Times: selection to first upload ${since(reading.marks, 'firstUpload')}; first kept ${since(reading.marks, 'firstStored')}; all uploaded ${since(reading.marks, 'allUploaded')}`,
  ];
}
