import { Download } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { AccountFilterNotice, type FilteredAccount } from '@/admin/AccountFilterNotice';
import { AdminPage } from '@/admin/AdminPage';
import { ExploreSettingsCard } from '@/admin/ExploreSettingsCard';
import { HeifOriginalReview } from '@/admin/HeifOriginalReview';
import { adminReviewUrl, type ModerationAction, reviewRequest, runReviewBatch } from '@/admin/mediaReview';
import { MediaReviewControls, RejectMediaButton } from '@/admin/MediaReviewControls';
import { MediaTagSettings } from '@/admin/MediaTagSettings';
import { similarityLabel, statusLabel } from '@/admin/status-labels';
import { accountHref, readUrlAccount, readUrlFilter, writeUrlFilter } from '@/admin/url-filters';
import { ProtectedImage } from '@/components/protected-image';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { fetchWrapper } from '@/fetchWrapper';
import { moduleEnabled } from '@/instance';
import { audienceName } from '@/lib/audience';
import { t, tc } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { CroppedImage } from '@/media/CroppedImage';
import { isHeifMimeType } from '@/media/heifPhoto';
import { HlsVideoPlayer } from '@/media/HlsVideoPlayer';
import { withLivePlayback } from '@/media/LivePhotoView';
import { MediaPlayer } from '@/media/MediaPlayer';
import { mediaTypeLabel } from '@/media/types';
import { type AdminMediaItem, formatBytes, type ModerationStatusValue, type PagedResponse } from '@/media/types';

/** A moderation status, everything, or the photos with a solid border (boldest crop first). */
type StatusFilter = ModerationStatusValue | 'all' | 'borders';

const FILTERS: StatusFilter[] = ['pending', 'requested', 'hidden', 'approved', 'rejected', 'all', 'borders'];


interface DuplicateScanStatus {
  truncated: boolean;
  scanned_media_count: number;
  scan_limit: number;
}

interface AdminMediaResponse extends PagedResponse<AdminMediaItem> {
  duplicate_scan?: DuplicateScanStatus;
  /** Videos awaiting review whose review copy is still being made (not listed yet). */
  preparing_videos?: number;
  /** Rows whose worker results the server is reading in the background. */
  refreshing?: number[];
  /** What the app does with solid photo borders (MEDIA_PHOTO_BORDERS). */
  photo_border_mode?: 'off' | 'detect' | 'on';
  filtered_user?: FilteredAccount | null;
}

interface ModerateResponse {
  data: AdminMediaItem & { refreshing?: boolean };
}

/** A refused moderation; a changed review copy comes with the row as it is now. */
interface ModerateRefusal {
  message?: string;
  code?: string;
  data?: AdminMediaItem & { refreshing?: boolean };
}

interface ProcessingState {
  id: number;
  /** A worker result (stream, PDQ hash) is still expected for this row. */
  pending: boolean;
  video: AdminMediaItem['video'];
  duplicate_of_media_id: number | null;
  cross_account_duplicates?: AdminMediaItem['cross_account_duplicates'];
  /** Read with the PDQ hash, so a photo's border can appear once it resolves. */
  border_crop?: AdminMediaItem['border_crop'];
}

export { BULK_CONCURRENCY } from '@/admin/mediaReview';

/** The status a moderation is expected to leave, shown before the server answers. */
const EXPECTED_STATUS: Record<ModerationAction, ModerationStatusValue> = { approve: 'approved', reject: 'rejected', hide: 'hidden', restore: 'approved', keep_hidden: 'hidden' };

/**
 * The work queue's Media link leaves out the uploads Events lists for review,
 * so nothing is counted twice. It stays in the address when the status changes.
 */
function leavesOutEventQueue(): boolean {
  return moduleEnabled('events') && readUrlFilter('events', ['show', 'hide'], 'show') === 'hide';
}

/** This list with the Event queue's uploads back in. */
function withEventQueueHref(filter: StatusFilter, uploaderId: number | null): string {
  const params = new URLSearchParams();
  if (filter !== 'pending') params.set('status', filter);
  if (uploaderId !== null) params.set('user_id', String(uploaderId));
  return `/admin/media${params.size > 0 ? `?${params}` : ''}`;
}

function restricted(item: AdminMediaItem): boolean {
  return item.moderation_status === 'hidden' || item.moderation_status === 'requested';
}

/** How often, and how many times, to re-check rows refreshing in the background. */
export const PROCESSING_POLL_MS = 8000;
export const PROCESSING_POLL_ATTEMPTS = 6;
/** Checks for videos whose review copy is made, every PROCESSING_POLL_MS (about two minutes). */
export const PREPARING_POLL_ATTEMPTS = 15;
/** Most list pages one check reads to find every held row. */
export const PREPARING_READ_LIMIT = 10;
/** The processing-state endpoint's limit (MediaProcessingRefresh::MAX_PER_REFRESH). */
export const PROCESSING_STATE_BATCH = 50;

function matchesFilter(item: AdminMediaItem, filter: StatusFilter): boolean {
  if (filter === 'borders') {
    // Rejected photos leave the list: their borders are never shown.
    return item.border_crop != null && item.moderation_status !== 'rejected';
  }
  return filter === 'all' || item.moderation_status === filter;
}

// Whether a moderated row keeps its place in the filter's server order. Only
// "borders" orders by something other than status (the share of the photo its
// crop keeps), so a row still listed there has not moved.
function holdsPlace(item: AdminMediaItem, filter: StatusFilter): boolean {
  return filter === 'borders' && matchesFilter(item, filter);
}

function getErrorMessage(err: unknown): string {
  return typeof err === 'string' ? err : t('Request failed.');
}

