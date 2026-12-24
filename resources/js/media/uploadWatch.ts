import { t } from '@/lib/i18n';

/**
 * Upload requests in flight, so the page can tell a live transfer from one a
 * suspended phone left behind. Each request keeps its own inactivity watchdog;
 * this only lets the page trip that watchdog early after returning to the
 * foreground. Tripping is the same internal failure the watchdog reports
 * (408, retried with the request's own budget), never a cancellation.
 */
interface WatchedRequest {
  signal: AbortSignal | undefined;
  /** Wall-clock time of the last byte progress, or the start for a JSON request. */
  lastActivityAt: number;
  stall: () => void;
}

const inFlight = new Set<WatchedRequest>();

export interface RequestWatch {
  touch: () => void;
  done: () => void;
}

export function watchRequest(signal: AbortSignal | undefined, stall: () => void): RequestWatch {
  const entry: WatchedRequest = { signal, lastActivityAt: Date.now(), stall };
  inFlight.add(entry);
  return {
    touch: () => { entry.lastActivityAt = Date.now(); },
    done: () => { inFlight.delete(entry); },
  };
}

export interface StallQuery {
  /** Only requests made for these uploads. */
  signals: ReadonlySet<AbortSignal>;
  /** The page came back at this time; anything heard from since is alive. */
  since: number;
  /** And silent for at least this long in total. */
  quietMs: number;
}

function stalled({ signals, since, quietMs }: StallQuery, now: number): WatchedRequest[] {
  return [...inFlight].filter((entry) => entry.signal !== undefined && signals.has(entry.signal) && !entry.signal.aborted
    && entry.lastActivityAt < since && now - entry.lastActivityAt >= quietMs);
}

/** How many requests a suspension left silent. Reads only. */
export function countStalledRequests(query: StallQuery): number {
  return stalled(query, Date.now()).length;
}

/** Report silent requests as stalled now instead of when their timer catches up. */
export function expediteStalledRequests(query: StallQuery): number {
  const found = stalled(query, Date.now());
  for (const entry of found) {
    inFlight.delete(entry);
    entry.stall();
  }
  return found.length;
}

/** The reason an internal restart gives an AbortController. Unlike Stop, a
 * pause keeps the reservation and any confirmed multipart parts. */
export const UPLOAD_PAUSED = t('Upload paused.');

export function pauseReason(): DOMException {
  return new DOMException(UPLOAD_PAUSED, 'AbortError');
}

export function isPaused(signal: AbortSignal | undefined): boolean {
  return signal?.aborted === true && signal.reason instanceof DOMException && signal.reason.message === UPLOAD_PAUSED;
}
