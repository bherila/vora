import { Trash2 } from 'lucide-react';
import { type FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';

import { Avatar } from '@/components/avatar';
import { RestrictionNotice } from '@/components/restriction-notice';
import { AlertDialog, AlertDialogAction, AlertDialogCancel, AlertDialogContent, AlertDialogDescription, AlertDialogFooter, AlertDialogHeader, AlertDialogTitle } from '@/components/ui/alert-dialog';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { formatLocale, t } from '@/lib/i18n';
import { COMMENT_THREAD_POLL_MS, useAdaptivePolling } from '@/lib/useAdaptivePolling';
import { activeRestriction } from '@/restrictions';
import { useProfileSetupGate } from '@/user/profile-setup-gate';

import { CommentApiError, communityApi, type DiscussionTarget } from './api';
import type { PostComment } from './types';

interface CommentThreadProps {
  postId: DiscussionTarget;
  initialCount: number;
  enabled?: boolean;
}

function formatDate(value: string | null): string {
  if (!value) return '';
  return new Intl.DateTimeFormat(formatLocale(), { dateStyle: 'medium', timeStyle: 'short' }).format(new Date(value));
}

export function CommentThread({ postId, initialCount, enabled = true }: CommentThreadProps) {
  const commentRestriction = activeRestriction('comment.create');
  const [comments, setComments] = useState<PostComment[]>([]);
  const [body, setBody] = useState('');
  const [replyTo, setReplyTo] = useState<PostComment | null>(null);
  const [loading, setLoading] = useState(true);
  const [saving, setSaving] = useState(false);
  const [pendingDelete, setPendingDelete] = useState<PostComment | null>(null);
  const [accessible, setAccessible] = useState(true);
  const { gate, dialog: profileSetupDialog } = useProfileSetupGate(t('Post comment'));
  const etagRef = useRef<string | null>(null);
  const draftRevisionRef = useRef(0);

  const load = useCallback(async (showLoading = false): Promise<void> => {
    if (showLoading) setLoading(true);
    try {
      const response = await communityApi.comments(postId, etagRef.current);
      etagRef.current = response.etag;
      if (response.changed) setComments(response.data ?? []);
    } catch (error) {
      if (error instanceof CommentApiError && [401, 403, 404].includes(error.status)) {
        etagRef.current = null;
        setComments([]);
        setAccessible(false);
        return;
      }
      throw error;
    } finally {
      if (showLoading) setLoading(false);
    }
  }, [postId]);

  useEffect(() => {
    etagRef.current = null;
    setComments([]);
    setAccessible(true);
  }, [postId]);

  useEffect(() => {
    if (!enabled || !accessible) return;
    void load(true).catch((error: unknown) => {
      toast.error(typeof error === 'string' ? error : t('Could not load comments.'));
    });
  }, [accessible, enabled, load]);

  useAdaptivePolling({
    enabled: enabled && accessible,
    intervalMs: COMMENT_THREAD_POLL_MS,
    onPoll: load,
    group: 'comment-threads',
    maxGroupPollers: 3,
  });

  const refreshAfterMutation = async (): Promise<void> => {
    try {
      await load();
    } catch {
      toast.error(t('Your change was saved, but comments could not be refreshed.'));
    }
  };

  const submit = (event: FormEvent<HTMLFormElement>): void => {
    event.preventDefault();
    if (!body.trim()) return;
    if (typeof postId === 'string') void send(body, replyTo);
    else gate(() => send(body, replyTo));
  };

  const send = async (submittedBody: string, replyingTo: typeof replyTo): Promise<void> => {
    const submittedRevision = draftRevisionRef.current;
    const trimmed = submittedBody.trim();
    setSaving(true);
    try {
      const created = await communityApi.comment(postId, trimmed, replyingTo?.id ?? null);
      setComments((current) => [...current, created]);
      // Posting must not discard a follow-up draft or reply choice made in flight.
      setBody((current) => current === submittedBody ? '' : current);
      if (draftRevisionRef.current === submittedRevision) setReplyTo(null);
      // Refresh directly rather than through the bounded poll slot: a fourth
      // open feed card may not own a scheduled slot, but its local write must
      // still reconcile immediately.
      await refreshAfterMutation();
    } catch (err) {
      toast.error(typeof err === 'string' ? err : t('Could not add comment.'));
    } finally {
      setSaving(false);
    }
  };

  const confirmDelete = async (): Promise<void> => {
    const comment = pendingDelete;
    if (!comment) return;
    setPendingDelete(null);
    try {
      await communityApi.deleteComment(postId, comment.id);
      toast.success(t('Comment deleted.'));
      await refreshAfterMutation();
    } catch (err) {
      toast.error(typeof err === 'string' ? err : t('Could not delete comment.'));
    }
  };

  const roots = comments.filter((comment) => comment.parent_id === null);
  const repliesFor = (parentId: number): PostComment[] => comments.filter((comment) => comment.parent_id === parentId);

  const row = (comment: PostComment, reply = false) => (
    <div key={comment.id} className={reply ? 'ml-4 rounded-md border border-border p-3' : 'space-y-2 rounded-md border border-border p-3'}>
      <div className="flex items-start justify-between gap-2">
        <div className="flex min-w-0 items-start gap-2">
          <Avatar name={comment.deleted ? t('Deleted comment') : comment.author?.display_name ?? t('Deleted user')} src={comment.author?.avatar_url} crop={comment.author?.avatar_crop} sizeClassName="h-7 w-7" />
          <div className="min-w-0">
            <p className="text-sm font-medium">{comment.deleted ? t('Deleted comment') : comment.author?.display_name ?? t('Deleted user')}</p>
            {!comment.deleted && <p className="whitespace-pre-wrap text-sm">{comment.body}</p>}
            <p className="text-xs text-muted-foreground">{formatDate(comment.created_at)}</p>
          </div>
        </div>
        {comment.can_delete && <Button type="button" size="sm" variant="ghost" onClick={() => setPendingDelete(comment)} title={t('Delete comment')}><Trash2 className="h-4 w-4" /></Button>}
      </div>
      {!reply && !comment.deleted && !commentRestriction && <Button type="button" size="sm" variant="ghost" onClick={() => { draftRevisionRef.current += 1; setReplyTo(comment); }}>{t('Reply')}</Button>}
      {!reply && repliesFor(comment.id).map((child) => row(child, true))}
    </div>
  );

  if (!enabled) return null;

  if (!accessible) {
    return (
      <div className="border-t border-border pt-4">
        <p className="text-sm text-muted-foreground">{t('Comments are no longer available.')}</p>
      </div>
    );
  }

  return (
    <div className="space-y-4 border-t border-border pt-4">
      {/* An empty thread needs no notice: the composer invites the first comment. */}
      {loading ? <p className="text-sm text-muted-foreground">{t('Loading comments...')}</p> : comments.length === 0
        ? initialCount > 0 && <p className="text-sm text-muted-foreground">{t('No visible comments.')}</p>
        : <div className="space-y-3">{roots.map((comment) => row(comment))}</div>}
      {commentRestriction ? (
        <RestrictionNotice restriction={commentRestriction} />
      ) : (
        <form className="space-y-2" onSubmit={submit}>
          {replyTo && <div className="flex items-center justify-between rounded-md bg-muted px-3 py-2 text-sm"><span>{replyTo.author ? t('Replying to :name', { name: replyTo.author.display_name }) : t('Replying to comment')}</span><Button type="button" size="sm" variant="ghost" onClick={() => { draftRevisionRef.current += 1; setReplyTo(null); }}>{t('Cancel')}</Button></div>}
          <Textarea value={body} onChange={(event) => { draftRevisionRef.current += 1; setBody(event.target.value); }} placeholder={comments.length === 0 ? t('Be the first to comment…') : t('Add a comment…')} aria-label={t('Comment')} rows={3} />
          <Button type="submit" disabled={saving || body.trim().length === 0}>{saving ? t('Posting...') : t('Post comment')}</Button>
        </form>
      )}
      <AlertDialog open={pendingDelete !== null} onOpenChange={(open) => { if (!open) setPendingDelete(null); }}>
        <AlertDialogContent><AlertDialogHeader><AlertDialogTitle>{t('Delete this comment?')}</AlertDialogTitle><AlertDialogDescription>{t('Your contribution will be removed. Replies by other people will remain.')}</AlertDialogDescription></AlertDialogHeader><AlertDialogFooter><AlertDialogCancel>{t('Cancel')}</AlertDialogCancel><AlertDialogAction onClick={() => void confirmDelete()}>{t('Delete')}</AlertDialogAction></AlertDialogFooter></AlertDialogContent>
      </AlertDialog>
      {profileSetupDialog}
    </div>
  );
}
