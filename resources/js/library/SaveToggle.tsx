import { Bookmark } from 'lucide-react';
import { type ReactNode, useRef, useState } from 'react';
import { toast } from 'sonner';

import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms } from '@/instance';
import { t, tc } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { OrganizeSavedDialog } from '@/library/OrganizeSavedDialog';
import { type LibraryItem } from '@/library/types';

/** A Save's state, its toggle and its dialogs, for a page that shows the button in more than one place. */
export interface SaveToggleState {
  /** What the button shows; differs from the server's state only while a request is in flight. */
  shown: boolean;
  busy: boolean;
  toggle: () => void;
  /** Organize and remove confirmations: render once, wherever the buttons are. */
  dialogs: ReactNode;
}

/**
 * Save to the Library, or remove it again. Optimistic: the bookmark flips at
 * once and returns to the last confirmed state if the request fails. Removing
 * an item that is in a collection asks first, since it leaves the collection too.
 */
export function useSaveToggle(mediaUlid: string, savedUlid: string | null): SaveToggleState {
  const library = libraryTerms();
  const pending = useRef(false);
  const [saved, setSaved] = useState(savedUlid);
  // What the button shows; differs from `saved` only while a request is in flight.
  const [shown, setShown] = useState(savedUlid !== null);
  const [busy, setBusy] = useState(false);
  const [organizing, setOrganizing] = useState(false);
  const [confirm, setConfirm] = useState<{ item: string; collections: number } | null>(null);

  const save = async (): Promise<void> => {
    setShown(true);
    try {
      const response = await fetchWrapper.post('/api/library/save', { media_ulid: mediaUlid, collection_ulid: null }) as { data: LibraryItem };
      setSaved(response.data.ulid);
      toast.success(t('Saved privately to :yours.', { yours: library.yours }), { action: { label: t('Organize…'), onClick: () => setOrganizing(true) } });
    } catch {
      setShown(false);
      toast.error(t('Couldn’t save it to :yours. Try again.', { yours: library.yours }));
    }
  };

  const unsave = async (item: string): Promise<void> => {
    setShown(false);
    try {
      await fetchWrapper.delete(`/api/library/items/${encodeURIComponent(item)}`);
      setSaved(null);
    } catch {
      setShown(true);
      toast.error(t('Couldn’t remove it from :yours. Try again.', { yours: library.yours }));
    }
  };

  const run = async (work: () => Promise<void>): Promise<void> => {
    pending.current = true;
    setBusy(true);
    try { await work(); } finally {
      pending.current = false;
      setBusy(false);
    }
  };

  const toggle = (): void => {
    if (pending.current) return;
    const item = saved;
    if (item === null) { void run(save); return; }
    void run(async () => {
      // Collections are the owner's own organization: removing would undo it, so ask.
      let collections = 0;
      try {
        const response = await fetchWrapper.get(`/api/library/items/${encodeURIComponent(item)}`) as { data: Pick<LibraryItem, 'collection_ulids'> };
        collections = response.data.collection_ulids.length;
      } catch {
        toast.error(t('Couldn’t check collections. Try again before removing this item.'));
        return;
      }
      if (collections > 0) setConfirm({ item, collections });
      else await unsave(item);
    });
  };

  const dialogs = <>
    <OrganizeSavedDialog itemUlid={saved} open={organizing} onOpenChange={setOrganizing} />
    <Dialog open={confirm !== null} onOpenChange={(open) => { if (!open) setConfirm(null); }}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('Remove from :yours?', { yours: library.yours })}</DialogTitle>
          <DialogDescription>
            {tc('It’s in a collection, and removing it takes it out of that collection too.|It’s in :count collections, and removing it takes it out of them too.', confirm?.collections ?? 0)}
          </DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button variant="outline" onClick={() => setConfirm(null)}>{t('Keep it')}</Button>
          <Button variant="destructive" onClick={() => {
            const item = confirm?.item;
            setConfirm(null);
            if (item) void run(() => unsave(item));
          }}>{t('Remove')}</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  </>;

  return { shown, busy, toggle, dialogs };
}

interface SaveToggleProps {
  mediaUlid: string;
  /** The viewer's saved Library item for this media, if any. */
  savedUlid: string | null;
  /** Show the word as well as the bookmark; the button keeps its name either way. */
  labelled?: boolean;
  /** State owned by the page, so every copy of the button agrees; the page then renders its dialogs. */
  state?: SaveToggleState;
}

export function SaveToggle({ mediaUlid, savedUlid, labelled = true, state }: SaveToggleProps) {
  const own = useSaveToggle(mediaUlid, savedUlid);
  const { shown, busy, toggle } = state ?? own;
  return <>
    <Button
      type="button"
      variant="outline"
      size={labelled ? 'sm' : 'icon-sm'}
      aria-pressed={shown}
      aria-busy={busy || undefined}
      className={cn(shown && 'border-foreground/40')}
      onClick={toggle}
    >
      <Bookmark aria-hidden="true" className={cn('h-4 w-4', shown && 'fill-current')} />
      <span className={labelled ? undefined : 'sr-only'}>{shown ? t('Saved') : t('Save')}</span>
    </Button>
    {!state && own.dialogs}
  </>;
}
