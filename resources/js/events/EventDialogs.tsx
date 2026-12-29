import { ArrowLeft, ChevronLeft, ChevronRight, Download, Eye, PanelBottom, PanelRight } from 'lucide-react';
import { type ComponentProps, type KeyboardEvent, type ReactNode, type Ref, useEffect, useId, useImperativeHandle, useLayoutEffect, useRef, useState, useSyncExternalStore } from 'react';
import { toast } from 'sonner';

import { FavoriteButton, useFavoriteToggle } from '@/components/favorite-button';
import { ReportButton } from '@/components/report-button';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Tooltip, TooltipContent, TooltipTrigger } from '@/components/ui/tooltip';
import { takenLabel } from '@/events/capture-time';
import { AttendeePicker } from '@/events/EventForm';
import { eventMediaStatus, mediaNeedsRefresh } from '@/events/media-status';
import { MediaActivity } from '@/events/MediaActivity';
import { NARROW_STRIP_SLOTS, PhotoDetails, stripSlots, useEventPhotoVersions, WIDE_STRIP_SLOTS } from '@/events/PhotoVersionsChooser';
import { PinButton, type PinToggle } from '@/events/PinnedMedia';
import { type ReviewAction, ReviewPanel } from '@/events/ReviewPanel';
import { SharingSection } from '@/events/SharingSection';
import { type EventAttendee, eventError, type EventMediaItem, type EventSettings, type MediaStats } from '@/events/types';
import type { PhotoVersionList } from '@/events/usePhotoVersions';
import { VersionThumb } from '@/events/version-parts';
import { usePhotoZoom, ZoomStage } from '@/events/ZoomStage';
import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms, moduleEnabled } from '@/instance';
import { t, tc } from '@/lib/i18n';
import { txc } from '@/lib/i18n-rich';
import { cn } from '@/lib/utils';
import { SaveToggle, useSaveToggle } from '@/library/SaveToggle';
import { GalleryRestriction } from '@/media/GalleryRestriction';
import { HIDDEN_ITEMS_PATH, HiddenCover, HideAction, hideMedia, type HideResult, type HideScope, unhiddenToast, unhideMedia } from '@/media/hide';
import { MediaDiscussion } from '@/media/MediaDiscussion';
import { MediaPlayer } from '@/media/MediaPlayer';
import { MediaViewerHeader, useHeaderReveal } from '@/media/MediaViewerHeader';
import { preloadImage } from '@/media/prefetch';
import { TagBadges } from '@/media/tags';
import { formatBytes } from '@/media/types';
import { usePhotoSwipe } from '@/media/usePhotoSwipe';
import { originalDownloadLabel, VideoQualityBadges } from '@/media/VideoQuality';
import { safeInternalUrl } from '@/security/dom-url';

interface CuratorEditorProps {
  settings: EventSettings;
  attendees: EventAttendee[];
  onClose: () => void;
  onSaved: () => void;
}

export function CuratorEditor({ settings, attendees, onClose, onSaved }: CuratorEditorProps) {
  const [ids, setIds] = useState(settings.featured_curators.map((curator) => curator.id));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const save = async (): Promise<void> => {
    setBusy(true);
    setError('');
    try {
      await fetchWrapper.put('/api/admin/events/settings', { featured_curator_ids: ids });
      onSaved();
      onClose();
    } catch (error) { setError(eventError(error)); }
    finally { setBusy(false); }
  };
  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose(); }}>
    <DialogContent><DialogHeader><DialogTitle>{t('Featured curators')}</DialogTitle><DialogDescription>{t('Featured favorites show media favorited by these attendees, within each viewer’s event access.')}</DialogDescription></DialogHeader>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      <AttendeePicker attendees={attendees} selected={ids} onChange={setIds} disabled={busy} label={t('Curators')} />
      <DialogFooter><Button variant="outline" disabled={busy} onClick={onClose}>{t('Cancel')}</Button><Button disabled={busy} onClick={() => void save()}>{busy ? t('Saving…') : t('Save curators')}</Button></DialogFooter>
    </DialogContent>
  </Dialog>;
}

