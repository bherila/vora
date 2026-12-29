import { CalendarPlus, ChevronDown, FolderHeart, ImagePlus, LayoutGrid, Link2, List, MonitorPlay, Pencil, Pin, RefreshCw, SlidersHorizontal, Star, Tags, Users } from 'lucide-react';
import { type MouseEvent, type PointerEvent, type ReactNode, type RefObject, useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { RequestChat } from '@/chat/RequestChat';
import { FavoriteButton } from '@/components/favorite-button';
import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Popover, PopoverContent, PopoverTrigger } from '@/components/ui/popover';
import { gallerySections } from '@/events/capture-time';
import { CuratorEditor, EventMediaDialog } from '@/events/EventDialogs';
import { EventPhotoEditor, mergeable } from '@/events/EventPhotoEditor';
import { EventTagEditor, TagFilters } from '@/events/EventTags';
import { pendingUpload, useGridReview } from '@/events/GridReview';
import { eventFormHref, eventGuestsHref, slideshowHref } from '@/events/links';
import { EVENT_REFRESH_LIMIT, eventMediaStatus, eventRefreshDelay, isShared, mediaNeedsRefresh } from '@/events/media-status';
import { PinnedMedia, type PinToggle } from '@/events/PinnedMedia';
import type { ReviewAction } from '@/events/ReviewPanel';
import { registerShareTarget } from '@/events/sharedFiles';
import { type EventAttendee, eventError, type EventMediaItem, type EventProfile, type EventSettings } from '@/events/types';
import { type ListingResponse, useGalleryPages } from '@/events/useGalleryPages';
import { isPublished, usePins } from '@/events/usePins';
import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms, moduleEnabled, sitePreference } from '@/instance';
import { formatLocale, t, tc } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { BulkTransferActions } from '@/media/BulkTransferActions';
import { GalleryBackToTop } from '@/media/GalleryBackToTop';
import { useGallerySentinel, warmThumbnails } from '@/media/galleryLoading';
import { hiddenMessage, hiddenSelectionMessage, hiddenToast, hideError, type HideResult, type HideScope, HideSelectedAction, hideSelection, unhideMedia, unhideSelection } from '@/media/hide';
import { MediaGrid } from '@/media/MediaGrid';
import { MediaThumbnailGrid, THUMBNAIL_GRID_FIRST_ROW } from '@/media/MediaThumbnailGrid';
import { prefetchAllowed, prefetchInto, preloadImage, TtlCache } from '@/media/prefetch';
import { TagBadges } from '@/media/tags';
import { LiveBadge, VersionsBadge } from '@/media/TileBadges';
import { VideoQualityBadges } from '@/media/VideoQuality';

function pageUrl(params: URLSearchParams, changes: Record<string, string | null>, pathname = window.location.pathname): string {
  const next = new URLSearchParams(params);
  if ('item' in changes) next.delete('media');
  for (const [key, value] of Object.entries(changes)) {
    if (value) next.set(key, value);
    else next.delete(key);
  }
  return `${pathname}${next.size ? `?${next.toString()}` : ''}`;
}

type GalleryView = 'gallery' | 'details';

const clearSearch = { source: null, tag: null, title: null, from: null, to: null };

interface GallerySearch {
  title: string;
  from: string;
  to: string;
}

interface GallerySearchFormProps extends GallerySearch {
  timezone: string;
  onSearch: (values: GallerySearch) => void;
}

function GallerySearchForm({ title, from, to, timezone, onSearch }: GallerySearchFormProps) {
  const [query, setQuery] = useState(title);
  const [start, setStart] = useState(from);
  const [end, setEnd] = useState(to);
  return <form role="search" aria-label={t('Search event media')} className="grid w-full min-w-0 gap-3 border-t pt-3 sm:grid-cols-2 lg:grid-cols-[1fr_11rem_11rem_auto] lg:items-end" onSubmit={(event) => {
    event.preventDefault();
    onSearch({ title: query.trim(), from: start, to: end });
  }}>
    <div className="grid min-w-0 gap-1 sm:col-span-2 lg:col-span-1">
      <Label htmlFor="event-title">{t('Title contains')}</Label>
      <Input id="event-title" type="search" name="title" maxLength={100} value={query} onChange={(event) => setQuery(event.target.value)} />
    </div>
    <div className="grid min-w-0 gap-1">
      <Label htmlFor="event-from">{t('From')}</Label>
      <Input id="event-from" type="date" name="from" min="1990-01-01" max="2100-12-31" value={start} onChange={(event) => setStart(event.target.value)} aria-describedby="event-date-help" />
    </div>
    <div className="grid min-w-0 gap-1">
      <Label htmlFor="event-to">{t('Through')}</Label>
      <Input id="event-to" type="date" name="to" min={start || '1990-01-01'} max="2100-12-31" value={end} onChange={(event) => setEnd(event.target.value)} aria-describedby="event-date-help" />
    </div>
    <Button type="submit" className="sm:col-span-2 lg:col-span-1">{t('Search')}</Button>
    <p id="event-date-help" className="col-span-full text-xs text-muted-foreground">{t('Dates include both days in :timezone. We use the time taken, or upload time when unknown.', { timezone })}</p>
  </form>;
}

interface ListingFilters extends GallerySearch {
  source: string;
  tag: string;
  eventUlid: string;
  section: string;
  viewerId: number | undefined;
  attendeeId: string;
  favoritesOf: string;
  featured: boolean;
  videoFilter: string;
  recent: boolean;
  /** The site's default order; only a different choice is named in the request. */
  defaultRecent: boolean;
  reviewMode: boolean;
}

/** All pages, including prefetched neighbours, share a single filter set. */
function listingFilters({ source, tag, eventUlid, section, viewerId, attendeeId, favoritesOf, featured, videoFilter, recent, defaultRecent, reviewMode, title, from, to }: ListingFilters): string {
  const search = new URLSearchParams();
  if (source) search.set('source', source);
  if (tag) search.set('tag', tag);
  if (eventUlid) search.set('event_ulid', eventUlid);
  if (section === 'mine' && viewerId) search.set('attendee_id', String(viewerId));
  else if (attendeeId) search.set('attendee_id', attendeeId);
  if (favoritesOf) search.set('favorites_of', favoritesOf);
  if (featured) search.set('featured', '1');
  if (videoFilter) search.set('video', videoFilter);
  if (recent !== defaultRecent) search.set('sort', recent ? 'recent' : 'taken');
  if (reviewMode) search.set('review', '1');
  if (title) search.set('title', title);
  if (from) search.set('from', from);
  if (to) search.set('to', to);
  return search.toString();
}

function listingQuery(page: number, filters: string): string {
  return `page=${page}${filters ? '&' + filters : ''}`;
}

interface DetailResponse { data: EventMediaItem }

const fetchListing = (query: string): Promise<ListingResponse> => fetchWrapper.get(`/api/events/media?${query}`) as Promise<ListingResponse>;
const fetchDetail = (ulid: string): Promise<DetailResponse> => fetchWrapper.get(`/api/events/media/${encodeURIComponent(ulid)}`) as Promise<DetailResponse>;

/**
 * Prefetched details and listing pages are kept briefly and used once, so
 * moderation, deletion and revoked access show on the next fetch. They come
 * from the same API routes the viewer uses, authorized the same way.
 */
const PREFETCH_TTL_MS = 30_000;
const PREFETCHED_DETAILS = 6;
const PREFETCHED_PAGES = 2;

interface PrefetchCaches {
  images: Map<string, AbortController>;
  detail: TtlCache<Promise<DetailResponse>>;
  listing: TtlCache<Promise<ListingResponse>>;
}

/** The page's prefetch caches, made on first use. */
function prefetchCachesOf(ref: RefObject<PrefetchCaches | null>): PrefetchCaches {
  return ref.current ??= {
    images: new Map(),
    detail: new TtlCache(PREFETCHED_DETAILS, PREFETCH_TTL_MS),
    listing: new TtlCache(PREFETCHED_PAGES, PREFETCH_TTL_MS),
  };
}

/**
 * Brings the tile of the item the viewer showed last into view, when browsing
 * the viewer moved past what the gallery showed when it opened. A pinned item
 * has two links; the one among the days is its tile. `item` is what the viewer
 * showed, which can be a version that is pinned while its group has another tile.
 */
function revealTile({ tile, item }: { tile: string; item: string }): void {
  const linksTo = (ulid: string): HTMLElement[] => /^[\w-]+$/.test(ulid) ? Array.from(document.querySelectorAll<HTMLElement>(`a[href*="item=${ulid}"]`)) : [];
  const links = linksTo(tile);
  const onScreen = [...links, ...linksTo(item)].some((link) => {
    const { top, bottom } = link.getBoundingClientRect();
    return top >= 0 && bottom <= window.innerHeight;
  });
  if (onScreen) return;
  links.find((link) => !link.closest('[data-pinned-media]'))?.scrollIntoView({ block: 'center' });
}

