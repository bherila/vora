import { useEffect, useState } from 'react';

import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { MediaBulkEditDialog } from '@/media/MediaBulkEditDialog';
import { MediaGrid } from '@/media/MediaGrid';
import type { CharacterOption } from '@/media/MediaUploadDialog';
import type { MediaItem, MediaTypeFilter, PageMeta } from '@/media/types';
import { useMediaListing } from '@/media/useMediaListing';

type AudienceFilter = NonNullable<keyof NonNullable<PageMeta['audience_counts']>>;

/** Narrowest to widest, the order the upload page offers them. */
const AUDIENCES: { value: AudienceFilter; label: string }[] = [
  { value: 'only_me', label: 'Only me' },
  { value: 'specific', label: 'Chosen people' },
  { value: 'mutuals', label: 'Mutuals' },
  { value: 'followers', label: 'Followers' },
  { value: 'everyone', label: 'Public' },
];

const SELECT_CLASS = 'h-9 rounded-md border border-input bg-background px-2 text-sm';

function audienceLabel(item: MediaItem): string {
  if (item.audience === 'specific') {
    return item.audience_member_count === 0 ? 'Only me' : `Chosen people${item.audience_member_count ? ` (${item.audience_member_count})` : ''}`;
  }
  return AUDIENCES.find((entry) => entry.value === item.audience)?.label ?? item.audience;
}

interface ProfileMediaViewProps {
  characters: Pick<CharacterOption, 'id' | 'display_name'>[];
}

/**
 * Everything the owner has posted to their profile and personas, in one place:
 * filter by who can see it, which identity posted it and review state, sort,
 * and select items to change privacy, move them between personas, or delete
 * them. Library items keep their own sections; this lists profile media only.
 */
export function ProfileMediaView({ characters }: ProfileMediaViewProps) {
  const [audience, setAudience] = useState<AudienceFilter | ''>('');
  const [postedAs, setPostedAs] = useState('');
  const [type, setType] = useState<MediaTypeFilter>('all');
  const [review, setReview] = useState('');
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
  if (sort !== 'newest') extraParams.sort = sort;
  if (search) extraParams.q = search;
  const listing = useMediaListing('/api/media', { type, interestIds: [], extraParams });

  const counts = listing.meta?.audience_counts;
  const total = counts ? Object.values(counts).reduce((sum, count) => sum + count, 0) : null;
  const filtered = audience !== '' || postedAs !== '' || type !== 'all' || review !== '' || search !== '';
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
    setQuery('');
    setSearch('');
  };

  return (
    <section className="min-w-0 space-y-4" aria-labelledby="profile-media-heading">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <h2 id="profile-media-heading" className="text-lg font-semibold">Profile media</h2>
          <p className="text-sm text-muted-foreground">Photos and videos on your profile{characters.length > 0 ? ' and personas' : ''}. Select items to change who can see them.</p>
        </div>
        <Button asChild><a href="/upload">Upload media</a></Button>
      </div>

      <div role="group" aria-label="Who can see it" className="flex flex-wrap gap-2">
        {[{ value: '' as const, label: 'All' }, ...AUDIENCES].map((entry) => {
          const count = entry.value === '' ? total : counts?.[entry.value];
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

      <div className="flex flex-wrap items-end gap-3">
        <div className="grid min-w-48 flex-1 gap-1">
          <Label htmlFor="profile-media-search">Search titles</Label>
          <Input id="profile-media-search" value={query} onChange={(event) => setQuery(event.target.value)} />
        </div>
        {characters.length > 0 && (
          <div className="grid gap-1">
            <Label htmlFor="profile-media-posted-as">Posted as</Label>
            <select id="profile-media-posted-as" value={postedAs} onChange={(event) => setPostedAs(event.target.value)} className={SELECT_CLASS}>
              <option value="">Anyone</option>
              <option value="account">You</option>
              {characters.map((character) => <option key={character.id} value={String(character.id)}>{character.display_name}</option>)}
            </select>
          </div>
        )}
        <div className="grid gap-1">
          <Label htmlFor="profile-media-type">Type</Label>
          <select id="profile-media-type" value={type} onChange={(event) => setType(event.target.value as MediaTypeFilter)} className={SELECT_CLASS}>
            <option value="all">Photos and videos</option>
            <option value="photo">Photos</option>
            <option value="video">Videos</option>
          </select>
        </div>
        <div className="grid gap-1">
          <Label htmlFor="profile-media-review">Review</Label>
          <select id="profile-media-review" value={review} onChange={(event) => setReview(event.target.value)} className={SELECT_CLASS}>
            <option value="">Any</option>
            <option value="in_review">Waiting for review</option>
            <option value="live">Reviewed</option>
          </select>
        </div>
        <div className="grid gap-1">
          <Label htmlFor="profile-media-sort">Sort</Label>
          <select id="profile-media-sort" value={sort} onChange={(event) => setSort(event.target.value)} className={SELECT_CLASS}>
            <option value="newest">Newest first</option>
            <option value="oldest">Oldest first</option>
            <option value="title">Title A–Z</option>
          </select>
        </div>
      </div>

      {listing.items.length > 0 && (
        <div className="flex flex-wrap items-center gap-2">
          <span className="text-sm text-muted-foreground">{selectedIds.length} selected</span>
          <Button
            type="button"
            size="sm"
            variant="outline"
            onClick={() => setSelectedIds(allVisibleSelected ? [] : listing.items.map((item) => item.id))}
          >
            {allVisibleSelected ? 'Clear selection' : 'Select all shown'}
          </Button>
          <Button type="button" size="sm" disabled={selectedIds.length === 0} onClick={() => setEditing(true)}>Edit selected</Button>
        </div>
      )}

      {listing.loading ? (
        <p role="status" className="py-8 text-sm text-muted-foreground">Loading profile media…</p>
      ) : listing.error ? (
        <p role="alert" className="text-sm text-destructive">{listing.error}</p>
      ) : listing.items.length === 0 ? (
        <div className="rounded-lg border border-dashed p-8 text-center text-sm">
          {filtered ? (
            <>
              <p className="font-medium">Nothing matches these filters.</p>
              <Button type="button" variant="link" onClick={clearFilters}>Clear filters</Button>
            </>
          ) : (
            <>
              <p className="font-medium">You haven&rsquo;t posted any photos or videos to your profile yet.</p>
              <p className="mt-2 text-muted-foreground"><a className="underline underline-offset-4" href="/upload">Upload media</a> to get started.</p>
            </>
          )}
        </div>
      ) : (
        <MediaGrid
          items={listing.items}
          thumbnailSize="compact"
          selectedIds={selectedIds}
          onSelectionChange={setSelectedIds}
          renderActions={(item) => (
            <div className="flex flex-wrap items-center gap-1">
              <Badge variant="secondary">{audienceLabel(item)}</Badge>
              {item.character_id !== null && <Badge variant="outline">{item.character?.display_name ?? characterNames.get(item.character_id) ?? 'Persona'}</Badge>}
              {item.under_review && <Badge variant="outline" className="text-amber-700">In review</Badge>}
              {item.video?.status === 'processing' && <Badge variant="outline">Processing…</Badge>}
            </div>
          )}
        />
      )}
      {listing.hasMore && (
        <div className="flex justify-center">
          <Button type="button" variant="outline" disabled={listing.loadingMore} onClick={listing.loadMore}>
            {listing.loadingMore ? 'Loading…' : 'Load more'}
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
