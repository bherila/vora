import { Eye, EyeOff, ImageOff } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { ProtectedImage } from '@/components/protected-image';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { formatLocale, t, tc } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { type BorderCrop, CroppedImage } from '@/media/CroppedImage';
import { hideError, hideMedia, unhiddenToast, unhideMedia } from '@/media/hide';
import type { ViewerHidden } from '@/media/types';
import { safeInternalUrl } from '@/security/dom-url';

interface HiddenEntry extends ViewerHidden {
  /** How many versions this Hide covers that the viewer could still open. */
  versions: number;
  hidden_at: string | null;
  media: {
    ulid: string;
    type: 'photo' | 'video';
    title: string | null;
    href: string;
    event: { name: string; timezone: string | null } | null;
    taken_at: string | null;
    uploader: string | null;
    display_crop: BorderCrop | null;
    thumbnail_url: string | null;
    thumbnail_url_fallback?: string | null;
  };
}

interface HiddenPage {
  data: HiddenEntry[];
  meta: { current_page: number; per_page: number; total: number; has_more: boolean };
}

/** Entries a page of the list holds (HiddenItems::PAGE_SIZE). */
const PAGE_SIZE = 24;

function fetchPage(page: number): Promise<HiddenPage> {
  return fetchWrapper.get(`/api/hidden-items?page=${page}`) as Promise<HiddenPage>;
}

function day(value: string | null, timeZone?: string | null): string | null {
  if (!value) return null;
  return new Date(value).toLocaleDateString(formatLocale(), { dateStyle: 'medium', ...(timeZone ? { timeZone } : {}) });
}

/** "Video by Sam" or the item's title: what the card is called without its picture. */
function entryName({ media }: HiddenEntry): string {
  return media.title || (media.uploader
    ? media.type === 'video' ? t('Video by :name', { name: media.uploader }) : t('Photo by :name', { name: media.uploader })
    : media.type === 'video' ? t('Video') : t('Photo'));
}

interface HiddenCardProps {
  entry: HiddenEntry;
  previews: boolean;
  busy: boolean;
  onUnhide: () => void;
}

function HiddenCard({ entry, previews, busy, onUnhide }: HiddenCardProps) {
  const { media } = entry;
  const name = entryName(entry);
  const details = [media.event?.name, day(media.taken_at, media.event?.timezone)].filter(Boolean).join(' · ');
  const hiddenOn = day(entry.hidden_at);
  const image = { loading: 'lazy', decoding: 'async' } as const;
  const picture = cn('h-full w-full', !previews && 'scale-110 blur-xl');
  return (
    <li className="flex flex-col overflow-hidden rounded-lg border bg-card" data-hidden-item={entry.ulid}>
      <a href={safeInternalUrl(media.href) ?? '#'} aria-label={t('Open :name', { name })} className="relative block aspect-square overflow-hidden bg-muted outline-none focus-visible:ring-2 focus-visible:ring-ring focus-visible:ring-inset">
        {media.thumbnail_url === null
          ? <span className="grid h-full place-items-center text-muted-foreground"><ImageOff aria-hidden="true" className="size-8" /></span>
          : media.display_crop
            ? <CroppedImage src={media.thumbnail_url} fallbackSrc={media.thumbnail_url_fallback} alt="" crop={media.display_crop} fit="cover" className={picture} {...image} />
            : <ProtectedImage src={media.thumbnail_url} fallbackSrc={media.thumbnail_url_fallback} alt="" className={cn(picture, 'object-cover')} {...image} />}
      </a>
      <div className="flex flex-1 flex-col gap-2 p-3">
        <div className="min-w-0 space-y-0.5 text-sm">
          <p className="truncate font-medium">{name}</p>
          {details && <p className="truncate text-xs text-muted-foreground">{details}</p>}
          {hiddenOn && <p className="text-xs text-muted-foreground">{t('Hidden :hidden_on', { hidden_on: hiddenOn })}</p>}
        </div>
        {!entry.whole_photo && media.type === 'photo' && <Badge variant="secondary">{t('One version')}</Badge>}
        {entry.whole_photo && entry.versions > 1 && <Badge variant="secondary">{t('All versions')}</Badge>}
        <Button type="button" variant="outline" size="sm" className="mt-auto" disabled={busy} aria-label={t('Unhide :name', { name })} data-unhide={entry.ulid} onClick={onUnhide}><Eye aria-hidden="true" />{t('Unhide')}</Button>
      </div>
    </li>
  );
}

/**
 * Hidden items: what the viewer hid from their own view, and the way back.
 * Previews start blurred, because these are pictures they asked not to see.
 */
