import { useState } from 'react';
import { toast } from 'sonner';

import { ProtectedImage } from '@/components/protected-image';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { eventError, type EventMediaItem, type EventProfile } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { t, tc } from '@/lib/i18n';

/** Ungrouping runs in the viewer's Ungroup panel, not here. */
type Action = 'group' | 'move';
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

const names = { group: t('Merge into group'), move: t('Move to another Event') };

/** The still photo formats Event versions support; videos, GIF and AVIF stay separate. */
const MERGEABLE = ['image/jpeg', 'image/png', 'image/heic', 'image/heif'];

export function mergeable(photo: Pick<EventMediaItem, 'type' | 'mime_type'>): boolean {
  return photo.type === 'photo' && MERGEABLE.includes(photo.mime_type);
}

function versionCount(photo: EventMediaItem): number {
  return Math.max(1, photo.photo_versions?.visible_count ?? 1);
}

function audience(event: Audience): string {
  return event.name + ' · ' + (event.visibility === 'everyone' ? t('All attendees') : t('Selected attendees'))
    + (event.original_downloads === 'everyone' ? ` · ${t('Original downloads on by default')}` : ` · ${t('Original downloads limited by default')}`);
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
        toast.success(move ? t('Moved to :name', { name: data.destination?.name }) : t('Merged into one group'));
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
          {move ? t('Moving changes who can see these photos. Saved Library copies stay with their owners.')
            : t('The selected cards become one card in :name, with every version of each. Each person sees only the versions they have access to. All originals are kept.', { name: source?.name })}
        </DialogDescription>
      </DialogHeader>
      <fieldset disabled={busy || !!preview} className="grid min-w-0 gap-3 text-sm">
        {group && <>
          <legend className="mb-2 font-medium">{t('Choose a cover')}</legend>
          <div className="grid max-h-[35vh] grid-cols-2 gap-2 overflow-auto sm:grid-cols-3">
            {photos.map((photo, i) => <label key={photo.ulid} className="grid min-w-0 cursor-pointer gap-1 rounded-md border p-2 has-checked:border-primary has-checked:bg-muted">
              {photo.thumbnail_url && <ProtectedImage src={photo.thumbnail_url} fallbackSrc={photo.thumbnail_url_fallback} alt="" loading="lazy" className="h-24 w-full rounded object-contain" />}
              <span className="flex items-center gap-2"><input type="radio" name="cover" value={photo.ulid} checked={photo.ulid === cover} onChange={() => setCover(photo.ulid)} />
                <span className="truncate">{photo.title || photo.original_filename || t('Photo :i', { i: i + 1 })}</span></span>
              <span className="truncate text-xs text-muted-foreground">{photo.uploader.display_name}{versionCount(photo) > 1 && ` · ${tc(':count versions', versionCount(photo))}`}</span>
            </label>)}
          </div>
        </>}
        {move && <>
          <label className="grid gap-1">{t('Move from :name to', { name: source?.name })}
            <select className="h-10 min-w-0 rounded-md border bg-background px-2" value={destination} onChange={(e) => setDestination(e.target.value)}>
              <option value="">{t('Choose an Event')}</option>
              {destinations.map((event) => <option key={event.ulid} value={event.ulid}>{event.name}</option>)}
            </select>
          </label>
          {photos.every((photo) => photo.owned) && <label className="flex items-center gap-2">
            <input type="checkbox" checked={byFolder} onChange={(e) => setByFolder(e.target.checked)} />
            {t('Move my entire upload folder instead')}
          </label>}
          {byFolder && <label className="grid gap-1">{t('Original folder path')}
            <Input value={folder} maxLength={500} placeholder={t('Reception')} onChange={(e) => setFolder(e.target.value)} />
            <span className="text-xs text-muted-foreground">{t('All your approved still photos in this folder and its subfolders in :name, including other versions, up to 1,000.', { name: source?.name })}</span>
          </label>}
        </>}
        {group && unsupported > 0 && <p role="alert" className="text-destructive">{tc('Videos, GIF and AVIF images cannot be merged. Deselect it to continue.|Videos, GIF and AVIF images cannot be merged. Deselect them to continue.', unsupported)}</p>}
        {group && unsupported === 0 && versions > photos.length && <p>{tc(':count cards · :versions versions you can see. Every version moves into the new group.', photos.length, { versions })}</p>}
        {move && !byFolder && <p>{tc('Only the :count selected upload will change. Other versions stay where they are.|Only the :count selected uploads will change. Other versions stay where they are.', photos.length)}</p>}
      </fieldset>
      {preview && <div role="status" className="grid gap-1 rounded-md bg-muted p-3 text-sm">
        <strong>{preview.cards !== undefined && `${tc(':count card into 1|:count cards into 1', preview.cards)} · `}{tc(':count photo|:count photos', preview.count)} · {tc(':count uploader|:count uploaders', preview.uploaders)}</strong>
        {preview.destination && <><p>{t('From :source', { source: audience(preview.source) })}</p><p>{t('To :destination', { destination: audience(preview.destination) })}</p></>}
      </div>}
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      <DialogFooter>
        {preview && <Button variant="ghost" disabled={busy} onClick={() => setPreview(null)}>{t('Edit')}</Button>}
        <Button variant="outline" disabled={busy} onClick={() => onClose(false)}>{t('Cancel')}</Button>
        <Button disabled={busy || unsupported > 0 || (move && !destination) || (byFolder && !folder.trim())} onClick={() => void submit()}>
          {!preview ? t('Preview changes') : move ? t('Move photos') : t('Merge photos')}
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>;
}
