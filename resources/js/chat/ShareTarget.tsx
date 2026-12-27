import { useEffect, useRef, useState } from 'react';

import { ATTACHMENT_BODY, chatApi } from '@/chat/api';
import { ChatPrivacy } from '@/chat/ChatPrivacy';
import { uploadAttachment } from '@/chat/Photos';
import type { ChatConversation } from '@/chat/types';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';

export function ShareTarget({ file, onUpload }: { file: File; onUpload: () => void }) {
  const [inbox, setInbox] = useState<ChatConversation[]>([]);
  const [cursor, setCursor] = useState<string | null>(null);
  const [selected, setSelected] = useState('');
  const [progress, setProgress] = useState('');
  const [error, setError] = useState('');
  const [attempt, setAttempt] = useState<{ photo: string; key: string }>();
  const [canceled, setCanceled] = useState(false);
  const upload = useRef<AbortController | null>(null);
  const recipient = inbox.find((thread) => thread.id === selected)?.other_user?.display_name;

  async function load(next: string | null) {
    try {
      const { data, next_cursor } = await chatApi.conversations(next);
      const available = data.filter((thread) => thread.may_send && thread.other_user);
      setInbox((previous) => next ? [...previous, ...available] : available);
      setCursor(next_cursor);
    } catch {
      setError(t('Could not load conversations.'));
    }
  }

  useEffect(() => { void load(null); }, []);

  async function send() {
    if (!recipient || progress) return;
    setError('');
    setCanceled(false);
    const controller = new AbortController();
    upload.current = attempt ? null : controller;
    let uploaded = !!attempt;
    try {
      const payload = attempt ?? { photo: await uploadAttachment(selected, file, setProgress, controller.signal), key: crypto.randomUUID() };
      // The file is uploaded: from here the same key must be retried, and cancelling could no longer stop delivery.
      upload.current = null;
      uploaded = true;
      setAttempt(payload);
      setProgress(t('Sending…'));
      await chatApi.send(selected, payload.key, ATTACHMENT_BODY, payload.photo);
      window.location.replace('/messages/' + encodeURIComponent(selected));
    } catch {
      upload.current = null;
      setProgress('');
      if (!uploaded && controller.signal.aborted) setCanceled(true);
      else setError(uploaded ? t('Could not confirm delivery. Retry here or check Messages.') : t('The upload stopped before sending. Check your connection and retry.'));
    }
  }

  return <section className="mx-auto max-w-md space-y-4 rounded-xl border p-5">
    <h1 className="text-xl font-semibold wrap-anywhere">{t('Share :name', { name: file.name })}</h1>
    <p className="text-sm">{t('Choose a conversation to send privately, or continue to your regular upload.')}</p>
    <label className="block">{t('Send privately to')}
      <select className="mt-1 block w-full rounded border bg-background p-2" value={selected} disabled={!!progress || !!attempt} onChange={(e) => setSelected(e.target.value)}>
        <option value="">{t('Choose a conversation')}</option>
        {inbox.map((thread) => <option key={thread.id} value={thread.id}>{thread.other_user?.display_name}</option>)}
      </select>
    </label>
    {cursor && <Button variant="ghost" onClick={() => void load(cursor)}>{t('More conversations')}</Button>}
    {recipient && <ChatPrivacy />}
    {progress && <p role="status">{progress}</p>}
    {canceled && <p role="status">{t('Upload canceled. No message sent.')}</p>}
    {error && <p role="alert">{error}</p>}
    <div className="flex flex-wrap gap-2">
      <Button className="h-auto min-h-11 max-w-full whitespace-normal wrap-anywhere" disabled={!recipient || !!progress} onClick={() => void send()}>{recipient ? t('Send to :recipient', { recipient }) : t('Send privately')}</Button>
      <Button variant="outline" disabled={!!progress || !!attempt} onClick={onUpload}>{t('Continue to upload')}</Button>
      {progress && progress !== t('Sending…') && <Button variant="outline" className="min-h-11" onClick={() => upload.current?.abort()}>{t('Cancel upload')}</Button>}
      {!progress && <Button variant="ghost" asChild><a href="/messages">{attempt ? t('Check messages') : t('Cancel')}</a></Button>}
    </div>
  </section>;
}