interface EventMediaDialogProps {
  item: EventMediaItem;
  /** Site admins also see who viewed and downloaded the item. */
  isAdmin?: boolean;
  /** Pins the item to the top of its Event; given only to those who look after the Event, for an item that can be pinned. */
  pin?: PinToggle | undefined;
  onClose: () => void;
  onDeleted: () => void;
  onSeparate?: (() => void) | undefined;
  /** Which versions this viewer may take out of a group. */
  canSeparate?: ((version: EventMediaItem) => boolean) | undefined;
  onNavigate?: (direction: -1 | 1) => void;
  onChooseVersion?: (ulid: string) => void;
  hasPrevious?: boolean;
  hasNext?: boolean;
  navigationBusy?: boolean;
  /** The URL has changed but the new item's details have not arrived yet. */
  switching?: boolean;
  onWarmPhoto?: (ulid: string) => void;
  position?: string | undefined;
  onRefresh?: () => void;
  refreshPaused?: boolean;
  /** Organizers reviewing a pending upload; called after approval or rejection. */
  onModerated?: (action: ReviewAction) => void;
  /**
   * Called with the item's ulid once what it shows has loaded (a photo's
   * image, a video's poster) or there is nothing to wait for.
   */
  onSettled?: (ulid: string) => void;
  /** After the viewer hid this item, or its whole photo, from their own view. Without it there is no Hide. */
  onHidden?: (result: HideResult, scope: HideScope) => void;
  onUnhidden?: () => void;
  /** The viewer chose Show once for this hidden item. */
  revealed?: boolean;
  onReveal?: () => void;
}

/** Wide enough for the photo and a sidebar beside it (Tailwind's `lg`). */
const WIDE_QUERY = '(min-width: 64rem)';
const SIDEBAR_KEY = 'vora.eventViewer.sidebar';
const DETAILS_KEY = 'vora.eventViewer.details';

function subscribeWide(change: () => void): () => void {
  const query = typeof window.matchMedia === 'function' ? window.matchMedia(WIDE_QUERY) : null;
  query?.addEventListener?.('change', change);
  return () => query?.removeEventListener?.('change', change);
}

/** Without matchMedia (tests, old browsers) the wide layout is the default. */
function wideNow(): boolean {
  return typeof window.matchMedia === 'function' ? window.matchMedia(WIDE_QUERY).matches : true;
}

/** A per-browser on/off preference. Storage failures keep the default. */
function useStoredFlag(key: string, fallback: boolean): [boolean, (next: boolean) => void] {
  const [value, setValue] = useState(() => {
    try {
      const stored = localStorage.getItem(key);
      return stored === null ? fallback : stored === 'shown';
    } catch { return fallback; }
  });
  const update = (next: boolean): void => {
    setValue(next);
    try { localStorage.setItem(key, next ? 'shown' : 'hidden'); } catch { /* A convenience only. */ }
  };
  return [value, update];
}

interface ActionTipProps {
  title: string;
  children: ReactNode;
  body: string;
}

/** What an action means, on hover and keyboard focus. */
function ActionTip({ title, body, children }: ActionTipProps) {
  return <Tooltip>
    <TooltipTrigger render={<span className="inline-flex min-w-0" />}>{children}</TooltipTrigger>
    <TooltipContent side="bottom" className="max-w-60 text-left">
      <span className="block font-semibold">{title}</span>{body}
    </TooltipContent>
  </Tooltip>;
}

/** How long an item stays on screen before it counts as viewed, so paging past it does not. */
const VIEW_AFTER_MS = 1500;

/**
 * The item's view and download counts, and its view: recorded once it has
 * been on screen for a moment (the server counts a person once a day, and
 * never the uploader).
 */
function useViewCount(item: EventMediaItem, shown: boolean): MediaStats | null {
  const [stats, setStats] = useState<MediaStats | null>(item.stats ?? null);
  const { ulid } = item;
  useEffect(() => { setStats(item.stats ?? null); }, [item.stats]);
  useEffect(() => {
    if (!shown) return;
    let active = true;
    const timer = window.setTimeout(() => {
      Promise.resolve()
        .then(() => fetchWrapper.post(`/api/events/media/${encodeURIComponent(ulid)}/view`, {}) as Promise<{ data?: MediaStats } | undefined>)
        .then((response) => { if (active && response?.data) setStats(response.data); })
        .catch(() => { /* A count is not worth an error message. */ });
    }, VIEW_AFTER_MS);
    return () => { active = false; window.clearTimeout(timer); };
  }, [ulid, shown]);
  return stats;
}

