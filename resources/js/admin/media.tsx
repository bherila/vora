import { Download } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { HeifOriginalReview } from '@/admin/HeifOriginalReview';
import { ProtectedImage } from '@/components/protected-image';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { fetchWrapper } from '@/fetchWrapper';
import { isHeifMimeType } from '@/media/heifPhoto';
import { MediaPlayer } from '@/media/MediaPlayer';
import { type AdminMediaItem, formatBytes, type ModerationStatusValue, type PagedResponse } from '@/media/types';

type StatusFilter = 'pending' | 'approved' | 'rejected' | 'all';

const FILTERS: StatusFilter[] = ['pending', 'approved', 'rejected', 'all'];

interface DuplicateScanStatus {
  truncated: boolean;
  scanned_media_count: number;
  scan_limit: number;
}

interface MediaSettings {
  pre_review_video_processing: boolean;
}

interface AdminMediaResponse extends PagedResponse<AdminMediaItem> {
  duplicate_scan?: DuplicateScanStatus;
  settings?: MediaSettings;
  /** Rows whose worker results the server is reading in the background. */
  refreshing?: number[];
}

interface ModerateResponse {
  data: AdminMediaItem & { refreshing?: boolean };
}

interface ProcessingState {
  id: number;
  /** A worker result (stream, PDQ hash) is still expected for this row. */
  pending: boolean;
  video: AdminMediaItem['video'];
  duplicate_of_media_id: number | null;
  cross_account_duplicates?: AdminMediaItem['cross_account_duplicates'];
}

/** How often, and how many times, to re-check rows refreshing in the background. */
export const PROCESSING_POLL_MS = 8000;
export const PROCESSING_POLL_ATTEMPTS = 6;
/** The processing-state endpoint's limit (MediaProcessingRefresh::MAX_PER_REFRESH). */
export const PROCESSING_STATE_BATCH = 50;

function matchesFilter(item: AdminMediaItem, filter: StatusFilter): boolean {
  return filter === 'all' || item.moderation_status === filter;
}

function getErrorMessage(err: unknown): string {
  return typeof err === 'string' ? err : 'Request failed.';
}

function badgeClass(status: ModerationStatusValue): string {
  switch (status) {
    case 'approved':
      return 'text-green-700';
    case 'rejected':
      return 'text-destructive';
    default:
      return 'text-amber-600';
  }
}

