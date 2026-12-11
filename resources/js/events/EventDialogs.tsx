import { type FormEvent, type KeyboardEvent, type TouchEvent, useEffect, useRef, useState } from 'react';

import { FavoriteButton } from '@/components/favorite-button';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { takenLabel } from '@/events/capture-time';
import { eventMediaStatus, mediaNeedsRefresh } from '@/events/media-status';
import { PhotoDetails, PhotoVersionsChooser } from '@/events/PhotoVersionsChooser';
import { type ReviewAction, ReviewPanel } from '@/events/ReviewPanel';
import { type EventAttendee, eventError, type EventMediaItem, type EventProfile, type EventSettings, type OriginalDownloadOverride, type OriginalDownloads } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { moduleEnabled } from '@/instance';
import { SaveToLibraryButton } from '@/library/SaveToLibraryButton';
import { MediaPlayer } from '@/media/MediaPlayer';
import { preloadImage } from '@/media/prefetch';
import { originalDownloadLabel, VideoQualityBadges } from '@/media/VideoQuality';
import { safeInternalUrl } from '@/security/dom-url';

interface AttendeePickerProps {
  attendees: EventAttendee[];
  selected: number[];
  onChange: (ids: number[]) => void;
  disabled: boolean;
  label: string;
}

function AttendeePicker({ attendees, selected, onChange, disabled, label }: AttendeePickerProps) {
  return <fieldset className="grid gap-2" disabled={disabled}>
    <legend className="mb-2 text-sm font-medium">{label}</legend>
    <div className="grid max-h-48 gap-2 overflow-y-auto rounded border p-3">
      {attendees.length === 0 && <p className="text-sm text-muted-foreground">No attendees available.</p>}
      {attendees.map((attendee) => <label key={attendee.id} className="flex items-center gap-2 text-sm">
        <input type="checkbox" checked={selected.includes(attendee.id)} onChange={(event) => onChange(event.target.checked ? [...selected, attendee.id] : selected.filter((id) => id !== attendee.id))} />
        {attendee.display_name}
      </label>)}
    </div>
  </fieldset>;
}

interface EventEditorProps {
  event: EventProfile | null;
  attendees: EventAttendee[];
  onClose: () => void;
  onSaved: () => void;
}

function localDateTime(value: string | null | undefined): string {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  const part = (number: number): string => String(number).padStart(2, '0');
  return `${date.getFullYear()}-${part(date.getMonth() + 1)}-${part(date.getDate())}T${part(date.getHours())}:${part(date.getMinutes())}:${part(date.getSeconds())}`;
}

