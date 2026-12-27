import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/components/ui/alert-dialog';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { libraryTerms, moduleEnabled } from '@/instance';
import { t, tc } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { LibraryBulkActions } from '@/library/LibraryBulkActions';
import { LibraryCollectionDialog, LibraryNoteDialog, LibraryShareDialog, type ShareTarget } from '@/library/LibraryDialogs';
import { LibraryItemPreview } from '@/library/LibraryItemView';
import { libraryItemHref } from '@/library/links';
import { ProfileMediaView } from '@/library/ProfileMediaView';
import { StorageQuotaSummary, StorageQuotaWarning } from '@/library/StorageQuotaSummary';
import { type AccountStorageUsage, EMPTY_STORAGE_USAGE, type LibraryCollection, libraryError, type LibraryItem } from '@/library/types';
import { BulkTransferActions } from '@/media/BulkTransferActions';
import { formatBytes, type PagedResponse } from '@/media/types';

/** Columns at the item grid's widest breakpoint (xl:grid-cols-3): its first row loads first. */
const LIBRARY_GRID_FIRST_ROW = 3;

interface LibraryBootstrap {
  library?: { enabled: boolean; storage_usage: AccountStorageUsage; characters?: { id: number; display_name: string }[] };
}

const SECTIONS = [
  { key: 'all', label: t('All my items') },
  { key: 'uploaded', label: t('Uploaded') },
  { key: 'saved', label: t('Saved') },
  { key: 'notes', label: t('Notes') },
  { key: 'shared', label: t('Shared with me') },
  // Profile and persona uploads: a different store, listed by its own API.
  { key: 'media', label: t('Profile media') },
];

