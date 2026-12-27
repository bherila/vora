import { EyeOff, MessageCircle } from 'lucide-react';
import { useState } from 'react';
import { toast } from 'sonner';

import { ATTACHMENT_BODY, chatApi, ChatApiError } from '@/chat/api';
import type { ChatConversation } from '@/chat/types';
import { Button } from '@/components/ui/button';
import { fetchWrapper } from '@/fetchWrapper';
import { moduleEnabled } from '@/instance';
import { t } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import type { MediaItem } from '@/media/types';

type RestrictedItem = Pick<MediaItem, 'ulid' | 'type' | 'character_id' | 'title' | 'gallery_hidden' | 'review_requested'>;

/** `share` false leaves out Share privately where the page offers its own way to send it. */
export function GalleryRestriction({ item, share = true }: { item: RestrictedItem; share?: boolean }) {
  const [busy, setBusy] = useState(false);
  const [requested, setRequested] = useState(false);
  if (!item.gallery_hidden) return null;
  // Chat attachments come from the owner's own account uploads, never a persona's.
  const shareable = share && moduleEnabled('chat') && (item.type === 'photo' || item.type === 'video') && item.character_id === null;
  const requestReview = async () => {
    setBusy(true);
    try {
      const result = await fetchWrapper.postResponse(`/api/media/by-ulid/${item.ulid}/request-review`, {});
      if (result.ok) setRequested(true);
      else toast.error(t('Could not request review. Refresh this item and try again.'));
    } catch {
      toast.error(t('Could not reach the server. Please try again.'));
    } finally {
      setBusy(false);
    }
  };
  return (
    <div className="space-y-2">
      <div className="space-y-1 text-sm" role="status">
        <p className="font-medium"><EyeOff aria-hidden className="mr-1 inline" size={15} />{t('Hidden by admin')}</p>
        <p className="text-xs">{t('You and admins can see this upload.')}{shareable ? ` ${t('You can still share it in a private chat.')}` : ''}{' '}{t('If an admin clears it, your audience settings still apply.')}</p>
        {requested || item.review_requested
          ? <span>{t('Review requested')}</span>
          : <button type="button" disabled={busy} className="underline" onClick={() => void requestReview()}>{t('Request review')}</button>}
      </div>
      {shareable && <SharePrivately ulid={item.ulid} title={item.title} />}
    </div>
  );
}

type Stage =
  | { step: 'closed' }
  | { step: 'loading' }
  | { step: 'choose'; threads: ChatConversation[]; cursor: string | null }
  | { step: 'confirm'; threads: ChatConversation[]; cursor: string | null; thread: ChatConversation; key: string }
  | { step: 'sent'; thread: ChatConversation };

function recipientName(thread: ChatConversation): string {
  return thread.other_user?.display_name ?? t('this person');
}

