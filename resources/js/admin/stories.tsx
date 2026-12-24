import { useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { AdminPage } from '@/admin/AdminPage';
import type { ReviewAction } from '@/admin/mediaReview';
import { emptyReviewText, type RejectCopy, ReviewControls, ReviewListState } from '@/admin/ReviewControls';
import { statusLabel } from '@/admin/status-labels';
import { readUrlFilter, writeUrlFilter } from '@/admin/url-filters';
import { Button } from '@/components/ui/button';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';

interface AdminStory {
  id: number;
  ulid: string;
  title: string;
  type: string;
  status: string;
  audience: string;
  discoverable: boolean;
  owner: { id: number; display_name: string } | null;
  moderation_status: 'pending' | 'approved' | 'rejected';
  moderation_notes: string | null;
  node_count: number | null;
}

const STATUS_FILTERS = ['pending', 'approved', 'rejected', 'all'] as const;
type StatusFilter = (typeof STATUS_FILTERS)[number];

function badgeClass(status: string): string {
  if (status === 'approved') return 'bg-green-100 text-green-800 dark:bg-green-900/40 dark:text-green-200';
  if (status === 'rejected') return 'bg-red-100 text-red-800 dark:bg-red-900/40 dark:text-red-200';
  return 'bg-amber-100 text-amber-800 dark:bg-amber-900/40 dark:text-amber-200';
}

const REJECT_COPY: RejectCopy = {
  title: t('Reject this story?'),
  description: t('Rejection takes the story away from its readers. Its author still sees it, marked as rejected, and readers get it back only after it is approved again.'),
};

interface PaginationMeta {
  current_page: number;
  last_page: number;
  has_more: boolean;
}

export function AdminStoriesPage() {
  const [stories, setStories] = useState<AdminStory[]>([]);
  const [filter, setFilter] = useState<StatusFilter>(() => readUrlFilter('status', STATUS_FILTERS, 'pending'));
  const [loading, setLoading] = useState(true);
  const [busyId, setBusyId] = useState<number | null>(null);
  const [notes, setNotes] = useState<Record<number, string>>({});
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(false);
  const [loadingMore, setLoadingMore] = useState(false);

  // Page 1 replaces the list (filter change / after a moderation action);
  // higher pages append via the "Load more" control.
  const load = async (status: StatusFilter, nextPage: number): Promise<void> => {
    const params = new URLSearchParams({ page: String(nextPage) });
    if (status !== 'all') params.set('status', status);
    if (nextPage > 1) setLoadingMore(true);
    else setLoading(true);
    try {
      const response = await fetchWrapper.get(`/api/admin/stories?${params.toString()}`) as { data: AdminStory[]; meta?: PaginationMeta };
      setStories((prev) => (nextPage === 1 ? response.data ?? [] : [...prev, ...(response.data ?? [])]));
      setHasMore(response.meta?.has_more ?? false);
      setPage(nextPage);
    } catch (e) {
      toast.error(typeof e === 'string' ? e : t('Could not load stories.'));
    } finally {
      setLoading(false);
      setLoadingMore(false);
    }
  };
  useEffect(() => { void load(filter, 1); }, [filter]);

  const chooseFilter = (value: StatusFilter): void => {
    writeUrlFilter('status', value, 'pending');
    if (value !== filter) setLoading(true);
    setFilter(value);
  };

  const moderate = async (story: AdminStory, action: ReviewAction, note: string): Promise<void> => {
    setBusyId(story.id);
    try {
      await fetchWrapper.post(`/api/admin/stories/${story.id}/moderate`, { action, notes: note.trim() || null });
      toast.success(action === 'approve' ? t('Story approved.') : t('Story rejected.'));
      setNotes((current) => ({ ...current, [story.id]: '' }));
      await load(filter, 1);
    } catch (e) {
      toast.error(typeof e === 'string' ? e : t('Could not moderate story.'));
    } finally {
      setBusyId(null);
    }
  };

  return (
    <AdminPage title={t('Story review')}>

      <div className="flex flex-wrap gap-2">
        {STATUS_FILTERS.map((f) => (
          <Button key={f} type="button" size="sm" aria-pressed={filter === f} variant={filter === f ? 'default' : 'outline'} onClick={() => chooseFilter(f)}>
            {statusLabel(f)}
          </Button>
        ))}
      </div>

      <ReviewListState loading={loading} empty={stories.length === 0} emptyText={emptyReviewText('stories', filter)}>
        <Table>
          <TableHeader>
            <TableRow>
              <TableHead>{t('Title')}</TableHead>
              <TableHead>{t('Owner')}</TableHead>
              <TableHead>{t('Type')}</TableHead>
              <TableHead>{t('Status')}</TableHead>
              <TableHead>{t('Review')}</TableHead>
              <TableHead>{t('Actions')}</TableHead>
            </TableRow>
          </TableHeader>
          <TableBody>
            {stories.map((story) => (
              <TableRow key={story.id}>
                <TableCell>
                  <a className="underline underline-offset-4" href={`/s/${story.ulid}`} target="_blank" rel="noopener noreferrer">{story.title}</a>
                </TableCell>
                <TableCell>{story.owner?.display_name ?? '—'}</TableCell>
                <TableCell>{story.type === 'cyoa' ? t('Adventure (:node_count)', { node_count: story.node_count ?? 0 }) : t('Long form')}</TableCell>
                <TableCell>{statusLabel(story.status)}</TableCell>
                <TableCell>
                  <span className={`rounded px-2 py-0.5 text-xs ${badgeClass(story.moderation_status)}`}>{statusLabel(story.moderation_status)}</span>
                  {story.moderation_notes && <p className="mt-1 text-xs text-muted-foreground">{t('Notes: :moderation_notes', { moderation_notes: story.moderation_notes })}</p>}
                </TableCell>
                <TableCell>
                  <div className="grid min-w-56 gap-2">
                    <ReviewControls
                      busy={busyId === story.id}
                      canApprove={story.moderation_status !== 'approved'}
                      canReject={story.moderation_status !== 'rejected'}
                      note={notes[story.id] ?? ''}
                      onNoteChange={(note) => setNotes((current) => ({ ...current, [story.id]: note }))}
                      onReview={(action, note) => moderate(story, action, note)}
                      reject={REJECT_COPY}
                    />
                  </div>
                </TableCell>
              </TableRow>
            ))}
          </TableBody>
        </Table>
      </ReviewListState>

      {hasMore && (
        <div className="flex justify-center">
          <Button type="button" variant="outline" disabled={loadingMore} onClick={() => void load(filter, page + 1)}>
            {loadingMore ? t('Loading…') : t('Load more')}
          </Button>
        </div>
      )}
      <Toaster position="top-right" richColors closeButton />
    </AdminPage>
  );
}

const mount = document.getElementById('admin-stories');
if (mount) createRoot(mount).render(<AdminStoriesPage />);
