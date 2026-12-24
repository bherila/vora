import { type FormEvent, useEffect, useState } from 'react';
import { toast } from 'sonner';

import { UserPicker } from '@/community/UserPicker';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { fetchWrapper } from '@/fetchWrapper';
import { libraryTerms, moduleEnabled } from '@/instance';
import { t, tc } from '@/lib/i18n';
import { libraryItemHref } from '@/library/links';
import { type LibraryCollection, libraryError, type LibraryItem, type LibraryPersona } from '@/library/types';

export interface ShareTarget {
  kind: 'items' | 'collections';
  ulid: string;
  title: string;
  member_ids: number[];
}

interface ShareDialogProps {
  target: ShareTarget;
  onClose: () => void;
  onChanged: () => void;
}

export function LibraryShareDialog({ target, onClose, onChanged }: ShareDialogProps) {
  const [ids, setIds] = useState(target.member_ids);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const link = `${window.location.origin}${target.kind === 'items' ? libraryItemHref(target.ulid) : `/library?collection=${encodeURIComponent(target.ulid)}`}`;

  const save = async (recipients: number[]): Promise<void> => {
    setBusy(true);
    setError('');
    try {
      await fetchWrapper.put(`/api/library/${target.kind}/${target.ulid}/sharing`, { user_ids: recipients });
      toast.success(recipients.length === 0 ? t('Direct sharing removed.') : t('Sharing updated.'));
      onChanged();
      onClose();
    } catch (error) {
      setError(libraryError(error));
    } finally {
      setBusy(false);
    }
  };

  const copyLink = async (): Promise<void> => {
    try {
      await navigator.clipboard.writeText(link);
      toast.success(t('Link copied. Only people with access can open it.'));
    } catch {
      setError(t('Could not copy the link. Select and copy it from the field below.'));
    }
  };

  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose(); }}>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{t('Share :title', { title: target.title })}</DialogTitle>
        <DialogDescription>
          {t('Selected people can view and save this content. Saved items remain in their Libraries if you stop sharing or delete your account.')}
        </DialogDescription>
      </DialogHeader>
      {target.kind === 'collections' && <p className="text-sm text-muted-foreground">{t('Sharing includes all current and future items you upload or write, including notes. Items saved from someone else remain private to you.')}</p>}
      {target.kind === 'items' && <p className="text-sm text-muted-foreground">{t('These are direct recipients. People with access through a shared collection can also view this item.')}</p>}
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      {moduleEnabled('galleries') ? <UserPicker selectedIds={ids} onChange={setIds} disabled={busy} /> : moduleEnabled('events') ? <LibraryAttendeePicker selectedIds={ids} onChange={setIds} disabled={busy} /> : <p className="text-sm text-muted-foreground">{t('Recipient selection is unavailable. You can still remove direct sharing.')}</p>}
      <Label htmlFor="library-share-link">{t('Link for recipients')}</Label>
      <Input id="library-share-link" value={link} readOnly />
      <Button variant="outline" onClick={() => void copyLink()}>{t('Copy link')}</Button>
      <DialogFooter>
        <Button variant="outline" disabled={busy} onClick={() => void save([])}>{t('Stop direct sharing')}</Button>
        <Button disabled={busy || !moduleEnabled('galleries') && !moduleEnabled('events')} onClick={() => void save(ids)}>{busy ? t('Saving…') : t('Save sharing')}</Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>;
}

interface LibraryAttendeePickerProps {
  selectedIds: number[];
  onChange: (ids: number[]) => void;
  disabled: boolean;
}

