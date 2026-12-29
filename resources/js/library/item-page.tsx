import { ArrowLeft } from 'lucide-react';
import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { BROWSING_PAGE_WIDTH, READING_PAGE_WIDTH } from '@/components/page-width';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { libraryTerms } from '@/instance';
import { t } from '@/lib/i18n';
import { LibraryShareDialog, type ShareTarget } from '@/library/LibraryDialogs';
import { LibraryItemView } from '@/library/LibraryItemView';
import { libraryReturnPath } from '@/library/links';
import { type LibraryCollection, libraryError, type LibraryItem } from '@/library/types';
import { NeighbourNav, type Neighbours } from '@/media/NeighbourNav';

interface LibraryItemBootstrap {
  /** `neighbours` steps through the Library view named by `?from=`; null without one. */
  libraryItem?: { enabled: boolean; item: LibraryItem; neighbours?: Neighbours | null };
}

export function LibraryItemPage() {
  const [initial] = useState(() => readInitialData<LibraryItemBootstrap>().libraryItem);
  const [item, setItem] = useState<LibraryItem | null>(initial?.item ?? null);
  const [collections, setCollections] = useState<LibraryCollection[]>([]);
  const [shareTarget, setShareTarget] = useState<ShareTarget | null>(null);
  // Set once the photo has loaded or failed, so warming its neighbours no longer competes with it.
  const [imageSettled, setImageSettled] = useState(false);
  const [backHref] = useState(() => libraryReturnPath(new URLSearchParams(window.location.search).get('from'), document.referrer, window.location.origin));
  const libraryName = libraryTerms().name;
  const owned = item?.owned ?? false;

  useEffect(() => {
    if (!owned) return;
    let active = true;
    (fetchWrapper.get('/api/library/collections') as Promise<{ data: LibraryCollection[] }>)
      .then((response) => { if (active) setCollections(response.data); })
      .catch((error: unknown) => { if (active) toast.error(libraryError(error)); });
    return () => { active = false; };
  }, [owned]);

  const sharingChanged = (): void => {
    if (!item) return;
    fetchWrapper.get(`/api/library/items/${item.ulid}`).then((response) => {
      setItem((response as { data: LibraryItem }).data);
    }).catch((error: unknown) => toast.error(libraryError(error)));
  };

  const backLink = <a href={backHref} className="inline-flex w-fit items-center gap-1 text-sm text-muted-foreground underline-offset-4 hover:underline">
    <ArrowLeft className="h-4 w-4" aria-hidden="true" />{' '}{t('Back to :library_name', { library_name: libraryName })}
  </a>;

  if (!item) {
    return <div className={`${READING_PAGE_WIDTH} space-y-4 px-4 py-6`}>{backLink}<p className="text-muted-foreground">{t('This item is unavailable.')}</p></div>;
  }

  const media = item.available ? item.media : null;
  const imageSettles = media?.type === 'photo' && media.upload_status === 'ready' && !!media.url;

  // Media gets the wide stage with a details rail; a note keeps a readable line length.
  // The layout already provides the main landmark.
  return <div className={`${item.media ? BROWSING_PAGE_WIDTH : READING_PAGE_WIDTH} space-y-4 px-4 py-6`}>
    {backLink}
    <NeighbourNav neighbours={initial?.neighbours} settled={!imageSettles || imageSettled} label={libraryName} />
    <LibraryItemView
      item={item}
      neighbours={initial?.neighbours}
      collections={collections}
      enabled={initial?.enabled ?? false}
      onItemChanged={setItem}
      onShare={setShareTarget}
      onRemoved={() => window.location.assign(backHref)}
      onImageSettled={imageSettles ? () => setImageSettled(true) : undefined}
    />
    {shareTarget && <LibraryShareDialog key={`${shareTarget.kind}:${shareTarget.ulid}`} target={shareTarget} onClose={() => setShareTarget(null)} onChanged={sharingChanged} />}
    <Toaster position="top-right" richColors closeButton />
  </div>;
}

const mount = document.getElementById('library-item');
if (mount) createRoot(mount).render(<LibraryItemPage />);
