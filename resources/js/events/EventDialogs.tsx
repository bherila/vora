import { type KeyboardEvent, type TouchEvent, useEffect, useRef, useState } from 'react';

import { FavoriteButton } from '@/components/favorite-button';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { takenLabel } from '@/events/capture-time';
import { AttendeePicker } from '@/events/EventForm';
import { eventMediaStatus, mediaNeedsRefresh } from '@/events/media-status';
import { PhotoDetails, PhotoVersionsChooser } from '@/events/PhotoVersionsChooser';
import { type ReviewAction, ReviewPanel } from '@/events/ReviewPanel';
import { type EventAttendee, eventError, type EventMediaItem, type EventSettings, type OriginalDownloadOverride, type OriginalDownloads } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms, moduleEnabled } from '@/instance';
import { SaveToLibraryButton } from '@/library/SaveToLibraryButton';
import { GalleryRestriction } from '@/media/GalleryRestriction';
import { MediaDiscussion } from '@/media/MediaDiscussion';
import { MediaPlayer } from '@/media/MediaPlayer';
import { preloadImage } from '@/media/prefetch';
import { TagBadges } from '@/media/tags';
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
    <DialogContent><DialogHeader><DialogTitle>Featured curators</DialogTitle><DialogDescription>Featured favorites show media favorited by these attendees, within each viewer’s event access.</DialogDescription></DialogHeader>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      <AttendeePicker attendees={attendees} selected={ids} onChange={setIds} disabled={busy} label="Curators" />
      <DialogFooter><Button variant="outline" disabled={busy} onClick={onClose}>Cancel</Button><Button disabled={busy} onClick={() => void save()}>{busy ? 'Saving…' : 'Save curators'}</Button></DialogFooter>
    </DialogContent>
  </Dialog>;
}

interface EventMediaDialogProps {
  item: EventMediaItem;
  onClose: () => void;
  onDeleted: () => void;
  onNavigate?: (direction: -1 | 1) => void;
  onChooseVersion?: (ulid: string) => void;
  hasPrevious?: boolean;
  hasNext?: boolean;
  navigationBusy?: boolean;
  position?: string;
  onRefresh?: () => void;
  refreshPaused?: boolean;
  /** Organizers reviewing a pending upload; called after approval or rejection. */
  onModerated?: (action: ReviewAction) => void;
  /**
   * Called with the item's ulid once what it shows has loaded (a photo's
   * image, a video's poster) or there is nothing to wait for.
   */
  onSettled?: (ulid: string) => void;
}

