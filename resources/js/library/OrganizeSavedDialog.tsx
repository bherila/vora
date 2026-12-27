import { useEffect, useId, useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import { t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { type LibraryCollection, libraryError } from '@/library/types';

interface OrganizeSavedDialogProps {
  /** The saved Library item; the dialog is closed while this is null. */
  itemUlid: string | null;
  open: boolean;
  onOpenChange: (open: boolean) => void;
}

/** Add an item already saved privately to one of your collections. Optional. */
export function OrganizeSavedDialog({ itemUlid, open, onOpenChange }: OrganizeSavedDialogProps) {
  const library = libraryTerms();
  const fieldId = useId();
  const [collections, setCollections] = useState<LibraryCollection[]>([]);
  const [collection, setCollection] = useState('');
  const [busy, setBusy] = useState(false);
  const [loading, setLoading] = useState(false);
  const [error, setError] = useState('');

  const loadCollections = async (): Promise<void> => {
    setLoading(true);
    setError('');
    try {
      const response = await fetchWrapper.get('/api/library/collections') as { data: LibraryCollection[] };
      setCollections(response.data.filter((entry) => entry.owned));
    } catch (error) {
      setError(libraryError(error));
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    if (open) void loadCollections();
  }, [open]);

  const organize = async (): Promise<void> => {
    if (busy || !itemUlid || !collection) return;
    setBusy(true);
    setError('');
    try {
      await fetchWrapper.post(`/api/library/items/${encodeURIComponent(itemUlid)}/collections`, { collection_ulid: collection });
      onOpenChange(false);
      toast.success(t('Added to collection. Your saved item stays private.'));
    } catch (error) {
      setError(libraryError(error));
    } finally {
      setBusy(false);
    }
  };

  return <Dialog open={open && itemUlid !== null} onOpenChange={(value) => { if (!busy) onOpenChange(value); }}>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{t('Organize your saved item')}</DialogTitle>
        <DialogDescription>{t('Already saved privately. Adding it to a collection is optional.')}</DialogDescription>
      </DialogHeader>
      {error && <div role="alert" className="grid gap-2 text-sm text-destructive"><p>{error}</p>{collections.length === 0 && <Button variant="outline" disabled={loading} onClick={() => void loadCollections()}>{t('Retry loading collections')}</Button>}</div>}
      {loading ? <p role="status">{t('Loading collections…')}</p> : collections.length > 0 ? <>
        <Label htmlFor={`${fieldId}-collection`}>{t('Collection')}</Label>
        <select id={`${fieldId}-collection`} className="h-10 rounded-md border border-input bg-background px-3" value={collection} onChange={(event) => setCollection(event.target.value)} disabled={busy}>
          <option value="">{t('Choose a collection')}</option>
          {collections.map((entry) => <option key={entry.ulid} value={entry.ulid}>{entry.name}{entry.member_ids.length > 0 ? ` ${t('(shared)')}` : ''}</option>)}
        </select>
      </> : !error && <p className="text-sm">{tx('You don’t have any collections yet. <a>Create one in :yours</a> whenever you like.', { a: (text) => <a className="underline" href="/library">{text}</a>, yours: library.yours })}</p>}
      <p className="text-sm text-muted-foreground">{t('Items saved from someone else stay private to you, including in shared collections. You keep access if the uploader removes the item, deletes their account, or stops sharing it.')}</p>
      <DialogFooter>
        <Button variant="outline" disabled={busy} onClick={() => onOpenChange(false)}>{t('Done')}</Button>
        {collections.length > 0 && <Button disabled={busy || loading || !collection} onClick={() => void organize()}>{busy ? t('Adding…') : t('Add to collection')}</Button>}
      </DialogFooter>
    </DialogContent>
  </Dialog>;
}