// One request for both the viewer and the preload, so signed URLs match.
// A selected photo keeps its in-flight download across the detail change.
function warmDetail(caches: PrefetchCaches, ulid: string): void {
  if (caches.detail.has(ulid)) return;
  const request = prefetchInto(caches.detail, ulid, () => fetchDetail(ulid));
  void request.then(async ({ data }) => {
    if (caches.detail.get(ulid) !== request || data.type !== 'photo' || data.upload_status !== 'ready'
      || !data.url || data.viewer_hidden || data.review || caches.images.has(ulid)) return;
    const oldest = caches.images.keys().next().value;
    if (caches.images.size >= PREFETCHED_DETAILS && oldest !== undefined) {
      caches.images.get(oldest)?.abort();
      caches.images.delete(oldest);
    }
    const controller = new AbortController();
    caches.images.set(ulid, controller);
    try {
      await preloadImage(data.url, { signal: controller.signal, decode: true });
    } finally {
      if (caches.images.get(ulid) === controller) caches.images.delete(ulid);
    }
  }).catch(() => undefined);
}

function clearPrefetch(caches: PrefetchCaches | null): void {
  if (!caches) return;
  caches.detail.clear();
  caches.listing.clear();
  for (const controller of caches.images.values()) controller.abort();
  caches.images.clear();
}

const GALLERY_VIEW_KEY = 'vora:events:view';

function storedGalleryView(): GalleryView {
  try { return localStorage.getItem(GALLERY_VIEW_KEY) === 'details' ? 'details' : 'gallery'; } catch { return 'gallery'; }
}

function eventDate(event: EventProfile): string | null {
  if (!event.starts_at) return null;
  try {
    return `${new Intl.DateTimeFormat(formatLocale(), { dateStyle: 'medium', timeStyle: 'short', timeZone: event.timezone }).format(new Date(event.starts_at))} (${event.timezone})`;
  } catch { return event.starts_at; }
}

function EventManagement({ returnPath, onCurators }: { returnPath: string; onCurators: (() => void) | undefined }) {
  const [open, setOpen] = useState(false);
  const action = 'h-10 w-full justify-start';
  return <Popover open={open} onOpenChange={setOpen}>
    <PopoverTrigger asChild>
      <Button variant="outline" className="h-10 flex-1 sm:flex-none">{t('Manage events')}{' '}<ChevronDown aria-hidden="true" /></Button>
    </PopoverTrigger>
    <PopoverContent aria-label={t('Manage events')} align="start" className="w-60 p-1">
      <Button asChild variant="ghost" className={action}><a href={eventFormHref(null, returnPath)}><CalendarPlus aria-hidden="true" />{t('Create event')}</a></Button>
      <Button asChild variant="ghost" className={action}><a href="/events/organizer"><Users aria-hidden="true" />{t('Manage attendees')}</a></Button>
      {onCurators && <Button variant="ghost" className={action} onClick={() => { setOpen(false); onCurators(); }}><Star aria-hidden="true" />{t('Manage featured curators')}</Button>}
    </PopoverContent>
  </Popover>;
}