/** The photo or video, as large as the space left allows. */
const STAGE_CLASS = 'flex min-h-0 flex-1 items-center justify-center overflow-hidden rounded-md bg-muted phone-landscape:h-[100svh] phone-landscape:flex-none phone-landscape:rounded-none phone-landscape:bg-black';

type PaintedFrame = Pick<EventMediaDialogProps, 'item' | 'pin' | 'position'>;

interface ViewerControls {
  keyDown: (event: KeyboardEvent<HTMLDivElement>) => void;
  openChange: NonNullable<ComponentProps<typeof Dialog>['onOpenChange']>;
}

/** Keep the portal, backdrop and focus trap for the entire visit. Only the
 * contents are keyed, so drafts, zoom and actions belong to one upload. */
export function EventMediaDialog({ switching: loadingDetail = false, ...props }: EventMediaDialogProps) {
  // Hold only an ordinary still. Stop playback and remove sensitive content immediately.
  const holdStill = props.item.type === 'photo' && !props.item.viewer_hidden && !props.item.review && !props.item.live;
  // Leave the painted frame exactly where it is until the real incoming
  // <img> loads, including any fallback. A warmed URL alone cannot guarantee
  // a cache hit (some protected responses deliberately use no-store).
  const [painted, setPainted] = useState<PaintedFrame | null>(null);
  const [strip, setStrip] = useState<PhotoVersionList | null>(null);
  const canHold = holdStill && props.item.upload_status === 'ready' && !!props.item.url;
  const outgoing = canHold && painted && (loadingDetail || painted.item.ulid !== props.item.ulid) ? painted : null;
  const switching = loadingDetail || !!outgoing;
  useLayoutEffect(() => {
    if (!canHold) setPainted(null);
    if (!holdStill || !props.item.photo_versions) setStrip(null);
  }, [canHold, holdStill, props.item.photo_versions]);
  const controls = useRef<ViewerControls>(null);
  const popup = useRef<HTMLDivElement>(null);
  useLayoutEffect(() => {
    // The focused thumbnail or arrow is about to become inert or disappear.
    if (switching) popup.current?.focus({ preventScroll: true });
  }, [switching]);

  return <Dialog open onOpenChange={(open, details) => {
    if (open) return;
    // A press on a toast, such as Undo after Hide, is not a press outside.
    if (details.reason === 'outside-press' && (details.event.target as Element | null)?.closest('[data-sonner-toaster]')) { details.cancel(); return; }
    if (switching) props.onClose();
    else controls.current?.openChange(open, details);
  }}>
    <DialogContent
      ref={popup}
      showCloseButton={false}
      aria-busy={switching}
      aria-label={switching ? t('Loading media details…') : undefined}
      className="top-0 left-0 block h-[100dvh] max-h-none w-full max-w-none translate-x-0 translate-y-0 overflow-hidden rounded-none border-0 p-0 shadow-none sm:max-w-none data-[open]:zoom-in-100 data-[closed]:zoom-out-100"
      onKeyDown={(event) => { if (!switching) controls.current?.keyDown(event); }}
    >
      {outgoing && <ViewerItem key={outgoing.item.ulid} {...props} {...outgoing} switching controls={null} />}
      {(!loadingDetail || (holdStill && !outgoing)) &&
        <ViewerItem key={props.item.ulid} {...props} switching={switching} controls={controls}
          preparing={!!outgoing} previousStrip={holdStill ? strip : null} onStrip={setStrip}
          onPainted={canHold ? setPainted : undefined} />}
      {switching && <div className="absolute inset-x-0 bottom-6 z-30 mx-auto flex w-fit items-center gap-3 rounded-lg border bg-background px-3 py-2 text-sm shadow-sm transition-opacity delay-150 focus-within:delay-0 starting:opacity-0">
        <span role="status">{t('Loading media details…')}</span>
        <Button type="button" variant="outline" size="sm" onClick={props.onClose}>{t('Close')}</Button>
      </div>}
    </DialogContent>
  </Dialog>;
}

