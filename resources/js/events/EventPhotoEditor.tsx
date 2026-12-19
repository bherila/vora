import { useState } from 'react';
import { toast } from 'sonner';

import { ProtectedImage } from '@/components/protected-image';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { eventError, type EventMediaItem, type EventProfile } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

type Action = 'group' | 'move' | 'separate';
interface Audience {
  name: string;
  visibility: EventProfile['visibility'];
  original_downloads: EventProfile['original_downloads'];
}
interface Preview {
  count: number;
  uploaders: number;
  /** Merges only: how many cards the selection stood for. */
  cards?: number;
  source: Audience;
  destination: Audience | null;
  confirmation: string;
}
interface EventPhotoEditorProps {
  action: Action;
  photos: EventMediaItem[];
  destinations: EventProfile[];
  onClose: (changed: boolean) => void;
}

const names = { group: 'Merge into group', move: 'Move to another Event', separate: 'Show as a separate photo' };

/** The still photo formats Event versions support; videos, GIF and AVIF stay separate. */
const MERGEABLE = ['image/jpeg', 'image/png', 'image/heic', 'image/heif'];

export function mergeable(photo: Pick<EventMediaItem, 'type' | 'mime_type'>): boolean {
  return photo.type === 'photo' && MERGEABLE.includes(photo.mime_type);
}

function versionCount(photo: EventMediaItem): number {
  return Math.max(1, photo.photo_versions?.visible_count ?? 1);
}

function audience(event: Audience): string {
  return event.name + ' · ' + (event.visibility === 'everyone' ? 'All attendees' : 'Selected attendees')
    + (event.original_downloads === 'everyone' ? ' · Original downloads on by default' : ' · Original downloads limited by default');
}

export function EventPhotoEditor({ action, photos, destinations, onClose }: EventPhotoEditorProps) {
  const [cover, setCover] = useState(photos[0]?.ulid);
  const [destination, setDestination] = useState('');
  const [byFolder, setByFolder] = useState(false);
  const [folder, setFolder] = useState('');
  const [preview, setPreview] = useState<Preview | null>(null);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const source = photos[0]?.event;
  const move = action === 'move';
  const group = action === 'group';
  const unsupported = group ? photos.filter((photo) => !mergeable(photo)).length : 0;
  const versions = photos.reduce((total, photo) => total + versionCount(photo), 0);

  async function submit() {
    setBusy(true);
    setError('');
    try {
      const body = {
        action, event: source?.ulid,
        ...(byFolder ? { folder: folder.trim().replace(/\/+$/, '') } : { files: photos.map((photo) => photo.ulid) }),
        ...(group && { cover }), ...(move && { destination }),
        ...(preview && { confirmation: preview.confirmation }),
      };
      const { data } = await fetchWrapper.post('/api/events/media/organize', body) as { data: Preview };
      if (!preview) setPreview(data);
      else {
        toast.success(move ? 'Moved to ' + data.destination?.name : group ? 'Merged into one group' : 'Photo separated');
        onClose(true);
      }
    } catch (err) {
      setError(eventError(err));
      setPreview(null);
    } finally {
      setBusy(false);
    }
  }

  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose(false); }}>
    <DialogContent className="max-h-[90dvh] overflow-auto">
      <DialogHeader>
        <DialogTitle>{names[action]}</DialogTitle>
        <DialogDescription>
          {move ? 'Moving changes who can see these photos. Saved Library copies stay with their owners.'
            : group ? 'The selected cards become one card in ' + source?.name + ', with every version of each. Each person sees only the versions they have access to. All originals are kept.'
            : 'This version gets its own card in ' + source?.name + '. All originals are kept.'}
        </DialogDescription>
      </DialogHeader>
      <fieldset disabled={busy || !!preview} className="grid min-w-0 gap-3 text-sm">
        {group && <>
          <legend className="mb-2 font-medium">Choose a cover</legend>
          <div className="grid max-h-[35vh] grid-cols-2 gap-2 overflow-auto sm:grid-cols-3">
            {photos.map((photo, i) => <label key={photo.ulid} className="grid min-w-0 cursor-pointer gap-1 rounded-md border p-2 has-checked:border-primary has-checked:bg-muted">
              {photo.thumbnail_url && <ProtectedImage src={photo.thumbnail_url} fallbackSrc={photo.thumbnail_url_fallback} alt="" loading="lazy" className="h-24 w-full rounded object-contain" />}
              <span className="flex items-center gap-2"><input type="radio" name="cover" value={photo.ulid} checked={photo.ulid === cover} onChange={() => setCover(photo.ulid)} />
                <span className="truncate">{photo.title || photo.original_filename || 'Photo ' + (i + 1)}</span></span>
              <span className="truncate text-xs text-muted-foreground">{photo.uploader.display_name}{versionCount(photo) > 1 && ` · ${versionCount(photo)} versions`}</span>
            </label>)}
          </div>
        </>}
        {move && <>
          <label className="grid gap-1">Move from {source?.name} to
            <select className="h-10 min-w-0 rounded-md border bg-background px-2" value={destination} onChange={(e) => setDestination(e.target.value)}>
              <option value="">Choose an Event</option>
              {destinations.map((event) => <option key={event.ulid} value={event.ulid}>{event.name}</option>)}
            </select>
          </label>
          {photos.every((photo) => photo.owned) && <label className="flex items-center gap-2">
            <input type="checkbox" checked={byFolder} onChange={(e) => setByFolder(e.target.checked)} />
            Move my entire upload folder instead
          </label>}
          {byFolder && <label className="grid gap-1">Original folder path
            <Input value={folder} maxLength={500} placeholder="Reception" onChange={(e) => setFolder(e.target.value)} />
            <span className="text-xs text-muted-foreground">All your approved still photos in this folder and its subfolders in {source?.name}, including other versions, up to 1,000.</span>
          </label>}
        </>}
        {group && unsupported > 0 && <p role="alert" className="text-destructive">Videos, GIF and AVIF images cannot be merged. Deselect {unsupported === 1 ? 'it' : 'them'} to continue.</p>}
        {group && unsupported === 0 && versions > photos.length && <p>{photos.length} cards · {versions} versions you can see. Every version moves into the new group.</p>}
        {move && !byFolder && <p>Only the {photos.length} selected {photos.length === 1 ? 'upload' : 'uploads'} will change. Other versions stay where they are.</p>}
      </fieldset>
      {preview && <div role="status" className="grid gap-1 rounded-md bg-muted p-3 text-sm">
        <strong>{preview.cards !== undefined && `${preview.cards} cards into 1 · `}{preview.count} {preview.count === 1 ? 'photo' : 'photos'} · {preview.uploaders} {preview.uploaders === 1 ? 'uploader' : 'uploaders'}</strong>
        {preview.destination && <><p>From {audience(preview.source)}</p><p>To {audience(preview.destination)}</p></>}
      </div>}
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      <DialogFooter>
        {preview && <Button variant="ghost" disabled={busy} onClick={() => setPreview(null)}>Edit</Button>}
        <Button variant="outline" disabled={busy} onClick={() => onClose(false)}>Cancel</Button>
        <Button disabled={busy || unsupported > 0 || (move && !destination) || (byFolder && !folder.trim())} onClick={() => void submit()}>
          {!preview ? 'Preview changes' : move ? 'Move photos' : group ? 'Merge photos' : 'Separate photo'}
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>;
}
