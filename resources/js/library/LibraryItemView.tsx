import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { ProtectedImage } from '@/components/protected-image';
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { itemShareTarget, type ShareTarget } from '@/library/LibraryDialogs';
import { SaveToLibraryButton } from '@/library/SaveToLibraryButton';
import { type LibraryCollection, libraryError, type LibraryItem } from '@/library/types';
import { CroppedImage } from '@/media/CroppedImage';
import { tileImageProps } from '@/media/MediaGrid';
import { MediaPlayer } from '@/media/MediaPlayer';
import { type Neighbours, useNeighbourSwipe } from '@/media/NeighbourNav';
import { mediaTypeLabel } from '@/media/types';
import { formatBytes } from '@/media/types';

interface LibraryItemViewProps {
  item: LibraryItem;
  collections: LibraryCollection[];
  neighbours?: Neighbours | null | undefined;
  enabled: boolean;
  onItemChanged: (item: LibraryItem) => void;
  onShare: (target: ShareTarget) => void;
  /** Called once the item is removed; the caller leaves the page. */
  onRemoved: () => void;
  /** Called once a photo's image has loaded or failed. */
  onImageSettled?: (() => void) | undefined;
}

export function libraryItemTitle(item: LibraryItem): string {
  return item.title || (item.body !== null ? t('Untitled note') : t('Untitled media'));
}