export function EventMediaDialog({ item, onClose, onDeleted, onNavigate, onChooseVersion, hasPrevious = false, hasNext = false, navigationBusy = false, position, onRefresh, refreshPaused = false, onModerated, onSettled }: EventMediaDialogProps) {
  const [confirmDelete, setConfirmDelete] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const downloadUrl = safeInternalUrl(item.download_url);
  const touchStart = useRef<{ x: number; y: number } | null>(null);
  const interactive = (target: EventTarget): boolean => target instanceof Element
    && !!target.closest('video,input,textarea,select,[contenteditable="true"],[role="slider"],[data-video-controls],[aria-label="Photo versions"]');
  // A photo settles when its image loads or fails; anything else here.
  const imageSettles = item.type === 'photo' && item.upload_status === 'ready' && !!item.url;
  const { ulid, type, thumbnail_url: poster } = item;
  useEffect(() => {
    if (!onSettled || imageSettles) return;
    if (type !== 'video' || !poster) { onSettled(ulid); return; }
    const controller = new AbortController();
    preloadImage(poster, { signal: controller.signal }).then(
      () => onSettled(ulid),
      () => { if (!controller.signal.aborted) onSettled(ulid); },
    );
    return () => controller.abort();
  }, [onSettled, imageSettles, ulid, type, poster]);
  const navigate = (direction: -1 | 1): void => {
    if (!busy && !navigationBusy && !confirmDelete && (direction === -1 ? hasPrevious : hasNext)) onNavigate?.(direction);
  };
  const keyDown = (event: KeyboardEvent<HTMLDivElement>): void => {
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || interactive(event.target) || (event.target instanceof Element && event.target.closest('[role="dialog"]') !== event.currentTarget)) return;
    if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
      event.preventDefault();
      navigate(event.key === 'ArrowLeft' ? -1 : 1);
    }
  };
  const startSwipe = (event: TouchEvent<HTMLDivElement>): void => {
    const touch = event.touches[0];
    touchStart.current = item.type === 'photo' && event.touches.length === 1 && touch && !interactive(event.target) ? { x: touch.clientX, y: touch.clientY } : null;
  };
  const endSwipe = (event: TouchEvent<HTMLDivElement>): void => {
    const start = touchStart.current;
    touchStart.current = null;
    const end = event.changedTouches[0];
    if (!start || !end || interactive(event.target)) return;
    const dx = end.clientX - start.x;
    const dy = end.clientY - start.y;
    if (Math.abs(dx) >= 60 && Math.abs(dx) > Math.abs(dy) * 1.5) navigate(dx < 0 ? 1 : -1);
  };
  const remove = async (): Promise<void> => {
    setBusy(true);
    setError('');
    try {
      await fetchWrapper.delete(`/api/media/${item.id}`);
      onDeleted();
      onClose();
    } catch (error) { setError(eventError(error)); }
    finally { setBusy(false); }
  };
  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose(); }}>
    <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-4xl" onKeyDown={keyDown}>
      <DialogHeader><DialogTitle>{item.title || 'Event media'}</DialogTitle><DialogDescription>{item.uploader.display_name}{item.event ? ` · ${item.event.name}` : ''}{` · ${eventMediaStatus(item)}`}{takenLabel(item) && <span className="block">{takenLabel(item)}</span>}{item.type === 'video' && <span className="mt-1 block"><VideoQualityBadges quality={item.video_quality} /></span>}</DialogDescription></DialogHeader>
      <TagBadges tags={item.tags} />
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      {onNavigate && <nav aria-label="Media navigation" className="flex items-center justify-between gap-3">
        <Button variant="outline" size="sm" disabled={!hasPrevious || busy || navigationBusy || confirmDelete} onClick={() => navigate(-1)}>Previous item</Button>
        {position && <span className="text-sm text-muted-foreground">{position}</span>}
        <Button variant="outline" size="sm" disabled={!hasNext || busy || navigationBusy || confirmDelete} onClick={() => navigate(1)}>Next item</Button>
      </nav>}
      <div className="touch-pan-y touch-pinch-zoom" onTouchStart={startSwipe} onTouchEnd={endSwipe} onTouchCancel={() => { touchStart.current = null; }} data-testid="event-media-surface">
        <MediaPlayer item={item} className="max-h-[65vh] w-full object-contain" onImageSettled={imageSettles && onSettled ? () => onSettled(item.ulid) : undefined} />
      </div>
      {item.owned && <GalleryRestriction key={item.ulid} item={item} />}
      {item.review && onModerated && <ReviewPanel key={item.review.review_version} item={{ ...item, review: item.review }} onModerated={onModerated} />}
      {mediaNeedsRefresh(item) && <p className="text-xs text-muted-foreground">{refreshPaused ? 'Automatic updates have paused.' : 'Status updates automatically for a short time.'} {onRefresh && <button type="button" className="underline underline-offset-4" onClick={onRefresh}>Check for updates</button>}</p>}
      {item.type === 'photo' && <PhotoDetails item={item} />}
      <div className="flex flex-wrap items-center gap-2">
        {moduleEnabled('favorites') && <FavoriteButton type="media" id={item.id} initialFavorited={item.favorited} />}
        {moduleEnabled('library') && (item.can_save_to_library || item.library_item_ulid) && <SaveToLibraryButton mediaUlid={item.ulid} savedUlid={item.library_item_ulid ?? null} />}
        {downloadUrl && <a href={downloadUrl} download className="text-sm underline underline-offset-4">{originalDownloadLabel(item)}</a>}
        {item.owned && !confirmDelete && <Button variant="destructive" size="sm" onClick={() => setConfirmDelete(true)}>Delete my upload</Button>}
      </div>
      {item.owned && item.original_download && <OriginalDownloadControl key={item.ulid} item={item} disabled={busy || navigationBusy} onChanged={onRefresh} />}
      <p className="text-xs text-muted-foreground">Favorites are visible to attendees who can access the media. {moduleEnabled('library') ? `Items you save to ${libraryTerms().yours} stay private and retain access; downloads` : 'Downloads'} are stored on your device.</p>
      {item.type === 'photo' && onChooseVersion && <PhotoVersionsChooser item={item} onChoose={onChooseVersion} disabled={busy || navigationBusy || confirmDelete} />}
      {item.discussion_count != null && <MediaDiscussion key={item.ulid} media={item} eventCount={item.discussion_count} />}
      {confirmDelete && <div className="grid gap-3 rounded border border-destructive p-3">
        <p className="text-sm">Delete this upload from the event? Anyone who already saved it keeps their private copy.</p>
        <div className="flex gap-2"><Button variant="outline" disabled={busy} onClick={() => setConfirmDelete(false)}>Keep upload</Button><Button variant="destructive" disabled={busy} onClick={() => void remove()}>{busy ? 'Deleting…' : 'Confirm delete'}</Button></div>
      </div>}
    </DialogContent>
  </Dialog>;
}

const eventDefaultLabel: Record<OriginalDownloads, string> = {
  everyone: 'everyone who can see it can download',
  owners_and_organizers: 'only you and the organizers can download',
};

interface OriginalDownloadControlProps {
  item: EventMediaItem;
  disabled?: boolean;
  onChanged?: (() => void) | undefined;
}

/** The uploader's per-item choice about downloads of the original file. */
export function OriginalDownloadControl({ item, disabled = false, onChanged }: OriginalDownloadControlProps) {
  const [mode, setMode] = useState<OriginalDownloadOverride>(item.original_download ?? 'inherit');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const eventDefault = item.event?.original_downloads ?? 'everyone';
  const change = async (next: OriginalDownloadOverride): Promise<void> => {
    const previous = mode;
    setMode(next); setSaving(true); setError('');
    try {
      await fetchWrapper.put(`/api/events/media/${encodeURIComponent(item.ulid)}/original-download`, { mode: next });
      onChanged?.();
    } catch (error) { setMode(previous); setError(eventError(error)); }
    finally { setSaving(false); }
  };
  return <div className="grid gap-1">
    <Label htmlFor={`original-download-${item.ulid}`}>Downloads of the original</Label>
    <select id={`original-download-${item.ulid}`} className="rounded border bg-background p-2 text-sm" value={mode} disabled={disabled || saving} onChange={(event) => void change(event.target.value as OriginalDownloadOverride)}>
      <option value="inherit">Follow the event ({eventDefaultLabel[eventDefault]})</option>
      <option value="allow">Allow everyone who can see it</option>
      <option value="block">Only me and the organizers</option>
    </select>
    <p className="text-xs text-muted-foreground">Others can still view and stream it. Nobody can download without signing in.</p>
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
  </div>;
}