export function EventsPage() {
  const heading = useRef<HTMLHeadingElement>(null);
  const [location, setLocation] = useState(() => window.location.pathname + window.location.search);
  const [events, setEvents] = useState<EventProfile[]>([]);
  const [attendees, setAttendees] = useState<EventAttendee[]>([]);
  const [settings, setSettings] = useState<EventSettings | null>(null);
  const { pages, items, meta, put, reset, remove } = useGalleryPages();
  const byId = useMemo(() => new Map(items.map((item) => [item.id, item])), [items]);
  const [appending, setAppending] = useState(false);
  const [appendError, setAppendError] = useState('');
  const nextRequest = useRef<AbortController | null>(null);
  const [firstPage, setFirstPage] = useState<number | null>(null);
  const detailPage = useRef<number | null>(null);
  // Set to read this page and every loaded one after it again, together.
  const reloadFrom = useRef<number | null>(null);
  const loadedThrough = useRef(1);
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [view, setView] = useState<GalleryView>(storedGalleryView);
  const [selecting, setSelecting] = useState(false);
  const [hidingSelection, setHidingSelection] = useState(false);
  const [initialLoading, setInitialLoading] = useState(true);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');
  const [mediaError, setMediaError] = useState('');
  const [detailError, setDetailError] = useState('');
  const [detailLoading, setDetailLoading] = useState(false);
  const [activeItem, setActiveItem] = useState<EventMediaItem | null>(null);
  const [revision, setRevision] = useState(0);
  const [curatorsOpen, setCuratorsOpen] = useState(false);
  const filterButton = useRef<HTMLButtonElement>(null);
  const [filtersOpen, setFiltersOpen] = useState<boolean | null>(null);
  const [joiningLinkFallback, setJoiningLinkFallback] = useState('');
  const [listRevision, setListRevision] = useState(0);
  const [listRefreshPaused, setListRefreshPaused] = useState(false);
  const [detailRefreshPaused, setDetailRefreshPaused] = useState(false);
  const [detailRevision, setDetailRevision] = useState(0);
  const galleryScroll = useRef(0);
  const galleryPointerStart = useRef<{ anchor: HTMLAnchorElement; scroll: number } | null>(null);
  const itemRef = useRef('');
  // The tile of the item the viewer showed last, so closing it returns there.
  const lastShown = useRef({ tile: '', item: '' });
  const [returnTile, setReturnTile] = useState('');
  const openedHere = useRef(false);
  const pendingEdge = useRef<'first' | 'last' | null>(null);
  const previousListing = useRef('');
  const pendingScrollRestore = useRef<number | null>(null);
  const prefetchCaches = useRef<PrefetchCaches | null>(null);
  // The item whose image (or poster) has loaded, so warming its neighbours no longer competes with it.
  const [settledUlid, setSettledUlid] = useState('');
  // The hide whose item the viewer chose to show once, until the viewer closes.
  const [revealedHide, setRevealedHide] = useState('');
  const parsed = new URL(location, window.location.origin);
  const params = parsed.searchParams;
  const favoritesEnabled = moduleEnabled('favorites');
  const section = params.get('section') ?? 'all';
  const attendeePath = parsed.pathname.match(/^\/(?:events\/)?attendees\/(\d+)\/?$/);
  const attendeeId = attendeePath?.[1] ?? params.get('attendee_id') ?? '';
  const attendeeIndex = /^\/(?:events\/)?attendees\/?$/.test(parsed.pathname);
  const eventUlid = params.get('event_ulid') ?? '';
  const title = eventUlid ? params.get('title') ?? '' : '';
  const from = eventUlid ? params.get('from') ?? '' : '';
  const to = eventUlid ? params.get('to') ?? '' : '';
  const favoritesOf = favoritesEnabled ? params.get('favorites_of') ?? '' : '';
  const featured = favoritesEnabled && params.get('featured') === '1';
  // The site's default order (Admin → Features) applies until the URL names one.
  const defaultSort = sitePreference('gallery_sort');
  const sortParam = params.get('sort');
  const recent = sortParam === 'recent' || (sortParam !== 'taken' && defaultSort === 'recent');
  const videoFilter = ['4k', 'hfr'].includes(params.get('video') ?? '') ? params.get('video')! : '';
  const reviewMode = params.get('review') === '1';
  const source = !reviewMode && ['official', 'community'].includes(params.get('source') ?? '') ? params.get('source')! : '';
  const tag = !reviewMode ? params.get('tag') ?? '' : '';
  const [proposal, setProposal] = useState(() => {
    const fragment = new URLSearchParams(window.location.hash.slice(1));
    return fragment.has('proposal') ? fragment : null;
  });
  const [editPhotos, setEditPhotos] = useState<'group' | 'move' | null>(null);
  const [tagging, setTagging] = useState(!!proposal);
  const itemUlid = params.get('item') ?? params.get('media') ?? '';
  const urlPage = Math.max(1, Number.parseInt(params.get('page') ?? '1', 10) || 1);
  // A dialog URL can name a later page while the list underneath still starts at one.
  const page = itemUlid && firstPage !== null ? firstPage : urlPage;
  const lastLoaded = meta?.current_page ?? page;
  useEffect(() => { loadedThrough.current = lastLoaded; }, [lastLoaded]);
  // With one accessible Event, all media is that Event's: name it instead of
  // offering a choice. Presentation only: the listing still asks for whatever
  // the URL names, so the viewer's own uploads elsewhere stay listed.
  const soleEvent = events.length === 1 ? events[0] : undefined;
  const selectedEvent = eventUlid ? events.find((event) => event.ulid === eventUlid) : soleEvent;
  const selectedAttendee = attendees.find((attendee) => String(attendee.id) === attendeeId);
  /** Whether this viewer looks after the Event, as its host or an administrator. */
  const manages = (ulid: string | undefined): boolean => events.some((event) => event.ulid === ulid && event.can_manage);
  const canSelectItem = (item: { id: number; upload_status: string }): boolean => item.upload_status === 'ready'
    && (!reviewMode || !!byId.get(item.id)?.review?.pending);
  const selectableItems = items.filter(canSelectItem);
  const selectedItems = selectableItems.filter((item) => selectedIds.includes(item.id));
  const isEventIndex = section === 'events' && !attendeeIndex && !attendeeId;
  const showMedia = !isEventIndex && !attendeeIndex;
  // Anything that reloads or changes media drops what was prefetched before it.
  const dropPrefetched = (): void => clearPrefetch(prefetchCaches.current);
  useEffect(() => {
    const caches = prefetchCachesOf(prefetchCaches);
    return () => clearPrefetch(caches);
  }, []);
  const viewerId = settings?.viewer_id;
  const warmPhoto = useCallback((ulid: string): void => {
    if (viewerId && prefetchAllowed()) warmDetail(prefetchCachesOf(prefetchCaches), ulid);
  }, [viewerId]);
  const refresh = (): void => { dropPrefetched(); setRevision((value) => value + 1); };
  const reloadDetail = (): void => { setActiveItem(null); dropPrefetched(); setDetailRevision((value) => value + 1); };
  useEffect(() => { setSelectedIds([]); setEditPhotos(null); }, [location]);
  const changeView = (next: GalleryView): void => {
    setView(next);
    setSelecting(false);
    setSelectedIds([]);
    try { localStorage.setItem(GALLERY_VIEW_KEY, next); } catch { /* Per-viewer convenience only. */ }
  };
  useEffect(() => {
    setSelectedIds((current) => current.filter((id) => items.some((item) => item.id === id && item.upload_status === 'ready')));
  }, [items]);
  const replaceLocation = (url: string): void => {
    window.history.replaceState(window.history.state, '', url);
    setLocation(window.location.pathname + window.location.search);
  };
  useEffect(registerShareTarget, []);
  const navigate = (url: string, scrollPosition = window.scrollY): void => {
    pendingScrollRestore.current = null;
    const target = new URL(url, window.location.origin);
    const targetItem = target.searchParams.get('item') ?? target.searchParams.get('media');
    if (targetItem && itemRef.current) { replaceLocation(url); return; }
    if (targetItem) { setFirstPage(page); galleryScroll.current = scrollPosition; openedHere.current = true; lastShown.current = { tile: '', item: '' }; }
    if (!targetItem) {
      setFirstPage(null);
      dropPrefetched();
      window.scrollTo(0, 0);
    }
    window.history.pushState(targetItem ? { eventViewer: true } : {}, '', url);
    setLocation(window.location.pathname + window.location.search);
  };
  const restoreScroll = (): void => {
    pendingScrollRestore.current = galleryScroll.current;
    window.requestAnimationFrame(() => { window.scrollTo(0, galleryScroll.current); revealTile(lastShown.current); });
  };
  const closeItem = (): void => {
    pendingEdge.current = null;
    dropPrefetched();
    if (openedHere.current && (window.history.state as { eventViewer?: boolean } | null)?.eventViewer) window.history.back();
    else { replaceLocation(pageUrl(params, { item: null })); restoreScroll(); setListRevision((value) => value + 1); }
  };
  useEffect(() => {
    itemRef.current = itemUlid;
    if (!itemUlid) setRevealedHide('');
  }, [itemUlid]);
  const captureGalleryPointer = (event: PointerEvent<HTMLElement>): void => {
    const anchor = (event.target as HTMLElement).closest('a');
    // Some mobile browsers scroll a link into focus before dispatching its click.
    galleryPointerStart.current = event.button === 0 && anchor ? { anchor, scroll: window.scrollY } : null;
  };
  const followInternalLink = (event: MouseEvent<HTMLElement>): void => {
    const pointerStart = galleryPointerStart.current;
    galleryPointerStart.current = null;
    if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
    const anchor = (event.target as HTMLElement).closest('a');
    // Only the views this page draws itself; other /events pages (the event
    // form, the organizer) load as pages.
    if (!anchor || anchor.origin !== window.location.origin || !/^\/(?:events\/?|(?:events\/)?attendees(?:\/\d+)?\/?)$/.test(anchor.pathname)) return;
    event.preventDefault();
    navigate(anchor.pathname + anchor.search, event.detail > 0 && pointerStart?.anchor === anchor ? pointerStart.scroll : window.scrollY);
  };

  useEffect(() => {
    const popstate = (): void => {
      const next = new URLSearchParams(window.location.search);
      if (itemRef.current && !next.get('item') && !next.get('media')) {
        pendingEdge.current = null;
        setFirstPage(null);
        clearPrefetch(prefetchCaches.current);
        setListRevision((value) => value + 1);
        pendingScrollRestore.current = galleryScroll.current;
        window.requestAnimationFrame(() => { window.scrollTo(0, galleryScroll.current); revealTile(lastShown.current); });
      }
      setLocation(window.location.pathname + window.location.search);
    };
    window.addEventListener('popstate', popstate);
    return () => window.removeEventListener('popstate', popstate);
  }, []);

  useEffect(() => {
    let active = true;
    setError('');
    Promise.all([
      fetchWrapper.get('/api/events') as Promise<{ data: EventProfile[] }>,
      fetchWrapper.get('/api/events/attendees') as Promise<{ data: EventAttendee[] }>,
      fetchWrapper.get('/api/events/settings') as Promise<{ data: EventSettings }>,
    ]).then(([eventResponse, attendeeResponse, settingsResponse]) => {
      if (!active) return;
      setEvents(eventResponse.data);
      setAttendees(attendeeResponse.data);
      setSettings(settingsResponse.data);
    }).catch((error: unknown) => { if (active) setError(eventError(error)); })
      .finally(() => { if (active) setInitialLoading(false); });
    return () => { active = false; };
  }, [revision]);

  const filters = listingFilters({ source, tag, eventUlid, section, viewerId, attendeeId, favoritesOf, featured, videoFilter, recent, defaultRecent: defaultSort === 'recent', reviewMode, title, from, to });
  useEffect(() => {
    nextRequest.current?.abort();
    nextRequest.current = null;
    setAppending(false);
    setAppendError('');
    if (!showMedia || !viewerId) { pendingScrollRestore.current = null; return; }
    let active = true;
    let timer: number | undefined;
    let attempts = 0;
    const base = viewerId + ':' + listingQuery(page, filters);
    const changed = previousListing.current !== base;
    previousListing.current = base;
    // Within what is loaded now: the filters may have changed since it was set.
    const spanStart = changed || reloadFrom.current === null ? null : Math.max(page, Math.min(reloadFrom.current, loadedThrough.current));
    const targetPage = changed ? page : spanStart ?? detailPage.current ?? page;
    reloadFrom.current = null;
    detailPage.current = null;
    // Pages after the first, read once; polling reads only the first again.
    const following = spanStart === null ? [] : Array.from({ length: Math.max(0, loadedThrough.current - spanStart) }, (_, index) => spanStart + index + 1);
    const key = listingQuery(targetPage, filters);
    // A page the viewer warmed while at the edge of this one; later polls fetch afresh.
    let warmed = prefetchCachesOf(prefetchCaches).listing.take(key);
    if (changed) { setLoading(true); reset(); }
    setMediaError('');
    setListRefreshPaused(false);
    const load = async (): Promise<void> => {
      try {
        const request = warmed ? warmed.catch(() => fetchListing(key)) : fetchListing(key);
        warmed = undefined;
        const [result, ...later] = await Promise.all([request, ...following.splice(0).map((number) => fetchListing(listingQuery(number, filters)))]);
        if (!active) return;
        // Moderating or deleting the last item on a later page empties it; step back
        // to the last page that still has items instead of claiming none remain.
        if (result.data.length === 0 && page > 1 && result.meta.last_page < page) {
          replaceLocation(pageUrl(new URLSearchParams(window.location.search), { page: result.meta.last_page > 1 ? String(result.meta.last_page) : null }));
          return;
        }
        [result, ...later].forEach(put);
        if (pendingScrollRestore.current !== null) {
          const scroll = pendingScrollRestore.current;
          pendingScrollRestore.current = null;
          window.requestAnimationFrame(() => { window.scrollTo(0, scroll); revealTile(lastShown.current); });
        }
        const edge = pendingEdge.current;
        pendingEdge.current = null;
        if (edge) {
          const target = edge === 'first' ? result.data[0] : result.data.at(-1);
          const url = new URL(window.location.href);
          url.searchParams.delete('media');
          if (target) url.searchParams.set('item', target.ulid);
          else url.searchParams.delete('item');
          window.history.replaceState(window.history.state, '', url);
          setLocation(url.pathname + url.search);
        }
        if (result.data.some(mediaNeedsRefresh)) schedule();
      } catch (error) {
        if (!active) return;
        reset(); setMediaError(eventError(error));
      } finally { if (active) setLoading(false); }
    };
    const schedule = (): void => {
      if (!active) return;
      if (attempts >= EVENT_REFRESH_LIMIT) { setListRefreshPaused(true); return; }
      timer = window.setTimeout(() => {
        attempts += 1;
        if (document.hidden) schedule();
        else void load();
      }, eventRefreshDelay(attempts));
    };
    void load();
    return () => { active = false; window.clearTimeout(timer); nextRequest.current?.abort(); };
  }, [reset, put, showMedia, viewerId, page, filters, revision, listRevision]);

  useEffect(() => {
    let active = true;
    let timer: number | undefined;
    let attempts = 0;
    setDetailError('');
    setDetailRefreshPaused(false);
    // Keep the viewer mounted while moving between items. A close, refusal
    // or explicit refresh still discards the previous detail.
    if (!itemUlid) { setActiveItem(null); setDetailLoading(false); return; }
    setDetailLoading(true);
    // Use a detail prefetched while viewing a neighbour once; polling fetches afresh.
    let warmed = prefetchCachesOf(prefetchCaches).detail.take(itemUlid);
    const load = async (): Promise<void> => {
      try {
        const request = warmed ? warmed.catch(() => fetchDetail(itemUlid)) : fetchDetail(itemUlid);
        warmed = undefined;
        const response = await request;
        if (!active) return;
        setActiveItem(response.data);
        if (mediaNeedsRefresh(response.data)) schedule();
      } catch (error) {
        if (!active) return;
        setActiveItem(null);
        remove(itemUlid);
        setDetailError(eventError(error));
      } finally { if (active) setDetailLoading(false); }
    };
    const schedule = (): void => {
      if (!active) return;
      if (attempts >= EVENT_REFRESH_LIMIT) { setDetailRefreshPaused(true); return; }
      timer = window.setTimeout(() => {
        attempts += 1;
        if (document.hidden) schedule();
        else void load();
      }, eventRefreshDelay(attempts));
    };
    void load();
    return () => { active = false; window.clearTimeout(timer); };
  }, [itemUlid, detailRevision, remove]);

  const loadNext = useCallback((openFirst = false): void => {
    if (!viewerId || !meta?.has_more || nextRequest.current || loading) return;
    const target = lastLoaded + 1;
    const query = listingQuery(target, filters);
    const controller = new AbortController();
    nextRequest.current = controller;
    setAppending(true);
    setAppendError('');
    const warmed = prefetchCachesOf(prefetchCaches).listing.take(query);
    const request = warmed ? warmed.catch(() => fetchListing(query)) : fetchListing(query);
    void request.then((result) => {
      if (controller.signal.aborted) return;
      if (result.meta.current_page !== target) throw new Error(t('Unexpected gallery page.'));
      put(result);
      if (openFirst && itemRef.current) {
        const next = result.data.find((item) => !byId.has(item.id));
        if (next) {
          setFirstPage(page);
          replaceLocation(pageUrl(new URLSearchParams(window.location.search), { item: next.ulid, page: String(target) }));
        }
      } else if (!itemRef.current) {
        warmThumbnails(result.data);
      }
    }).catch((error: unknown) => {
      if (controller.signal.aborted) return;
      setAppendError(eventError(error));
      if (openFirst && itemRef.current) toast.error(eventError(error));
    }).finally(() => {
      if (nextRequest.current === controller) {
        nextRequest.current = null;
        setAppending(false);
      }
    });
  }, [viewerId, meta, loading, lastLoaded, filters, put, byId, page]);
  const sentinel = useGallerySentinel(
    showMedia && !!meta?.has_more && !reviewMode && !itemUlid && !loading && !appending && !appendError,
    loadNext, prefetchAllowed() ? 720 : 0,
  );

  const concreteIndex = items.findIndex((item) => item.ulid === itemUlid);
  const activeGroup = activeItem?.photo_versions?.preferred_ulid;
  const activeIndex = concreteIndex >= 0 ? concreteIndex : activeGroup ? items.findIndex((item) => item.photo_versions?.preferred_ulid === activeGroup || item.ulid === activeGroup) : -1;
  useEffect(() => {
    if (!itemUlid || activeIndex < 0) return;
    for (const [index, result] of pages) {
      if (result.data.some((item) => item.id === items[activeIndex]?.id)) {
        detailPage.current = index;
        break;
      }
    }
  }, [pages, items, itemUlid, activeIndex]);
  // A version shown from a group returns to the group's tile.
  const shownTile = itemUlid && activeIndex >= 0 ? items[activeIndex]?.ulid ?? '' : '';
  useEffect(() => {
    if (!shownTile) return;
    lastShown.current = { tile: shownTile, item: itemUlid };
    setReturnTile(shownTile);
  }, [shownTile, itemUlid]);
  const browse = (direction: -1 | 1): void => {
    if (activeIndex < 0) return;
    const target = activeIndex >= 0 ? items[activeIndex + direction] : undefined;
    if (target) replaceLocation(pageUrl(params, { item: target.ulid }));
    else if (direction === 1 && !reviewMode) loadNext(true);
    else if (direction === -1 ? page > 1 : meta?.has_more) {
      setFirstPage(null);
      pendingEdge.current = direction === -1 ? 'last' : 'first';
      replaceLocation(pageUrl(params, { page: String(page + direction) }));
    }
  };
  // Hidden from this viewer only: go to the version that took its place, else
  // to the next photo. The tile's own page of the gallery is read again.
  const hiddenByViewer = (result: HideResult, scope: HideScope): void => {
    const hidden = activeItem;
    if (!hidden) return;
    setActiveItem(null);
    const tile = activeIndex >= 0 ? items[activeIndex] : undefined;
    const holder = tile && Array.from(pages).find(([, listed]) => listed.data.some((item) => item.id === tile.id))?.[0];
    const next = result.next_ulid ?? (tile && (items[activeIndex + 1] ?? items[activeIndex - 1])?.ulid);
    const versionsLeft = result.next_ulid ? (hidden.photo_versions?.visible_count ?? 1) - 1 : 0;
    hiddenToast(hiddenMessage(hidden.type, scope, versionsLeft), async () => {
      await unhideMedia(result.ulid);
      detailPage.current = holder ?? null;
      if (itemRef.current) replaceLocation(pageUrl(new URLSearchParams(window.location.search), { item: hidden.ulid }));
      refresh();
    });
    if (next) replaceLocation(pageUrl(params, { item: next }));
    else closeItem();
    if (tile && !result.next_ulid) remove(tile.ulid);
    refresh();
  };
  // Hiding several moves every later item up, so the pages shown are read again
  // from the first one that changed, and so are the pins. The gallery keeps its place.
  const hideable = selectedItems.filter((item) => !item.owned && !item.review);
  const hideSelected = async (): Promise<void> => {
    const own = selectedItems.filter((item) => item.owned).length;
    // The viewer's own version can take over a hidden card at its own time, on an earlier page.
    const from = hideable.some((item) => item.photo_versions) ? page
      : Array.from(pages).find(([, listed]) => listed.data.some((item) => hideable.some(({ id }) => id === item.id)))?.[0] ?? page;
    const reload = (): void => { reloadFrom.current = from; refresh(); };
    setHidingSelection(true);
    try {
      const result = await hideSelection(hideable.map((item) => item.ulid));
      const { message, description } = hiddenSelectionMessage(hideable, result.hidden, own);
      hiddenToast(message, async () => { await unhideSelection(result.hides); reload(); }, description);
      setSelecting(false);
      setSelectedIds([]);
      reload();
    } catch (error) { toast.error(hideError(error)); }
    finally { setHidingSelection(false); }
  };
  // In the review queue, move straight to the next waiting item.
  const moderated = (action: ReviewAction): void => {
    toast.success(action === 'approve' ? t('Approved. Attendees can now see it.') : t('Rejected.'));
    const next = reviewMode && activeIndex >= 0 ? items[activeIndex + 1] ?? items[activeIndex - 1] : undefined;
    if (next) replaceLocation(pageUrl(params, { item: next.ulid }));
    else if (reviewMode) closeItem();
    else reloadDetail();
    refresh();
  };
  // Once the shown item has loaded, warm its neighbours: their details through
  // the viewer's own API and their images, and at a page edge the adjacent page.
  const prefetchFrom = activeItem && activeItem.ulid === itemUlid && activeItem.ulid === settledUlid ? activeIndex : -1;
  const shownUlid = activeItem?.ulid ?? '';
  const hasMore = !!meta?.has_more;
  useEffect(() => {
    if (prefetchFrom < 0 || !viewerId || !prefetchAllowed()) return;
    const controller = new AbortController();
    const { signal } = controller;
    const caches = prefetchCachesOf(prefetchCaches);
    const warmNeighbour = (ulid: string): void => {
      if (ulid !== shownUlid && !signal.aborted) warmDetail(caches, ulid);
    };
    const warmPage = (target: number, edge: 'first' | 'last'): void => {
      const query = listingQuery(target, filters);
      void prefetchInto(caches.listing, query, () => fetchListing(query))
        .then(({ data }) => {
          const neighbour = edge === 'first' ? data[0] : data.at(-1);
          if (neighbour) warmNeighbour(neighbour.ulid);
        })
        .catch(() => undefined);
    };
    const previous = items[prefetchFrom - 1];
    const next = items[prefetchFrom + 1];
    if (previous) warmNeighbour(previous.ulid);
    else if (page > 1) warmPage(page - 1, 'last');
    if (next) warmNeighbour(next.ulid);
    else if (hasMore) warmPage(lastLoaded + 1, 'first');
    return () => controller.abort();
  }, [prefetchFrom, shownUlid, items, page, lastLoaded, hasMore, viewerId, filters]);
  const copyJoiningLink = async (): Promise<void> => {
    if (!selectedEvent) return;
    try {
      await navigator.clipboard.writeText(`${window.location.origin}/events/join/${selectedEvent.ulid}`);
      setJoiningLinkFallback('');
      toast.success(t('Joining link copied. Attendees sign in and need access to this event.'));
    } catch {
      setJoiningLinkFallback(`${window.location.origin}/events/join/${selectedEvent.ulid}`);
      toast.error(t('Clipboard access is unavailable. Select and copy the joining link below.'));
    }
  };
  const allMediaUrl = pageUrl(params, { ...clearSearch, review: null, event_ulid: null, section: null, attendee_id: null, favorites_of: null, featured: null, video: null, page: null, item: null }, '/events');
  const eventsUrl = pageUrl(params, { ...clearSearch, review: null, event_ulid: null, section: 'events', attendee_id: null, favorites_of: null, featured: null, video: null, page: null, item: null }, '/events');
  // The event form returns here, without an open item.
  const returnPath = pageUrl(params, { item: null }, parsed.pathname);
  // The upload page opens on this event, or on Events with none chosen yet.
  const uploadUrl = pageUrl(new URLSearchParams(), {
    to: selectedEvent ? null : 'event', event: selectedEvent?.ulid ?? null, from: returnPath === '/events' ? null : returnPath,
  }, '/upload');
  const attendeesUrl = pageUrl(params, { ...clearSearch, review: null, section: null, attendee_id: null, favorites_of: null, featured: null, video: null, page: null, item: null }, '/attendees');
  const featuredUrl = pageUrl(params, { ...clearSearch, review: null, section: null, attendee_id: null, favorites_of: null, featured: '1', page: null, item: null }, '/events');
  const mineUrl = pageUrl(params, { ...clearSearch, review: null, section: 'mine', attendee_id: null, favorites_of: null, featured: null, video: null, page: null, item: null }, '/events');

  const curatorNames = settings?.featured_curators.map((curator) => curator.display_name).join(' & ') ?? '';
  const featuredLabel = curatorNames ? t(':curator_names’s favorites', { curator_names: curatorNames }) : t('Featured favorites');
  const libraryName = libraryTerms().name;
  const searchActive = !!title || !!from || !!to || !!attendeeId || !!favoritesOf || featured || !!videoFilter || section === 'mine';
  const filtersActive = searchActive || !!source || !!tag;
  const pins = usePins(selectedEvent?.ulid ?? '', showMedia && !!viewerId, revision);
  const filtersVisible = filtersOpen ?? searchActive;
  const searchGallery = (values: GallerySearch): void => {
    // On a phone the expanded filters can fill the screen. Reveal the
    // results and leave keyboard focus on the button to edit the search.
    setFiltersOpen(false);
    filterButton.current?.focus({ preventScroll: true });
    navigate(pageUrl(params, { ...values, event_ulid: selectedEvent?.ulid ?? null, page: null, item: null }));
  };
  const reviewUrl = pageUrl(params, { ...clearSearch, review: '1', section: null, attendee_id: null, favorites_of: null, featured: null, video: null, page: null, item: null }, '/events');
  const pendingReviewCount = settings?.pending_review_count ?? 0;
  const clearFiltersUrl = pageUrl(params, { ...clearSearch, review: reviewMode ? '1' : null, attendee_id: null, favorites_of: null, featured: null, video: null, section: null, page: null, item: null }, '/events');
  const videoFilterUrl = (value: string): string => pageUrl(params, { video: videoFilter === value ? null : value, review: null, page: null, item: null }, '/events');
  const mediaHeading = reviewMode ? t('Awaiting review') : featured ? featuredLabel : favoritesOf ? t(':name’s favorites', { name: attendees.find((entry) => String(entry.id) === favoritesOf)?.display_name ?? t('Attendee') }) : section === 'mine' ? t('My uploads') : selectedAttendee ? t('Uploads by :name', { name: selectedAttendee.display_name }) : selectedEvent?.name ?? t('All photos & videos');

  const tabClassName = 'shrink-0 whitespace-nowrap border-b-2 border-transparent py-2.5 text-sm max-[360px]:text-xs sm:px-1 font-medium text-muted-foreground hover:text-foreground aria-[current=page]:border-primary aria-[current=page]:text-foreground';
  const showEventHeading = !!selectedEvent && mediaHeading === selectedEvent.name;
  const hasSelection = !loading && selectedItems.length > 0;
  const sourceEvent = selectedItems[0]?.event?.ulid;
  const destinations = events.filter((event) => event.ulid !== sourceEvent);
  const publishedInOneEvent = hasSelection && !!sourceEvent && !reviewMode && !itemUlid
    && selectedItems.every((item) => item.event?.ulid === sourceEvent && !item.under_review && !item.gallery_hidden);
  // Editable by this viewer. Merging then explains any video or other format it cannot hold.
  const canEditSelection = publishedInOneEvent && selectedItems.every((item) => item.owned || settings?.is_admin);
  const canOrganize = canEditSelection && selectedItems.every(mergeable);
  const finishEdit = (): void => {
    setSelecting(false);
    setSelectedIds([]);
    previousListing.current = '';
    refresh();
  };
  const pinEvent = publishedInOneEvent && manages(sourceEvent) ? sourceEvent : undefined;
  const unpinning = !!pinEvent && selectedItems.every(pins.isPinned);
  const pinFull = !!pinEvent && !unpinning && pins.exceeds(pinEvent, selectedItems.filter((item) => !pins.isPinned(item)).length);
  const pinSelection = (): void => {
    if (!pinEvent) return;
    const count = selectedItems.length;
    const name = selectedItems[0]?.event?.name ?? t('the event');
    void pins.setPinned(pinEvent, selectedItems, !unpinning).then((saved) => {
      if (saved) toast.success(unpinning ? tc('Unpinned :count item.|Unpinned :count items.', count) : t('Pinned to the top of :name.', { name }));
    });
    setSelecting(false);
    setSelectedIds([]);
  };
  const viewedPin = ((): PinToggle | undefined => {
    const event = activeItem?.event;
    if (!activeItem || !event || !manages(event.ulid)) return undefined;
    const pinned = pins.isPinned(activeItem);
    // What attendees cannot see yet cannot be pinned; a pin it already has can go.
    if (!pinned && !isPublished(activeItem)) return undefined;
    return { pinned, full: pins.exceeds(event.ulid, 1), eventName: event.name, toggle: () => void pins.setPinned(event.ulid, [activeItem], !pinned) };
  })();
  const gridReview = useGridReview(!!settings?.can_review && !itemUlid, () => {
    setSelectedIds([]);
    setSelecting(false);
    refresh();
  });
  const reviewingSelection = reviewMode || (!!settings?.can_review && selectedItems.some(pendingUpload));
  const canTag = showMedia && settings?.is_admin && !reviewMode && !itemUlid;
  const tagButton = canTag && !loading && selectableItems.length > 0 && <Button size="sm" variant="outline" title={hasSelection ? t('Tag selected') : t('Tag media')} onClick={() => setTagging(true)}>
    {hasSelection ? <span>{tx('Tag<span> selected</span>', { span: (text) => <span className="max-sm:sr-only">{text}</span> })}</span> : <><Tags aria-hidden="true" /><span className="sr-only sm:not-sr-only">{t('Tag media')}</span></>}
  </Button>;
  const tagContext = [
    eventUlid ? selectedEvent?.name ?? eventUlid : t('All Events'),
    attendeeId ? selectedAttendee?.display_name ?? t('Uploader #:attendee_id', { attendee_id: attendeeId }) : section === 'mine' ? t('My uploads') : t('All uploaders'),
  ].join(' · ');
  const renderThumbnails = (list: EventMediaItem[], startIndex = 0): ReactNode => <MediaThumbnailGrid items={list} onWarmPhoto={itemUlid || selecting || reviewMode ? undefined : warmPhoto} gallerySize={items.length} priorityCount={Math.max(0, THUMBNAIL_GRID_FIRST_ROW - startIndex)} selecting={selecting} selectedIds={selectedIds} onSelectionChange={setSelectedIds} canSelect={canSelectItem} getHref={(item) => pageUrl(params, { item: item.ulid })} keepMountedUlid={returnTile || undefined} renderOverlay={(media) => {
    const item = byId.get(media.id);
    if (!item) return null;
    const shared = isShared(item);
    const controls = !selecting && gridReview.actions([item], 'tile');
    const official = item.tags?.some((entry) => entry.slug === 'official');
    const pinned = pins.isPinned(item);
    return <>
      {shared && !!item.discussion_count && <span className="pointer-events-none absolute bottom-1 left-1 rounded bg-black/75 px-1.5 py-0.5 text-xs text-white">{tc(':count comment|:count comments', item.discussion_count)}</span>}
      {(pinned || item.photo_versions || item.live || official) && <span className="pointer-events-none absolute left-1 top-1 flex max-w-[80%] flex-wrap gap-0.5">
        {pinned && <span className="flex items-center rounded bg-black/75 p-1 text-white"><Pin aria-hidden="true" className="size-3 fill-current" /><span className="sr-only">{t('Pinned')}</span></span>}
        {official && <span className="rounded bg-black/75 px-1.5 py-0.5 text-[11px] font-medium text-white">{t('Official')}</span>}
        {item.live && <LiveBadge overlay />}
        {item.photo_versions && <VersionsBadge count={item.photo_versions.visible_count} preferred={item.photo_versions.is_preferred} />}
      </span>}
      {controls || (!shared && <span className="pointer-events-none absolute bottom-1 left-1 max-w-[calc(100%-2rem)] truncate rounded bg-black/65 px-1.5 py-0.5 text-[11px] text-white">{eventMediaStatus(item)}</span>)}
      {item.type === 'video' && <VideoQualityBadges quality={item.video_quality} overlay />}
      {!controls && item.favorited && <span className="pointer-events-none absolute bottom-1 right-1 text-yellow-300 drop-shadow"><Star aria-hidden="true" className="size-4 fill-current" /><span className="sr-only">{t('Favorited')}</span></span>}
    </>;
  }} />;
  const renderBulkActions = (compact: boolean): ReactNode => <div className="flex flex-wrap items-center gap-1">
    {gridReview.actions(selectedItems, 'selection')}
    {reviewingSelection ? <Button size="sm" variant="outline" onClick={() => setSelectedIds([])}>{t('Clear selection')}</Button> : <>
    {pinEvent && <Button size="sm" variant="outline" disabled={pinFull} title={pinFull ? t('An event can have 6 pins. Unpin one first.') : undefined} onClick={pinSelection}><Pin aria-hidden="true" />{unpinning ? t('Unpin') : <span>{tx('Pin<span> to top</span>', { span: (text) => <span className="max-sm:sr-only">{text}</span> })}</span>}</Button>}
    {pinFull && <span className="text-xs text-muted-foreground">{t('An event can have 6 pins.')}</span>}
    {tagButton}
    {canEditSelection && selectedItems.length > 1 && selectedItems.some(mergeable) && <Button size="sm" variant="outline" onClick={() => setEditPhotos('group')}><span>{tx('Merge<span> into group</span>', { span: (text) => <span className="max-sm:sr-only">{text}</span> })}</span></Button>}
    {canOrganize && destinations.length > 0 && <Button size="sm" variant="outline" onClick={() => setEditPhotos('move')}><span>{tx('Move<span> to Event</span>', { span: (text) => <span className="max-sm:sr-only">{text}</span> })}</span></Button>}
    <HideSelectedAction count={hideable.length} own={selectedItems.filter((item) => item.owned).length} busy={hidingSelection} onHide={() => void hideSelected()} />
    <BulkTransferActions compact={compact} source="events" ulids={selectedItems.map((item) => item.ulid)} saveUlids={selectedItems.filter((item) => item.can_save_to_library).map((item) => item.ulid)} downloadUlids={selectedItems.filter((item) => item.download_url !== null).map((item) => item.ulid)} canSave={moduleEnabled('library') && selectedItems.some((item) => item.can_save_to_library)} onSaved={() => { setSelectedIds([]); refresh(); }} onClear={() => setSelectedIds([])} /></>}</div>;

  return <div className={`mx-auto w-full ${BROWSING_PAGE_WIDTH} space-y-3 sm:px-4 sm:py-4`} onPointerDownCapture={captureGalleryPointer} onClick={followInternalLink}>
    <Toaster />
    <header className="flex flex-wrap items-center justify-between gap-x-5 gap-y-1 border-b">
      <h1 ref={heading} tabIndex={-1} className="sr-only">{t('Event photos & videos')}</h1>
      {!initialLoading && !error && <div className="flex w-full flex-wrap items-center gap-2 sm:w-auto lg:order-last lg:pb-1">
        {settings?.is_admin && <EventManagement returnPath={returnPath} onCurators={favoritesEnabled ? () => setCuratorsOpen(true) : undefined} />}
        <Button asChild className="h-10 flex-1 sm:flex-none">
          <a href={uploadUrl} aria-label={t('Add photos & videos')}><ImagePlus aria-hidden="true" /><span className="hidden min-[400px]:inline">{t('Add photos & videos')}</span><span className="min-[400px]:hidden">{t('Add media')}</span></a>
        </Button>
      </div>}
      <nav aria-label={t('Event navigation')} className="flex w-full min-w-0 items-center justify-between gap-2 overflow-x-auto [scrollbar-width:none] sm:justify-start sm:gap-4 lg:w-auto lg:flex-1 lg:gap-5">
        <a href={allMediaUrl} aria-current={showMedia && !filtersActive && !eventUlid && !reviewMode ? 'page' : undefined} className={tabClassName} aria-label={t('All media')}>{tx('All<span> media</span>', { span: (text) => <span className="hidden sm:inline">{text}</span> })}</a>
        {(!soleEvent || isEventIndex) && <a href={eventsUrl} aria-current={isEventIndex ? 'page' : undefined} className={tabClassName}>{t('Events')}</a>}
        {favoritesEnabled && curatorNames && <a href={featuredUrl} aria-current={featured ? 'page' : undefined} className={`${tabClassName} max-w-52 truncate`} title={featuredLabel} aria-label={featuredLabel}>
          <span className="sm:hidden">{t('Favorites')}</span><span className="hidden sm:inline">{featuredLabel}</span>
        </a>}
        {settings?.can_review && (pendingReviewCount > 0 || reviewMode) && <a href={reviewUrl} aria-current={reviewMode ? 'page' : undefined} className={tabClassName} aria-label={t('Awaiting review (:pending_review_count)', { pending_review_count: pendingReviewCount })}>
          <span className="sm:hidden">{t('Review')}</span><span className="hidden sm:inline">{t('Awaiting review')}</span> ({pendingReviewCount})
        </a>}
        {moduleEnabled('library') && <a href="/library" className={tabClassName} aria-label={libraryName} title={libraryName}>
          <FolderHeart aria-hidden="true" className="size-5 sm:hidden" /><span className="hidden sm:inline">{libraryName}</span>
        </a>}
      </nav>
    </header>
    {initialLoading ? <p role="status">{t('Loading events…')}</p> : error ? <div role="alert" className="space-y-2 text-sm text-destructive"><p>{error}</p><Button variant="outline" onClick={refresh}>{t('Try again')}</Button></div> : <>
      {isEventIndex && <section aria-label={t('Available events')} className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
        {events.length === 0 && <p className="text-sm text-muted-foreground">{t('No events are available yet. An organizer will add them here.')}</p>}
        {events.map((event) => <Card key={event.ulid} className="py-0"><CardContent className="grid gap-2 p-4"><h2 className="font-semibold"><a href={pageUrl(params, { ...clearSearch, event_ulid: event.ulid, section: null, page: null, item: null }, '/events')} className="block underline underline-offset-4">{event.name}</a></h2>{eventDate(event) && <p className="text-xs text-muted-foreground">{eventDate(event)}</p>}<p className="text-xs text-muted-foreground">{event.visibility === 'everyone' ? t('All attendees') : t('Selected attendees')}</p>{event.description && <p className="text-sm">{event.description}</p>}{event.can_manage && <div className="flex flex-wrap gap-2"><Button asChild size="sm" variant="outline"><a href={eventGuestsHref(event.ulid)}>{t('Guests of :name', { name: event.name })}</a></Button>{event.can_edit && <Button asChild size="sm" variant="outline"><a href={eventFormHref(event.ulid, returnPath)}>{t('Edit :name', { name: event.name })}</a></Button>}</div>}</CardContent></Card>)}
      </section>}
      {listRefreshPaused && <p role="status" className="text-sm text-muted-foreground">{t('Automatic updates have paused. Choose Check for updates to look again.')}</p>}
      {!isEventIndex && <div className="flex flex-wrap items-center gap-1 sm:gap-2">
        <div className="flex min-w-0 flex-1 items-center gap-1">
          <div className="relative min-w-0 flex-1 md:max-w-64">
            {soleEvent && selectedEvent === soleEvent ? <p className="truncate py-2 text-sm font-medium">{soleEvent.name}</p> : <>
            <Label htmlFor="event-filter" className="sr-only">{t('Event')}</Label>
            <select id="event-filter" className="h-10 w-full min-w-0 appearance-none truncate rounded-md border bg-background pl-3 pr-7 text-sm font-medium hover:bg-muted/60 focus-visible:bg-muted/60 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring" value={eventUlid} onChange={(event) => navigate(pageUrl(params, { ...clearSearch, event_ulid: event.target.value, section: null, page: null, item: null }))}><option value="">{t('All events')}</option>{events.map((event) => <option key={event.ulid} value={event.ulid}>{event.name}</option>)}</select>
            <ChevronDown aria-hidden="true" className="pointer-events-none absolute right-1.5 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
            </>}
          </div>
          {selectedEvent && <Button asChild variant="ghost" size="icon"><a href={slideshowHref(selectedEvent.ulid)} aria-label={t('Show slideshow')} title={t('Show slideshow')}><MonitorPlay aria-hidden="true" /></a></Button>}
          {selectedEvent && <Button variant="ghost" size="icon" aria-label={t('Copy joining link')} title={t('Copy joining link')} onClick={() => void copyJoiningLink()}><Link2 aria-hidden="true" /></Button>}
          {selectedEvent?.can_manage && <Button asChild variant="ghost" size="icon"><a href={eventGuestsHref(selectedEvent.ulid)} aria-label={t('Guest list')} title={t('Guest list')}><Users aria-hidden="true" /></a></Button>}
          {selectedEvent?.can_edit && <Button asChild variant="ghost" size="icon"><a href={eventFormHref(selectedEvent.ulid, returnPath)} aria-label={t('Edit event')} title={t('Edit event')}><Pencil aria-hidden="true" /></a></Button>}
          <Button ref={filterButton} variant="ghost" size="icon" className="relative" aria-label={t('Filter media')} title={t('Filter media')} aria-expanded={filtersVisible} aria-controls="event-media-filters" onClick={() => setFiltersOpen((value) => !(value ?? searchActive))}><SlidersHorizontal aria-hidden="true" />{filtersActive && <span aria-hidden="true" className="absolute right-1.5 top-1.5 size-2 rounded-full bg-primary" />}</Button>
          <Button variant="ghost" size="icon" aria-label={t('Check for updates')} title={t('Check for updates')} onClick={refresh}><RefreshCw aria-hidden="true" /></Button>
        </div>
        {(searchActive || (filtersActive && filtersVisible)) && <a href={clearFiltersUrl} className="basis-full whitespace-nowrap text-sm underline underline-offset-4 lg:basis-auto">{t('Clear filters')}</a>}
        {showMedia && (
          <div className="ml-auto flex w-full items-center justify-end gap-1.5 sm:flex-wrap sm:gap-2 md:w-auto">
            <select aria-label={t('Sort media')} className="mr-auto h-9 min-w-0 rounded-md border bg-background px-2 text-sm md:mr-0" value={recent ? 'recent' : 'taken'} onChange={(event) => navigate(pageUrl(params, { sort: event.target.value === defaultSort ? null : event.target.value, page: null, item: null }))}><option value="taken">{t('Time taken')}</option><option value="recent">{t('Recently uploaded')}</option></select>
            {!hasSelection && tagButton}
            {view === 'gallery' && !loading && selectableItems.length > 0 && <Button size="sm" variant={selecting ? 'default' : 'outline'} aria-pressed={selecting} onClick={() => { if (selecting) setSelectedIds([]); setSelecting(!selecting); }}>{selecting ? t('Cancel') : t('Select')}</Button>}
            <div role="group" aria-label={t('Layout')} className="inline-flex shrink-0 overflow-hidden rounded-md border">
              <Button variant="ghost" size="icon-sm" className="rounded-none aria-pressed:bg-muted" aria-label={t('Gallery view')} title={t('Gallery view')} aria-pressed={view === 'gallery'} onClick={() => changeView('gallery')}><LayoutGrid aria-hidden="true" /></Button>
              <Button variant="ghost" size="icon-sm" className="rounded-none aria-pressed:bg-muted" aria-label={t('Details view')} title={t('Details view')} aria-pressed={view === 'details'} onClick={() => changeView('details')}><List aria-hidden="true" /></Button>
            </div>
          </div>
        )}
      </div>}
      {!isEventIndex && filtersVisible && <section id="event-media-filters" aria-label={t('Media filters')} className="flex flex-wrap items-end gap-4 rounded border p-4">
        <div className="grid min-w-48 gap-1"><Label htmlFor="attendee-filter">{t('Uploaded by')}</Label><select id="attendee-filter" className="rounded-md border bg-background p-2" value={section === 'mine' ? String(viewerId) : attendeeId} onChange={(event) => navigate(pageUrl(params, { attendee_id: event.target.value, section: null, page: null, item: null }, '/events'))}><option value="">{t('All attendees')}</option>{attendees.map((attendee) => <option key={attendee.id} value={attendee.id}>{attendee.display_name}</option>)}</select></div>
        {favoritesEnabled && <div className="grid min-w-48 gap-1"><Label htmlFor="favorites-filter">{t('Favorites by')}</Label><select id="favorites-filter" className="rounded-md border bg-background p-2" value={favoritesOf} onChange={(event) => navigate(pageUrl(params, { favorites_of: event.target.value, featured: null, page: null, item: null }, '/events'))}><option value="">{t('Everyone / unfiltered')}</option>{attendees.map((attendee) => <option key={attendee.id} value={attendee.id}>{attendee.display_name}</option>)}</select></div>}
        <div className="grid gap-1"><span className="text-sm font-medium" id="video-filter-label">{t('Videos')}</span><div className="flex gap-2" role="group" aria-labelledby="video-filter-label">{([['4k', '4K'], ['hfr', t('High frame rate')]] as const).map(([value, label]) => <a key={value} href={videoFilterUrl(value)} aria-pressed={videoFilter === value} className={`rounded-full border px-3 py-1 text-sm ${videoFilter === value ? 'border-primary bg-primary text-primary-foreground' : ''}`}>{label}</a>)}</div></div>
        <a href={mineUrl} className="text-sm underline underline-offset-4">{t('My uploads')}</a><a href={attendeesUrl} className="text-sm underline underline-offset-4">{t('Browse attendees')}</a>
        {showMedia && (selectedEvent
          ? <GallerySearchForm key={JSON.stringify([eventUlid, title, from, to])} title={title} from={from} to={to} timezone={selectedEvent.timezone}
              onSearch={searchGallery} />
          : <p className="w-full text-sm text-muted-foreground">{t('Select an event to search by title or date.')}</p>)}
      </section>}
      {/* The picker above shows the name; this keeps it in the heading outline and adds only what is informative. */}
      {selectedEvent && <section aria-label={t('Event details')} className="flex flex-wrap items-center gap-x-3 gap-y-1">
        <h2 className="sr-only">{selectedEvent.name}</h2>
        {showEventHeading && showMedia && !loading && meta && <span className="text-sm text-muted-foreground">{tc(':count item|:count items', meta.total)}</span>}
        {(eventDate(selectedEvent) || selectedEvent.visibility !== 'everyone') && <div className="flex flex-wrap items-center gap-2 text-xs text-muted-foreground">{eventDate(selectedEvent) && <span>{eventDate(selectedEvent)}</span>}{selectedEvent.visibility !== 'everyone' && <Badge variant="outline">{t('Selected attendees only')}</Badge>}</div>}
        {joiningLinkFallback === `${window.location.origin}/events/join/${selectedEvent.ulid}` && <div className="grid gap-1"><Label htmlFor="event-joining-link">{t('Joining link')}</Label><Input id="event-joining-link" readOnly value={joiningLinkFallback} onFocus={(event) => event.target.select()} /></div>}
        {selectedEvent.description && <p className="min-w-0 whitespace-pre-wrap break-words text-sm">{selectedEvent.description}</p>}
      </section>}
      {eventUlid && !selectedEvent && <p role="alert" className="text-sm text-destructive">{t('This event is unavailable or you do not have access.')}</p>}
      {attendeeIndex ? <section aria-label={t('Attendee galleries')} className="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        {attendees.length === 0 && <p>{t('No attendee galleries are available yet.')}</p>}
        {attendees.map((attendee) => <Card key={attendee.id}><CardContent className="grid gap-3 p-4"><h2 className="font-semibold">{attendee.display_name}</h2><a className="text-sm underline" href={pageUrl(params, { section: null, favorites_of: null, page: null, item: null }, `/attendees/${attendee.id}`)}>{t('View uploads by :name', { name: attendee.display_name })}</a>{favoritesEnabled && <a className="text-sm underline" href={pageUrl(params, { section: null, favorites_of: String(attendee.id), page: null, item: null }, '/events')}>{t('View favorites by :name', { name: attendee.display_name })}</a>}</CardContent></Card>)}
      </section> : !isEventIndex && <section className="space-y-2" aria-label={t('Event media')}>
        {!reviewMode && <TagFilters tags={pages.get(page)?.tags ?? []} source={source} tag={tag} onChange={(filter, value) => navigate(pageUrl(params, { [filter]: value, page: null, item: null }))} />}
        {canEditSelection && editPhotos && <EventPhotoEditor action={editPhotos} photos={selectedItems} destinations={destinations} onClose={(changed) => {
          setEditPhotos(null);
          if (changed) finishEdit();
        }} />}
        {canTag && tagging && <EventTagEditor key={filters} selected={selectedItems.map((item) => item.ulid)} context={tagContext} filters={filters} proposal={proposal} onClose={(changed) => {
          setTagging(false);
          if (proposal) {
            setProposal(null);
            replaceLocation(window.location.pathname + window.location.search);
          }
          if (changed) finishEdit();
        }} />}
        {selectedAttendee?.chat_id && selectedAttendee.id !== viewerId && <RequestChat key={selectedAttendee.chat_id} id={selectedAttendee.chat_id} name={selectedAttendee.display_name} />}
        {!showEventHeading && <h2 className={reviewMode || filtersActive ? 'truncate text-base font-semibold' : 'sr-only'}>{mediaHeading}</h2>}
        {selectedEvent && !reviewMode && !filtersActive && page === 1 && !loading && !mediaError && <PinnedMedia key={selectedEvent.ulid} pins={pins} canArrange={selectedEvent.can_manage} getHref={(item) => pageUrl(params, { item: item.ulid })} />}
        {!loading && selectableItems.length > 0 && (view === 'details' || selecting) && <Label className="flex w-fit items-center gap-2 text-sm text-muted-foreground"><Checkbox checked={selectedItems.length === selectableItems.length} indeterminate={selectedItems.length > 0 && selectedItems.length < selectableItems.length} onCheckedChange={(checked) => setSelectedIds(checked ? selectableItems.map((item) => item.id) : [])} />{t('Select all loaded items')}</Label>}
        {reviewMode && !loading && !mediaError && !hasSelection && gridReview.actions(items, 'page')}
        {gridReview.dialog}
        {view === 'details' && hasSelection && renderBulkActions(false)}
        {mediaError ? <div role="alert" className="space-y-2 text-sm text-destructive"><p>{mediaError}</p><Button variant="outline" onClick={refresh}>{t('Try again')}</Button></div> : loading ? <p role="status">{t('Loading media…')}</p> : items.length === 0 && reviewMode ? <p className="rounded-lg border border-dashed p-6 text-center text-sm text-muted-foreground">{filtersActive ? t('No pending uploads match these filters.') : t('Nothing is waiting for review.')}</p> : items.length === 0 ? <div className="space-y-3 rounded-lg border border-dashed p-6 text-center"><p className="font-medium">{filtersActive ? t('No moments match these filters.') : events.length === 0 ? t('No events are available yet.') : t('Be the first to share a moment.')}</p><p className="text-sm text-muted-foreground">{filtersActive ? t('Change or clear the filters to see more.') : events.length === 0 ? t('An organizer will make events available here.') : t('Choose Add photos & videos to contribute.')}</p>{events.length === 0 && settings?.is_admin && <Button asChild><a href={eventFormHref(null, returnPath)}>{t('Create event')}</a></Button>}{filtersActive && <a href={clearFiltersUrl} className="inline-block text-sm underline underline-offset-4">{t('Show all media')}</a>}</div> : view === 'gallery' ? (recent ? renderThumbnails(items) : <div className="space-y-4">{gallerySections(items, selectedEvent?.timezone).map((section) => <section key={section.key} aria-label={section.label} className="space-y-1">
          <h3 className="sticky top-0 z-10 -mx-4 flex items-baseline justify-between gap-2 bg-background/95 px-4 py-1.5 text-sm font-semibold backdrop-blur sm:mx-0 sm:px-0"><span>{section.label}</span>{section.span && <span className="text-xs font-normal text-muted-foreground">{section.span}</span>}</h3>
          {renderThumbnails(section.items, section.startIndex)}
        </section>)}</div>) : <MediaGrid items={items} thumbnailSize="compact" selectedIds={selectedIds} onSelectionChange={setSelectedIds} canSelect={canSelectItem} getHref={(item) => pageUrl(params, { item: item.ulid })} renderActions={(media) => {
          const item = byId.get(media.id);
          return item && <div className="flex min-w-0 flex-wrap items-center gap-2">{gridReview.actions([item], 'details')}{pins.isPinned(item) && <Badge variant="secondary"><Pin aria-hidden="true" />{t('Pinned')}</Badge>}<TagBadges tags={item.tags} />{favoritesEnabled && <FavoriteButton key={`${item.id}:${item.favorited}`} type="media" id={item.id} initialFavorited={item.favorited} />}<span className="min-w-0 break-words text-xs text-muted-foreground">{item.uploader.display_name}{item.event && item.event.ulid !== selectedEvent?.ulid ? ` · ${item.event.name}` : ''} · {eventMediaStatus(item)}</span>{!!item.discussion_count && <Badge variant="secondary">{tc(':count comment|:count comments', item.discussion_count)}</Badge>}{item.photo_versions && <Badge variant="secondary">{item.photo_versions.is_preferred ? tc(':count versions · Preferred', item.photo_versions.visible_count) : tc(':count versions', item.photo_versions.visible_count)}</Badge>}</div>;
        }} />}
        {/* Below the grid and pinned to the viewport, so tapping a tile never shifts the tiles. */}
        {view === 'gallery' && hasSelection && <div className="sticky bottom-2 z-20 rounded bg-background shadow-lg">{renderBulkActions(true)}</div>}
        {!reviewMode && page > 1 && <Button variant="outline" onClick={() => navigate(pageUrl(params, { page: null, item: null }))}>{t('Back to first page')}</Button>}
        {!reviewMode && meta?.has_more && <div ref={sentinel} className="grid justify-items-center gap-2 py-4">
          {appendError && <p role="alert" className="text-sm text-destructive">{appendError}</p>}
          <Button variant="outline" disabled={appending} onClick={() => loadNext()}>{appending ? t('Loading more…') : appendError ? t('Try again') : t('Load more')}</Button>
        </div>}
        {reviewMode && meta && meta.last_page > 1 && <nav className="flex items-center justify-between gap-3" aria-label={t('Media pages')}><Button variant="outline" disabled={page <= 1 || loading} onClick={() => navigate(pageUrl(params, { page: String(page - 1), item: null }))}>{t('Previous')}</Button><span className="text-sm">{t('Page :page of :pages', { page: meta.current_page, pages: meta.last_page })}</span><Button variant="outline" disabled={!meta.has_more || loading} onClick={() => navigate(pageUrl(params, { page: String(page + 1), item: null }))}>{t('Next')}</Button></nav>}
      </section>}
    </>}
    {showMedia && !reviewMode && !loading && items.length > 0 && !selecting && !hasSelection && !itemUlid && !curatorsOpen && <GalleryBackToTop heading={heading} />}
    {detailLoading && !activeItem && <p role="status">{t('Loading media details…')}</p>}
    {detailError && <div role="alert" className="flex items-center gap-3 text-sm text-destructive"><p>{detailError}</p><Button variant="outline" onClick={reloadDetail}>{t('Try again')}</Button><Button variant="outline" onClick={closeItem}>{t('Dismiss')}</Button></div>}
    {itemUlid && activeItem && <EventMediaDialog onWarmPhoto={warmPhoto} switching={activeItem.ulid !== itemUlid} item={activeItem} isAdmin={!!settings?.is_admin} pin={viewedPin} onClose={closeItem} onDeleted={refresh} onSeparate={finishEdit} canSeparate={(version) => version.owned || !!settings?.is_admin} onNavigate={browse} onChooseVersion={(ulid) => replaceLocation(pageUrl(params, { item: ulid }))} hasPrevious={activeIndex >= 0 && (activeIndex > 0 || page > 1)} hasNext={activeIndex >= 0 && (activeIndex < items.length - 1 || !!meta?.has_more)} navigationBusy={loading || detailLoading || appending} position={activeIndex >= 0 ? meta ? tc('Item :page of :count', meta.total, { page: (page - 1) * meta.per_page + activeIndex + 1 }) : t('Item :page', { page: (page - 1) * items.length + activeIndex + 1 }) : t('Shared media')} refreshPaused={detailRefreshPaused} onRefresh={reloadDetail} onModerated={moderated} onSettled={setSettledUlid} onHidden={hiddenByViewer} onUnhidden={() => { refresh(); reloadDetail(); }} revealed={!!activeItem.viewer_hidden && activeItem.viewer_hidden.ulid === revealedHide} onReveal={() => setRevealedHide(activeItem.viewer_hidden?.ulid ?? '')} />}
    {curatorsOpen && settings && <CuratorEditor settings={settings} attendees={attendees} onClose={() => setCuratorsOpen(false)} onSaved={refresh} />}
  </div>;
}

const element = document.getElementById('events');
if (element) createRoot(element).render(<EventsPage />);