function LibraryAttendeePicker({ selectedIds, onChange, disabled }: LibraryAttendeePickerProps) {
  const [attendees, setAttendees] = useState<{ id: number; display_name: string }[] | null>(null);
  const [query, setQuery] = useState('');
  const [error, setError] = useState('');
  // People you already share with keep access, even when you no longer share an Event with them.
  const unlisted = attendees === null ? 0 : selectedIds.filter((id) => !attendees.some((attendee) => attendee.id === id)).length;
  useEffect(() => {
    let active = true;
    Promise.all([
      fetchWrapper.get('/api/events/attendees') as Promise<{ data: { id: number; display_name: string }[] }>,
      fetchWrapper.get('/api/events/settings') as Promise<{ data: { viewer_id: number } }>,
    ]).then(([response, settings]) => {
      if (active) setAttendees(response.data.filter((attendee) => attendee.id !== settings.data.viewer_id));
    }).catch((error: unknown) => { if (active) setError(libraryError(error)); });
    return () => { active = false; };
  }, []);
  return <fieldset className="grid gap-2 rounded border p-3" disabled={disabled}>
    <legend className="text-sm font-medium">{t('Specific attendees')}</legend>
    <Label htmlFor="library-attendee-search">{t('Search attendees')}</Label><Input id="library-attendee-search" value={query} onChange={(event) => setQuery(event.target.value)} />
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    {unlisted > 0 && <p className="text-sm text-muted-foreground">{tc('1 person you already share with is not listed here. They keep access. Stop direct sharing to remove everyone.|:count people you already share with are not listed here. They keep access. Stop direct sharing to remove everyone.', unlisted)}</p>}
    <div className="grid max-h-48 gap-2 overflow-auto">
      {(attendees ?? []).filter((attendee) => attendee.display_name.toLowerCase().includes(query.trim().toLowerCase())).map((attendee) => <label key={attendee.id} className="flex items-center gap-2 text-sm"><input type="checkbox" checked={selectedIds.includes(attendee.id)} onChange={(event) => onChange(event.target.checked ? [...selectedIds, attendee.id] : selectedIds.filter((id) => id !== attendee.id))} />{attendee.display_name}</label>)}
    </div>
  </fieldset>;
}

interface CollectionDialogProps {
  collection: LibraryCollection | null;
  personasEnabled?: boolean;
  onClose: () => void;
  onChanged: () => void;
}

export function LibraryCollectionDialog({ collection, personasEnabled = true, onClose, onChanged }: CollectionDialogProps) {
  const [name, setName] = useState(collection?.name ?? '');
  const [description, setDescription] = useState(collection?.description ?? '');
  const [personaUlid, setPersonaUlid] = useState(collection?.related_persona?.ulid ?? '');
  const [personaChanged, setPersonaChanged] = useState(false);
  const [query, setQuery] = useState('');
  const [personas, setPersonas] = useState<LibraryPersona[]>(collection?.related_persona ? [collection.related_persona] : []);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  useEffect(() => {
    if (!personasEnabled) return;
    let active = true;
    const timer = window.setTimeout(() => {
      fetchWrapper.get(`/api/library/personas?q=${encodeURIComponent(query)}`).then((response) => {
        if (!active) return;
        const options = (response as { data: LibraryPersona[] }).data;
        setPersonas((current) => {
          const selected = current.find((entry) => entry.ulid === personaUlid);
          return selected && !options.some((entry) => entry.ulid === selected.ulid) ? [selected, ...options] : options;
        });
      }).catch(() => { if (active) setError(t('Could not load personas. You can create a collection without a persona link.')); });
    }, 250);
    return () => { active = false; window.clearTimeout(timer); };
  }, [query, personaUlid, personasEnabled]);

  const save = async (event: FormEvent): Promise<void> => {
    event.preventDefault();
    setBusy(true);
    setError('');
    const payload = {
      name: name.trim(), description: description.trim() || null,
      ...(personasEnabled && (!collection || personaChanged) ? { related_persona_ulid: personaUlid || null } : {}),
    };
    try {
      if (collection) await fetchWrapper.patch(`/api/library/collections/${collection.ulid}`, payload);
      else await fetchWrapper.post('/api/library/collections', payload);
      toast.success(collection ? t('Collection updated.') : t('Private collection created.'));
      onChanged();
      onClose();
    } catch (error) {
      setError(libraryError(error));
    } finally {
      setBusy(false);
    }
  };

  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose(); }}>
    <DialogContent>
      <DialogHeader>
        <DialogTitle>{collection ? t('Edit collection') : t('New private collection')}</DialogTitle>
        <DialogDescription>{personasEnabled ? t('A related persona is a label for organizing your content. It grants no access and sends no notification.') : t('Organize uploads, saved media, and notes in a private collection. You choose whether to share your uploads and notes.')}</DialogDescription>
      </DialogHeader>
      <form onSubmit={(event) => void save(event)} className="grid gap-3">
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
        <Label htmlFor="collection-name">{t('Collection name')}</Label>
        <Input id="collection-name" value={name} onChange={(event) => setName(event.target.value)} required maxLength={255} disabled={busy} />
        <Label htmlFor="collection-description">{t('Description (optional)')}</Label>
        <Textarea id="collection-description" value={description} onChange={(event) => setDescription(event.target.value)} maxLength={2000} disabled={busy} />
        {personasEnabled && <><Label htmlFor="persona-search">{t('Search existing personas')}</Label>
        <Input id="persona-search" value={query} onChange={(event) => setQuery(event.target.value)} placeholder={t('Search public personas or paste a persona link')} disabled={busy} />
        <Label htmlFor="related-persona">{t('Related persona (optional)')}</Label>
        <select id="related-persona" value={personaUlid} onChange={(event) => { setPersonaChanged(true); setPersonaUlid(event.target.value); }} disabled={busy} className="h-10 rounded-md border border-input bg-background px-3">
          <option value="">{collection?.related_persona_unavailable && !personaChanged ? t('Keep unavailable persona link') : t('No related persona')}</option>
          {personas.map((persona) => <option key={persona.ulid} value={persona.ulid}>{persona.display_name}</option>)}
        </select>
        {collection?.related_persona_unavailable && <Button type="button" variant="outline" disabled={busy} onClick={() => { setPersonaUlid(''); setPersonaChanged(true); }}>{t('Clear unavailable persona link')}</Button>}</>}
        <DialogFooter>
          <Button type="button" variant="outline" disabled={busy} onClick={onClose}>{t('Cancel')}</Button>
          <Button type="submit" disabled={busy}>{busy ? t('Saving…') : collection ? t('Save collection') : t('Create collection')}</Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>;
}

