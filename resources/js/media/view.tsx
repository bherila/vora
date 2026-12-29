import { ArrowLeft, Eye, EyeOff, Flag, ListOrdered, MoreHorizontal, Trash2 } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { Avatar } from '@/components/avatar';
import { FavoriteButton } from '@/components/favorite-button';
import { ReportButton } from '@/components/report-button';
import {
  AlertDialog,
  AlertDialogAction,
  AlertDialogCancel,
  AlertDialogContent,
  AlertDialogDescription,
  AlertDialogFooter,
  AlertDialogHeader,
  AlertDialogTitle,
} from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { moduleEnabled } from '@/instance';
import { t, tc } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { useAdaptivePolling } from '@/lib/useAdaptivePolling';
import { cn } from '@/lib/utils';
import { SaveToLibraryButton } from '@/library/SaveToLibraryButton';
import { ChapterBar } from '@/media/ChapterBar';
import { ChapterEditor } from '@/media/ChapterEditor';
import { ChapterList } from '@/media/ChapterList';
import { chapterListProblems } from '@/media/chapters';
import { GalleryRestriction } from '@/media/GalleryRestriction';
import { HiddenCover, hiddenMessage, hiddenToast, hideMedia, unhiddenToast, unhideMedia } from '@/media/hide';
import { MediaDiscussion } from '@/media/MediaDiscussion';
import { MediaPlayer } from '@/media/MediaPlayer';
import { MEDIA_STAGE_CLASS, MediaViewerHeader, useHeaderReveal } from '@/media/MediaViewerHeader';
import { MomentCapture } from '@/media/MomentCapture';
import { listMoments } from '@/media/moments';
import { MomentsStrip } from '@/media/MomentsStrip';
import { NeighbourNav, type Neighbours, useNeighbourSwipe } from '@/media/NeighbourNav';
import { ShareLinksDialog } from '@/media/ShareLinksDialog';
import { mediaTypeLabel } from '@/media/types';
import { formatBytes, type MediaItem, type VideoChapter, type VideoMoment } from '@/media/types';
import type { VideoPlayback } from '@/media/videoPlayback';
import { formatClock } from '@/media/videoTime';
import { VideoToolbar } from '@/media/VideoToolbar';
import { safeInternalUrl } from '@/security/dom-url';

function getErrorMessage(err: unknown): string {
  return typeof err === 'string' ? err : err instanceof Error ? err.message : t('Request failed.');
}

interface MediaViewBootstrap {
  mediaView?: MediaItem & { neighbours?: Neighbours | null; back_href?: string | null };
}

function getInitialMedia(): MediaItem | null {
  return readInitialData<MediaViewBootstrap>().mediaView ?? null;
}

/** The Explore view this page was opened from, when it was; Back returns there. */
function getInitialBackHref(): string | null {
  return readInitialData<MediaViewBootstrap>().mediaView?.back_href ?? null;
}

/** Previous/Next within the Explore view it was opened from, or the owner's gallery; null without that context. */
function getInitialNeighbours(): Neighbours | null {
  return readInitialData<MediaViewBootstrap>().mediaView?.neighbours ?? null;
}