interface ViewerItemProps extends EventMediaDialogProps {
  controls: Ref<ViewerControls>;
  preparing?: boolean;
  previousStrip?: PhotoVersionList | null | undefined;
  onStrip?: (list: PhotoVersionList) => void;
  onPainted?: ((frame: PaintedFrame) => void) | undefined;
  switching: boolean;
}

function ViewerItem({ controls, switching, preparing = false, previousStrip = null, onStrip, onPainted, onWarmPhoto, item, isAdmin = false, pin, onClose, onDeleted, onSeparate, canSeparate, onNavigate, onChooseVersion, hasPrevious = false, hasNext = false, navigationBusy = false, position, onRefresh, refreshPaused = false, onModerated, onSettled, onHidden, onUnhidden, revealed: hiddenRevealed = false, onReveal }: ViewerItemProps) {
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [busy, setBusy] = useState(false);
  const [deleteError, setDeleteError] = useState('');
  const wide = useSyncExternalStore(subscribeWide, wideNow, () => true);
  const [sidebar, setSidebar] = useStoredFlag(SIDEBAR_KEY, true);
  const [details, setDetails] = useStoredFlag(DETAILS_KEY, false);
  const detailsId = useId();
  const viewerHidden = item.viewer_hidden ?? null;
  const covered = viewerHidden !== null && !hiddenRevealed && !item.review;
  const chooseVersion = !covered && item.type === 'photo' && (item.photo_versions?.visible_count ?? 0) > 1 ? onChooseVersion : undefined;
  const versions = useEventPhotoVersions({
    item, previousStrip, onWarmPhoto: switching || item.viewer_hidden || item.review ? undefined : onWarmPhoto, enabled: !!chooseVersion, wide, disabled: busy || navigationBusy || confirmDelete, onChoose: (ulid) => chooseVersion?.(ulid),
    canSeparate, onSeparated: onSeparate && ((ulids) => {
      onSeparate();
      // The photo on screen left the group: its card is elsewhere now.
      if (ulids.includes(item.ulid)) onClose();
      else onRefresh?.();
    }),
  });
  const ungrouping = versions.ungrouping;
  const downloadUrl = safeInternalUrl(item.download_url);
  const { revealed, toggleFromStage } = useHeaderReveal();
  // Ungroup holds the stage: no full size until it ends.
  const zoom = usePhotoZoom(item, ungrouping);
  const stats = useViewCount(item, !covered && !switching);
  const interactive = (target: EventTarget): boolean => target instanceof Element
    && !!target.closest('video,input,textarea,select,[contenteditable="true"],[role="slider"],[data-video-controls],[aria-label="Photo versions"]');
  // A photo settles when its image loads or fails; anything else here.
  const imageSettles = item.type === 'photo' && item.upload_status === 'ready' && !!item.url;
  const [settledImage, setSettledImage] = useState<string | null>(null);
  // A pin can change after the image loads. Keep the latest controls for
  // the visible still, even after the gallery position has moved on.
  useLayoutEffect(() => {
    if (onPainted && settledImage && settledImage === item.url) onPainted({ item, pin, position });
  }, [onPainted, settledImage, item, pin, position]);
  const { ulid, type, thumbnail_url: poster } = item;
  const list = versions.list;
  useEffect(() => {
    if (!list || switching || covered || item.viewer_hidden || item.review) return;
    onStrip?.(list);
    if (!onWarmPhoto || !item.url || settledImage !== item.url) return;
    const { shown } = stripSlots(list.entries, list.total, item, wide ? WIDE_STRIP_SLOTS : NARROW_STRIP_SLOTS);
    for (const { variant } of shown) {
      if (variant.ulid !== ulid) onWarmPhoto(variant.ulid);
    }
  }, [list, switching, covered, item, onStrip, onWarmPhoto, settledImage, wide, ulid]);
  useEffect(() => {
    if (!onSettled || covered || imageSettles) return;
    if (type !== 'video' || !poster) { onSettled(ulid); return; }
    const controller = new AbortController();
    preloadImage(poster, { signal: controller.signal }).then(
      () => onSettled(ulid),
      () => { if (!controller.signal.aborted) onSettled(ulid); },
    );
    return () => controller.abort();
  }, [onSettled, covered, imageSettles, ulid, type, poster]);
  const navigate = (direction: -1 | 1): void => {
    if (!busy && !navigationBusy && !confirmDelete && !ungrouping && (direction === -1 ? hasPrevious : hasNext)) onNavigate?.(direction);
  };
  const keyDown = (event: KeyboardEvent<HTMLDivElement>): void => {
    if (ungrouping || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || interactive(event.target) || (event.target instanceof Element && event.target.closest('[role="dialog"]') !== event.currentTarget)) return;
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
      // At full size, keys on the photo scroll it.
      if (zoom.pans(event.target)) return;
      event.preventDefault();
      navigate(event.key === 'ArrowLeft' ? -1 : 1);
    } else if ((event.key === 'i' || event.key === 'I') && wide) {
      event.preventDefault();
      setSidebar(!sidebar);
    } else if ((event.key === 'z' || event.key === 'Z') && zoom.zoomable) {
      event.preventDefault();
      zoom.toggle();
    }
  };
  const swipe = usePhotoSwipe(item.type === 'photo' && !zoom.zoomed && !switching ? navigate : undefined);
  const remove = async (): Promise<void> => {
    setBusy(true);
    setDeleteError('');
    try {
      await fetchWrapper.delete(`/api/media/${item.id}`);
      onDeleted();
      onClose();
    } catch (error) { setDeleteError(eventError(error)); }
    finally { setBusy(false); }
  };
  const hide = async (scope: HideScope): Promise<void> => {
    setBusy(true);
    try {
      const result = await hideMedia(item.ulid, scope);
      setBusy(false);
      onHidden?.(result, scope);
    } catch (error) { setBusy(false); toast.error(eventError(error)); }
  };
  const unhide = async (): Promise<void> => {
    if (!viewerHidden) return;
    setBusy(true);
    try {
      const still = await unhideMedia(viewerHidden.ulid);
      unhiddenToast(viewerHidden.whole_photo || item.type === 'video' ? item.event ? t('Back in :name.', { name: item.event.name }) : t('Back in your galleries.') : t('Version back in view.'), still);
      onUnhidden?.();
    } catch (error) { toast.error(eventError(error)); }
    finally { setBusy(false); }
  };
  const status = eventMediaStatus(item);
  const taken = takenLabel(item);
  const navDisabled = busy || navigationBusy || confirmDelete || ungrouping;
  const library = libraryTerms();
  // Ungroup runs in the sidebar, so it shows while ungrouping and returns to how it was after.
  const sidebarOpen = sidebar || ungrouping;
  const sidebarShown = wide && sidebarOpen && !covered;

  const nav = onNavigate && (
    <nav aria-label={t('Media navigation')} className={cn('flex items-center gap-2', sidebarShown && 'justify-between')}>
      {position && <span className={cn('text-xs whitespace-nowrap text-muted-foreground', !wide && 'hidden sm:inline', sidebarShown && 'text-sm')}>{position}</span>}
      <span className="flex items-center">
        <Button type="button" variant="outline" size="icon-sm" className="rounded-r-none" aria-label={t('Previous item')} title={t('Previous item (←)')} aria-keyshortcuts="ArrowLeft" disabled={!hasPrevious || navDisabled} onClick={() => navigate(-1)}><ChevronLeft aria-hidden="true" /></Button>
        <Button type="button" variant="outline" size="icon-sm" className="-ml-px rounded-l-none" aria-label={t('Next item')} title={t('Next item (→)')} aria-keyshortcuts="ArrowRight" disabled={!hasNext || navDisabled} onClick={() => navigate(1)}><ChevronRight aria-hidden="true" /></Button>
      </span>
    </nav>
  );
  // Labelled where there is room for words; icons with the same tooltips elsewhere.
  // One state per toggle, so the sidebar's buttons and the top bar's agree.
  const favoriteState = useFavoriteToggle('media', item.id, item.favorited);
  const saveState = useSaveToggle(item.ulid, item.library_item_ulid ?? null);
  const saveShown = moduleEnabled('library') && (item.can_save_to_library || !!item.library_item_ulid);
  const favorite = (labelled: boolean): ReactNode => moduleEnabled('favorites') && (
    <ActionTip title={t('Favorite · public')} body={item.type === 'video' ? t('Attendees who can see this video see that you favorited it.') : t('Attendees who can see this photo see that you favorited it.')}>
      <FavoriteButton type="media" id={item.id} initialFavorited={item.favorited} state={favoriteState} {...(labelled ? {} : { labelClassName: 'sr-only' })} />
    </ActionTip>
  );
  const save = (labelled: boolean): ReactNode => saveShown && (
    <ActionTip title={t('Save · private')} body={t('Adds it to :yours. Only you see it, and you keep it if you leave the Event.', { yours: library.yours })}>
      <SaveToggle mediaUlid={item.ulid} savedUlid={item.library_item_ulid ?? null} labelled={labelled} state={saveState} />
    </ActionTip>
  );
  const download = (labelled: boolean): ReactNode => downloadUrl && (
    <ActionTip title={t('Download')} body={item.size_bytes ? t('The original file (:size_bytes) to this device.', { size_bytes: formatBytes(item.size_bytes) }) : t('The original file to this device.')}>
      <Button asChild variant="outline" size={labelled ? 'sm' : 'icon-sm'}>
        <a href={downloadUrl} download aria-label={originalDownloadLabel(item)}><Download aria-hidden="true" />{labelled && <span aria-hidden="true">{t('Download')}</span>}</a>
      </Button>
    </ActionTip>
  );
  const detailsToggle = wide
    ? <Button type="button" variant="outline" size="icon-sm" className="aria-pressed:bg-muted" aria-label={t('Photo details')} title={sidebar ? t('Hide details (I)') : t('Show details (I)')} aria-keyshortcuts="I" aria-pressed={sidebar} aria-controls={detailsId} onClick={() => setSidebar(!sidebar)}><PanelRight aria-hidden="true" /></Button>
    : <Button type="button" variant="outline" size="icon-sm" className="aria-expanded:bg-muted" aria-label={t('Photo details')} aria-expanded={details} aria-controls={detailsId} onClick={() => setDetails(!details)}><PanelBottom aria-hidden="true" /></Button>;

  const header = <MediaViewerHeader
    revealed={revealed}
    leading={!ungrouping && (
      <Button type="button" variant="outline" size="icon-sm" className="shrink-0" aria-label={t('Close')} title={t('Back to the gallery (Esc)')} disabled={busy} onClick={onClose}>
        <ArrowLeft aria-hidden="true" />
      </Button>
    )}
    title={!preparing && <DialogTitle className="truncate text-lg leading-tight">{item.title || t('Event media')}</DialogTitle>}
    subtitle={!preparing && (
      <DialogDescription className="truncate text-xs">
        {item.uploader.display_name}{item.event ? ` · ${item.event.name}` : ''}{status ? ` · ${status}` : ''}
      </DialogDescription>
    )}
    nav={ungrouping ? undefined : <>{wide && versions.strip}{!sidebarShown && nav}</>}
    actions={wide && !ungrouping && !covered ? <>{!sidebar && <>{favorite(false)}{save(false)}{download(false)}</>}{detailsToggle}</> : undefined}
  />;

  // Entering Ungroup can leave the very same image on screen. Its load
  // still counts, but previewing another version must not settle this one.
  const showingCurrent = versions.stageItem.ulid === item.ulid && versions.stageItem.url === item.url;
  const stage = <div className="flex min-h-0 flex-1 flex-col gap-2 phone-landscape:order-first phone-landscape:-mx-3 phone-landscape:flex-none">
    <ZoomStage
      zoom={zoom}
      className={STAGE_CLASS}
      {...swipe}
      onTap={toggleFromStage}
      data-testid="event-media-surface"
    >
      <MediaPlayer item={versions.stageItem} className="mx-auto h-full w-full object-contain" onImageSettled={imageSettles && showingCurrent ? () => {
        setSettledImage(item.url);
        onSettled?.(item.ulid);
      } : undefined} />
      {imageSettles && !preparing && !ungrouping && poster && settledImage !== item.url && (
        <div aria-hidden="true" className="pointer-events-none absolute inset-0">
          <VersionThumb variant={item} fit="contain" className="size-full" />
        </div>
      )}
    </ZoomStage>
  </div>;

  const body = <>
    {pin && <PinButton {...pin} />}
    {item.review && onModerated && <ReviewPanel key={item.review.review_version} item={{ ...item, review: item.review }} onModerated={onModerated} />}
    {item.owned && <GalleryRestriction key={'restriction-' + item.ulid} item={item} share={false} />}
    {mediaNeedsRefresh(item) && <p className="text-xs text-muted-foreground">{refreshPaused ? t('Automatic updates have paused.') : t('Status updates automatically for a short time.')} {onRefresh && <button type="button" className="underline underline-offset-2" onClick={onRefresh}>{t('Check for updates')}</button>}</p>}
    <TagBadges tags={item.tags} />
    {(taken || item.type === 'photo' || item.type === 'video') && <section aria-label={t('About this file')} className="grid gap-1">
      {taken && <p className="text-sm font-medium">{taken}</p>}
      {item.type === 'photo' && <PhotoDetails item={item} />}
      {versions.versionLine}
      {!!item.hidden_version_count && <p className="text-xs text-muted-foreground">{txc('You hid :count version · <a>Hidden items</a>|You hid :count versions · <a>Hidden items</a>', item.hidden_version_count, { a: (text) => <a href={HIDDEN_ITEMS_PATH} className="text-foreground underline underline-offset-2">{text}</a> })}</p>}
      {item.type === 'video' && <VideoQualityBadges quality={item.video_quality} />}
      {stats && <p className="text-xs text-muted-foreground">{tc(':count view|:count views', stats.views)} · {tc(':count download|:count downloads', stats.downloads)}</p>}
    </section>}
    <SharingSection item={item} wide={wide} disabled={busy || navigationBusy} onChanged={onRefresh} />
    {isAdmin && <MediaActivity key={item.ulid} ulid={item.ulid} />}
    {item.discussion_count != null && <MediaDiscussion key={item.ulid} media={item} eventCount={item.discussion_count} />}
    {(item.owned || !item.review) && <div role="group" aria-label={t('More actions')} className="-ml-2 mt-auto flex flex-wrap gap-1 border-t pt-2">
      {!item.owned && !item.review && (viewerHidden
        ? <Button type="button" variant="ghost" size="sm" disabled={busy} onClick={() => void unhide()}><Eye aria-hidden="true" />{t('Unhide')}</Button>
        : onHidden && <HideAction versions={item.photo_versions?.visible_count ?? 1} uploader={item.uploader.display_name} disabled={busy || navigationBusy} onHide={(scope) => void hide(scope)} />)}
      {!item.owned && !item.review && <ReportButton type="media" id={item.id} label={t('Report…')} variant="ghost" />}
      {item.owned && <Button type="button" variant="ghost" size="sm" className="text-destructive hover:text-destructive" disabled={busy} onClick={() => { setDeleteError(''); setConfirmDelete(true); }}>{t('Delete…')}</Button>}
    </div>}
  </>;

  useImperativeHandle(controls, () => ({
    keyDown,
    openChange(open, details) {
      if (open) return;
      // Esc leaves Ungroup, then full size, before it closes the viewer.
      if (ungrouping) { details.cancel(); versions.cancelUngroup(); return; }
      if (zoom.zoomed && details.reason === 'escape-key') { details.cancel(); zoom.fit(); return; }
      if (!busy) onClose();
    },
  }));

  return <div inert={switching} data-immersive-media={imageSettles && !covered && !confirmDelete ? true : undefined}
    className={cn('h-full phone-landscape:overflow-y-auto', preparing && 'invisible absolute inset-0')}>
      {covered ? (
        <div className="flex h-full flex-col gap-3 overflow-y-auto px-3 py-3 lg:px-6 lg:py-4">
          {header}
          <HiddenCover type={item.type} hide={viewerHidden} eventName={item.event?.name} disabled={busy} onUnhide={() => void unhide()} onShowOnce={() => onReveal?.()}
            onOtherVersions={viewerHidden.next_ulid && onChooseVersion ? () => onChooseVersion(viewerHidden.next_ulid!) : undefined} />
          <div role="group" aria-label={t('More actions')}><ReportButton type="media" id={item.id} label={t('Report…')} variant="ghost" /></div>
        </div>
      ) : wide ? (
        <div className={cn('grid h-full', sidebarOpen ? 'grid-cols-[minmax(0,1fr)_22.5rem]' : 'grid-cols-[minmax(0,1fr)]')}>
          <div className="flex min-h-0 min-w-0 flex-col gap-3 px-6 py-4">
            {header}
            {stage}
          </div>
          {/* Hidden, not removed, so a comment draft and the like survive hiding it. Ungroup
              runs here, so it shows while ungrouping and returns to how it was after. */}
          <aside id={detailsId} aria-label={t('Photo details')} hidden={!sidebarOpen} className={cn('flex min-h-0 min-w-0 flex-col gap-4 overflow-y-auto border-l bg-muted/30 px-5 py-4', !sidebarOpen && 'hidden')}>
            {versions.panel}
            <div hidden={ungrouping} className={ungrouping ? 'hidden' : 'contents'}>
              {nav}
              <div role="group" aria-label={t('Photo actions')} className="grid grid-cols-3 gap-2 [&_a]:w-full [&_button]:w-full [&_button]:px-2">{favorite(true)}{save(true)}{download(true)}</div>
              {body}
            </div>
          </aside>
        </div>
      ) : (
        <div className="mx-auto flex h-full w-full max-w-3xl flex-col gap-3 px-3 py-3 phone-landscape:h-auto phone-landscape:pt-0">
          {header}
          {stage}
          {ungrouping && <section aria-label={t('Ungroup versions')} className="flex max-h-[55svh] min-h-0 shrink-0 flex-col pb-2">{versions.panel}</section>}
          {/* While ungrouping, the row and the details step aside; hidden, not removed. */}
          <div role="group" aria-label={t('Photo actions')} hidden={ungrouping} className={cn('flex shrink-0 items-center gap-2', ungrouping && 'hidden')}>
            {versions.strip}
            <span className="ml-auto flex shrink-0 items-center gap-2">{favorite(false)}{detailsToggle}</span>
          </div>
          <section id={detailsId} aria-label={t('Photo details')} hidden={!details || ungrouping} className={cn('grid max-h-[50svh] min-h-0 shrink-0 grid-cols-[minmax(0,1fr)] content-start gap-3 overflow-y-auto pb-2 phone-landscape:max-h-none', (!details || ungrouping) && 'hidden')}>
            <div className="flex flex-wrap items-start gap-2">{save(true)}{download(true)}</div>
            {body}
          </section>
        </div>
      )}
      {/* Dialogs live here, not in the sidebar or details, which may be hidden. */}
      {/* Portals escape the inert container. A delayed Save lookup can finish mid-switch. */}
      {!switching && saveShown && saveState.dialogs}
      <Dialog open={!switching && confirmDelete} onOpenChange={(open) => { if (!open && !busy) setConfirmDelete(false); }}>
        <DialogContent>
          <DialogHeader>
            <DialogTitle>{t('Delete this upload?')}</DialogTitle>
            <DialogDescription>{t('It leaves the Event for everyone. Anyone who already saved it keeps their private copy.')}</DialogDescription>
          </DialogHeader>
          {deleteError && <p role="alert" className="text-sm text-destructive">{deleteError}</p>}
          <DialogFooter>
            <Button variant="outline" disabled={busy} onClick={() => setConfirmDelete(false)}>{t('Keep upload')}</Button>
            <Button variant="destructive" disabled={busy} onClick={() => void remove()}>{busy ? t('Deleting…') : t('Delete upload')}</Button>
          </DialogFooter>
        </DialogContent>
      </Dialog>
  </div>;
}