function badgeClass(status: ModerationStatusValue): string {
  switch (status) {
    case 'approved':
      return 'text-green-700';
    case 'rejected':
      return 'text-destructive';
    default:
      return 'text-amber-700 dark:text-amber-400';
  }
}

function ClipReview({ src }: { src: string }) {
  const [open, setOpen] = useState(false);
  const [failed, setFailed] = useState(false);
  return <details onToggle={(event) => setOpen(event.currentTarget.open)}>
    <summary className="cursor-pointer text-sm">{t('Review Live Photo with sound')}</summary>
    {open && <HlsVideoPlayer src={src} controls className="max-h-64 w-full" onError={() => setFailed(true)} />}
    {failed && <p role="alert">{t('Clip playback failed. Reload and check the audio before approving.')}</p>}
  </details>;
}

export function AdminMediaPage() {
  const [items, setItems] = useState<AdminMediaItem[]>([]);
  const [borderBusy, setBorderBusy] = useState<Record<number, boolean>>({});
  const [borderMode, setBorderMode] = useState<'off' | 'detect' | 'on' | null>(null);
  const [filter, setFilter] = useState<StatusFilter>(() => readUrlFilter('status', FILTERS, 'pending'));
  // A link from the Users page narrows the list to one account's uploads.
  const [uploaderId, setUploaderId] = useState(() => readUrlAccount());
  const [uploader, setUploader] = useState<FilteredAccount | null>(null);
  const [loading, setLoading] = useState(true);
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(false);
  const [loadingMore, setLoadingMore] = useState(false);
  const [loadFailed, setLoadFailed] = useState(false);
  const [notes, setNotes] = useState<Record<number, string>>({});
  const [busy, setBusy] = useState<Record<number, boolean>>({});
  const [checkedOriginals, setCheckedOriginals] = useState<Record<number, string>>({});
  const [reviewEpoch, setReviewEpoch] = useState(0);
  const [scanStatus, setScanStatus] = useState<DuplicateScanStatus | null>(null);
  const [preparingVideos, setPreparingVideos] = useState(0);
  const [selected, setSelected] = useState<Set<number>>(new Set());
  // Rows whose stored copy changed after the page showed them (an approval was
  // refused for it); they are shown as they are now, to be checked again.
  const [changed, setChanged] = useState<Set<number>>(new Set());
  const [bulkRunning, setBulkRunning] = useState(false);
  // Moderations not answered yet, as state so the empty-page refill waits for them.
  const [inFlight, setInFlight] = useState(0);

  // Each load gets a number; a response for an older load (the filter changed
  // meanwhile) is dropped instead of overwriting the newer list.
  const loadSeq = useRef(0);
  // Rows held from the current filtered order. "Load more" asks for rows after
  // that many, less moderations still in flight (each may move its row out of
  // the order): a row seen twice is dropped, but one skipped would never show.
  const heldIds = useRef<Set<number>>(new Set());
  const moderationsInFlight = useRef(0);
  // Rows whose moderation in flight leaves them where they are in the order:
  // they still count toward the offset.
  const inPlaceInFlight = useRef<Set<number>>(new Set());
  // Counts moderations started, so a "Load more" response that a moderation
  // may have shifted while it was in flight is asked for again.
  const moderationStarts = useRef(0);
  // The filter and rows on screen, for responses that arrive later.
  const filterRef = useRef(filter);
  const itemsRef = useRef(items);
  useEffect(() => {
    filterRef.current = filter;
    itemsRef.current = items;
  }, [filter, items]);
  const polling = useRef<{ ids: Set<number>; attempts: number; timer: ReturnType<typeof setTimeout> | null }>({
    ids: new Set(),
    attempts: 0,
    timer: null,
  });

  // Videos still being copied for review are not listed: the first page is
  // read again (bounded) and rows that have appeared are added in place.
  const preparing = useRef<{ attempts: number; timer: ReturnType<typeof setTimeout> | null }>({ attempts: 0, timer: null });
  const stopPreparingChecks = (): void => {
    if (preparing.current.timer !== null) clearTimeout(preparing.current.timer);
    preparing.current = { attempts: 0, timer: null };
  };

  const stopPolling = (): void => {
    if (polling.current.timer !== null) clearTimeout(polling.current.timer);
    polling.current = { ids: new Set(), attempts: 0, timer: null };
  };

  const fetchStates = async (ids: number[]): Promise<Map<number, ProcessingState>> => {
    const batches: number[][] = [];
    for (let start = 0; start < ids.length; start += PROCESSING_STATE_BATCH) {
      batches.push(ids.slice(start, start + PROCESSING_STATE_BATCH));
    }
    const responses = await Promise.all(batches.map((batch) => {
      const params = new URLSearchParams();
      batch.forEach((id) => params.append('ids[]', String(id)));
      return fetchWrapper.get(`/api/admin/media/processing-state?${params.toString()}`) as Promise<{ data: ProcessingState[] }>;
    }));

    return new Map(responses.flatMap((response) => response.data ?? []).map((state) => [state.id, state]));
  };

  // Only the processing fields change: signed URLs and every other row stay as
  // they are, so players and HEIF checks elsewhere are not reset.
  const mergeStates = (states: Map<number, ProcessingState>): void => {
    setItems((current) => current.map((item) => {
      const state = states.get(item.id);
      if (!state) return item;
      const videoChanged = JSON.stringify(state.video) !== JSON.stringify(item.video);
      const crossAccount = state.cross_account_duplicates ?? item.cross_account_duplicates;
      const crossChanged = JSON.stringify(crossAccount) !== JSON.stringify(item.cross_account_duplicates);
      const borderCrop = state.border_crop === undefined ? item.border_crop : state.border_crop;
      const borderChanged = JSON.stringify(borderCrop) !== JSON.stringify(item.border_crop);
      if (!videoChanged && !crossChanged && !borderChanged && state.duplicate_of_media_id === item.duplicate_of_media_id) return item;
      return {
        ...item,
        video: videoChanged ? state.video : item.video,
        duplicate_of_media_id: state.duplicate_of_media_id,
        ...(crossAccount !== undefined ? { cross_account_duplicates: crossAccount } : {}),
        ...(borderChanged ? { border_crop: borderCrop } : {}),
      };
    }));
  };

  // A finished lookup can flag a row other than its own (the newer photo of a
  // pair, which was already hashed, or a cross-account match): re-read the
  // flags of the other shown rows, once per poll in which something finished.
  const refreshFlags = async (seq: number, skip: Set<number>): Promise<void> => {
    const ids = itemsRef.current.filter((item) => !skip.has(item.id)).map((item) => item.id);
    if (ids.length === 0) return;
    try {
      const states = await fetchStates(ids);
      if (seq === loadSeq.current) mergeStates(states);
    } catch {
      // Advisory only; the next reload shows the flag.
    }
  };

  const poll = async (seq: number): Promise<void> => {
    const { ids } = polling.current;
    polling.current.timer = null;
    if (seq !== loadSeq.current || ids.size === 0) return;
    polling.current.attempts += 1;
    try {
      const polled = new Set(ids);
      const states = await fetchStates([...polled]);
      if (seq !== loadSeq.current) return;
      mergeStates(states);
      let finished = false;
      states.forEach((state) => {
        if (!state.pending && ids.delete(state.id)) finished = true;
      });
      if (finished) void refreshFlags(seq, polled);
    } catch {
      // A failed poll only delays the update; the next one (or a reload) retries.
    }
    schedulePoll(seq);
  };

  const schedulePoll = (seq: number): void => {
    if (seq !== loadSeq.current || polling.current.ids.size === 0 || polling.current.attempts >= PROCESSING_POLL_ATTEMPTS) return;
    if (polling.current.timer !== null) return;
    polling.current.timer = setTimeout(() => void poll(seq), PROCESSING_POLL_MS);
  };

  const watch = (ids: number[]): void => {
    if (ids.length === 0) return;
    ids.forEach((id) => polling.current.ids.add(id));
    polling.current.attempts = 0;
    schedulePoll(loadSeq.current);
  };

  const fetchList = async (next: StatusFilter, params: URLSearchParams): Promise<AdminMediaResponse> => {
    if (next !== 'all') {
      params.set('status', next);
    }
    if (leavesOutEventQueue()) params.set('events', 'hide');
    // Read from the address, like the Event setting, so every later check asks for the same list.
    const account = readUrlAccount();
    if (account !== null) params.set('user_id', String(account));
    return (await fetchWrapper.get(`/api/admin/media?${params.toString()}`)) as AdminMediaResponse;
  };

  // page 1 replaces the list (filter change, or an emptied page); higher pages
  // append for the "Load more" control.
  const load = async (next: StatusFilter, nextPage = 1): Promise<void> => {
    const seq = nextPage > 1 ? loadSeq.current : ++loadSeq.current;
    if (nextPage > 1) {
      setLoadingMore(true);
    } else {
      stopPolling();
      stopPreparingChecks();
      heldIds.current = new Set();
      setSelected(new Set());
      setChanged(new Set());
      setCheckedOriginals({});
      setReviewEpoch((value) => value + 1);
      setLoadFailed(false);
      setLoading(true);
    }
    try {
      let response: AdminMediaResponse;
      if (nextPage > 1) {
        // A moderation that starts while this is in flight can move a row out
        // of the order before the server reads it; ask again (bounded) rather
        // than risk skipping a row.
        for (let attempt = 1; ; attempt += 1) {
          const started = moderationStarts.current;
          const offset = Math.max(0, heldIds.current.size - (moderationsInFlight.current - inPlaceInFlight.current.size));
          response = await fetchList(next, new URLSearchParams({ offset: String(offset) }));
          if (seq !== loadSeq.current) return;
          if (moderationStarts.current === started || attempt >= 3) break;
        }
      } else {
        response = await fetchList(next, new URLSearchParams({ page: '1' }));
        if (seq !== loadSeq.current) return;
      }
      const rows = response.data ?? [];
      rows.forEach((row) => heldIds.current.add(row.id));
      setItems((current) => {
        if (nextPage === 1) return rows;
        const shown = new Set(current.map((item) => item.id));
        return [...current, ...rows.filter((row) => !shown.has(row.id))];
      });
      setHasMore(response.meta?.has_more ?? false);
      setScanStatus(response.duplicate_scan ?? null);
      setPreparingVideos(response.preparing_videos ?? 0);
      setBorderMode(response.photo_border_mode ?? null);
      setUploader(response.filtered_user ?? null);
      setPage(nextPage);
      watch(response.refreshing ?? []);
    } catch (err) {
      if (seq === loadSeq.current) {
        if (nextPage === 1) {
          // Never leave the previous filter's rows under the new filter.
          setItems([]);
          setHasMore(false);
          setLoadFailed(true);
        }
        toast.error(getErrorMessage(err));
      }
    } finally {
      if (seq === loadSeq.current) {
        setLoading(false);
        setLoadingMore(false);
      }
    }
  };

  useEffect(() => () => {
    stopPolling();
    stopPreparingChecks();
  }, []);

  // Reads the server's order from the top until it has seen every held row
  // (bounded), so rows prepared since are found wherever they sort.
  const readThroughHeld = async (): Promise<{ rows: AdminMediaItem[]; refreshing: number[]; response: AdminMediaResponse } | null> => {
    const rows: AdminMediaItem[] = [];
    const refreshing: number[] = [];
    const seen = new Set<number>();
    let first: AdminMediaResponse | null = null;
    for (let read = 0; read < PREPARING_READ_LIMIT; read += 1) {
      const response = await fetchList(filterRef.current, new URLSearchParams({ offset: String(rows.length) }));
      first ??= response;
      refreshing.push(...(response.refreshing ?? []));
      const batch = (response.data ?? []).filter((row) => !seen.has(row.id));
      batch.forEach((row) => {
        seen.add(row.id);
        rows.push(row);
      });
      const allHeldSeen = [...heldIds.current].every((id) => seen.has(id));
      if (allHeldSeen || batch.length === 0 || response.meta?.has_more === false) return { rows, refreshing, response: first };
    }
    return null;
  };

  // Adds rows that are not shown, each after the shown row that precedes it
  // in the server's order (at the top when none does). Only rows up to the
  // last held one are added, so the held rows stay the start of the server's
  // order and "Load more" (which asks from that count) skips none; later rows
  // are left to "Load more".
  const checkPrepared = async (seq: number): Promise<void> => {
    preparing.current.timer = null;
    if (seq !== loadSeq.current) return;
    // A moderation or "Load more" in flight moves rows; look again later.
    if (moderationsInFlight.current > 0) {
      schedulePreparingCheck(seq);
      return;
    }
    preparing.current.attempts += 1;
    try {
      const started = moderationStarts.current;
      const read = await readThroughHeld();
      if (seq !== loadSeq.current) return;
      if (read === null) {
        schedulePreparingCheck(seq);
        return;
      }
      const { rows, refreshing, response } = read;
      const remaining = response.preparing_videos ?? 0;
      setPreparingVideos(remaining);
      if (remaining > 0) schedulePreparingCheck(seq);
      if (moderationStarts.current === started) {
        let lastHeld = -1;
        rows.forEach((row, index) => {
          if (heldIds.current.has(row.id)) lastHeld = index;
        });
        if (lastHeld < 0 && heldIds.current.size > 0) {
          // None of the held rows are in the order any more (moderated
          // elsewhere): the shown rows say nothing about where to add.
          await load(filterRef.current);
          return;
        }
        // Nothing held: the first page is the start of the order.
        const end = lastHeld < 0 ? (response.data ?? []).length : lastHeld + 1;
        const candidates = rows.slice(0, end);
        const shown = new Set(itemsRef.current.map((item) => item.id));
        const added = candidates.filter((row) => !shown.has(row.id) && !heldIds.current.has(row.id));
        if (added.length > 0) {
          added.forEach((row) => heldIds.current.add(row.id));
          setItems((current) => {
            const next = [...current];
            const ids = new Set(next.map((item) => item.id));
            candidates.forEach((row, index) => {
              if (!added.includes(row) || ids.has(row.id)) return;
              const before = candidates.slice(0, index).reverse().find((candidate) => ids.has(candidate.id));
              const at = before === undefined ? 0 : next.findIndex((item) => item.id === before.id) + 1;
              next.splice(at, 0, row);
              ids.add(row.id);
            });
            return next;
          });
          const addedIds = new Set(added.map((row) => row.id));
          watch(refreshing.filter((id) => addedIds.has(id)));
        }
        // More rows than are held now: offer "Load more", which asks for the
        // rows after them.
        if (typeof response.meta?.total === 'number' && response.meta.total > heldIds.current.size) setHasMore(true);
      } else {
        // A moderation started while reading moved rows: read again, even if
        // nothing is left to prepare, so rows prepared meanwhile still appear.
        schedulePreparingCheck(seq);
      }
    } catch {
      // Advisory: a later check (or a reload) shows them.
      schedulePreparingCheck(seq);
    }
  };

  const schedulePreparingCheck = (seq: number): void => {
    if (preparing.current.timer !== null || preparing.current.attempts >= PREPARING_POLL_ATTEMPTS) return;
    preparing.current.timer = setTimeout(() => void checkPrepared(seq), PROCESSING_POLL_MS);
  };

  useEffect(() => {
    if (!loading && !loadFailed && preparingVideos > 0) schedulePreparingCheck(loadSeq.current);
  }, [preparingVideos, loading, loadFailed]);

  // Moderating the last shown rows away leaves an empty page while more rows
  // exist: fetch the list again rather than show "Nothing to review". Once
  // only: a failed refill leaves the error shown instead of retrying in a loop.
  // It waits for moderations still in flight: rows removed ahead of their
  // answer come back if it fails, and the refill would race them.
  useEffect(() => {
    if (!loading && !loadingMore && !loadFailed && inFlight === 0 && items.length === 0 && hasMore) void load(filter);
  }, [items.length, hasMore, loading, loadingMore, loadFailed, inFlight, filter]);

  useEffect(() => {
    void load(filter);
  }, [filter, uploaderId]);

  const needsOriginalCheck = (item: AdminMediaItem): boolean => isHeifMimeType(item.mime_type)
    && checkedOriginals[item.id] !== `${reviewEpoch}:${item.download_url}`;

  // Show the expected outcome at once: the row leaves a filter it no longer
  // matches, or (under "all") shows its new status. Returns how to put the row
  // back if the server refuses (false when a list loaded since replaced it).
  const applyExpected = (item: AdminMediaItem, action: ModerationAction): (() => boolean) => {
    const seq = loadSeq.current;
    const expected: AdminMediaItem = { ...item, moderation_status: EXPECTED_STATUS[action] };
    const keep = matchesFilter(expected, filterRef.current);
    const index = itemsRef.current.findIndex((row) => row.id === item.id);
    if (holdsPlace(expected, filterRef.current)) inPlaceInFlight.current.add(item.id);
    moderationsInFlight.current += 1;
    moderationStarts.current += 1;
    setInFlight((count) => count + 1);
    setBusy((current) => ({ ...current, [item.id]: true }));
    setSelected((current) => {
      if (!current.has(item.id)) return current;
      const next = new Set(current);
      next.delete(item.id);
      return next;
    });
    setItems((current) => (keep
      ? current.map((row) => (row.id === item.id ? expected : row))
      : current.filter((row) => row.id !== item.id)));

    return () => {
      // A list loaded since shows the row as the server has it.
      if (seq !== loadSeq.current) return false;
      setItems((current) => {
        if (keep) return current.map((row) => (row.id === item.id ? item : row));
        if (current.some((row) => row.id === item.id)) return current;
        const next = [...current];
        next.splice(index < 0 ? next.length : Math.min(index, next.length), 0, item);
        return next;
      });
      return true;
    };
  };

  // Sends one moderation whose expected outcome is already shown. Resolves to
  // null on success, or the error message after putting the row back.
  const send = async (item: AdminMediaItem, action: ModerationAction, undo: () => boolean, note: string): Promise<string | null> => {
    try {
      const result = await fetchWrapper.postResponse(...reviewRequest(adminReviewUrl(item.id), item.review_version, { action, note }));
      if (!result.ok) {
        const refusal = (result.data ?? {}) as ModerateRefusal;
        // The row comes back, so the action can be retried.
        const restored = undo();
        if (restored && result.status === 409 && refusal.code === 'review_version_changed' && refusal.data) {
          // Its stored copy changed since the page loaded (most often the
          // scheduled pre-review copy of a video): show it as it is now (new
          // review version, no stream from the old copy) to be checked again.
          showChanged(item.id, refusal.data);
        }
        return typeof refusal.message === 'string' && refusal.message !== '' ? refusal.message : t('Request failed.');
      }
      const response = result.data as ModerateResponse | null;
      if (!response?.data) {
        // No row came back to update in place: fall back to a fresh list.
        await load(filterRef.current);
        return null;
      }
      // Applied to the list shown now, which may be another filter's by now.
      const { refreshing, ...updated } = response.data;
      const keep = matchesFilter(updated, filterRef.current);
      // Unless it holds its place (still listed under "borders", which does
      // not order by status), the row is no longer where it was in the
      // server's order: it left the filter, or (under "all", which lists
      // pending rows first) moved behind the rows not loaded yet. Then it
      // stops counting toward the offset; if it shows up again it is dropped
      // as already shown.
      if (!holdsPlace(updated, filterRef.current)) heldIds.current.delete(item.id);
      setItems((current) => (keep
        ? current.map((row) => (row.id === item.id ? updated : row))
        : current.filter((row) => row.id !== item.id)));
      setChanged((current) => {
        if (!current.has(item.id)) return current;
        const next = new Set(current);
        next.delete(item.id);
        return next;
      });
      setNotes((current) => {
        const { [item.id]: _removed, ...rest } = current;
        return rest;
      });
      // A moderated row's original check no longer applies; other rows keep theirs.
      setCheckedOriginals((current) => {
        const { [item.id]: _removed, ...rest } = current;
        return rest;
      });
      if (keep && refreshing && itemsRef.current.some((row) => row.id === item.id)) watch([item.id]);
      if (!keep) polling.current.ids.delete(item.id);
      return null;
    } catch (err) {
      // The request itself failed: the row comes back as it was.
      undo();
      return getErrorMessage(err);
    } finally {
      inPlaceInFlight.current.delete(item.id);
      moderationsInFlight.current -= 1;
      setInFlight((count) => count - 1);
      setBusy((current) => ({ ...current, [item.id]: false }));
    }
  };

  // Shows a photo whole despite its detected border (a wrong crop), or crops
  // it again.
  // Shows one photo whole (or cropped again); null on success, else the error.
  const sendBorder = async (item: AdminMediaItem, showWhole: boolean): Promise<string | null> => {
    setBorderBusy((current) => ({ ...current, [item.id]: true }));
    try {
      const response = await fetchWrapper.put(`/api/admin/media/${item.id}/photo-border`, { show_whole: showWhole }) as { data?: { border_ignored?: boolean } };
      const ignored = response.data?.border_ignored === true;
      setItems((current) => current.map((row) => (row.id === item.id ? { ...row, border_ignored: ignored } : row)));
      return null;
    } catch (err) {
      return getErrorMessage(err);
    } finally {
      setBorderBusy((current) => ({ ...current, [item.id]: false }));
    }
  };

  const setBorderIgnored = async (item: AdminMediaItem, showWhole: boolean): Promise<void> => {
    const error = await sendBorder(item, showWhole);
    if (error === null) toast.success(showWhole ? t('This photo is shown whole.') : t('This photo is shown without its border.'));
    else toast.error(error);
  };

  // Replaces a row (put back by its undo) with the server's current copy.
  const showChanged = (id: number, row: AdminMediaItem & { refreshing?: boolean }): void => {
    const { refreshing, ...fresh } = row;
    if (!matchesFilter(fresh, filterRef.current)) {
      setItems((current) => current.filter((item) => item.id !== id));
      return;
    }
    setItems((current) => current.map((item) => (item.id === id ? fresh : item)));
    setChanged((current) => new Set(current).add(id));
    setCheckedOriginals((current) => {
      const { [id]: _removed, ...rest } = current;
      return rest;
    });
    if (refreshing) watch([id]);
  };

  const moderate = async (item: AdminMediaItem, action: ModerationAction, note: string): Promise<void> => {
    if ((action === 'approve' || action === 'restore') && needsOriginalCheck(item)) {
      toast.error(t('Check the stored original before approving this HEIC/HEIF photo.'));
      return;
    }
    const error = await send(item, action, applyExpected(item, action), note);
    if (error === null) toast.success(t('Media :expected_status.', { expected_status: EXPECTED_STATUS[action] }));
    else toast.error(error);
  };

  const shownSelected = items.filter((item) => selected.has(item.id));
  const reviewTargets = shownSelected.filter((item) => !busy[item.id]);
  const allSelected = items.length > 0 && shownSelected.length === items.length;

  const setRowSelected = (id: number, on: boolean): void => {
    setSelected((current) => {
      const next = new Set(current);
      if (on) next.add(id);
      else next.delete(id);
      return next;
    });
  };

  // Shows every selected bordered photo whole, or crops them again, through
  // the same per-photo endpoint, at most BULK_CONCURRENCY at a time.
  const setSelectedBordersIgnored = async (showWhole: boolean): Promise<void> => {
    const run = shownSelected.filter((item) => item.border_crop != null && (item.border_ignored === true) !== showWhole && !borderBusy[item.id]);
    if (run.length === 0) return;
    setBulkRunning(true);
    const errors = await runReviewBatch(run, (item) => sendBorder(item, showWhole));
    setBulkRunning(false);

    const done = run.length - errors.length;
    const summary = showWhole
      ? tc(':count photo shown whole.|:count photos shown whole.', done)
      : tc(':count photo shown without its border.|:count photos shown without their border.', done);
    if (errors.length === 0) toast.success(summary);
    else toast.error(`${summary} ${tc(':count failed: :errors', errors.length, { errors: [...new Set(errors)].join(' ') })}`);
  };

  // Every selected row is updated at once; the requests go out at most
  // BULK_CONCURRENCY at a time through the same per-row endpoint, so each keeps
  // its own lock, review-version check and error. Failed rows come back.
  const moderateSelected = async (action: ModerationAction, reason = ''): Promise<void> => {
    const targets = reviewTargets;
    const unchecked = action === 'approve' ? targets.filter(needsOriginalCheck) : [];
    const run = targets.filter((item) => !unchecked.includes(item));
    if (unchecked.length > 0) {
      toast.error(tc(':count HEIC/HEIF photo was left selected: check the stored original before approving.|:count HEIC/HEIF photos were left selected: check the stored original before approving.', unchecked.length));
    }
    if (run.length === 0) return;
    setBulkRunning(true);
    const undos = new Map(run.map((item) => [item.id, applyExpected(item, action)]));
    const errors = await runReviewBatch(run, (item) => send(item, action, undos.get(item.id)!, notes[item.id]?.trim() || reason));
    setBulkRunning(false);

    const approved = action === 'approve';
    const done = run.length - errors.length;
    if (errors.length === 0) {
      toast.success(approved ? tc('Approved :count item.|Approved :count items.', done) : tc('Rejected :count item.|Rejected :count items.', done));
    } else {
      toast.error([
        approved ? t('Approved :done of :total.', { done, total: run.length }) : t('Rejected :done of :total.', { done, total: run.length }),
        tc(':count failed and is back in the list: :errors|:count failed and are back in the list: :errors', errors.length, { errors: [...new Set(errors)].join(' ') }),
      ].join(' '));
    }
  };

  return (
    <AdminPage
      title={t('Media review')}
      description={t('Check that uploaded photos and videos follow the Terms of Service and Acceptable Use Policy. Uploaders cannot see this review status.')}
    >
      <ExploreSettingsCard />
      <MediaTagSettings />
      {preparingVideos > 0 && (
        <p role="status" className="mb-6 text-sm text-muted-foreground">
          {tc(':count video is being prepared for review and will appear here shortly.|:count videos are being prepared for review and will appear here shortly.', preparingVideos)}
        </p>
      )}
      {scanStatus?.truncated && (
        <p role="alert" className="mb-6 rounded-md border border-amber-500/40 bg-amber-500/10 p-3 text-sm text-amber-800">
          {tc('Duplicate signals cover only the newest :count eligible photos. Review the cluster page for the bounded scan details.', scanStatus.scanned_media_count)}
        </p>
      )}

      <div className="mb-6 flex flex-wrap gap-2">
        {FILTERS.map((value) => (
          <Button
            key={value}
            type="button"
            size="sm"
            aria-pressed={filter === value}
            variant={filter === value ? 'default' : 'outline'}
            onClick={() => {
              writeUrlFilter('status', value, 'pending');
              setFilter(value);
            }}
          >
            {statusLabel(value)}
          </Button>
        ))}
      </div>
      {uploaderId !== null && (
        <div className="-mt-2 mb-6">
          <AccountFilterNotice label={t('Uploads by')} id={uploaderId} account={uploader} onClear={() => { writeUrlFilter('user_id', '', ''); setUploaderId(null); }} />
        </div>
      )}
      {leavesOutEventQueue() && (
        <p className="-mt-4 mb-6 text-sm text-muted-foreground">
          {tx('Event uploads awaiting review are left out. <a>Review them in Events</a> or <a2>show them here</a2>.', { a: (text) => <a className="underline underline-offset-4" href="/events?review=1">{text}</a>, a2: (text) => <a className="underline underline-offset-4" href={withEventQueueHref(filter, uploaderId)}>{text}</a> })}
        </p>
      )}
      {filter === 'borders' && (
        <p className="-mt-4 mb-6 text-sm text-muted-foreground">
          {t('Borders lists photos with a solid frame or band of one colour around the picture, the widest first. When photo borders are on, viewers see each one cropped to the picture inside, unless you choose to show it whole.')}
        </p>
      )}

      {loading ? (
        <p className="text-muted-foreground">{t('Loading…')}</p>
      ) : items.length === 0 && loadFailed ? (
        <div className="flex items-center gap-3 text-muted-foreground">
          <p>{t('The review queue could not be loaded.')}</p>
          <Button type="button" size="sm" variant="outline" onClick={() => void load(filter)}>
            {t('Try again')}
          </Button>
        </div>
      ) : items.length === 0 && filter === 'borders' ? (
        <p className="text-muted-foreground">
          {borderMode === 'off'
            ? t('Solid photo borders are not read while MEDIA_PHOTO_BORDERS is off.')
            : t('No photo has a solid border.')}
        </p>
      ) : items.length === 0 ? (
        preparingVideos > 0 ? null : <p className="text-muted-foreground">{t('Nothing to review here.')}</p>
      ) : (
        <>
        <div className="mb-4 flex flex-wrap items-center gap-3 rounded-md border border-border p-3">
          <label className="flex items-center gap-2 text-sm font-medium">
            <Checkbox
              checked={allSelected}
              indeterminate={shownSelected.length > 0 && !allSelected}
              onCheckedChange={(checked) => setSelected(checked === true ? new Set(items.map((item) => item.id)) : new Set())}
            />
            {t('Select all on page')}
          </label>
          <span className="text-sm text-muted-foreground" aria-live="polite">
            {tc(':count selected', shownSelected.length)}
          </span>
          <Button type="button" size="sm" disabled={shownSelected.length === 0 || bulkRunning || shownSelected.some(restricted)} onClick={() => void moderateSelected('approve')}>
            {t('Approve selected')}
          </Button>
          <RejectMediaButton
            key={reviewTargets.map((item) => item.id).join(',')}
            count={reviewTargets.length}
            busy={bulkRunning}
            onReject={(reason) => void moderateSelected('reject', reason)}
          />
          {items.some((item) => item.border_crop != null) && (
            <>
              <Button
                type="button"
                size="sm"
                variant="outline"
                disabled={bulkRunning || !shownSelected.some((item) => item.border_crop != null && item.border_ignored !== true)}
                onClick={() => void setSelectedBordersIgnored(true)}
              >
                {t('Show selected whole')}
              </Button>
              <Button
                type="button"
                size="sm"
                variant="outline"
                disabled={bulkRunning || !shownSelected.some((item) => item.border_crop != null && item.border_ignored === true)}
                onClick={() => void setSelectedBordersIgnored(false)}
              >
                {t('Crop selected borders')}
              </Button>
            </>
          )}
        </div>
        <div className="grid gap-4 md:grid-cols-2">
          {items.map((item) => (
            <Card key={item.id} id={`media-${item.id}`}>
              <CardHeader>
                <CardTitle className="flex items-center justify-between gap-2 text-base">
                  <Checkbox
                    checked={selected.has(item.id)}
                    disabled={busy[item.id]}
                    onCheckedChange={(checked) => setRowSelected(item.id, checked === true)}
                    aria-label={t('Select :title', { title: item.title || item.original_filename })}
                  />
                  <span className="min-w-0 flex-1 truncate">{item.title || item.original_filename}</span>
                  <span className={`text-xs font-medium ${badgeClass(item.moderation_status)}`}>
                    {statusLabel(item.moderation_status)}
                  </span>
                </CardTitle>
              </CardHeader>
              <CardContent className="grid gap-3">
                {changed.has(item.id) && (
                  <p role="status" className="rounded-md border border-amber-600/40 bg-amber-600/10 p-2 text-xs text-amber-700 dark:text-amber-400">
                    {t('This item changed after the page loaded (for a video, usually its copy for processing before review), so it was not approved. It is shown as it is now: check it again, then approve.')}
                  </p>
                )}
                <div className="overflow-hidden rounded-md bg-muted">
                  {isHeifMimeType(item.mime_type)
                    ? withLivePlayback(<HeifOriginalReview key={`${reviewEpoch}:${item.download_url}`} item={item} onVerified={() => { if (item.download_url !== null) setCheckedOriginals((current) => ({ ...current, [item.id]: `${reviewEpoch}:${item.download_url}` })); }} />, item.live, item.id)
                    : <MediaPlayer item={item} className="max-h-64 w-full object-contain" />}
                </div>
                {item.live?.status === 'ready' && item.live.master_url && <ClipReview key={item.live.master_url} src={item.live.master_url} />}
                {item.display_url && !isHeifMimeType(item.mime_type) && (
                  <div className="grid gap-1">
                    <span className="text-xs text-muted-foreground">
                      {t('Display copy (shown in viewers — review this too)')}
                    </span>
                    <div className="overflow-hidden rounded-md bg-muted">
                      <ProtectedImage
                        src={item.display_url}
                        alt={t('Display copy of :title', { title: item.title || item.original_filename })}
                        className="max-h-64 w-full object-contain"
                      />
                    </div>
                  </div>
                )}
                {item.thumbnail_url && (
                  <div className="grid gap-1">
                    <span className="text-xs text-muted-foreground">
                      {t('Thumbnail/poster (shown in listings — review this too)')}
                    </span>
                    <div className="overflow-hidden rounded-md bg-muted">
                      <ProtectedImage
                        src={item.thumbnail_url}
                        alt={t('Thumbnail for :title', { title: item.title || item.original_filename })}
                        className="max-h-40 w-full object-contain"
                      />
                    </div>
                  </div>
                )}
                {item.border_crop && (item.thumbnail_url ?? item.url) && (
                  <div className="grid gap-1" data-testid="border-preview" data-media-id={item.id}>
                    {item.border_ignored ? (
                      <span className="text-xs text-muted-foreground">
                        {t('Solid border detected: keeps :width% × :height% of the image. Shown whole, as chosen by an admin.', { width: Math.round(item.border_crop.width * 100), height: Math.round(item.border_crop.height * 100) })}
                      </span>
                    ) : (
                      <>
                        <span className="text-xs text-muted-foreground">
                          {t('Solid border detected: keeps :width% × :height% of the image. With photo borders on, it is shown like this:', { width: Math.round(item.border_crop.width * 100), height: Math.round(item.border_crop.height * 100) })}
                        </span>
                        <CroppedImage
                          src={(item.thumbnail_url ?? item.url) as string}
                          alt={t('Without its border: :title', { title: item.title || item.original_filename })}
                          crop={item.border_crop}
                          className="max-h-80 w-full max-w-xs rounded-md bg-muted"
                        />
                      </>
                    )}
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      className="justify-self-start"
                      disabled={borderBusy[item.id] === true}
                      onClick={() => { void setBorderIgnored(item, !item.border_ignored); }}
                    >
                      {item.border_ignored ? t('Crop the border') : t('Show the whole image')}
                    </Button>
                  </div>
                )}
                <dl className="text-xs text-muted-foreground">
                  <div className="flex justify-between">
                    <dt>{t('Uploader')}</dt>
                    <dd>{item.user.id === null ? t('Former uploader') : <><a className="underline underline-offset-4" href={accountHref(item.user.id)}>{item.user.name}</a> ({item.user.email})</>}</dd>
                  </div>
                  <div className="flex justify-between">
                    <dt>{t('Type / size')}</dt>
                    <dd>{mediaTypeLabel(item.type)} · {formatBytes(item.size_bytes)}</dd>
                  </div>
                  <div className="flex justify-between">
                    <dt>{t('Audience')}</dt>
                    <dd>{audienceName(item.audience)}{item.discoverable ? '' : ` · ${t('link-only')}`}</dd>
                  </div>
                  {item.duplicate_of_media_id !== null && (
                    <div className="flex justify-between text-amber-700 dark:text-amber-400">
                      <dt>{t('Possible duplicate')}</dt>
                      <dd>{t('of media #:duplicate_of_media_id', { duplicate_of_media_id: item.duplicate_of_media_id })}</dd>
                    </div>
                  )}
                  {(item.cross_account_duplicates?.other_account_count ?? 0) > 0 && (
                    <div className="mt-2 border-t border-border pt-2 text-amber-700 dark:text-amber-400">
                      <dt>
                        {tc(':count other account uploaded near-identical media|:count other accounts uploaded near-identical media', item.cross_account_duplicates?.other_account_count ?? 0)}
                      </dt>
                      <dd className="mt-1 space-y-1 text-right">
                        {item.cross_account_duplicates?.matches.map((match) => (
                          <span key={match.media_id} className="block">
                            <a className="underline underline-offset-4" href={match.media_href}>
                              {t('media #:media_id', { media_id: match.media_id })}
                            </a>
                            {' · '}
                            <a className="underline underline-offset-4" href={match.account_href}>
                              {match.account_name ?? t('account #:account_id', { account_id: match.account_id })}
                            </a>
                            {' · '}{similarityLabel(match.distance)}
                          </span>
                        ))}
                      </dd>
                    </div>
                  )}
                </dl>
                {item.interests.length > 0 && (
                  <p className="text-xs text-muted-foreground">{item.interests.map((i) => i.name).join(', ')}</p>
                )}
                {item.moderation_notes && (
                  <p className="text-xs">{t('Notes: :moderation_notes', { moderation_notes: item.moderation_notes })}</p>
                )}
                {(item.type === 'video' || isHeifMimeType(item.mime_type)) && item.download_url && (
                  <Button asChild size="sm" variant="outline">
                    <a href={item.download_url} download={item.original_filename} target="_blank" rel="noreferrer">
                      <Download className="h-4 w-4" />
                      {t('Download original')}
                    </a>
                  </Button>
                )}
                <MediaReviewControls
                  busy={!!busy[item.id]}
                  canApprove={!needsOriginalCheck(item)}
                  note={notes[item.id] ?? ''}
                  onNoteChange={(note) => setNotes((current) => ({ ...current, [item.id]: note }))}
                  restore={restricted(item)}
                  onReview={(action, note) => moderate(item, restricted(item) && action === 'approve' ? 'restore' : action, note)}
                />
                {['gallery', 'event'].includes(item.purpose) && !['hidden', 'rejected'].includes(item.moderation_status) && (
                  <div className="space-y-1">
                    <Button size="sm" variant="outline" disabled={!!busy[item.id]}
                      onClick={() => void moderate(item, restricted(item) ? 'keep_hidden' : 'hide', notes[item.id] ?? '')}>
                      {restricted(item) ? t('Keep hidden') : t('Hide from galleries')}
                    </Button>
                    <p className="text-xs text-muted-foreground">{t('Public links are revoked. The uploader keeps the file and can still send it privately.')}</p>
                  </div>
                )}
              </CardContent>
            </Card>
          ))}
        </div>
        </>
      )}
      {hasMore && (
        <div className="mt-6 flex justify-center">
          <Button type="button" variant="outline" disabled={loadingMore} onClick={() => void load(filter, page + 1)}>
            {loadingMore ? t('Loading…') : t('Load more')}
          </Button>
        </div>
      )}
      <Toaster position="top-right" richColors closeButton />
    </AdminPage>
  );
}

const mountEl = document.getElementById('admin-media');
if (mountEl) {
  createRoot(mountEl).render(<AdminMediaPage />);
}
