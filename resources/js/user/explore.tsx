import { BookOpen, Images, VenetianMask } from 'lucide-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { SuggestedPeopleStrip } from '@/components/app-side-rail';
import { FavoriteButton } from '@/components/favorite-button';
import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { Button } from '@/components/ui/button';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import { ExploreFilters } from '@/explore/ExploreFilters';
import { exploreItemHref, type ExploreTab, isExploreTab, parseExploreQuery, useExploreUrlSync } from '@/explore/exploreUrlState';
import { type PersonaDiscoveryItem, PersonaGrid } from '@/explore/PersonaGrid';
import { StoryGrid } from '@/explore/StoryGrid';
import { usePersonaListing } from '@/explore/usePersonaListing';
import { useStoryListing } from '@/explore/useStoryListing';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { moduleEnabled } from '@/instance';
import { t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { GalleryBackToTop } from '@/media/GalleryBackToTop';
import { useGallerySentinel } from '@/media/galleryLoading';
import { MediaGrid } from '@/media/MediaGrid';
import { prefetchAllowed } from '@/media/prefetch';
import type { MediaItem, MediaTypeFilter, PagedResponse } from '@/media/types';
import { useMediaListing } from '@/media/useMediaListing';
import type { StoryDiscoveryItem } from '@/stories/types';

interface ExploreInitial {
  media?: PagedResponse<MediaItem>;
  stories?: PagedResponse<StoryDiscoveryItem>;
  personas?: PagedResponse<PersonaDiscoveryItem>;
  default_interest_ids?: number[];
  /** The interest selection the server applied to the pages above (URL or defaults). */
  interest_ids?: number[];
  /** The viewer's saved preference for seeing their own media here. */
  include_own?: boolean;
}

const TABS: ReadonlyArray<{ value: ExploreTab; label: string; Icon: typeof Images }> = [
  { value: 'media', label: t('Media'), Icon: Images },
  { value: 'stories', label: t('Stories'), Icon: BookOpen },
  { value: 'personas', label: t('Personas'), Icon: VenetianMask },
];

const TAB_TRIGGER_CLASS = 'h-auto flex-none rounded-none border-0 border-b-2 border-transparent px-3 pb-2 pt-1 text-muted-foreground shadow-none data-[active]:border-foreground data-[active]:bg-transparent data-[active]:text-foreground data-[active]:shadow-none dark:data-[active]:border-foreground dark:data-[active]:bg-transparent';

/**
 * Cross-user exploration. Media discovery mirrors the owner's library filters;
 * story discovery lists published, approved, discoverable stories and shares the
 * same interest filter. Explore opens pre-filtered to the viewer's own profile
 * interests (seeded server-side); the viewer can reset to those defaults or clear
 * the filter to browse everything as an explicit exception. The tab and filters
 * live in the URL (see exploreUrlState), so a view can be linked and survives
 * Back from an item.
 */
export function ExplorePage() {
  const heading = useRef<HTMLHeadingElement>(null);
  const initial = readInitialData<{ explore?: ExploreInitial }>().explore;
  const defaultInterestIds = useMemo(() => initial?.default_interest_ids ?? [], [initial]);
  const [fromUrl] = useState(() => parseExploreQuery(window.location.search));
  const [tab, setTab] = useState<ExploreTab>(fromUrl.tab);
  const [typeFilter, setTypeFilter] = useState<MediaTypeFilter>(fromUrl.type);
  // The server parsed the same URL and dropped interests that no longer
  // exist, so its applied selection wins over the client's own parse.
  const [interestIds, setInterestIds] = useState<number[]>(
    () => initial?.interest_ids ?? fromUrl.interestIds ?? initial?.default_interest_ids ?? [],
  );
  const [includeOwn, setIncludeOwn] = useState<boolean>(() => initial?.include_own !== false);
  const [savingIncludeOwn, setSavingIncludeOwn] = useState(false);
  useExploreUrlSync({ tab, type: typeFilter, interestIds }, defaultInterestIds);
  const mediaListing = useMediaListing('/api/explore', { type: typeFilter, interestIds }, initial?.media);
  const { reload: reloadMedia } = mediaListing;

  // The preference is saved on the account, so the listing reads it on the
  // server; the page only reloads once the save has landed.
  const changeIncludeOwn = async (next: boolean): Promise<void> => {
    setSavingIncludeOwn(true);
    try {
      await fetchWrapper.patch('/api/account', { explore_include_own: next });
      setIncludeOwn(next);
      reloadMedia();
    } catch (err) {
      toast.error(typeof err === 'string' ? err : t('Could not save that preference.'));
    } finally {
      setSavingIncludeOwn(false);
    }
  };
  const storyListing = useStoryListing(interestIds, initial?.stories);
  const personaListing = usePersonaListing(interestIds, initial?.personas);
  const activeListing = tab === 'media' ? mediaListing : tab === 'stories' ? storyListing : personaListing;

  // Back can recreate the entire document. Store only the listing position,
  // then ask the authorized API again for the pages needed to reach it.
  const listKey = JSON.stringify([tab, typeFilter, interestIds, includeOwn]);
  const [returnTo, setReturnTo] = useState(() => {
    const saved = (window.history.state as { explorePosition?: { key: string; page: number; y: number } } | null)?.explorePosition;
    return saved?.key === listKey && Number.isSafeInteger(saved.page) && saved.page > 0 && Number.isFinite(saved.y) ? saved : null;
  });
  const { hasMore, loading, loadingMore, loadMore, error } = activeListing;
  const { page: loadedPage } = mediaListing;
  useEffect(() => {
    const save = (): void => {
      const explorePosition = tab === 'media' && !loading ? { key: listKey, page: loadedPage, y: window.scrollY } : null;
      window.history.replaceState({ ...window.history.state, explorePosition }, '');
    };
    window.addEventListener('pagehide', save);
    return () => window.removeEventListener('pagehide', save);
  }, [tab, loading, listKey, loadedPage]);
  useEffect(() => {
    if (!returnTo) return;
    if (returnTo.key !== listKey || error) { setReturnTo(null); return; }
    if (loading || loadingMore) return;
    if (loadedPage < returnTo.page && hasMore) { loadMore(); return; }
    const frame = window.requestAnimationFrame(() => {
      window.scrollTo(0, returnTo.y);
      setReturnTo(null);
    });
    return () => window.cancelAnimationFrame(frame);
  }, [returnTo, listKey, loadedPage, loading, loadingMore, hasMore, error, loadMore]);
  const sentinelRef = useGallerySentinel(
    !returnTo && hasMore && !loading && !loadingMore && !error,
    loadMore, prefetchAllowed() ? 720 : 0,
  );

  // Explore is a browsing surface: no side rail, so the grid gets the full
  // width; suggestions sit in one slim row above the results instead.
  return (
    <div className={`${BROWSING_PAGE_WIDTH} space-y-4 px-4 py-6`}>
      <Tabs value={tab} onValueChange={(value) => { if (isExploreTab(value)) setTab(value); }} className="gap-0">
        <div className="flex flex-wrap items-end gap-x-6 gap-y-1 border-b border-border">
          <h1 ref={heading} tabIndex={-1} className="pb-2 text-2xl font-bold">{t('Explore')}</h1>
          <TabsList aria-label={t('Explore content type')} className="h-auto gap-1 rounded-none bg-transparent p-0">
            {TABS.map(({ value, label, Icon }) => (
              <TabsTrigger key={value} value={value} className={TAB_TRIGGER_CLASS}>
                <Icon className="h-4 w-4" aria-hidden="true" /> {label}
              </TabsTrigger>
            ))}
          </TabsList>
        </div>
      </Tabs>

      <ExploreFilters
        type={tab === 'media' ? typeFilter : undefined}
        onTypeChange={tab === 'media' ? setTypeFilter : undefined}
        interestIds={interestIds}
        onInterestIdsChange={setInterestIds}
        defaultInterestIds={defaultInterestIds}
        includeOwn={tab === 'media' ? includeOwn : undefined}
        onIncludeOwnChange={tab === 'media' ? (next) => { void changeIncludeOwn(next); } : undefined}
        disabled={activeListing.loading || savingIncludeOwn}
      />

      <SuggestedPeopleStrip />

      {activeListing.loading ? (
        <p className="text-muted-foreground">{t('Loading...')}</p>
      ) : activeListing.error && activeListing.items.length === 0 ? (
        <p className="text-destructive">{activeListing.error}</p>
      ) : activeListing.items.length === 0 ? (
        interestIds.length > 0 ? (
          <p className="text-muted-foreground">
            {t('Nothing matches these interests yet.')}{' '}
            <button type="button" className="font-medium text-foreground underline underline-offset-4" onClick={() => setInterestIds([])}>
              {t('Show everything')}
            </button>
          </p>
        ) : (
          <p className="text-muted-foreground">
            {t('Nothing shared here yet.')}
            {moduleEnabled('galleries') && moduleEnabled('following') && (
              <>
                {' '}{tx('<a>Find people to follow</a> to see what they share.', { a: (text) => <a href="/users" className="font-medium text-foreground underline underline-offset-4">{text}</a> })}
              </>
            )}
          </p>
        )
      ) : tab === 'media' ? (
        <MediaGrid
          items={mediaListing.items}
          thumbnailSize="compact"
          getHref={(item) => exploreItemHref(item.ulid, { type: typeFilter, interestIds }, defaultInterestIds)}
          renderActions={(item) => <FavoriteButton type="media" id={item.id} initialFavorited={item.favorited ?? false} />}
        />
      ) : tab === 'stories' ? (
        <StoryGrid
          items={storyListing.items}
          renderActions={(story) => <FavoriteButton type="story" id={story.id} initialFavorited={story.favorited ?? false} />}
        />
      ) : (
        <PersonaGrid
          items={personaListing.items}
          renderActions={(persona) => <FavoriteButton type="character" id={persona.id} initialFavorited={persona.favorited ?? false} />}
        />
      )}
      {activeListing.hasMore && (
        <div ref={sentinelRef} className="mt-6 grid justify-items-center gap-2">
          {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
          <Button type="button" variant="outline" disabled={activeListing.loadingMore} onClick={activeListing.loadMore}>
            {activeListing.loadingMore ? t('Loading...') : error ? t('Try again') : t('Load more')}
          </Button>
        </div>
      )}
      {!loading && activeListing.items.length > 0 && <GalleryBackToTop heading={heading} />}
      <Toaster position="top-right" richColors closeButton />
    </div>
  );
}

const mountEl = document.getElementById('explore');
if (mountEl) {
  createRoot(mountEl).render(<ExplorePage />);
}