export function MediaViewPage() {
  const [item, setItem] = useState<MediaItem | null>(getInitialMedia);
  const [neighbours] = useState<Neighbours | null>(getInitialNeighbours);
  const swipe = useNeighbourSwipe(item?.type === 'photo' ? neighbours : null);
  const [backHrefFromServer] = useState<string | null>(getInitialBackHref);
  // Set once the photo has loaded or failed, so warming its neighbours no longer competes with it.
  const [imageSettled, setImageSettled] = useState(false);
  const [deleted, setDeleted] = useState(false);
  const [deleteOpen, setDeleteOpen] = useState(false);
  const [shareOpen, setShareOpen] = useState(false);
  const [reportOpen, setReportOpen] = useState(false);
  const [deleteBusy, setDeleteBusy] = useState(false);
  const [hideBusy, setHideBusy] = useState(false);
  // The viewer hid this item and chose Show once.
  const [shownOnce, setShownOnce] = useState(false);
  const [playback, setPlayback] = useState<VideoPlayback | null>(null);
  const [chapters, setChapters] = useState<VideoChapter[]>(() => item?.chapters ?? []);
  const [editingChapters, setEditingChapters] = useState(false);
  // Bumped after each save so the player re-fetches its WebVTT chapters track.
  const [chaptersVersion, setChaptersVersion] = useState(0);
  const [moments, setMoments] = useState<VideoMoment[]>([]);
  const [capturing, setCapturing] = useState(false);
  const [localPreviews, setLocalPreviews] = useState<ReadonlyMap<string, string>>(() => new Map());
  const previewUrls = useRef(new Set<string>());
  const [pendingPolls, setPendingPolls] = useState(0);
  const [refreshCopies, setRefreshCopies] = useState(false);
  const { revealed, toggleFromStage } = useHeaderReveal();

  const momentsUlid = item?.type === 'video' ? item.ulid : null;
  useEffect(() => {
    if (momentsUlid === null) {
      return undefined;
    }
    let cancelled = false;
    listMoments(momentsUlid).then((loaded) => {
      if (!cancelled) {
        setMoments(loaded);
      }
    }).catch(() => {
      // Moments are an addition to the page; it works without them.
    });
    return () => {
      cancelled = true;
    };
  }, [momentsUlid]);

  // Recheck copies on focus, reconnect and while visible, even after all
  // their frames are ready. Ordinary pending frames still get up to 30 polls.
  const hasCopies = moments.some((moment) => moment.from_copy);
  const waitingForFrames = moments.some((moment) => moment.frame_status === 'pending');
  useAdaptivePolling({
    enabled: !deleted && momentsUlid !== null && (hasCopies || refreshCopies || (waitingForFrames && pendingPolls < 30)),
    intervalMs: 10_000,
    onPoll: async () => {
      if (momentsUlid === null) return;
      if (waitingForFrames) setPendingPolls((count) => count + 1);
      try {
        const next = await listMoments(momentsUlid);
        setMoments((current) => current === moments ? next : current);
        setRefreshCopies(false);
      } catch (error) {
        if (hasCopies) {
          // If access cannot be confirmed, hide those moments until a
          // successful refresh. The adaptive poller backs off on errors.
          setRefreshCopies(true);
          setMoments((current) => current.filter((moment) => !moment.from_copy));
        }
        throw error;
      }
    },
  });

  useEffect(() => () => {
    previewUrls.current.forEach((url) => URL.revokeObjectURL(url));
  }, []);

  const profiles = moduleEnabled('galleries');
  if (deleted) {
    return (
      <div className="mx-auto max-w-3xl space-y-3 px-4 py-8">
        <h1 className="text-xl font-semibold">{t('Media deleted.')}</h1>
        <p className="text-muted-foreground">{t('The item is hidden from your profile and retained for admin recovery.')}</p>
        <a href={profiles ? '/me' : '/me/media'} className="inline-flex text-sm underline underline-offset-4">{profiles ? t('Return to your profile') : t('Return to Your media')}</a>
        <Toaster position="top-right" richColors closeButton />
      </div>
    );
  }

  if (!item) {
    return <div className="mx-auto max-w-3xl px-4 py-8"><p className="text-muted-foreground">{t('This media is unavailable.')}</p></div>;
  }

  const isVideo = item.type === 'video';
  const imageSettles = item.type === 'photo' && item.upload_status === 'ready' && !!item.url;

  const replaceMoment = (moment: VideoMoment): void => {
    // Edits return the moment in its source video's context.
    setMoments((current) => current.map((candidate) => {
      if (candidate.ulid !== moment.ulid) return candidate;
      return candidate.from_copy ? { ...moment, from_copy: true, can_use_as_cover: false } : moment;
    }));
  };

  const makeChapterFromMoment = async (moment: VideoMoment): Promise<void> => {
    const start = moment.time_ms + 1;
    if (chapters.some((chapter) => Math.abs(chapter.start_ms - start) < 1000)) {
      toast.error(t('A chapter already starts there.'));
      return;
    }
    const next = [
      ...(chapters.length === 0 && start > 0 ? [{ start_ms: 0, title: t('Beginning') }] : []),
      ...chapters,
      { start_ms: start, title: moment.caption ?? t('Moment at :start', { start: formatClock(start / 1000) }) },
    ].sort((a, b) => a.start_ms - b.start_ms);
    const problems = chapterListProblems(next, item.video_duration_ms ?? null);
    if (problems.length > 0) {
      toast.error(problems[0] ?? t('Could not add the chapter.'));
      return;
    }
    try {
      const response = await fetchWrapper.put(`/api/media/by-ulid/${encodeURIComponent(item.ulid)}/chapters`, { chapters: next }) as { data: VideoChapter[] };
      setChapters(response.data);
      setChaptersVersion((version) => version + 1);
      toast.success(t('Chapter added.'));
    } catch (err) {
      toast.error(getErrorMessage(err));
    }
  };
  const showChapterRail = isVideo && chapters.length > 0;
  const chaptersTrackSrc = isVideo && chapters.length > 0 && item.chapters_vtt_url !== undefined
    ? `${item.chapters_vtt_url}?v=${chaptersVersion}`
    : null;
  const owner = item.owner ?? null;
  const ownerHref = profiles ? safeInternalUrl(owner?.href) : null;
  const editable = item.editable;
  // Opened from Explore, Back and Previous/Next keep to the Explore view it came from.
  const exploreBack = safeInternalUrl(backHrefFromServer);
  const fromExplore = exploreBack !== null;
  const backHref = exploreBack ?? (profiles ? '/explore' : '/me/media');
  const backLabel = profiles || fromExplore ? t('Back to Explore') : t('Back to Your media');
  const favoriteCount = typeof item.favorite_count === 'number' ? item.favorite_count : 0;
  const viewerHidden = item.viewer_hidden ?? null;
  const covered = viewerHidden !== null && !shownOnce;
  const hasMenu = !!item.share_links?.available || !!item.can_hide || !!item.can_report || !!editable;

  const hide = async (): Promise<void> => {
    setHideBusy(true);
    try {
      const result = await hideMedia(item.ulid, 'photo');
      setShownOnce(false);
      setPlayback(null);
      setCapturing(false);
      setItem((current) => current === null ? current : { ...current, viewer_hidden: result });
      hiddenToast(hiddenMessage(item.type, 'photo'), async () => {
        const still = await unhideMedia(result.ulid);
        setItem((current) => current === null ? current : { ...current, viewer_hidden: still });
      });
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setHideBusy(false);
    }
  };
  const unhide = async (): Promise<void> => {
    if (viewerHidden === null) return;
    setHideBusy(true);
    try {
      const still = await unhideMedia(viewerHidden.ulid);
      setItem((current) => current === null ? current : { ...current, viewer_hidden: still });
      unhiddenToast(isVideo ? t('Video back in your view.') : t('Photo back in your view.'), still);
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setHideBusy(false);
    }
  };

  const deleteItem = async (): Promise<void> => {
    setDeleteBusy(true);
    try {
      await fetchWrapper.delete(`/api/media/${item.id}`);
      setDeleted(true);
      toast.success(t('Media deleted.'));
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setDeleteBusy(false);
    }
  };

  const ownerName = owner && (ownerHref
    ? <a href={ownerHref} className="underline underline-offset-4" title={owner.is_self ? t('Go to your profile') : t('View profile')}>{owner.display_name}</a>
    : owner.display_name);

  return (
    // A wide container plus a viewport-sized stage so the media uses the space
    // available on large screens and portrait phones alike. The stage is a fixed
    // fraction of the viewport height; object-contain scales the photo/video up
    // or down to fill it while preserving the original aspect ratio.
    // On a phone held sideways the stage takes the whole screen and the rest
    // of the page follows below it.
    <div className="mx-auto flex w-full max-w-6xl flex-col gap-3 px-4 py-6 phone-landscape:pt-0" data-immersive-media={imageSettles && !covered ? true : undefined}>
      <MediaViewerHeader
        revealed={revealed}
        leading={(
          <Button asChild variant="outline" size="icon-sm" className="shrink-0">
            <a href={backHref} aria-label={backLabel} title={backLabel}><ArrowLeft aria-hidden="true" /></a>
          </Button>
        )}
        avatar={owner && (ownerHref ? (
          // The name below links to the same profile; this is a larger target, not a second stop.
          <a href={ownerHref} tabIndex={-1} aria-hidden="true" className="shrink-0">
            <Avatar name={owner.display_name} src={owner.avatar_url} crop={owner.avatar_crop} sizeClassName="h-8 w-8" />
          </a>
        ) : (
          <span className="shrink-0"><Avatar name={owner.display_name} src={owner.avatar_url} crop={owner.avatar_crop} sizeClassName="h-8 w-8" /></span>
        ))}
        title={<h1 className="truncate text-lg font-semibold leading-tight">{item.title || item.original_filename || t('Untitled media')}</h1>}
        subtitle={(owner || favoriteCount > 0) && (
          <p className="truncate text-xs text-muted-foreground" data-test="media-byline">
            {owner && (
              <>
                {owner.is_self ? ownerName : tx('by :name', { name: ownerName })}
                {owner.is_self && ` · ${t('Your media')}`}
              </>
            )}
            {favoriteCount > 0 && `${owner ? ' · ' : ''}${tc(':count favorite|:count favorites', favoriteCount)}`}
          </p>
        )}
        nav={<NeighbourNav neighbours={neighbours} settled={!imageSettles || imageSettled} label={fromExplore ? t('Explore') : t('Gallery')} variant="compact" />}
        actions={(
          <>
            {/* Kept while the cover is up: each button holds what the viewer changed on this page. */}
            <span className={covered ? 'hidden' : 'contents'}>
              {item.favorited !== undefined && <FavoriteButton type="media" id={item.id} initialFavorited={item.favorited} labelClassName="sr-only sm:not-sr-only" />}
              {(item.can_save_to_library || item.library_item_ulid) && <SaveToLibraryButton mediaUlid={item.ulid} savedUlid={item.library_item_ulid ?? null} />}
            </span>
            {editable && profiles && <Button asChild size="sm" variant="outline"><a href={`/m/${encodeURIComponent(item.ulid)}/edit`}>{t('Edit')}</a></Button>}
            {hasMenu && (
              <DropdownMenu>
                <DropdownMenuTrigger asChild>
                  <Button type="button" variant="outline" size="icon-sm" aria-label={t('More actions')} data-test="media-more-actions"><MoreHorizontal aria-hidden="true" /></Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end">
                  {item.share_links?.available && <DropdownMenuItem onClick={() => setShareOpen(true)} data-test="media-share-link">{t('Public link')}</DropdownMenuItem>}
                  {item.can_hide && (viewerHidden
                    ? <DropdownMenuItem disabled={hideBusy} onClick={() => void unhide()}><Eye aria-hidden="true" />{' '}{t('Unhide')}</DropdownMenuItem>
                    : <DropdownMenuItem disabled={hideBusy} onClick={() => void hide()} data-test="media-hide"><EyeOff aria-hidden="true" />{' '}{t('Hide')}</DropdownMenuItem>)}
                  {item.can_report && <DropdownMenuItem onClick={() => setReportOpen(true)}><Flag aria-hidden="true" />{' '}{t('Report')}</DropdownMenuItem>}
                  {editable && (
                    <>
                      {(item.share_links?.available || item.can_hide || item.can_report) && <DropdownMenuSeparator />}
                      <DropdownMenuItem variant="destructive" onClick={() => setDeleteOpen(true)}><Trash2 aria-hidden="true" />{' '}{t('Delete…')}</DropdownMenuItem>
                    </>
                  )}
                </DropdownMenuContent>
              </DropdownMenu>
            )}
          </>
        )}
      />
      {item.can_report && <ReportButton type="media" id={item.id} showTrigger={false} open={reportOpen} onOpenChange={setReportOpen} />}

      {owner?.is_self && item.submitted === false && (
        <p className="rounded-md border border-sky-300/60 bg-sky-50 px-3 py-2 text-sm text-sky-900 dark:border-sky-700/50 dark:bg-sky-950/40 dark:text-sky-100" data-test="not-submitted-notice">
          {t('Not submitted yet. Only you can see this until you submit it.')}
        </p>
      )}
      {owner?.is_self && <GalleryRestriction key={'restriction-' + item.ulid} item={item} />}
      {owner?.is_self && item.submitted !== false && item.under_review && (
        <p className="rounded-md border border-amber-300/60 bg-amber-50 px-3 py-2 text-sm text-amber-800 dark:border-amber-700/50 dark:bg-amber-950/40 dark:text-amber-200">
          {t('Only you can see this — it’s awaiting review before others can.')}
        </p>
      )}
      {covered && <HiddenCover type={item.type} hide={viewerHidden} disabled={hideBusy} onUnhide={() => void unhide()} onShowOnce={() => setShownOnce(true)} />}
      {!covered && <>
      {/* With chapters, a rail beside the stage on wide screens (below it on
          phones) lists them; the stage keeps its viewport-sized height. */}
      <div className={cn('phone-landscape:order-first phone-landscape:-mx-4', showChapterRail && 'grid gap-3 lg:grid-cols-[minmax(0,1fr)_18rem]')}>
        <div className="min-w-0">
          <div {...swipe} className={cn(MEDIA_STAGE_CLASS, swipe && 'touch-pan-y touch-pinch-zoom')} onClick={toggleFromStage} data-test="media-stage">
            <MediaPlayer
              item={item}
              className="mx-auto h-full w-full object-contain"
              onPlayback={isVideo ? setPlayback : undefined}
              chaptersTrackSrc={chaptersTrackSrc}
              chapters={chapters}
              onImageSettled={imageSettles ? () => setImageSettled(true) : undefined}
            />
          </div>
          {isVideo && playback !== null && <ChapterBar chapters={chapters} playback={playback} durationMs={item.video_duration_ms ?? null} />}
        </div>
        {showChapterRail && playback !== null && (
          <aside className="lg:h-[78svh] lg:overflow-y-auto">
            <h2 className="mb-2 px-2 text-sm font-semibold">{t('Chapters')}</h2>
            <ChapterList chapters={chapters} playback={playback} />
          </aside>
        )}
      </div>
      {isVideo && playback !== null && (
        <>
          <div className="flex flex-wrap items-center justify-between gap-2">
            <VideoToolbar playback={playback} mediaUlid={item.ulid} chapters={chapters} onSaveMoment={() => setCapturing(true)} />
            {item.can_edit_chapters && !editingChapters && (
              <Button type="button" size="sm" variant="outline" onClick={() => setEditingChapters(true)}>
                <ListOrdered aria-hidden="true" /> {chapters.length > 0 ? t('Edit chapters') : t('Add chapters')}
              </Button>
            )}
          </div>
          {capturing && (
            <MomentCapture
              mediaUlid={item.ulid}
              playback={playback}
              onClose={() => setCapturing(false)}
              onSaved={(moment, preview) => {
                setMoments((current) => [...current, moment].sort((a, b) => a.time_ms - b.time_ms));
                if (preview !== null) {
                  previewUrls.current.add(preview);
                  setLocalPreviews((current) => new Map(current).set(moment.ulid, preview));
                }
                setPendingPolls(0);
                setCapturing(false);
                toast.success(t('Moment saved.'));
              }}
            />
          )}
          <MomentsStrip
            mediaUlid={item.ulid}
            playback={playback}
            moments={moments}
            localPreviews={localPreviews}
            onChange={replaceMoment}
            onRemove={(ulid) => setMoments((current) => current.filter((moment) => moment.ulid !== ulid))}
            // Not while the editor is open: it saves its own draft, which
            // would drop a chapter added from here.
            onMakeChapter={item.can_edit_chapters && !editingChapters ? (moment) => void makeChapterFromMoment(moment) : undefined}
          />
          {item.can_edit_chapters && editingChapters && (
            <ChapterEditor
              mediaUlid={item.ulid}
              chapters={chapters}
              playback={playback}
              durationMs={item.video_duration_ms ?? null}
              onCancel={() => setEditingChapters(false)}
              onSaved={(saved) => {
                setChapters(saved);
                setChaptersVersion((version) => version + 1);
                setEditingChapters(false);
                toast.success(t('Chapters saved.'));
              }}
            />
          )}
        </>
      )}
      <p className="text-xs text-muted-foreground">
        {mediaTypeLabel(item.type)} · {formatBytes(item.size_bytes)}
      </p>
      {item.interests.length > 0 && (
        <p className="text-sm text-muted-foreground">{item.interests.map((i) => i.name).join(', ')}</p>
      )}
      <MediaDiscussion key={item.ulid} media={item} onStarted={(post) => setItem((current) => current === null ? current : { ...current, canonical_post: post })} />
      </>}

      {item.share_links?.available && <ShareLinksDialog mediaUlid={item.ulid} open={shareOpen} onOpenChange={setShareOpen} />}
      <AlertDialog open={deleteOpen} onOpenChange={(open) => { if (!deleteBusy) setDeleteOpen(open); }}>
        <AlertDialogContent>
          <AlertDialogHeader>
            <AlertDialogTitle>{t('Delete this item?')}</AlertDialogTitle>
            <AlertDialogDescription>
              {t('It will be hidden from your profile and retained for admin recovery.')}
            </AlertDialogDescription>
          </AlertDialogHeader>
          <AlertDialogFooter>
            <AlertDialogCancel disabled={deleteBusy}>{t('Cancel')}</AlertDialogCancel>
            <AlertDialogAction
              className="bg-destructive text-white hover:bg-destructive/90"
              disabled={deleteBusy}
              onClick={() => void deleteItem()}
            >
              {deleteBusy ? t('Deleting…') : t('Delete')}
            </AlertDialogAction>
          </AlertDialogFooter>
        </AlertDialogContent>
      </AlertDialog>
      <Toaster position="top-right" richColors closeButton />
    </div>
  );
}

const mountEl = document.getElementById('media-view');
if (mountEl) {
  createRoot(mountEl).render(<MediaViewPage />);
}
