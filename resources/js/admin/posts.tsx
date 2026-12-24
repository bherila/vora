import { useCallback, useEffect, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { AdminPage } from '@/admin/AdminPage';
import type { ReviewAction } from '@/admin/mediaReview';
import { emptyReviewText, type RejectCopy, ReviewControls, ReviewListState } from '@/admin/ReviewControls';
import { statusLabel } from '@/admin/status-labels';
import { readUrlFilter, writeUrlFilter } from '@/admin/url-filters';
import type { CommunityPost, PostComment } from '@/community/types';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';
import type { ModerationStatusValue, PageMeta } from '@/media/types';

type StatusFilter = 'pending' | 'approved' | 'rejected' | 'all';
type ReviewTab = 'posts' | 'comments';

interface AdminPost extends CommunityPost {
  moderation_status: ModerationStatusValue;
  moderation_notes: string | null;
}

interface AdminComment extends PostComment {
  post: {
    id: number;
    ulid: string;
    body: string;
    author: { id: number; display_name: string } | null;
  } | null;
  moderation_status: ModerationStatusValue;
  moderation_notes: string | null;
}

interface PagedResponse<T> {
  success: boolean;
  data: T[];
  meta?: PageMeta;
}

const FILTERS: StatusFilter[] = ['pending', 'approved', 'rejected', 'all'];
const TABS: ReviewTab[] = ['posts', 'comments'];

const REJECT_COPY: Record<ReviewTab, RejectCopy> = {
  posts: {
    title: t('Reject this post?'),
    description: t('Rejection hides the post and its comments from everyone except its author. No placeholder is left in the feed.'),
  },
  comments: {
    title: t('Reject this comment?'),
    description: t('Rejection hides the comment and the replies under it. Only the author of the comment can still see it. No placeholder is left in the discussion.'),
  },
};

function badgeVariant(status: ModerationStatusValue): 'secondary' | 'outline' | 'destructive' {
  if (status === 'approved') return 'secondary';
  if (status === 'rejected') return 'destructive';
  return 'outline';
}

export function AdminPostsPage() {
  const [tab, setTab] = useState<ReviewTab>(() => readUrlFilter('tab', TABS, 'posts'));
  const [filter, setFilter] = useState<StatusFilter>(() => readUrlFilter('status', FILTERS, 'pending'));
  const [posts, setPosts] = useState<AdminPost[]>([]);
  const [comments, setComments] = useState<AdminComment[]>([]);
  const [loading, setLoading] = useState(true);
  const [page, setPage] = useState(1);
  const [hasMore, setHasMore] = useState(false);
  const [loadingMore, setLoadingMore] = useState(false);
  const [notes, setNotes] = useState<Record<string, string>>({});
  const [busy, setBusy] = useState<Record<string, boolean>>({});

  const endpoint = tab === 'posts' ? '/api/admin/posts' : '/api/admin/post-comments';

  const load = useCallback(async (nextPage = 1): Promise<void> => {
    if (nextPage > 1) {
      setLoadingMore(true);
    } else {
      setLoading(true);
    }
    try {
      const params = new URLSearchParams({ page: String(nextPage) });
      if (filter !== 'all') params.set('status', filter);
      const response = await fetchWrapper.get(`${endpoint}?${params.toString()}`) as PagedResponse<AdminPost | AdminComment>;
      if (tab === 'posts') {
        const rows = response.data as AdminPost[];
        setPosts((current) => nextPage > 1 ? [...current, ...rows] : rows);
      } else {
        const rows = response.data as AdminComment[];
        setComments((current) => nextPage > 1 ? [...current, ...rows] : rows);
      }
      setPage(nextPage);
      setHasMore(response.meta?.has_more ?? false);
    } catch (err) {
      toast.error(typeof err === 'string' ? err : t('Could not load moderation queue.'));
    } finally {
      setLoading(false);
      setLoadingMore(false);
    }
  }, [endpoint, filter, tab]);

  useEffect(() => {
    void load();
  }, [load]);

  const chooseTab = (value: ReviewTab): void => {
    writeUrlFilter('tab', value, 'posts');
    if (value !== tab) setLoading(true);
    setTab(value);
  };

  const chooseFilter = (value: StatusFilter): void => {
    writeUrlFilter('status', value, 'pending');
    if (value !== filter) setLoading(true);
    setFilter(value);
  };

  const moderate = async (type: ReviewTab, id: number, action: ReviewAction, note: string): Promise<void> => {
    const key = `${type}-${id}`;
    setBusy((current) => ({ ...current, [key]: true }));
    try {
      const url = type === 'posts' ? `/api/admin/posts/${id}/moderate` : `/api/admin/post-comments/${id}/moderate`;
      await fetchWrapper.post(url, { action, notes: note.trim() || null });
      toast.success(type === 'posts'
        ? action === 'approve' ? t('Post approved.') : t('Post rejected.')
        : action === 'approve' ? t('Comment approved.') : t('Comment rejected.'));
      setNotes((current) => ({ ...current, [key]: '' }));
      await load();
    } catch (err) {
      toast.error(typeof err === 'string' ? err : t('Moderation failed.'));
    } finally {
      setBusy((current) => ({ ...current, [key]: false }));
    }
  };

  return (
    <AdminPage title={t('Posts review')} description={t('Review live community posts and comments.')}>
      <div className="flex flex-wrap gap-2">
        <Button type="button" size="sm" aria-pressed={tab === 'posts'} variant={tab === 'posts' ? 'default' : 'outline'} onClick={() => chooseTab('posts')}>{t('Posts')}</Button>
        <Button type="button" size="sm" aria-pressed={tab === 'comments'} variant={tab === 'comments' ? 'default' : 'outline'} onClick={() => chooseTab('comments')}>{t('Comments')}</Button>
      </div>
      <div className="flex flex-wrap gap-2">
        {FILTERS.map((value) => (
          <Button key={value} type="button" size="sm" aria-pressed={filter === value} variant={filter === value ? 'default' : 'outline'} onClick={() => chooseFilter(value)}>
            {statusLabel(value)}
          </Button>
        ))}
      </div>
      <ReviewListState loading={loading} empty={(tab === 'posts' ? posts : comments).length === 0} emptyText={emptyReviewText(tab, filter)}>
      {tab === 'posts' ? (
        <div className="grid gap-4 md:grid-cols-2">
          {posts.map((post) => {
            const key = `posts-${post.id}`;
            return (
              <Card key={post.id}>
                <CardHeader>
                  <CardTitle className="flex items-center justify-between gap-3 text-base">
                    <span>{post.author?.display_name ?? t('Unknown')}</span>
                    <Badge variant={badgeVariant(post.moderation_status)}>{statusLabel(post.moderation_status)}</Badge>
                  </CardTitle>
                </CardHeader>
                <CardContent className="space-y-3">
                  <p className="whitespace-pre-wrap text-sm">{post.body}</p>
                  <p className="text-xs text-muted-foreground">{post.discoverable ? t(':audience · :reaction_count reactions · :comment_count comments', { audience: post.audience, reaction_count: post.reaction_count, comment_count: post.comment_count }) : t(':audience · unlisted · :reaction_count reactions · :comment_count comments', { audience: post.audience, reaction_count: post.reaction_count, comment_count: post.comment_count })}</p>
                  {post.attachments.length > 0 && (
                    <p className="text-xs text-muted-foreground">{t('Attachments: :attachments', { attachments: post.attachments.map((attachment) => attachment.label).join(', ') })}</p>
                  )}
                  {post.moderation_notes && <p className="text-xs">{t('Notes: :moderation_notes', { moderation_notes: post.moderation_notes })}</p>}
                  <ReviewControls
                    busy={busy[key] === true}
                    canApprove
                    note={notes[key] ?? ''}
                    onNoteChange={(note) => setNotes((current) => ({ ...current, [key]: note }))}
                    onReview={(action, note) => moderate('posts', post.id, action, note)}
                    reject={REJECT_COPY.posts}
                  />
                  <Button type="button" size="sm" variant="outline" asChild>
                    <a href={`/p/${post.ulid}`}>{t('Open post')}</a>
                  </Button>
                </CardContent>
              </Card>
            );
          })}
        </div>
      ) : (
        <div className="grid gap-4 md:grid-cols-2">
          {comments.map((comment) => {
            const key = `comments-${comment.id}`;
            return (
              <Card key={comment.id}>
                <CardHeader>
                  <CardTitle className="flex items-center justify-between gap-3 text-base">
                    <span>{comment.author?.display_name ?? t('Unknown')}</span>
                    <Badge variant={badgeVariant(comment.moderation_status)}>{statusLabel(comment.moderation_status)}</Badge>
                  </CardTitle>
                </CardHeader>
                <CardContent className="space-y-3">
                  <p className="whitespace-pre-wrap text-sm">{comment.body}</p>
                  {comment.post && <p className="line-clamp-2 text-xs text-muted-foreground">{t('On: :body', { body: comment.post.body })}</p>}
                  {comment.moderation_notes && <p className="text-xs">{t('Notes: :moderation_notes', { moderation_notes: comment.moderation_notes })}</p>}
                  <ReviewControls
                    busy={busy[key] === true}
                    canApprove
                    note={notes[key] ?? ''}
                    onNoteChange={(note) => setNotes((current) => ({ ...current, [key]: note }))}
                    onReview={(action, note) => moderate('comments', comment.id, action, note)}
                    reject={REJECT_COPY.comments}
                  />
                  {comment.post && (
                    <Button type="button" size="sm" variant="outline" asChild>
                      <a href={`/p/${comment.post.ulid}`}>{t('Open post')}</a>
                    </Button>
                  )}
                </CardContent>
              </Card>
            );
          })}
        </div>
      )}
      </ReviewListState>
      {hasMore && (
        <div className="flex justify-center">
          <Button type="button" variant="outline" disabled={loadingMore} onClick={() => void load(page + 1)}>
            {loadingMore ? t('Loading...') : t('Load more')}
          </Button>
        </div>
      )}
      <Toaster position="top-right" richColors closeButton />
    </AdminPage>
  );
}

const mountEl = document.getElementById('admin-posts');
if (mountEl) createRoot(mountEl).render(<AdminPostsPage />);