export function EventEditor({ event, attendees, onClose, onSaved }: EventEditorProps) {
  const [name, setName] = useState(event?.name ?? '');
  const [description, setDescription] = useState(event?.description ?? '');
  const [timezone, setTimezone] = useState(event?.timezone ?? Intl.DateTimeFormat().resolvedOptions().timeZone);
  const [startsAt, setStartsAt] = useState(localDateTime(event?.starts_at));
  const [endsAt, setEndsAt] = useState(localDateTime(event?.ends_at));
  const [visibility, setVisibility] = useState(event?.visibility ?? 'everyone');
  const [originalDownloads, setOriginalDownloads] = useState<OriginalDownloads>(event?.original_downloads ?? 'everyone');
  const availableIds = new Set(attendees.map((attendee) => attendee.id));
  const unavailableMembers = event?.member_ids?.some((id) => !availableIds.has(id)) ?? false;
  const [members, setMembers] = useState(() => (event?.member_ids ?? []).filter((id) => availableIds.has(id)));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const save = async (submit: FormEvent): Promise<void> => {
    submit.preventDefault();
    setBusy(true);
    setError('');
    try {
      const body = { name: name.trim(), description: description.trim() || null, timezone: timezone.trim(), starts_at: startsAt ? new Date(startsAt).toISOString() : null, ends_at: endsAt ? new Date(endsAt).toISOString() : null, visibility, original_downloads: originalDownloads, member_ids: visibility === 'specific' ? members : [] };
      if (event) await fetchWrapper.patch(`/api/admin/events/${event.ulid}`, body);
      else await fetchWrapper.post('/api/admin/events', body);
      onSaved();
      onClose();
    } catch (error) { setError(eventError(error)); }
    finally { setBusy(false); }
  };

  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose(); }}>
    <DialogContent className="max-h-[90vh] overflow-y-auto">
      <DialogHeader><DialogTitle>{event ? 'Edit event' : 'Create event'}</DialogTitle><DialogDescription>Organize attendee uploads with access controlled by this event.</DialogDescription></DialogHeader>
      <form className="grid gap-4" onSubmit={(submit) => void save(submit)}>
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
        <div className="grid gap-1"><Label htmlFor="event-name">Name</Label><Input id="event-name" required maxLength={255} value={name} onChange={(event) => setName(event.target.value)} disabled={busy} /></div>
        <div className="grid gap-1"><Label htmlFor="event-description">Description</Label><Textarea id="event-description" value={description} onChange={(event) => setDescription(event.target.value)} disabled={busy} /></div>
        <div className="grid gap-1"><Label htmlFor="event-timezone">Timezone</Label><Input id="event-timezone" placeholder="Europe/London" required value={timezone} onChange={(event) => setTimezone(event.target.value)} disabled={busy} /></div>
        <div className="grid gap-1"><Label htmlFor="event-start">Starts at (optional)</Label><Input id="event-start" type="datetime-local" step="1" value={startsAt} onChange={(event) => setStartsAt(event.target.value)} disabled={busy} /></div>
        <div className="grid gap-1"><Label htmlFor="event-end">Ends at (optional)</Label><Input id="event-end" type="datetime-local" step="1" value={endsAt} onChange={(event) => setEndsAt(event.target.value)} disabled={busy} /><p className="text-xs text-muted-foreground">Enter times in your device timezone ({Intl.DateTimeFormat().resolvedOptions().timeZone}). The timezone above controls how the event is displayed.</p></div>
        <div className="grid gap-1"><Label htmlFor="event-visibility">Who can access this event?</Label><select id="event-visibility" className="rounded border bg-background p-2" value={visibility} disabled={busy} onChange={(event) => setVisibility(event.target.value as EventProfile['visibility'])}><option value="everyone">All attendees</option><option value="specific">Selected attendees</option></select></div>
        <div className="grid gap-1"><Label htmlFor="event-original-downloads">Who can download original files?</Label><select id="event-original-downloads" className="rounded border bg-background p-2" value={originalDownloads} disabled={busy} onChange={(event) => setOriginalDownloads(event.target.value as OriginalDownloads)}><option value="everyone">Everyone who can see an item</option><option value="owners_and_organizers">Only the uploader and organizers</option></select><p className="text-xs text-muted-foreground">Uploaders can allow or block downloads of their own items either way. Viewing and streaming are not affected, and nobody can download without signing in.</p></div>
        {unavailableMembers && <p className="text-sm text-muted-foreground">Unavailable attendees will be removed when you save.</p>}
        {visibility === 'specific' && <AttendeePicker attendees={attendees} selected={members} onChange={setMembers} disabled={busy} label="Selected attendees" />}
        <DialogFooter><Button type="button" variant="outline" disabled={busy} onClick={onClose}>Cancel</Button><Button disabled={busy}>{busy ? 'Saving…' : 'Save event'}</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>;
}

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
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      {onNavigate && <nav aria-label="Media navigation" className="flex items-center justify-between gap-3">
        <Button variant="outline" size="sm" disabled={!hasPrevious || busy || navigationBusy || confirmDelete} onClick={() => navigate(-1)}>Previous item</Button>
        {position && <span className="text-sm text-muted-foreground">{position}</span>}
        <Button variant="outline" size="sm" disabled={!hasNext || busy || navigationBusy || confirmDelete} onClick={() => navigate(1)}>Next item</Button>
      </nav>}
      <div className="touch-pan-y touch-pinch-zoom" onTouchStart={startSwipe} onTouchEnd={endSwipe} onTouchCancel={() => { touchStart.current = null; }} data-testid="event-media-surface">
        <MediaPlayer item={item} className="max-h-[65vh] w-full object-contain" onImageSettled={imageSettles && onSettled ? () => onSettled(item.ulid) : undefined} />
      </div>
      {item.review && onModerated && <ReviewPanel item={{ ...item, review: item.review }} onModerated={onModerated} />}
      {mediaNeedsRefresh(item) && <p className="text-xs text-muted-foreground">{refreshPaused ? 'Automatic updates have paused.' : 'Status updates automatically for a short time.'} {onRefresh && <button type="button" className="underline underline-offset-4" onClick={onRefresh}>Check for updates</button>}</p>}
      {item.type === 'photo' && <PhotoDetails item={item} />}
      <div className="flex flex-wrap items-center gap-2">
        {moduleEnabled('favorites') && <FavoriteButton type="media" id={item.id} initialFavorited={item.favorited} />}
        {moduleEnabled('library') && (item.can_save_to_library || item.library_item_ulid) && <SaveToLibraryButton mediaUlid={item.ulid} savedUlid={item.library_item_ulid ?? null} />}
        {downloadUrl && <a href={downloadUrl} download className="text-sm underline underline-offset-4">{originalDownloadLabel(item)}</a>}
        {item.owned && !confirmDelete && <Button variant="destructive" size="sm" onClick={() => setConfirmDelete(true)}>Delete my upload</Button>}
      </div>
      {item.owned && item.original_download && <OriginalDownloadControl key={item.ulid} item={item} disabled={busy || navigationBusy} onChanged={onRefresh} />}
      <p className="text-xs text-muted-foreground">Favorites are visible to attendees who can access the media. Items saved to your collection stay private and retain access; downloads are stored on your device.</p>
      {item.type === 'photo' && onChooseVersion && <PhotoVersionsChooser item={item} onChoose={onChooseVersion} disabled={busy || navigationBusy || confirmDelete} />}
      {confirmDelete && <div className="grid gap-3 rounded border border-destructive p-3">
        <p className="text-sm">Delete this upload from the event? Items already saved to another account’s collection retain access.</p>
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
