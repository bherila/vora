import { EyeOff } from 'lucide-react';
import { useEffect, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { moduleEnabled } from '@/instance';
import { t, tc } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { DiscardUnsubmittedButton } from '@/media/DiscardUnsubmittedButton';
import { GalleryRestriction } from '@/media/GalleryRestriction';
import { MediaBulkEditDialog } from '@/media/MediaBulkEditDialog';
import { MediaGrid } from '@/media/MediaGrid';
import type { MediaItem, MediaTypeFilter, PageMeta } from '@/media/types';
import type { CharacterOption } from '@/media/uploadDestination';
import { useMediaListing } from '@/media/useMediaListing';

type AudienceFilter = NonNullable<keyof NonNullable<PageMeta['audience_counts']>>;
type SharingFilter = NonNullable<keyof NonNullable<PageMeta['sharing_counts']>>;
/** One "who can see it" choice: an audience, or a Privacy check refinement of one. */
type VisibilityFilter = AudienceFilter | Exclude<SharingFilter, 'in_review' | 'not_submitted'>;

interface VisibilityOption<T extends VisibilityFilter | ''> {
  value: T;
  label: string;
  /** Privacy check only: who that is, in a sentence. */
  detail: string;
}

/** Narrowest to widest, the order the upload page offers them. */
const AUDIENCES: VisibilityOption<AudienceFilter>[] = [
  { value: 'only_me', label: t('Only me'), detail: t('Nobody else can see these.') },
  { value: 'specific', label: t('Chosen people'), detail: t('Only the people you picked.') },
  { value: 'mutuals', label: t('Mutuals'), detail: t('People you follow who follow you back.') },
  { value: 'followers', label: t('Followers'), detail: t('Everyone who follows you or the persona that posted it.') },
  { value: 'everyone', label: t('Everyone'), detail: t('Anyone signed in.') },
];

/**
 * The Privacy check's choices, widest exposure first. A public link works
 * whatever the audience, so it overlaps the others; Everyone is split by
 * whether Explore lists the item.
 */
const PRIVACY_CHOICES: VisibilityOption<VisibilityFilter>[] = [
  { value: 'public_link', label: t('Public link'), detail: t('Anyone with the link can open these, without signing in, until it expires or you revoke it.') },
  { value: 'explore', label: t('Everyone, in Explore'), detail: t('Anyone signed in, and listed in Explore for people who don’t follow you.') },
  { value: 'unlisted', label: t('Everyone, not in Explore'), detail: t('Anyone signed in who finds your profile or the item’s link.') },
  ...AUDIENCES.filter((entry) => entry.value !== 'everyone').reverse(),
];

const SELECT_CLASS = 'h-9 rounded-md border border-input bg-background px-2 text-sm';

function audienceLabel(item: MediaItem): string {
  if (item.audience === 'specific') {
    return item.audience_member_count === 0 ? t('Only me') : item.audience_member_count ? tc('Chosen people (:count)', item.audience_member_count) : t('Chosen people');
  }
  return AUDIENCES.find((entry) => entry.value === item.audience)?.label ?? item.audience;
}

interface ProfileMediaViewProps {
  characters: Pick<CharacterOption, 'id' | 'display_name'>[];
  /**
   * `library` (default) is the Library's "Profile media" section. `privacy` is
   * the Privacy check page: the page supplies the heading, "who can see it"
   * becomes summary cards widest-first with public links and Explore listing
   * split out, and each item says whether Explore lists it or a link is live.
   * `uploads` is the Your media page, on every instance: the page supplies the
   * heading, and bulk privacy edits need personal galleries.
   */
  variant?: 'library' | 'privacy' | 'uploads';
}

/**
 * Everything the owner has posted to their profile and personas, in one place:
 * filter by who can see it, which identity posted it and review state, sort,
 * and select items to change privacy, move them between personas, or delete
 * them. Library items keep their own sections; this lists profile media only.
 */
export function ProfileMediaView({ characters, variant = 'library' }: ProfileMediaViewProps) {
  const privacy = variant === 'privacy';
  // Privacy edits publish to a profile; without one, owners can still filter and delete.
  const canEdit = moduleEnabled('galleries');
  const [audience, setAudience] = useState<VisibilityFilter | ''>('');
  const [postedAs, setPostedAs] = useState('');
  const [type, setType] = useState<MediaTypeFilter>('all');
  const [review, setReview] = useState('');
  const [submitted, setSubmitted] = useState<string>(() =>
    variant === 'uploads' && new URLSearchParams(window.location.search).get('submitted') === 'not_submitted' ? 'not_submitted' : '',
  );
  const [sort, setSort] = useState('newest');
  const [query, setQuery] = useState('');
  const [search, setSearch] = useState('');
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [editing, setEditing] = useState(false);

  // Search as the owner types, without a request per keystroke.
  useEffect(() => {
    const timer = window.setTimeout(() => setSearch(query.trim()), 250);
    return () => window.clearTimeout(timer);
  }, [query]);

  const extraParams: Record<string, string> = {};
  if (audience) extraParams.audience = audience;
  if (postedAs) extraParams.posted_as = postedAs;
  if (review) extraParams.review = review;
  if (submitted) extraParams.submitted = submitted;
  if (sort !== 'newest') extraParams.sort = sort;
  if (search) extraParams.q = search;
  // Every variant needs the count of uploads not submitted yet.
  extraParams.sharing_counts = '1';
  const listing = useMediaListing('/api/media', { type, interestIds: [], extraParams });

  const audienceCounts = listing.meta?.audience_counts;
  const sharingCounts = listing.meta?.sharing_counts;
  const total = audienceCounts ? Object.values(audienceCounts).reduce((sum, count) => sum + count, 0) : null;
  const countFor = (value: VisibilityFilter | ''): number | null | undefined => {
    if (value === '') return total;
    if (value === 'explore' || value === 'unlisted' || value === 'public_link') return sharingCounts?.[value];
    return audienceCounts?.[value];
  };
  const choices: VisibilityOption<VisibilityFilter | ''>[] = [
    { value: '', label: t('All'), detail: t('Every photo and video on your profile and personas.') },
    ...(privacy ? PRIVACY_CHOICES : AUDIENCES),
  ];
  const notSubmitted = sharingCounts?.not_submitted ?? 0;
  const filtered = audience !== '' || postedAs !== '' || type !== 'all' || review !== '' || submitted !== '' || search !== '';
  const allVisibleSelected = listing.items.length > 0 && listing.items.every((item) => selectedIds.includes(item.id));
  const characterNames = new Map(characters.map((character) => [character.id, character.display_name]));

  // A selection only covers what is listed: changing a filter drops the rest.
  useEffect(() => {
    const visible = new Set(listing.items.map((item) => item.id));
    setSelectedIds((current) => current.filter((id) => visible.has(id)));
  }, [listing.items]);

  const clearFilters = (): void => {
    setAudience('');
    setPostedAs('');
    setType('all');
    setReview('');
    setSubmitted('');
    setQuery('');
    setSearch('');
  };

  return (
    <section className="min-w-0 space-y-4" aria-labelledby={variant === 'library' ? 'profile-media-heading' : undefined} aria-label={variant === 'library' ? undefined : t('Your photos and videos')}>
      {variant === 'library' && (
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h2 id="profile-media-heading" className="text-lg font-semibold">{t('Profile media')}</h2>
            <p className="text-sm text-muted-foreground">
              {characters.length > 0 ? tx('Photos and videos on your profile and personas. Select items to change who can see them. <a>Run a privacy check</a>', { a: (text) => <a className="underline underline-offset-4" href="/me/privacy">{text}</a> }) : tx('Photos and videos on your profile. Select items to change who can see them. <a>Run a privacy check</a>', { a: (text) => <a className="underline underline-offset-4" href="/me/privacy">{text}</a> })}
            </p>
          </div>
          <Button asChild><a href="/upload">{t('Upload media')}</a></Button>
        </div>
      )}

      {notSubmitted > 0 && (
        <div className="flex flex-wrap items-center gap-x-3 gap-y-2 rounded-md border border-sky-300 bg-sky-50 px-3 py-2 text-sm text-sky-950 dark:border-sky-800 dark:bg-sky-950 dark:text-sky-100" data-test="not-submitted-notice">
          <p className="min-w-0 flex-1">
            {canEdit ? tc(':count upload hasn’t been submitted. Only you can see it until you submit it from Upload or change who can see it.|:count uploads haven’t been submitted. Only you can see them until you submit them from Upload or change who can see them.', notSubmitted) : tc(':count upload hasn’t been submitted. Only you can see it until you submit it from Upload.|:count uploads haven’t been submitted. Only you can see them until you submit them from Upload.', notSubmitted)}
          </p>
          <span className="flex flex-wrap gap-2">
            {submitted !== 'not_submitted' && <Button type="button" size="sm" variant="outline" onClick={() => { clearFilters(); setSubmitted('not_submitted'); }}>{tc('Show it|Show them', notSubmitted)}</Button>}
            <DiscardUnsubmittedButton count={notSubmitted} onDiscarded={() => { setSelectedIds([]); listing.reload(); }} />
          </span>
        </div>
      )}

      {privacy && sharingCounts !== undefined && sharingCounts.in_review > 0 && (
        <p className="rounded-md border border-amber-300 bg-amber-50 px-3 py-2 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950 dark:text-amber-100">
          {tc(':count item is waiting for review. Until it’s approved, only you can see it, whatever its setting says.|:count items are waiting for review. Until it’s approved, only you can see it, whatever its setting says.', sharingCounts.in_review)}{' '}<button type="button" className="font-medium underline underline-offset-4" onClick={() => setReview('in_review')}>{tc('Show it|Show them', sharingCounts.in_review)}</button>
        </p>
      )}

      {privacy ? (
        <div role="group" aria-label={t('Who can see it')} className="grid gap-2 sm:grid-cols-2 lg:grid-cols-4">
          {choices.map((entry) => {
            const count = countFor(entry.value);
            const pressed = audience === entry.value;
            const id = `privacy-choice-${entry.value || 'all'}`;
            return (
              <button
                key={entry.value || 'all'}
                type="button"
                aria-pressed={pressed}
                aria-labelledby={`${id}-label ${id}-count`}
                aria-describedby={`${id}-detail`}
                onClick={() => setAudience(entry.value)}
                className={`flex min-h-20 flex-col items-start gap-1 rounded-lg border p-3 text-left text-sm ${pressed ? 'border-foreground bg-muted' : 'border-border hover:bg-muted'}`}
              >
                <span className="flex w-full items-baseline justify-between gap-2">
                  <span id={`${id}-label`} className="font-medium">{entry.label}</span>
                  <span id={`${id}-count`} className="text-lg font-semibold tabular-nums">{count ?? ''}</span>
                </span>
                <span id={`${id}-detail`} className="text-xs text-muted-foreground">{entry.detail}</span>
              </button>
            );
          })}
        </div>
      ) : (
      <div role="group" aria-label={t('Who can see it')} className="flex flex-wrap gap-2">
        {choices.map((entry) => {
          const count = countFor(entry.value);
          return (
            <button
              key={entry.value || 'all'}
              type="button"
              aria-pressed={audience === entry.value}
              onClick={() => setAudience(entry.value)}
              className={`min-h-9 rounded-full border px-3 text-sm ${audience === entry.value ? 'border-foreground bg-muted font-medium' : 'border-border hover:bg-muted'}`}
            >
              {entry.label}
              {count !== undefined && count !== null && <span className="ml-1.5 text-muted-foreground">{count}</span>}
            </button>
          );
        })}
      </div>
      )}

      <div className="flex flex-wrap items-end gap-3">
        <div className="grid min-w-48 flex-1 gap-1">
          <Label htmlFor="profile-media-search">{t('Search titles')}</Label>
          <Input id="profile-media-search" value={query} onChange={(event) => setQuery(event.target.value)} />
        </div>
        {characters.length > 0 && (
          <div className="grid gap-1">
            <Label htmlFor="profile-media-posted-as">{t('Posted as')}</Label>
            <select id="profile-media-posted-as" value={postedAs} onChange={(event) => setPostedAs(event.target.value)} className={SELECT_CLASS}>
              <option value="">{t('Anyone')}</option>
              <option value="account">{t('You')}</option>
              {characters.map((character) => <option key={character.id} value={String(character.id)}>{character.display_name}</option>)}
            </select>
          </div>
        )}
        <div className="grid gap-1">
          <Label htmlFor="profile-media-type">{t('Type')}</Label>
          <select id="profile-media-type" value={type} onChange={(event) => setType(event.target.value as MediaTypeFilter)} className={SELECT_CLASS}>
            <option value="all">{t('Photos and videos')}</option>
            <option value="photo">{t('Photos')}</option>
            <option value="video">{t('Videos')}</option>
          </select>
        </div>
        <div className="grid gap-1">
          <Label htmlFor="profile-media-review">{t('Review')}</Label>
          <select id="profile-media-review" value={review} onChange={(event) => setReview(event.target.value)} className={SELECT_CLASS}>
            <option value="">{t('Any')}</option>
            <option value="in_review">{t('Waiting for review')}</option>
            <option value="live">{t('Reviewed')}</option>
          </select>
        </div>
        <div className="grid gap-1">
          <Label htmlFor="profile-media-submitted">{t('Submitted')}</Label>
          <select id="profile-media-submitted" value={submitted} onChange={(event) => setSubmitted(event.target.value)} className={SELECT_CLASS}>
            <option value="">{t('Any')}</option>
            <option value="not_submitted">{t('Not submitted')}</option>
            <option value="submitted">{t('Submitted')}</option>
          </select>
        </div>
        <div className="grid gap-1">
          <Label htmlFor="profile-media-sort">{t('Sort')}</Label>
          <select id="profile-media-sort" value={sort} onChange={(event) => setSort(event.target.value)} className={SELECT_CLASS}>
            <option value="newest">{t('Newest first')}</option>
            <option value="oldest">{t('Oldest first')}</option>
            <option value="title">{t('Title A–Z')}</option>
          </select>
        </div>
      </div>

      {listing.items.length > 0 && canEdit && (
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-sm text-muted-foreground">{tc(':count selected', selectedIds.length)}</span>
          <Button
            type="button"
            size="sm"
            variant="outline"
            onClick={() => setSelectedIds(allVisibleSelected ? [] : listing.items.map((item) => item.id))}
          >
            {allVisibleSelected ? t('Clear selection') : t('Select all shown')}
          </Button>
          <Button type="button" size="sm" disabled={selectedIds.length === 0} onClick={() => setEditing(true)}>{t('Edit selected')}</Button>
        </div>
      )}

      {listing.loading ? (
        <p role="status" className="py-8 text-sm text-muted-foreground">{t('Loading profile media…')}</p>
      ) : listing.error ? (
        <p role="alert" className="text-sm text-destructive">{listing.error}</p>
      ) : listing.items.length === 0 ? (
        <div className="rounded-lg border border-dashed p-8 text-center text-sm">
          {filtered ? (
            <>
              <p className="font-medium">{privacy && audience !== '' && !postedAs && type === 'all' && !review && !search ? t('Nothing here.') : t('Nothing matches these filters.')}</p>
              <Button type="button" variant="link" onClick={clearFilters}>{t('Clear filters')}</Button>
            </>
          ) : (
            <>
              <p className="font-medium">{variant === 'uploads' ? t('You haven’t uploaded any photos or videos yet.') : t('You haven’t posted any photos or videos to your profile yet.')}</p>
              <p className="mt-2 text-muted-foreground">{tx('<a>Upload media</a> to get started.', { a: (text) => <a className="underline underline-offset-4" href="/upload">{text}</a> })}</p>
            </>
          )}
        </div>
      ) : (
        <MediaGrid
          items={listing.items}
          getHref={(item) => `/m/${item.ulid}${submitted ? `?submitted=${submitted}` : ''}`}
          thumbnailSize="compact"
          selectedIds={selectedIds}
          {...(canEdit ? { onSelectionChange: setSelectedIds } : {})}
          renderActions={(item) => (
            <div className="flex flex-wrap items-center gap-1">
              {item.gallery_hidden ? <GalleryRestriction key={item.ulid} item={item} />
                : <Badge variant="secondary">{item.audience === 'specific' && item.audience_member_count === 0 && <EyeOff size={14} aria-hidden />}{audienceLabel(item)}</Badge>}
              {!item.gallery_hidden && privacy && item.audience === 'everyone' && <Badge variant="outline">{item.discoverable ? t('In Explore') : t('Not in Explore')}</Badge>}
              {(item.active_share_link_count ?? 0) > 0 && (
                <Badge variant="outline" className="border-sky-600 text-sky-800 dark:text-sky-200">
                  {tc('Public link|:count public links', item.active_share_link_count ?? 0)}
                </Badge>
              )}
              {item.character_id !== null && <Badge variant="outline">{item.character?.display_name ?? characterNames.get(item.character_id) ?? t('Persona')}</Badge>}
              {item.submitted === false
                ? <Badge variant="outline" className="border-sky-600 text-sky-800 dark:text-sky-200">{t('Not submitted')}</Badge>
                : item.under_review && <Badge variant="outline" className="text-amber-700 dark:text-amber-400">{t('In review')}</Badge>}
              {item.video?.status === 'processing' && <Badge variant="outline">{t('Processing…')}</Badge>}
            </div>
          )}
        />
      )}
      {listing.hasMore && (
        <div className="flex justify-center">
          <Button type="button" variant="outline" disabled={listing.loadingMore} onClick={listing.loadMore}>
            {listing.loadingMore ? t('Loading…') : t('Load more')}
          </Button>
        </div>
      )}

      <MediaBulkEditDialog
        open={editing}
        onOpenChange={setEditing}
        items={listing.items.filter((item) => selectedIds.includes(item.id))}
        characters={characters}
        onChanged={() => { setSelectedIds([]); listing.reload(); }}
      />
    </section>
  );
}