/** Send a hidden upload to one accepted conversation. Sending leaves the gallery audience unchanged. */
function SharePrivately({ ulid, title }: { ulid: string; title: string | null }) {
  const [stage, setStage] = useState<Stage>({ step: 'closed' });
  const [sending, setSending] = useState(false);
  const [error, setError] = useState('');
  const name = title ? t('“:title”', { title }) : t('this upload');

  async function load(cursor: string | null, previous: ChatConversation[] = []): Promise<void> {
    setError('');
    if (!cursor) setStage({ step: 'loading' });
    try {
      const { data, next_cursor } = await chatApi.conversations(cursor);
      const threads = [...previous, ...data.filter((thread) => thread.may_send && thread.other_user)];
      setStage({ step: 'choose', threads, cursor: next_cursor });
    } catch {
      setError(t('Could not load conversations.'));
      if (!cursor) setStage({ step: 'closed' });
    }
  }

  async function send(thread: ChatConversation, key: string): Promise<void> {
    setSending(true);
    setError('');
    try {
      await chatApi.send(thread.id, key, ATTACHMENT_BODY, ulid);
      setStage({ step: 'sent', thread });
    } catch (caught) {
      // A retry keeps the same key, so a lost response cannot send this upload twice.
      if (caught instanceof ChatApiError && caught.status === 404) setError(t('This upload cannot be shared in a chat.'));
      else if (caught instanceof ChatApiError && caught.status === 422) setError(t('You can no longer send messages to :thread.', { thread: recipientName(thread) }));
      else setError(t('Could not confirm delivery. Retry, or check Messages before sending again.'));
    } finally {
      setSending(false);
    }
  }

  if (stage.step === 'closed') {
    return <div className="space-y-1">
      <Button type="button" variant="outline" className="min-h-11" onClick={() => void load(null)}>
        <MessageCircle aria-hidden />{t('Share privately')}
      </Button>
      {error && <p role="alert" className="text-xs text-destructive">{error}</p>}
    </div>;
  }
  if (stage.step === 'loading') return <p role="status" className="text-xs text-muted-foreground">{t('Loading conversations…')}</p>;
  if (stage.step === 'sent') {
    return <p role="status" className="text-xs">
      {tx('Sent to :thread. The gallery audience is unchanged. <a>Open conversation</a>', { thread: recipientName(stage.thread), a: (text) => <a className="underline" href={'/messages/' + encodeURIComponent(stage.thread.id)}>{text}</a> })}
    </p>;
  }

  const close = <Button type="button" variant="ghost" className="min-h-11" disabled={sending} onClick={() => { setError(''); setStage({ step: 'closed' }); }}>{t('Cancel')}</Button>;

  if (stage.step === 'confirm') {
    const other = recipientName(stage.thread);
    return <div className="space-y-2 rounded border p-3 text-sm">
      <p className="font-medium wrap-anywhere">{t('Send :name privately?', { name })}</p>
      <p className="text-xs">{t('Only you and :other see the message unless it is reported. Sharing leaves the gallery audience unchanged.', { other })}</p>
      {error && <p role="alert" className="text-xs text-destructive">{error}</p>}
      <div className="flex flex-wrap gap-2">
        <Button type="button" className="h-auto min-h-11 max-w-full whitespace-normal wrap-anywhere" disabled={sending} onClick={() => void send(stage.thread, stage.key)}>
          {sending ? t('Sending…') : error ? t('Retry sending to :other', { other }) : t('Send to :other', { other })}
        </Button>
        {error
          ? <Button type="button" variant="ghost" className="min-h-11" asChild><a href="/messages">{t('Check messages')}</a></Button>
          : <>
            <Button type="button" variant="outline" className="min-h-11" disabled={sending} onClick={() => setStage({ step: 'choose', threads: stage.threads, cursor: stage.cursor })}>{t('Change recipient')}</Button>
            {close}
          </>}
      </div>
    </div>;
  }

  return <div className="space-y-2 rounded border p-3 text-sm">
    <p className="text-xs wrap-anywhere">{t('Choose an accepted conversation for :name.', { name })}</p>
    {stage.threads.length === 0 && !stage.cursor && <p className="text-xs text-muted-foreground">{t('You have no conversations you can send to yet.')}</p>}
    <ul className="grid gap-1">
      {stage.threads.map((thread) => <li key={thread.id}>
        <Button type="button" variant="outline" className="h-auto min-h-11 w-full justify-start whitespace-normal wrap-anywhere"
          onClick={() => setStage({ step: 'confirm', threads: stage.threads, cursor: stage.cursor, thread, key: crypto.randomUUID() })}>
          {recipientName(thread)}
        </Button>
      </li>)}
    </ul>
    {error && <p role="alert" className="text-xs text-destructive">{error}</p>}
    <div className="flex flex-wrap gap-2">
      {stage.cursor && <Button type="button" variant="ghost" className="min-h-11" onClick={() => void load(stage.cursor, stage.threads)}>{t('More conversations')}</Button>}
      {close}
    </div>
  </div>;
}