export function LibraryPage() {
  const [initial] = useState(() => readInitialData<LibraryBootstrap>().library);
  const enabled = initial?.enabled ?? false;
  const library = libraryTerms();
  const homeName = library.name;
  const personasEnabled = moduleEnabled('personas');
  const sections = SECTIONS.filter((entry) => entry.key !== 'media' || moduleEnabled('galleries'));
  const [usage, setUsage] = useState(initial?.storage_usage ?? EMPTY_STORAGE_USAGE);
  const [collections, setCollections] = useState<LibraryCollection[]>([]);
  const [items, setItems] = useState<LibraryItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [query, setQuery] = useState('');
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(false);
  const [selectedItems, setSelectedItems] = useState<string[]>([]);
  const [revision, setRevision] = useState(0);
  const [collectionEditor, setCollectionEditor] = useState<LibraryCollection | null>();
  const [noteOpen, setNoteOpen] = useState(false);
  const [shareTarget, setShareTarget] = useState<ShareTarget | null>(null);
  const [removeCollection, setRemoveCollection] = useState<LibraryCollection | null>(null);
  const [removingCollection, setRemovingCollection] = useState(false);
  const params = new URLSearchParams(window.location.search);
  const section = sections.some((entry) => entry.key === params.get('section')) ? params.get('section') ?? 'all' : 'all';
  const collectionUlid = params.get('collection') ?? '';
  const showProfileMedia = section === 'media' && !collectionUlid;
  const selectedCollection = collections.find((entry) => entry.ulid === collectionUlid);
  // Item pages link back to this section or collection.
  const returnPath = `/library${window.location.search}`;
  const canAddHere = enabled && (!collectionUlid || selectedCollection?.owned) && section !== 'shared';
  // The upload page opens on this collection, or on the Library outside any collection.
  const uploadParams = new URLSearchParams(collectionUlid ? { collection: collectionUlid } : { to: 'library' });
  if (returnPath !== '/library') uploadParams.set('from', returnPath);
  const uploadUrl = `/upload?${uploadParams}`;
  const refresh = (): void => setRevision((value) => value + 1);
  const selectableItems = items.filter((item) => item.owned || item.available);
  const selected = items.filter((item) => selectedItems.includes(item.ulid));
  const allSelectedOwned = selected.every((item) => item.owned);
  const selectedFiles = selected.filter((item) => item.downloadable);

  useEffect(() => { setSelectedItems([]); }, [section, collectionUlid, query, page, revision]);

  useEffect(() => {
    let active = true;
    Promise.all([
      fetchWrapper.get('/api/library/collections') as Promise<{ data: LibraryCollection[] }>,
      fetchWrapper.get('/api/account/storage') as Promise<{ data: AccountStorageUsage }>,
    ]).then(([collectionResponse, usageResponse]) => {
      if (!active) return;
      setCollections(collectionResponse.data);
      setUsage(usageResponse.data);
    }).catch((error: unknown) => { if (active) setError(libraryError(error)); });
    return () => { active = false; };
  }, [revision]);

  useEffect(() => {
    if (showProfileMedia) return;
    let active = true;
    setLoading(true);
    setError('');
    const timer = window.setTimeout(() => {
      const search = new URLSearchParams({ section: collectionUlid ? 'all' : section, page: String(page), q: query });
      if (collectionUlid) search.set('collection_ulid', collectionUlid);
      fetchWrapper.get(`/api/library/items?${search.toString()}`).then((response) => {
        if (!active) return;
        const data = response as PagedResponse<LibraryItem>;
        setItems(data.data);
        setHasMore(data.meta?.has_more ?? false);
      }).catch((error: unknown) => { if (active) { setItems([]); setError(libraryError(error)); } })
        .finally(() => { if (active) setLoading(false); });
    }, query ? 250 : 0);
    return () => { active = false; window.clearTimeout(timer); };
  }, [section, collectionUlid, query, page, revision, showProfileMedia]);

  const deleteCollection = async (): Promise<void> => {
    if (!removeCollection) return;
    setRemovingCollection(true);
    try {
      await fetchWrapper.delete(`/api/library/collections/${removeCollection.ulid}`);
      const url = new URL(window.location.href);
      url.searchParams.delete('collection');
      window.history.replaceState({}, '', url);
      setRemoveCollection(null);
      refresh();
      toast.success(t('Collection removed. Its items remain in :yours.', { yours: library.yours }));
    } catch (error) {
      toast.error(libraryError(error));
    } finally {
      setRemovingCollection(false);
    }
  };

  return <main className={`${BROWSING_PAGE_WIDTH} space-y-5 px-4 py-6`}>
    <header className="flex flex-wrap items-start justify-between gap-4">
      <div><h1 className="text-2xl font-semibold">{homeName}</h1><p className="mt-1 max-w-2xl text-sm text-muted-foreground">{t('A private place for notes, photos, and videos you upload or save.')}{' '}{personasEnabled ? t('Organize them around existing personas and choose who you share with.') : t('Organize your collections and choose who you share with.')}</p></div>
      {enabled && <Button onClick={() => setCollectionEditor(null)}>{t('New collection')}</Button>}
    </header>
    {!enabled && <Alert><AlertDescription>{t('Storage for :yours is enabled selectively by an administrator. You can still view shared content and manage items already in :yours.', { yours: library.yours })}</AlertDescription></Alert>}
    <StorageQuotaWarning usage={usage} />
    <div className="grid gap-6 md:grid-cols-[220px_minmax(0,1fr)]">
      <aside className="space-y-5">
        <nav aria-label={t(':home_name sections', { home_name: homeName })} className="flex flex-wrap gap-1 md:flex-col">
          {sections.map((entry) => <a key={entry.key} href={`/library?section=${entry.key}`} aria-current={!collectionUlid && section === entry.key ? 'page' : undefined} className={`rounded-md px-3 py-2 text-sm ${!collectionUlid && section === entry.key ? 'bg-muted font-medium' : 'hover:bg-muted'}`}>{entry.label}</a>)}
        </nav>
        <nav aria-label={t('Collections')} className="space-y-1">
          <h2 className="px-3 text-sm font-medium">{t('Collections')}</h2>
          {collections.map((entry) => <a key={entry.ulid} href={`/library?collection=${encodeURIComponent(entry.ulid)}`} aria-current={collectionUlid === entry.ulid ? 'page' : undefined} className={`block break-words rounded-md px-3 py-2 text-sm ${collectionUlid === entry.ulid ? 'bg-muted font-medium' : 'hover:bg-muted'}`}>{entry.name}<span className="block text-xs font-normal text-muted-foreground">{entry.owned ? entry.member_ids.length > 0 ? t('Shared collection') : t('Private collection') : t('Shared with you')}</span></a>)}
          {collections.length === 0 && <p className="px-3 text-sm text-muted-foreground">{t('No collections yet.')}</p>}
        </nav>
      </aside>
      {showProfileMedia ? <ProfileMediaView characters={personasEnabled ? initial?.characters ?? [] : []} /> : <section className="min-w-0 space-y-4" aria-label={t(':home_name items', { home_name: homeName })}>
        <div className="flex flex-wrap items-center justify-between gap-3">
          <h2 className="text-lg font-semibold">{selectedCollection?.name ?? sections.find((entry) => entry.key === section)?.label}</h2>
          <div className="flex flex-wrap gap-2">
            {canAddHere && <><Button asChild><a href={uploadUrl}>{t('Upload media')}</a></Button><Button variant="outline" onClick={() => setNoteOpen(true)}>{t('Add note')}</Button></>}
            {selectedCollection?.owned && <>
              {enabled && <Button variant="outline" onClick={() => setCollectionEditor(selectedCollection)}>{t('Edit collection')}</Button>}
              <Button variant="outline" onClick={() => setShareTarget({ kind: 'collections', ulid: selectedCollection.ulid, title: selectedCollection.name, member_ids: selectedCollection.member_ids })}>{t('Share collection')}</Button>
              <Button variant="ghost" onClick={() => setRemoveCollection(selectedCollection)}>{t('Remove collection')}</Button>
            </>}
          </div>
        </div>
        {selectedCollection?.description && <p className="whitespace-pre-wrap break-words text-sm text-muted-foreground">{selectedCollection.description}</p>}
        {personasEnabled && selectedCollection?.related_persona && <p className="text-sm">{tx('Related to :value', { value: <a className="underline underline-offset-4" href={selectedCollection.related_persona.href}>{selectedCollection.related_persona.display_name}</a> })}</p>}
        {personasEnabled && selectedCollection?.related_persona_unavailable && <p className="text-sm text-muted-foreground">{t('The related persona is unavailable. Your collection and files remain accessible.')}</p>}
        {selectedCollection?.owned && selectedCollection.member_ids.length > 0 && <p className="text-sm text-muted-foreground">{t('This collection is shared. Current and future items you upload or write, including notes, are visible to its recipients and can be saved by them. Items saved from someone else stay private to you.')}</p>}
        <Label htmlFor="library-search" className="sr-only">{t('Search :home_name items', { home_name: homeName })}</Label>
        <Input id="library-search" placeholder={t('Search titles and notes')} value={query} onChange={(event) => { setQuery(event.target.value); setPage(1); }} />
        {error && <Alert variant="destructive"><AlertDescription>{error}</AlertDescription></Alert>}
        {!loading && selectableItems.length > 0 && <Label className="flex items-center gap-2 text-sm"><Checkbox checked={selectedItems.length === selectableItems.length} indeterminate={selectedItems.length > 0 && selectedItems.length < selectableItems.length} onCheckedChange={(checked) => setSelectedItems(checked ? selectableItems.map((item) => item.ulid) : [])} />{t('Select all on this page')}</Label>}
        {!loading && selectedItems.length > 0 && <>
          {allSelectedOwned && <LibraryBulkActions itemUlids={selectedItems} collections={collections} currentCollection={selectedCollection} enabled={enabled} onChanged={refresh} onClear={() => setSelectedItems([])} />}
          {(!allSelectedOwned || selectedFiles.length > 0) && <BulkTransferActions source="library" ulids={selectedItems} saveUlids={selected.filter((item) => !item.owned).map((item) => item.ulid)} downloadUlids={selectedFiles.map((item) => item.ulid)} canSave={enabled && !allSelectedOwned} showSummary={!allSelectedOwned} onSaved={refresh} {...(!allSelectedOwned ? { onClear: () => setSelectedItems([]) } : {})} />}
        </>}
        {loading ? <p role="status" className="py-8 text-sm text-muted-foreground">{t('Loading :home_name…', { home_name: homeName })}</p> : items.length === 0 ? <div className="rounded-lg border border-dashed p-8 text-center"><p className="font-medium">{t('No items here yet.')}</p><p className="mt-2 text-sm text-muted-foreground">{t('Upload media, add a note, or choose Save to :home_name on a media page.', { home_name: homeName })}</p></div> : <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
          {items.map((item, index) => <Card key={item.ulid} className="overflow-hidden py-0">
            <a href={libraryItemHref(item.ulid, returnPath)} aria-label={t('Open :title', { title: item.title || t('untitled item') })} className="flex aspect-[4/3] w-full items-center justify-center overflow-hidden bg-muted"><LibraryItemPreview item={item} priority={index < LIBRARY_GRID_FIRST_ROW} /></a>
            <CardContent className="space-y-2 p-4"><div className="flex items-center gap-2">{(item.owned || item.available) && <Checkbox aria-label={t('Select :title', { title: item.title || t('untitled item') })} checked={selectedItems.includes(item.ulid)} onCheckedChange={(checked) => setSelectedItems((current) => checked ? [...current, item.ulid] : current.filter((ulid) => ulid !== item.ulid))} />}<h3 className="truncate font-medium">{item.title || (item.body !== null ? t('Untitled note') : t('Untitled media'))}</h3></div><div className="flex flex-wrap gap-1"><Badge variant="secondary">{item.body !== null ? t('Note') : item.media?.type ?? t('Media')}</Badge><Badge variant="outline">{item.owned ? item.source === 'saved' ? t('Saved') : t('Yours') : t('Shared with you')}</Badge></div></CardContent>
          </Card>)}
        </div>}
        {(page > 1 || hasMore) && <div className="flex items-center justify-between"><Button variant="outline" disabled={loading || page === 1} onClick={() => setPage((value) => value - 1)}>{t('Previous')}</Button><span className="text-sm">{t('Page :page', { page })}</span><Button variant="outline" disabled={loading || !hasMore} onClick={() => setPage((value) => value + 1)}>{t('Next')}</Button></div>}
      </section>}
    </div>
    {/* Page footer: kept below the content so it never pushes items down. */}
    <section aria-label={t('Storage')} className="space-y-1 border-t pt-4 text-sm">
      <StorageQuotaSummary usage={usage} showWarning={false} />
      <p className="text-xs text-muted-foreground">{t('Stored originals, including retention: :total_bytes · Uploaded: :uploaded_bytes · Saved: :saved_bytes · Retained deleted uploads: :retained_bytes. Each original counts once, even in several collections; processed copies are excluded.', { total_bytes: formatBytes(usage.total_bytes), uploaded_bytes: formatBytes(usage.uploaded_bytes), saved_bytes: formatBytes(usage.saved_bytes), retained_bytes: formatBytes(usage.retained_bytes) })}</p>
      {usage.unknown_size_file_count > 0 && <p className="text-xs text-muted-foreground">{tc('Sizes are unavailable for :count files and excluded from these totals.', usage.unknown_size_file_count)}</p>}
    </section>
    {collectionEditor !== undefined && <LibraryCollectionDialog personasEnabled={personasEnabled} collection={collectionEditor} onClose={() => setCollectionEditor(undefined)} onChanged={refresh} />}
    {noteOpen && <LibraryNoteDialog collections={collections} selectedCollection={collectionUlid} onClose={() => setNoteOpen(false)} onChanged={refresh} />}
    {shareTarget && <LibraryShareDialog key={`${shareTarget.kind}:${shareTarget.ulid}`} target={shareTarget} onClose={() => setShareTarget(null)} onChanged={refresh} />}
    <AlertDialog open={removeCollection !== null} onOpenChange={(open) => { if (!open && !removingCollection) setRemoveCollection(null); }}>
      <AlertDialogContent><AlertDialogHeader><AlertDialogTitle>{t('Remove this collection?')}</AlertDialogTitle><AlertDialogDescription>{t('Its items remain in :yours. Collection recipients lose access through this collection, but keep anything they saved.', { yours: library.yours })}</AlertDialogDescription></AlertDialogHeader><AlertDialogFooter><AlertDialogCancel disabled={removingCollection}>{t('Cancel')}</AlertDialogCancel><AlertDialogAction disabled={removingCollection} onClick={() => void deleteCollection()}>{t('Remove collection')}</AlertDialogAction></AlertDialogFooter></AlertDialogContent>
    </AlertDialog>
    <Toaster position="top-right" richColors closeButton />
  </main>;
}

const mount = document.getElementById('library');
if (mount) createRoot(mount).render(<LibraryPage />);
