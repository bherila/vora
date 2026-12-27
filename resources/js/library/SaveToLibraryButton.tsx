import { useId, useRef, useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import { t } from '@/lib/i18n';
import { libraryItemHref } from '@/library/links';
import { OrganizeSavedDialog } from '@/library/OrganizeSavedDialog';
import { libraryError, type LibraryItem } from '@/library/types';

interface SaveToLibraryButtonProps {
  mediaUlid?: string;
  itemUlid?: string;
  savedUlid?: string | null;
  onSaved?: () => void;
}

export function SaveToLibraryButton({ mediaUlid, itemUlid, savedUlid = null, onSaved }: SaveToLibraryButtonProps) {
  const library = libraryTerms();
  const descriptionId = useId();
  const saving = useRef(false);
  const [open, setOpen] = useState(false);
  const [saved, setSaved] = useState(savedUlid);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const save = async (): Promise<void> => {
    if (saving.current || saved) return;
    saving.current = true;
    setBusy(true);
    setError('');
    try {
      const response = await fetchWrapper.post('/api/library/save', {
        ...(mediaUlid ? { media_ulid: mediaUlid } : { item_ulid: itemUlid }),
        collection_ulid: null,
      }) as { data: LibraryItem };
      setSaved(response.data.ulid);
      toast.success(t('Saved privately. You’ll keep access here.'));
      onSaved?.();
    } catch (error) {
      setError(libraryError(error));
    } finally {
      saving.current = false;
      setBusy(false);
    }
  };

  return <div className="grid gap-1">
    <div className="flex flex-wrap items-center gap-2">
      {saved ? <>
        <a href={libraryItemHref(saved)} className="text-sm underline underline-offset-4">{t('Open in :name', { name: library.name })}</a>
        <Button type="button" size="sm" variant="outline" onClick={() => setOpen(true)}>{t('Organize')}</Button>
      </> : <Button type="button" size="sm" disabled={busy} aria-describedby={descriptionId} onClick={() => void save()}>{busy ? t('Saving…') : t('Save to :name', { name: library.name })}</Button>}
    </div>
    <p id={descriptionId} className="sr-only">{t('Keep private access here even if the uploader removes the item or stops sharing it. This does not download it to your device.')}</p>
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    <OrganizeSavedDialog itemUlid={saved} open={open} onOpenChange={setOpen} />
  </div>;
}