export function AdminMediaPage() {
  const [items, setItems] = useState<AdminMediaItem[]>([]);
  const [filter, setFilter] = useState<StatusFilter>('pending');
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
  const [settings, setSettings] = useState<MediaSettings | null>(null);
  const [savingSettings, setSavingSettings] = useState(false);

  // Each load gets a number; a response for an older load (the filter changed
  // meanwhile) is dropped instead of overwriting the newer list.
  const loadSeq = useRef(0);
  // Rows held from the current filtered order. "Load more" asks for rows after
  // that many, less moderations still in flight (each may move its row out of
  // the order): a row seen twice is dropped, but one skipped would never show.
  const heldIds = useRef<Set<number>>(new Set());
  const moderationsInFlight = useRef(0);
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
      if (!videoChanged && !crossChanged && state.duplicate_of_media_id === item.duplicate_of_media_id) return item;
      return {
        ...item,
        video: videoChanged ? state.video : item.video,
        duplicate_of_media_id: state.duplicate_of_media_id,
        ...(crossAccount !== undefined ? { cross_account_duplicates: crossAccount } : {}),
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
      heldIds.current = new Set();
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
          const offset = Math.max(0, heldIds.current.size - moderationsInFlight.current);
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
      if (response.settings) setSettings(response.settings);
      setPage(nextPage);
      watch(response.refreshing ?? []);
    } catch (err) {
      if (seq === loadSeq.current) {
        if (nextPage === 1) setLoadFailed(true);
        toast.error(getErrorMessage(err));
      }
    } finally {
      if (seq === loadSeq.current) {
        setLoading(false);
        setLoadingMore(false);
      }
    }
  };

  useEffect(() => () => stopPolling(), []);

  // Moderating the last shown rows away leaves an empty page while more rows
  // exist: fetch the list again rather than show "Nothing to review". Once
  // only: a failed refill leaves the error shown instead of retrying in a loop.
  useEffect(() => {
    if (!loading && !loadingMore && !loadFailed && items.length === 0 && hasMore) void load(filter);
  }, [items.length, hasMore, loading, loadingMore, loadFailed, filter]);

  useEffect(() => {
    void load(filter);
  }, [filter]);

  const savePreReviewProcessing = async (enabled: boolean): Promise<void> => {
    setSavingSettings(true);
    try {
      const response = (await fetchWrapper.put('/api/admin/media-settings', { pre_review_video_processing: enabled })) as { data: MediaSettings };
      setSettings(response.data);
      toast.success(enabled ? 'Videos will be processed before review.' : 'Videos will be processed after approval.');
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setSavingSettings(false);
    }
  };

  const moderate = async (item: AdminMediaItem, action: 'approve' | 'reject'): Promise<void> => {
    if (action === 'approve' && isHeifMimeType(item.mime_type) && checkedOriginals[item.id] !== `${reviewEpoch}:${item.download_url}`) {
      toast.error('Check the stored original before approving this HEIC/HEIF photo.');
      return;
    }
    setBusy((current) => ({ ...current, [item.id]: true }));
    moderationsInFlight.current += 1;
    moderationStarts.current += 1;
    try {
      const response = (await fetchWrapper.post(`/api/admin/media/${item.id}/moderate`, {
        action,
        notes: notes[item.id]?.trim() || null,
        review_version: item.review_version,
      })) as ModerateResponse;
      toast.success(`Media ${action === 'approve' ? 'approved' : 'rejected'}.`);
      if (!response?.data) {
        // No row came back to update in place: fall back to a fresh list.
        await load(filterRef.current);
        return;
      }
      // Applied to the list shown now, which may be another filter's by now.
      const { refreshing, ...updated } = response.data;
      const keep = matchesFilter(updated, filterRef.current);
      // Either way the row is no longer where it was in the server's order:
      // it left the filter, or (under "all", which lists pending rows first)
      // moved behind the rows not loaded yet. It stops counting toward the
      // offset; if it shows up again it is dropped as already shown.
      heldIds.current.delete(item.id);
      setItems((current) => (keep
        ? current.map((row) => (row.id === item.id ? updated : row))
        : current.filter((row) => row.id !== item.id)));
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
    } catch (err) {
      // The row stays as it was, so the action can be retried.
      toast.error(getErrorMessage(err));
    } finally {
      moderationsInFlight.current -= 1;
      setBusy((current) => ({ ...current, [item.id]: false }));
    }
  };

  return (
    <div className="mx-auto max-w-6xl px-4 py-8">
      <h1 className="mb-2 text-2xl font-bold">Media review</h1>
      <p className="mb-6 text-muted-foreground">
        Review uploaded photos and videos for TOS/AUP compliance. Uploaders cannot see this review status.
      </p>
      <Button asChild type="button" size="sm" variant="outline" className="mb-6">
        <a href="/admin/media-duplicates">Review cross-account duplicate clusters</a>
      </Button>
      <div className="mb-6 space-y-1">
        <label className="flex items-center gap-2 text-sm font-medium">
          <Checkbox
            checked={settings?.pre_review_video_processing ?? false}
            onCheckedChange={(checked) => void savePreReviewProcessing(checked === true)}
            disabled={settings === null || savingSettings}
          />
          Process videos before review
        </label>
        <p className="text-sm text-muted-foreground">
          Starts transcoding each uploaded video while it awaits review, so it can play as soon as you approve it.
          Videos stay hidden from other people until approved, and rejecting one deletes the copy made for processing.
        </p>
      </div>
      {scanStatus?.truncated && (
        <p role="alert" className="mb-6 rounded-md border border-amber-500/40 bg-amber-500/10 p-3 text-sm text-amber-800">
          Duplicate signals cover only the newest {scanStatus.scanned_media_count} eligible photos.
          Review the cluster page for the bounded scan details.
        </p>
      )}

      <div className="mb-6 flex gap-2">
        {FILTERS.map((value) => (
          <Button
            key={value}
            type="button"
            size="sm"
            variant={filter === value ? 'default' : 'outline'}
            onClick={() => setFilter(value)}
          >
            {value}
          </Button>
        ))}
      </div>

      {loading ? (
        <p className="text-muted-foreground">Loading…</p>
      ) : items.length === 0 && loadFailed ? (
        <div className="flex items-center gap-3 text-muted-foreground">
          <p>The review queue could not be loaded.</p>
          <Button type="button" size="sm" variant="outline" onClick={() => void load(filter)}>
            Try again
          </Button>
        </div>
      ) : items.length === 0 ? (
        <p className="text-muted-foreground">Nothing to review here.</p>
      ) : (
        <div className="grid gap-4 md:grid-cols-2">
          {items.map((item) => (
            <Card key={item.id} id={`media-${item.id}`}>
              <CardHeader>
                <CardTitle className="flex items-center justify-between text-base">
                  <span className="truncate">{item.title || item.original_filename}</span>
                  <span className={`text-xs uppercase ${badgeClass(item.moderation_status)}`}>
                    {item.moderation_status}
                  </span>
                </CardTitle>
              </CardHeader>
              <CardContent className="grid gap-3">
                <div className="overflow-hidden rounded-md bg-muted">
                  {isHeifMimeType(item.mime_type)
                    ? <HeifOriginalReview key={`${reviewEpoch}:${item.download_url}`} item={item} onVerified={() => { if (item.download_url !== null) setCheckedOriginals((current) => ({ ...current, [item.id]: `${reviewEpoch}:${item.download_url}` })); }} />
                    : <MediaPlayer item={item} className="max-h-64 w-full object-contain" />}
                </div>
                {item.thumbnail_url && (
                  <div className="grid gap-1">
                    <span className="text-xs text-muted-foreground">
                      Thumbnail/poster (shown in listings — review this too)
                    </span>
                    <div className="overflow-hidden rounded-md bg-muted">
                      <ProtectedImage
                        src={item.thumbnail_url}
                        alt={`Thumbnail for ${item.title || item.original_filename}`}
                        className="max-h-40 w-full object-contain"
                      />
                    </div>
                  </div>
                )}
                <dl className="text-xs text-muted-foreground">
                  <div className="flex justify-between">
                    <dt>Uploader</dt>
                    <dd>{item.user.id === null ? 'Former uploader' : <>{item.user.name} ({item.user.email})</>}</dd>
                  </div>
                  <div className="flex justify-between">
                    <dt>Type / size</dt>
                    <dd>{item.type} · {formatBytes(item.size_bytes)}</dd>
                  </div>
                  <div className="flex justify-between">
                    <dt>Audience</dt>
                    <dd>{item.audience}{item.discoverable ? '' : ' · link-only'}</dd>
                  </div>
                  {item.duplicate_of_media_id !== null && (
                    <div className="flex justify-between text-amber-600">
                      <dt>Possible duplicate</dt>
                      <dd>of media #{item.duplicate_of_media_id}</dd>
                    </div>
                  )}
                  {(item.cross_account_duplicates?.other_account_count ?? 0) > 0 && (
                    <div className="mt-2 border-t border-border pt-2 text-amber-600">
                      <dt>
                        {item.cross_account_duplicates?.other_account_count}{' '}
                        {item.cross_account_duplicates?.other_account_count === 1 ? 'other account' : 'other accounts'} uploaded near-identical media
                      </dt>
                      <dd className="mt-1 space-y-1 text-right">
                        {item.cross_account_duplicates?.matches.map((match) => (
                          <span key={match.media_id} className="block">
                            <a className="underline underline-offset-4" href={match.media_href}>
                              media #{match.media_id}
                            </a>
                            {' · '}
                            <a className="underline underline-offset-4" href={match.account_href}>
                              {match.account_name ?? `account #${match.account_id}`}
                            </a>
                            {' · '}distance {match.distance}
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
                  <p className="text-xs">Notes: {item.moderation_notes}</p>
                )}
                {(item.type === 'video' || isHeifMimeType(item.mime_type)) && item.download_url && (
                  <Button asChild size="sm" variant="outline">
                    <a href={item.download_url} download={item.original_filename} target="_blank" rel="noreferrer">
                      <Download className="h-4 w-4" />
                      Download original
                    </a>
                  </Button>
                )}
                <Input
                  value={notes[item.id] ?? ''}
                  onChange={(event) => setNotes((current) => ({ ...current, [item.id]: event.target.value }))}
                  placeholder="Review notes (optional)"
                />
                <div className="flex gap-2">
                  <Button type="button" size="sm" disabled={busy[item.id] || (isHeifMimeType(item.mime_type) && checkedOriginals[item.id] !== `${reviewEpoch}:${item.download_url}`)} onClick={() => void moderate(item, 'approve')}>
                    Approve
                  </Button>
                  <Button
                    type="button"
                    size="sm"
                    variant="destructive"
                    disabled={busy[item.id]}
                    onClick={() => void moderate(item, 'reject')}
                  >
                    Reject
                  </Button>
                </div>
              </CardContent>
            </Card>
          ))}
        </div>
      )}
      {hasMore && (
        <div className="mt-6 flex justify-center">
          <Button type="button" variant="outline" disabled={loadingMore} onClick={() => void load(filter, page + 1)}>
            {loadingMore ? 'Loading…' : 'Load more'}
          </Button>
        </div>
      )}
      <Toaster position="top-right" richColors closeButton />
    </div>
  );
}

const mountEl = document.getElementById('admin-media');
if (mountEl) {
  createRoot(mountEl).render(<AdminMediaPage />);
}