/** One Library item: its media or note, edits, collections, sharing, Save and removal. */
export function LibraryItemView({ item, neighbours, collections, enabled, onItemChanged, onShare, onRemoved, onImageSettled }: LibraryItemViewProps) {
  const library = libraryTerms();
  const removeLabel = library.removeItem;
  const [editing, setEditing] = useState(false);
  const [title, setTitle] = useState(item.title ?? '');
  const [body, setBody] = useState(item.body ?? '');
  const [collection, setCollection] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const [removeOpen, setRemoveOpen] = useState(false);
  const swipe = useNeighbourSwipe(item.media?.type === 'photo' && !busy && !editing ? neighbours : null);
  const ownCollections = collections.filter((entry) => entry.owned);
  const dirty = editing && (title !== (item.title ?? '') || (item.body !== null && body !== item.body));
  // Set once the item is removed, so leaving the page is not mistaken for discarding edits.
  const leaving = useRef(false);

  // Unsaved title or note edits survive an accidental reload or navigation.
  useEffect(() => {
    if (!dirty) return;
    const guard = (event: BeforeUnloadEvent): void => {
      if (leaving.current) return;
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', guard);

    return () => window.removeEventListener('beforeunload', guard);
  }, [dirty]);

  const refresh = async (): Promise<void> => {
    const response = await fetchWrapper.get(`/api/library/items/${item.ulid}`) as { data: LibraryItem };
    onItemChanged(response.data);
  };

  const toggleEditing = (): void => {
    if (editing) {
      setTitle(item.title ?? '');
      setBody(item.body ?? '');
    }
    setEditing(!editing);
  };

  const edit = async (): Promise<void> => {
    setBusy(true);
    setError('');
    try {
      await fetchWrapper.patch(`/api/library/items/${item.ulid}`, { title: title.trim() || null, ...(item.body !== null ? { body } : {}) });
      await refresh();
      setEditing(false);
      toast.success(t('Item updated.'));
    } catch (error) {
      setError(libraryError(error));
    } finally {
      setBusy(false);
    }
  };

  const membership = async (ulid: string, remove: boolean): Promise<void> => {
    setBusy(true);
    setError('');
    try {
      if (remove) await fetchWrapper.delete(`/api/library/items/${item.ulid}/collections/${ulid}`);
      else await fetchWrapper.post(`/api/library/items/${item.ulid}/collections`, { collection_ulid: ulid });
      await refresh();
      setCollection('');
    } catch (error) {
      setError(libraryError(error));
    } finally {
      setBusy(false);
    }
  };

  const remove = async (): Promise<void> => {
    setBusy(true);
    setError('');
    try {
      await fetchWrapper.delete(`/api/library/items/${item.ulid}`);
      leaving.current = true;
      toast.success(t('Removed from :yours.', { yours: library.yours }));
      onRemoved();
    } catch (error) {
      setError(libraryError(error));
      setBusy(false);
    } finally {
      setRemoveOpen(false);
    }
  };

  return <article className="space-y-4">
    <header className="space-y-1">
      <h1 className="break-words text-2xl font-semibold">{libraryItemTitle(item)}</h1>
      <p className="text-sm text-muted-foreground">{item.owned ? item.source === 'saved' ? t('Saved items are visible only to you, including in shared collections.') : t('Private in :yours. Only people you share with can view it.', { yours: library.yours }) : t('Shared with you.')}</p>
    </header>
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    <div className={item.media && item.available ? 'grid gap-6 lg:grid-cols-[minmax(0,1fr)_20rem]' : 'grid gap-6'}>
      <div className="min-w-0 space-y-2">
        {!item.available ? <p className="rounded-md border p-6 text-sm text-muted-foreground">{t('This media is currently unavailable.')}</p> : item.media ? <>
          <div {...swipe} className={cn('flex max-h-[75svh] min-h-48 items-center justify-center overflow-hidden rounded-md bg-muted', swipe && 'touch-pan-y touch-pinch-zoom')}>
            <MediaPlayer key={item.ulid} item={item.media} className="max-h-[75svh] w-full object-contain" onImageSettled={onImageSettled} />
          </div>
          <p className="text-xs text-muted-foreground">{mediaTypeLabel(item.media.type)} · {formatBytes(item.media.size_bytes)}</p>
        </> : <p className="whitespace-pre-wrap break-words rounded-md border p-4">{item.body}</p>}
      </div>
      <div className="min-w-0 space-y-4">
        <div className="flex flex-wrap items-center gap-2">
          {item.downloadable && <a href={`/api/library/items/${encodeURIComponent(item.ulid)}/download`} download className="text-sm underline underline-offset-4">{item.media?.live ? t('Download photo and Live video') : t('Download')}</a>}
          {!item.owned && enabled && item.available && <SaveToLibraryButton itemUlid={item.ulid} />}
          {item.owned && <>
            {enabled && <Button variant="outline" size="sm" disabled={busy} aria-expanded={editing} onClick={toggleEditing}>{editing ? t('Cancel editing') : t('Edit')}</Button>}
            {item.source !== 'saved' && <Button variant="outline" size="sm" disabled={busy} onClick={() => onShare(itemShareTarget(item))}>{t('Share')}</Button>}
            <Button variant="destructive" size="sm" disabled={busy} onClick={() => setRemoveOpen(true)}>{removeLabel}</Button>
          </>}
        </div>
        {editing && <div className="grid gap-3 rounded-md border p-4">
          <Label htmlFor="library-edit-title">{t('Title')}</Label>
          <Input id="library-edit-title" value={title} onChange={(event) => setTitle(event.target.value)} maxLength={255} disabled={busy} />
          {item.body !== null && <><Label htmlFor="library-edit-body">{t('Note')}</Label><Textarea id="library-edit-body" value={body} onChange={(event) => setBody(event.target.value)} rows={8} maxLength={100000} disabled={busy} /></>}
          <Button disabled={busy || (item.body !== null && !body.trim())} onClick={() => void edit()}>{busy ? t('Saving…') : t('Save changes')}</Button>
        </div>}
        {item.owned && <section className="grid gap-3 rounded-md border p-4" aria-label={t('Item collections')}>
          <h2 className="text-sm font-medium">{t('Collections')}</h2>
          {ownCollections.filter((entry) => item.collection_ulids.includes(entry.ulid)).map((entry) => <div key={entry.ulid} className="flex items-center justify-between gap-3 text-sm">
            <span className="min-w-0 break-words">{entry.name}{entry.member_ids.length > 0 ? ` · ${t('Shared')}` : ''}</span>
            <Button variant="ghost" size="sm" disabled={busy} aria-label={t('Remove from :name', { name: entry.name })} onClick={() => void membership(entry.ulid, true)}>{t('Remove from collection')}</Button>
          </div>)}
          {enabled && <>
            <Label htmlFor="library-add-collection">{t('Add to a collection')}</Label>
            <div className="flex flex-wrap gap-2">
              <select id="library-add-collection" value={collection} onChange={(event) => setCollection(event.target.value)} disabled={busy} className="h-10 min-w-0 flex-1 rounded-md border border-input bg-background px-3">
                <option value="">{t('Choose a collection')}</option>
                {ownCollections.filter((entry) => !item.collection_ulids.includes(entry.ulid)).map((entry) => <option key={entry.ulid} value={entry.ulid}>{entry.name}{entry.member_ids.length > 0 ? ` ${t('(shared)')}` : ''}</option>)}
              </select>
              <Button variant="outline" disabled={busy || !collection} onClick={() => void membership(collection, false)}>{t('Add')}</Button>
            </div>
            {item.source !== 'saved' && ownCollections.some((entry) => entry.ulid === collection && entry.member_ids.length > 0) && <p className="text-sm text-muted-foreground">{t('Adding this item shares it with this collection\'s recipients. They can save their own copy.')}</p>}
          </>}
        </section>}
      </div>
    </div>
    <AlertDialog open={removeOpen} onOpenChange={(open) => { if (!busy) setRemoveOpen(open); }}>
      <AlertDialogContent>
        <AlertDialogHeader><AlertDialogTitle>{t('Remove this item from :yours?', { yours: library.yours })}</AlertDialogTitle><AlertDialogDescription>{t('This removes it from all your collections. Other people keep their saved items. Deleted uploads may remain in admin retention.')}</AlertDialogDescription></AlertDialogHeader>
        <AlertDialogFooter><AlertDialogCancel disabled={busy}>{t('Cancel')}</AlertDialogCancel><AlertDialogAction disabled={busy} onClick={() => void remove()}>{removeLabel}</AlertDialogAction></AlertDialogFooter>
      </AlertDialogContent>
    </AlertDialog>
  </article>;
}

interface LibraryItemPreviewProps {
  item: LibraryItem;
  /** Load now with high priority, for tiles likely on screen at first. */
  priority?: boolean;
}

export function LibraryItemPreview({ item, priority = false }: LibraryItemPreviewProps) {
  if (!item.available) return <span className="text-sm text-muted-foreground">{t('Unavailable')}</span>;
  const image = item.media?.thumbnail_url || (item.media?.type === 'photo' ? item.media.url : null);
  const fallback = item.media?.thumbnail_url ? item.media.thumbnail_url_fallback : item.media?.url_fallback;
  const loading = tileImageProps(priority);
  if (image && item.media?.display_crop) return <CroppedImage src={image} fallbackSrc={fallback} alt="" crop={item.media.display_crop} fit="cover" {...loading} className="h-full w-full" />;
  if (image) return <ProtectedImage src={image} fallbackSrc={fallback} alt="" {...loading} className="h-full w-full object-cover" />;
  if (item.body !== null) return <span className="line-clamp-6 whitespace-pre-wrap break-words p-4 text-left text-sm text-muted-foreground">{item.body}</span>;
  return <span className="text-sm text-muted-foreground">{item.media?.type === 'video' ? t('Video') : t('Media')}</span>;
}
