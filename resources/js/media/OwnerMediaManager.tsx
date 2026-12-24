import { EyeOff } from 'lucide-react';
import { useEffect, useState } from 'react';

import { PrivacyBadge } from '@/components/privacy-badge';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { t, tc } from '@/lib/i18n';
import { GalleryRestriction } from '@/media/GalleryRestriction';
import { MediaBulkEditDialog } from '@/media/MediaBulkEditDialog';
import { MediaGrid } from '@/media/MediaGrid';
import type { CharacterOption } from '@/media/uploadDestination';
import { useMediaListing } from '@/media/useMediaListing';

interface OwnerMediaManagerProps {
  userId: number;
  /** null = the main-user identity; a number = one of the user's characters. */
  identity: number | null;
  characters: CharacterOption[];
}

/**
 * The owner's media management surface, rendered inside their own profile's
 * Media tab. Media is uploaded *on* the active identity (the user or one of
 * their characters). Filtering and sorting across every identity live in the
 * Library's Profile media view, which this links to.
 */
export function OwnerMediaManager({ userId, identity, characters }: OwnerMediaManagerProps) {
  const [submitted, setSubmitted] = useState('');
  const listing = useMediaListing(`/api/users/${userId}/media`, {
    type: 'all',
    interestIds: [],
    extraParams: { ...(identity === null ? {} : { character_id: identity }), ...(submitted ? { submitted } : {}) },
  });

  // Bulk selection + editing across the visible items.
  const [selectedIds, setSelectedIds] = useState<number[]>([]);
  const [bulkDialogOpen, setBulkDialogOpen] = useState(false);

  const allVisibleSelected = listing.items.length > 0 && listing.items.every((item) => selectedIds.includes(item.id));

  // Drop selections for items that scroll out of the current listing.
  useEffect(() => {
    const visibleIds = new Set(listing.items.map((item) => item.id));
    setSelectedIds((current) => current.filter((id) => visibleIds.has(id)));
  }, [listing.items]);

  const toggleVisibleSelection = (): void => {
    if (allVisibleSelected) {
      const visibleIds = new Set(listing.items.map((item) => item.id));
      setSelectedIds((current) => current.filter((id) => !visibleIds.has(id)));
      return;
    }
    setSelectedIds((current) => Array.from(new Set([...current, ...listing.items.map((item) => item.id)])));
  };

  return (
    <div className="space-y-4">
      <div className="flex flex-wrap items-center justify-between gap-2">
        {listing.items.length > 0 ? (
          <div className="flex flex-wrap items-center gap-2">
            <span className="text-sm text-muted-foreground">{tc(':count selected', selectedIds.length)}</span>
            <Button type="button" size="sm" variant="outline" onClick={toggleVisibleSelection}>
              {allVisibleSelected ? t('Clear visible') : t('Select visible')}
            </Button>
            <Button type="button" size="sm" onClick={() => setBulkDialogOpen(true)} disabled={selectedIds.length === 0}>
              {t('Edit selected')}
            </Button>
          </div>
        ) : <span />}
        <div className="flex flex-wrap items-center gap-2">
          <label className="text-sm">{t('Submitted')}
            <select className="ml-2 rounded border bg-background p-1" value={submitted} onChange={(event) => setSubmitted(event.target.value)}>
              <option value="">{t('Any')}</option>
              <option value="not_submitted">{t('Not submitted')}</option>
              <option value="submitted">{t('Submitted')}</option>
            </select>
          </label>
          <a href="/me/media" className="text-sm text-muted-foreground underline underline-offset-4 hover:text-foreground">{t('Manage all media')}</a>
          {/* The owner's profile always shows the active identity, which /upload also uploads as. */}
          <Button asChild size="sm">
            <a href="/upload">{t('Upload media')}</a>
          </Button>
        </div>
      </div>

      {listing.loading ? (
        <p className="text-muted-foreground">{t('Loading…')}</p>
      ) : listing.error ? (
        <p className="text-destructive">{listing.error}</p>
      ) : listing.items.length === 0 ? (
        <p className="rounded-lg border border-dashed border-border px-6 py-12 text-center text-sm text-muted-foreground">
          {t('You haven’t added media to this profile yet. Use “Upload media” to add a photo or video.')}
        </p>
      ) : (
        <MediaGrid
          items={listing.items}
          getHref={(item) => `/m/${item.ulid}${submitted ? `?submitted=${submitted}` : ''}`}
          thumbnailSize="large"
          selectedIds={selectedIds}
          onSelectionChange={setSelectedIds}
          renderActions={(item) => (
            <div className="flex flex-wrap items-center gap-2">
              {item.gallery_hidden ? <GalleryRestriction key={item.ulid} item={item} />
                : item.audience === 'specific' && item.audience_member_count === 0
                ? <Badge variant="secondary"><EyeOff size={14} aria-hidden />{t('Only me')}</Badge>
                : <PrivacyBadge audience={item.audience} discoverable={item.discoverable} />}
              {(item.active_share_link_count ?? 0) > 0 && <Badge variant="outline">{t('Public link')}</Badge>}
              {item.submitted === false
                ? <Badge variant="outline" className="border-sky-600 text-sky-800 dark:text-sky-200">{t('Not submitted')}</Badge>
                : item.under_review && <Badge variant="outline" className="text-amber-700 dark:text-amber-400">{t('In review')}</Badge>}
              {item.video?.status === 'processing' && <Badge variant="outline">{t('Processing…')}</Badge>}
            </div>
          )}
        />
      )}
      {listing.hasMore && (
        <div className="mt-2 flex justify-center">
          <Button type="button" variant="outline" disabled={listing.loadingMore} onClick={listing.loadMore}>
            {listing.loadingMore ? t('Loading…') : t('Load more')}
          </Button>
        </div>
      )}

      <MediaBulkEditDialog
        open={bulkDialogOpen}
        onOpenChange={setBulkDialogOpen}
        items={listing.items.filter((item) => selectedIds.includes(item.id))}
        characters={characters}
        onChanged={() => { setSelectedIds([]); listing.reload(); }}
      />
    </div>
  );
}