export function HiddenItemsPage() {
  const [entries, setEntries] = useState<HiddenEntry[] | null>(null);
  const [total, setTotal] = useState(0);
  const [hasMore, setHasMore] = useState(false);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [previews, setPreviews] = useState(false);
  const [busy, setBusy] = useState('');
  // One change to the list at a time: a page read during Unhide would be out of date.
  const changing = loading || busy !== '';
  const heading = useRef<HTMLHeadingElement>(null);
  const list = useRef<HTMLUListElement>(null);
  // Where focus goes once the card that held it is gone; empty for the heading.
  const focusNext = useRef<string | null>(null);

  const load = useCallback(async (shown: HiddenEntry[]): Promise<void> => {
    setLoading(true);
    setError('');
    try {
      // Unhiding moves later entries up a page, so read again from the page
      // the list now ends in, and add only what is not shown yet.
      const known = new Set(shown.map((entry) => entry.ulid));
      const added: HiddenEntry[] = [];
      let number = Math.floor(shown.length / PAGE_SIZE) + 1;
      let page = await fetchPage(number);
      for (;;) {
        added.push(...page.data.filter((entry) => !known.has(entry.ulid)));
        if (added.length > 0 || !page.meta.has_more) break;
        number += 1;
        page = await fetchPage(number);
      }
      // Undo can put a card back while this loads.
      setEntries((current) => {
        const kept = current ?? [];
        return [...kept, ...added.filter(({ ulid }) => !kept.some((entry) => entry.ulid === ulid))];
      });
      setTotal(page.meta.total);
      setHasMore(page.meta.has_more);
    } catch (reason) {
      setError(hideError(reason));
    } finally {
      setLoading(false);
    }
  }, []);
  useEffect(() => { void load([]); }, [load]);

  useEffect(() => {
    if (focusNext.current === null) return;
    const target = focusNext.current;
    focusNext.current = null;
    const button = target ? list.current?.querySelector<HTMLElement>(`[data-unhide="${target}"]`) : null;
    (button ?? heading.current)?.focus();
  }, [entries]);

  const unhide = async (entry: HiddenEntry): Promise<void> => {
    if (entries === null || changing) return;
    setBusy(entry.ulid);
    try {
      const still = await unhideMedia(entry.ulid);
      const index = entries.findIndex(({ ulid }) => ulid === entry.ulid);
      focusNext.current = (entries[index + 1] ?? entries[index - 1])?.ulid ?? '';
      setEntries((current) => current?.filter(({ ulid }) => ulid !== entry.ulid) ?? current);
      setTotal((value) => Math.max(0, value - 1));
      unhiddenToast(entry.media.type === 'video' ? t('Video back in your view.') : entry.whole_photo ? t('Photo back in your view.') : t('Version back in your view.'), still, {
        action: {
          label: t('Undo'),
          onClick: () => {
            hideMedia(entry.media.ulid, entry.whole_photo ? 'photo' : 'version').then((hide) => {
              setEntries((current) => {
                const restored = { ...entry, ulid: hide.ulid };
                const rest = (current ?? []).filter(({ ulid }) => ulid !== hide.ulid);
                return [...rest.slice(0, index), restored, ...rest.slice(index)];
              });
              setTotal((value) => value + 1);
            }).catch((reason: unknown) => toast.error(hideError(reason)));
          },
        },
      });
    } catch (reason) {
      toast.error(hideError(reason));
    } finally {
      setBusy('');
    }
  };

  return (
    <main className={`${BROWSING_PAGE_WIDTH} space-y-6 px-4 py-6`}>
      <header className="flex flex-wrap items-start justify-between gap-3">
        <div className="space-y-2">
          <h1 ref={heading} tabIndex={-1} className="text-2xl font-semibold outline-none">{t('Hidden items')}</h1>
          <p className="max-w-3xl text-sm text-muted-foreground">
            {t('Photos and videos you’ve hidden from your own view. Everyone else still sees them, and nobody is told. Photos an admin has hidden aren’t listed here.')}
          </p>
        </div>
        {!!entries?.length && <Button type="button" variant="outline" onClick={() => setPreviews((shown) => !shown)}>
          {previews ? <EyeOff aria-hidden="true" /> : <Eye aria-hidden="true" />}{previews ? t('Blur previews') : t('Show previews')}
        </Button>}
      </header>
      {!!entries?.length && <p className="text-sm text-muted-foreground" aria-live="polite">{tc(':count hidden', total)}</p>}
      {!!entries?.length && <ul ref={list} className="grid grid-cols-2 gap-3 sm:grid-cols-3 sm:gap-4 lg:grid-cols-4 xl:grid-cols-5">
        {entries.map((entry) => <HiddenCard key={entry.ulid} entry={entry} previews={previews} busy={changing} onUnhide={() => void unhide(entry)} />)}
      </ul>}
      {entries?.length === 0 && !hasMore && !loading && <div className="rounded-lg border border-dashed p-10 text-center">
        <EyeOff aria-hidden="true" className="mx-auto mb-3 size-8 text-muted-foreground" />
        <p className="font-medium">{t('Nothing hidden')}</p>
        <p className="mx-auto mt-1 max-w-md text-sm text-muted-foreground">{t('To stop seeing a photo or video, open it and choose Hide, next to Report. You can bring it back from here.')}</p>
      </div>}
      {loading && <p role="status" className="text-sm text-muted-foreground">{t('Loading hidden items…')}</p>}
      {error && <div role="alert" className="flex items-center gap-3 text-sm text-destructive"><p>{error}</p><Button type="button" variant="outline" size="sm" onClick={() => void load(entries ?? [])}>{t('Try again')}</Button></div>}
      {hasMore && !loading && !error && <div className="flex justify-center"><Button type="button" variant="outline" disabled={changing} onClick={() => void load(entries ?? [])}>{t('Show more')}</Button></div>}
      <Toaster position="top-right" richColors closeButton />
    </main>
  );
}

const mount = document.getElementById('hidden-items');
if (mount) createRoot(mount).render(<HiddenItemsPage />);
