import { useState } from 'react';

import { chatApi } from '@/chat/api';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';

export function RequestChat({ id, name }: { id: string; name: string }) {
  const [status, setStatus] = useState('');
  if (status === 'incoming') return <a href="/messages" className="underline">{t('Respond to message request')}</a>;
  if (status === 'pending') return <span role="status" className="text-sm">{t('Message request sent')}</span>;

  return <div className="flex flex-wrap items-center gap-2">
    <Button variant="outline" className="h-auto min-h-11 max-w-full whitespace-normal wrap-anywhere" disabled={status === 'busy'} onClick={async () => {
      setStatus('busy');
      try {
        const { data } = await chatApi.connection(id, 'ask');
        if (data.conversation) window.location.assign(`/messages/${encodeURIComponent(data.conversation)}`);
        else setStatus(data.status ?? 'error');
      } catch {
        setStatus('error');
      }
    }}>{t('Chat with :name', { name })}</Button>
    <span className="text-xs text-muted-foreground" role="status">{status === 'error' ? t('Messaging unavailable.') : t('Opens chat or sends a request without text or photos.')}</span>
  </div>;
}