interface NoteDialogProps {
  collections: LibraryCollection[];
  selectedCollection: string;
  onClose: () => void;
  onChanged: () => void;
}

export function LibraryNoteDialog({ collections, selectedCollection, onClose, onChanged }: NoteDialogProps) {
  const library = libraryTerms();
  const [title, setTitle] = useState('');
  const [body, setBody] = useState('');
  const [collection, setCollection] = useState(selectedCollection);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const save = async (event: FormEvent): Promise<void> => {
    event.preventDefault();
    setBusy(true);
    setError('');
    try {
      await fetchWrapper.post('/api/library/notes', { title: title.trim() || null, body, collection_ulid: collection || null });
      toast.success(t('Note added to :yours.', { yours: library.yours }));
      onChanged();
      onClose();
    } catch (error) {
      setError(libraryError(error));
    } finally {
      setBusy(false);
    }
  };

  return <Dialog open onOpenChange={(open) => { if (!open && !busy) onClose(); }}>
    <DialogContent>
      <DialogHeader><DialogTitle>{t('Add a note')}</DialogTitle><DialogDescription>{t('Keep text received elsewhere, or write your own note. Adding it to a collection is optional.')}</DialogDescription></DialogHeader>
      <form onSubmit={(event) => void save(event)} className="grid gap-3">
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
        <Label htmlFor="note-title">{t('Title (optional)')}</Label>
        <Input id="note-title" value={title} onChange={(event) => setTitle(event.target.value)} maxLength={255} disabled={busy} />
        <Label htmlFor="note-body">{t('Note')}</Label>
        <Textarea id="note-body" value={body} onChange={(event) => setBody(event.target.value)} required maxLength={100000} rows={8} disabled={busy} />
        <Label htmlFor="note-collection">{t('Collection (optional)')}</Label>
        <select id="note-collection" value={collection} onChange={(event) => setCollection(event.target.value)} disabled={busy} className="h-10 rounded-md border border-input bg-background px-3">
          <option value="">{t('Just add to :name', { name: library.name })}</option>
          {collections.filter((entry) => entry.owned).map((entry) => <option key={entry.ulid} value={entry.ulid}>{entry.name}{entry.member_ids.length > 0 ? ` ${t('(shared)')}` : ''}</option>)}
        </select>
        {collections.some((entry) => entry.ulid === collection && entry.member_ids.length > 0) && <p className="text-sm text-muted-foreground">{t('This note will be visible to this collection\'s recipients, who can save their own copy.')}</p>}
        <DialogFooter><Button type="button" variant="outline" disabled={busy} onClick={onClose}>{t('Cancel')}</Button><Button disabled={busy} type="submit">{busy ? t('Saving…') : t('Add note')}</Button></DialogFooter>
      </form>
    </DialogContent>
  </Dialog>;
}

export function itemShareTarget(item: LibraryItem): ShareTarget {
  return { kind: 'items', ulid: item.ulid, title: item.title || 'item', member_ids: item.member_ids };
}
