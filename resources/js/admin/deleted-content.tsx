import { Download, RotateCcw, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { AdminPage } from '@/admin/AdminPage';
import { ConfirmDestructive } from '@/components/confirm-destructive';
import { ProtectedImage } from '@/components/protected-image';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { StoryGrid } from '@/explore/StoryGrid';
import { fetchWrapper } from '@/fetchWrapper';
import { formatLocale, t } from '@/lib/i18n';
import { MediaGrid } from '@/media/MediaGrid';
import type { AdminMediaItem, MediaItem, PagedResponse,PageMeta } from '@/media/types';
import { safeHttpsUrl } from '@/security/dom-url';
import type { Audience, StoryDiscoveryItem } from '@/stories/types';

type DeletedContentType = 'media' | 'stories' | 'characters' | 'posts';

interface DeletedBase {
  id: number;
  deleted_at: string | null;
  library_reference_count?: number;
  can_restore?: boolean;
}

type DeletedMediaItem = AdminMediaItem & DeletedBase;

interface DeletedStoryItem extends StoryDiscoveryItem, DeletedBase {
  audience: Audience;
  discoverable: boolean;
  status: string;
  body: string | null;
}

interface DeletedCharacterItem extends DeletedBase {
  display_name: string;
  description: string | null;
  audience: Audience;
  discoverable: boolean;
  media_count: number;
  profile_picture: MediaItem | null;
  user: { id: number; name: string | null; email: string | null };
}

interface DeletedPostItem extends DeletedBase {
  ulid: string;
  body: string;
  audience: Audience;
  discoverable: boolean;
  author: { id: number; display_name: string } | null;
  comment_count: number;
  reaction_count: number;
}

type DeletedItem = DeletedMediaItem | DeletedStoryItem | DeletedCharacterItem | DeletedPostItem;

const TABS: Array<{ value: DeletedContentType; label: string; empty: string }> = [
  { value: 'media', label: t('Media'), empty: t('No deleted media.') },
  { value: 'stories', label: t('Stories'), empty: t('No deleted stories.') },
  { value: 'characters', label: t('Characters'), empty: t('No deleted characters.') },
  { value: 'posts', label: t('Posts'), empty: t('No deleted posts.') },
];

function getErrorMessage(err: unknown): string {
  return typeof err === 'string' ? err : err instanceof Error ? err.message : t('Request failed.');
}

function formatDate(value: string | null): string {
  if (!value) {
    return t('Unknown');
  }

  return new Date(value).toLocaleString(formatLocale());
}

export function AdminDeletedContentPage() {
  const [tab, setTab] = useState<DeletedContentType>('media');
  const [items, setItems] = useState<DeletedItem[]>([]);
  const [meta, setMeta] = useState<PageMeta | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadingMore, setLoadingMore] = useState(false);
  const [busy, setBusy] = useState<Record<number, boolean>>({});
  // The item stays set while the dialog closes, so its wording does not change mid-animation.
  const [confirmTarget, setConfirmTarget] = useState<DeletedBase | null>(null);
  const [confirmOpen, setConfirmOpen] = useState(false);
  const confirmRetained = (confirmTarget?.library_reference_count ?? 0) > 0;

  const load = async (type: DeletedContentType, page = 1): Promise<void> => {
    if (page > 1) {
      setLoadingMore(true);
    } else {
      setLoading(true);
    }

    try {
      const params = new URLSearchParams({ type, page: String(page) });
      const response = (await fetchWrapper.get(`/api/admin/deleted-content?${params.toString()}`)) as PagedResponse<DeletedItem>;
      const rows = response.data ?? [];
      setItems((current) => (page > 1 ? [...current, ...rows] : rows));
      setMeta(response.meta ?? null);
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setLoading(false);
      setLoadingMore(false);
    }
  };

  useEffect(() => {
    void load(tab);
  }, [tab]);

  const restore = async (id: number): Promise<void> => {
    setBusy((current) => ({ ...current, [id]: true }));
    try {
      await fetchWrapper.post(`/api/admin/deleted-content/${tab}/${id}/restore`, {});
      toast.success(t('Content restored.'));
      await load(tab);
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setBusy((current) => ({ ...current, [id]: false }));
    }
  };

  const permanentlyDelete = async (item: DeletedBase): Promise<void> => {
    const { id } = item;
    setConfirmOpen(false);
    setBusy((current) => ({ ...current, [id]: true }));
    try {
      const response = await fetchWrapper.delete(`/api/admin/deleted-content/${tab}/${id}`) as { message: string };
      toast.success(response.message);
      await load(tab);
    } catch (err) {
      toast.error(getErrorMessage(err));
    } finally {
      setBusy((current) => ({ ...current, [id]: false }));
    }
  };

  const actions = (item: DeletedBase, downloadUrl?: string | null) => {
    const safeDownloadUrl = safeHttpsUrl(downloadUrl);

    return (
      <div className="flex flex-wrap gap-2">
        {safeDownloadUrl && (
          <Button asChild type="button" size="sm" variant="outline">
            <a href={safeDownloadUrl} download target="_blank" rel="noreferrer">
              <Download className="h-4 w-4" />
              {t('Download')}
            </a>
          </Button>
        )}
        <Button type="button" size="sm" variant="outline" disabled={busy[item.id] || item.can_restore === false} onClick={() => void restore(item.id)}>
          <RotateCcw className="h-4 w-4" />
          {t('Restore')}
        </Button>
        <Button type="button" size="sm" variant="destructive" disabled={busy[item.id]} onClick={() => { setConfirmTarget(item); setConfirmOpen(true); }}>
          <Trash2 className="h-4 w-4" />
          {(item.library_reference_count ?? 0) > 0 ? t('Remove saved access') : t('Delete forever')}
        </Button>
      </div>
    );
  };

  const renderContent = () => {
    if (loading) {
      return <p className="text-muted-foreground">{t('Loading...')}</p>;
    }

    if (items.length === 0) {
      return <p className="text-muted-foreground">{TABS.find((item) => item.value === tab)?.empty}</p>;
    }

    if (tab === 'media') {
      const media = items as DeletedMediaItem[];

      return (
        <MediaGrid
          items={media}
          getHref={() => null}
          renderActions={(item) => {
            const deleted = item as DeletedMediaItem;

            return (
              <div className="grid gap-2">
                <p className="text-xs text-muted-foreground">{t('Deleted :deleted_at', { deleted_at: formatDate(deleted.deleted_at) })}</p>
                {actions(deleted, deleted.download_url)}
              </div>
            );
          }}
        />
      );
    }

    if (tab === 'stories') {
      return (
        <StoryGrid
          items={items as DeletedStoryItem[]}
          getHref={() => null}
          renderActions={(story) => (
            <div className="grid gap-2">
              <p className="text-xs text-muted-foreground">{t('Deleted :deleted_at', { deleted_at: formatDate((story as DeletedStoryItem).deleted_at) })}</p>
              {actions(story as DeletedStoryItem)}
            </div>
          )}
        />
      );
    }

    if (tab === 'characters') {
      return (
        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
          {(items as DeletedCharacterItem[]).map((character) => (
            <Card key={character.id}>
              <CardHeader>
                <CardTitle className="text-base">{character.display_name}</CardTitle>
              </CardHeader>
              <CardContent className="grid gap-3 text-sm">
                {character.profile_picture?.thumbnail_url || character.profile_picture?.url ? (
                  <div className="aspect-video overflow-hidden rounded-md bg-muted">
                    <ProtectedImage
                      src={character.profile_picture.thumbnail_url ?? character.profile_picture.url ?? ''}
                      alt={character.display_name}
                      className="h-full w-full object-cover"
                    />
                  </div>
                ) : null}
                {character.description && <p className="line-clamp-3 text-muted-foreground">{character.description}</p>}
                <dl className="grid gap-1 text-xs text-muted-foreground">
                  <div className="flex justify-between gap-3">
                    <dt>{t('Owner')}</dt>
                    <dd className="truncate">{character.user.name ?? character.user.email ?? `#${character.user.id}`}</dd>
                  </div>
                  <div className="flex justify-between gap-3">
                    <dt>{t('Media')}</dt>
                    <dd>{character.media_count}</dd>
                  </div>
                  <div className="flex justify-between gap-3">
                    <dt>{t('Deleted')}</dt>
                    <dd>{formatDate(character.deleted_at)}</dd>
                  </div>
                </dl>
                {actions(character)}
              </CardContent>
            </Card>
          ))}
        </div>
      );
    }

    return (
      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        {(items as DeletedPostItem[]).map((post) => (
          <Card key={post.id}>
            <CardHeader>
              <CardTitle className="text-base">{t('Post #:id', { id: post.id })}</CardTitle>
            </CardHeader>
            <CardContent className="grid gap-3 text-sm">
              <p className="line-clamp-5 whitespace-pre-wrap">{post.body}</p>
              <dl className="grid gap-1 text-xs text-muted-foreground">
                <div className="flex justify-between gap-3">
                  <dt>{t('Author')}</dt>
                  <dd className="truncate">{post.author?.display_name ?? t('Unknown')}</dd>
                </div>
                <div className="flex justify-between gap-3">
                  <dt>{t('Engagement')}</dt>
                  <dd>{t(':reaction_count reactions · :comment_count comments', { reaction_count: post.reaction_count, comment_count: post.comment_count })}</dd>
                </div>
                <div className="flex justify-between gap-3">
                  <dt>{t('Deleted')}</dt>
                  <dd>{formatDate(post.deleted_at)}</dd>
                </div>
              </dl>
              {actions(post)}
            </CardContent>
          </Card>
        ))}
      </div>
    );
  };

  return (
    <AdminPage title={t('Deleted content')} description={t('Restore retained user-deleted content or permanently remove it.')}>
      <div className="flex flex-wrap gap-2" role="group" aria-label={t('Deleted content type')}>
        {TABS.map((item) => (
          <Button
            key={item.value}
            type="button"
            size="sm"
            variant={tab === item.value ? 'default' : 'outline'}
            aria-pressed={tab === item.value}
            onClick={() => setTab(item.value)}
          >
            {item.label}
          </Button>
        ))}
      </div>

      {renderContent()}

      <ConfirmDestructive
        open={confirmOpen}
        title={confirmRetained ? t('Remove saved access?') : t('Delete forever?')}
        description={confirmRetained
          ? t('Remove access from all saved Library items? Files remain retained until their last Library reference is removed.')
          : t('Permanently delete this item? This removes the retained record and cannot be undone.')}
        confirmLabel={confirmRetained ? t('Remove saved access') : t('Delete forever')}
        onConfirm={() => { if (confirmTarget) void permanentlyDelete(confirmTarget); }}
        onCancel={() => setConfirmOpen(false)}
      />

      {meta?.has_more && (
        <div className="mt-6 flex justify-center">
          <Button type="button" variant="outline" disabled={loadingMore} onClick={() => void load(tab, meta.current_page + 1)}>
            {loadingMore ? t('Loading...') : t('Load more')}
          </Button>
        </div>
      )}
      <Toaster position="top-right" richColors closeButton />
    </AdminPage>
  );
}

const mountEl = document.getElementById('admin-deleted-content');
if (mountEl) {
  createRoot(mountEl).render(<AdminDeletedContentPage />);
}
