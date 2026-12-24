import { ArrowLeft, MessageCircle, RefreshCw, Send } from 'lucide-react';
import { type FormEvent, type ReactNode, useCallback, useEffect, useMemo, useRef, useState } from 'react';

import { ATTACHMENT_BODY, chatApi, ChatApiError } from '@/chat/api';
import { ChatPrivacy } from '@/chat/ChatPrivacy';
import { AttachPhoto, PrivatePhoto, type SendOutcome, uploadAttachment } from '@/chat/Photos';
import type { ChatConversation, ChatMessage } from '@/chat/types';
import { Avatar } from '@/components/avatar';
import { BROWSING_PAGE_WIDTH } from '@/components/page-width';
import { ReportButton } from '@/components/report-button';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { moduleEnabled } from '@/instance';
import { formatLocale, t, tc } from '@/lib/i18n';
import {
  ACTIVE_THREAD_POLL_MS,
  INBOX_POLL_MS,
  useAdaptivePolling,
} from '@/lib/useAdaptivePolling';
import { useOnline } from '@/lib/useOnline';
import { WindowedTileList } from '@/media/WindowedTileList';

const CONVERSATION_PATH = /^\/messages\/([0-9A-HJKMNP-TV-Z]{26})$/i;

function Reveal({ thread, id, onView }: { thread: string; id: string; onView: (thread: string, id: string) => Promise<void> }) {
  const element = useRef<HTMLButtonElement>(null);
  const [retry, setRetry] = useState(false);
  const open = useCallback(() => {
    void onView(thread, id).catch(() => setRetry(true));
  }, [thread, id, onView]);

  useEffect(() => {
    if (!element.current || typeof IntersectionObserver === 'undefined') return;
    let visible = false;
    function check() {
      if (visible && document.visibilityState === 'visible') {
        visible = false;
        observer.disconnect();
        open();
      }
    }
    const observer = new IntersectionObserver(([entry]) => {
      visible = entry?.isIntersecting === true;
      check();
    });
    observer.observe(element.current);
    document.addEventListener('visibilitychange', check);
    return () => {
      observer.disconnect();
      document.removeEventListener('visibilitychange', check);
    };
  }, [open]);

  return <button type="button" ref={element} onClick={open}>{retry ? t('Retry opening message') : t('Open private message')}</button>;
}

function MessageFrame({ expanded, mine, close, children }: { expanded: boolean; mine: boolean; close: () => void; children: ReactNode }) {
  if (!expanded) return <li className={mine ? 'flex justify-end' : 'flex justify-start'}>{children}</li>;
  return <li><Dialog open onOpenChange={(open) => { if (!open) close(); }}>
    <DialogContent className="max-h-[90dvh] overflow-y-auto sm:max-w-2xl">
      <DialogTitle>{mine ? t('Your upload') : t('Shared with you')}</DialogTitle>
      <DialogDescription className="sr-only">{t('Private conversation attachment')}</DialogDescription>
      {children}
    </DialogContent>
  </Dialog></li>;
}

// Refresh recent messages every poll and rotate through older pages without
// increasing the size or frequency of the request.
export function watchedIds(ids: string[], offset: number, selected: string | null): string[] {
  if (ids.length <= 100) return ids;
  const recent = ids.slice(-49);
  const history = ids.slice(0, -49);
  const start = offset % history.length;
  return [...new Set([...recent, ...history.slice(start, start + 50), ...(selected ? [selected] : [])])];
}

function initialConversationId(): string | null {
  return window.location.pathname.match(CONVERSATION_PATH)?.[1] ?? null;
}

function displayTime(value: string): string {
  const date = new Date(value);
  return Number.isNaN(date.getTime())
    ? ''
    : new Intl.DateTimeFormat(formatLocale(), { dateStyle: 'short', timeStyle: 'short' }).format(date);
}

function mergeMessages(current: ChatMessage[], incoming: ChatMessage[]): ChatMessage[] {
  const byId = new Map(current.map((message) => [message.id, message]));
  const optimisticByClient = new Map(
    current
      .filter((message) => message.client_message_id !== null)
      .map((message) => [message.client_message_id, message.id]),
  );

  for (const message of incoming) {
    const optimisticId = message.client_message_id
      ? optimisticByClient.get(message.client_message_id)
      : undefined;
    if (optimisticId && optimisticId !== message.id) byId.delete(optimisticId);
    byId.set(message.id, { ...message, local_status: 'sent' });
  }

  return [...byId.values()].sort((first, second) => (
    first.created_at.localeCompare(second.created_at) || first.id.localeCompare(second.id)
  ));
}

function updateConversation(
  conversations: ChatConversation[],
  updated: ChatConversation,
): ChatConversation[] {
  const remaining = conversations.filter((conversation) => conversation.id !== updated.id);
  return [updated, ...remaining].sort((first, second) => (
    second.last_activity_at.localeCompare(first.last_activity_at) || second.id.localeCompare(first.id)
  ));
}

export function ChatPage() {
  const [conversations, setConversations] = useState<ChatConversation[]>([]);
  const [nextConversationCursor, setNextConversationCursor] = useState<string | null>(null);
  const [selectedId, setSelectedId] = useState<string | null>(initialConversationId);
  const [requests, setRequests] = useState<{ id: string; display_name: string }[]>([]);
  const [messages, setMessages] = useState<ChatMessage[]>([]);
  const [olderCursor, setOlderCursor] = useState<string | null>(null);
  const [gallery, setGallery] = useState(false);
  const galleryRef = useRef(false);
  const [opened, setOpened] = useState<string | null>(null);
  const [progress, setProgress] = useState('');
  const [uploadCanceled, setUploadCanceled] = useState(false);
  const [composer, setComposer] = useState('');
  const [loadingInbox, setLoadingInbox] = useState(true);
  const [loadingThread, setLoadingThread] = useState(false);
  const [sending, setSending] = useState(false);
  const [error, setError] = useState<string | null>(null);
  const [announcement, setAnnouncement] = useState('');
  const online = useOnline();
  const syncEtagRef = useRef<string | null>(null);
  const watchOffset = useRef(0);
  const messagesRef = useRef<ChatMessage[]>([]);
  const selectedIdRef = useRef<string | null>(selectedId);
  const endRef = useRef<HTMLDivElement | null>(null);
  const uploadRef = useRef<AbortController | null>(null);
  const headingRef = useRef<HTMLHeadingElement | null>(null);

  useEffect(() => {
    messagesRef.current = messages;
  }, [messages]);

  useEffect(() => {
    selectedIdRef.current = selectedId;
    setComposer('');
    setUploadCanceled(false);
    watchOffset.current = 0;
  }, [selectedId]);

  const selected = useMemo(
    () => conversations.find((conversation) => conversation.id === selectedId) ?? null,
    [conversations, selectedId],
  );

  const clearPrivateState = useCallback((notice: string): void => {
    setRequests([]);
    setConversations([]);
    setNextConversationCursor(null);
    setSelectedId(null);
    setMessages([]);
    setOlderCursor(null);
    setComposer('');
    syncEtagRef.current = null;
    window.history.replaceState({}, '', '/messages');
    setError(notice);
  }, []);

  const loadInbox = useCallback(async (cursor: string | null = null): Promise<void> => {
    const response = await chatApi.conversations(cursor);
    if (!cursor) setRequests(response.requests ?? []);
    setConversations((current) => cursor
      ? [...current, ...response.data.filter((item) => !current.some((existing) => existing.id === item.id))]
      : response.data);
    setNextConversationCursor(response.next_cursor);
  }, []);

  const updateMessage = useCallback((id: string, updated?: ChatMessage) => {
    setMessages((items) => items.flatMap((item) => item.id === id ? (updated ? [updated] : []) : [item]));
  }, []);

  const reveal = useCallback(async (thread: string, id: string) => {
    try {
      const { data } = await chatApi.markRead(thread, id);
      if (selectedIdRef.current !== thread) return;
      updateMessage(id, data.message);
      setConversations((current) => current.map((conversation) => conversation.id === thread
        ? { ...conversation, unread_count: data.unread_count }
        : conversation));
    } catch (caught) {
      if (caught instanceof ChatApiError && caught.status === 404) updateMessage(id);
      else throw caught;
    }
  }, [updateMessage]);

  useEffect(() => {
    const deadlines = messages.flatMap((item) => item.expires_at ? [Date.parse(item.expires_at)] : []);
    if (!deadlines.length) return;
    function expire() {
      setMessages((current) => current.filter((item) => !item.expires_at || Date.parse(item.expires_at) > Date.now()));
    }
    const timer = window.setTimeout(expire, Math.max(0, Math.min(...deadlines) - Date.now()));
    document.addEventListener('visibilitychange', expire);
    return () => {
      window.clearTimeout(timer);
      document.removeEventListener('visibilitychange', expire);
    };
  }, [messages]);

  const loadThread = useCallback(async (conversationId: string, mediaOnly = false): Promise<void> => {
    galleryRef.current = mediaOnly;
    setGallery(mediaOnly);
    setOpened(null);
    setLoadingThread(true);
    setError(null);
    try {
      const [conversationResponse, messageResponse] = await Promise.all([
        chatApi.conversation(conversationId),
        mediaOnly ? chatApi.messages(conversationId, { gallery: true }) : chatApi.messages(conversationId),
      ]);
      if (selectedIdRef.current !== conversationId || galleryRef.current !== mediaOnly) return;
      const ordered = [...messageResponse.data].reverse();
      setConversations((current) => updateConversation(current, conversationResponse.data));
      setMessages(ordered);
      setOlderCursor(messageResponse.next_cursor);
      requestAnimationFrame(() => {
        headingRef.current?.focus();
        if (!mediaOnly) endRef.current?.scrollIntoView({ block: 'end' });
      });
    } catch (caught) {
      if (caught instanceof ChatApiError && caught.status === 404) {
        setConversations((current) => current.filter((conversation) => conversation.id !== conversationId));
        setMessages([]);
        setSelectedId(null);
        window.history.replaceState({}, '', '/messages');
        setError(t('That conversation is unavailable.'));
        return;
      }
      if (caught instanceof ChatApiError && (caught.status === 401 || caught.status === 403)) {
        clearPrivateState(t('Your messaging session is no longer available.'));
        return;
      }
      setError(t('Could not load this conversation.'));
    } finally {
      setLoadingThread(false);
    }
  }, [clearPrivateState]);

  const loadEverything = useCallback(async (cancelled: () => boolean): Promise<void> => {
    try {
      const sync = await chatApi.sync(null);
      if (cancelled()) return;
      syncEtagRef.current = sync.etag;
      await loadInbox();
      if (cancelled()) return;
      const initialId = initialConversationId();
      if (initialId) await loadThread(initialId);
    } catch (caught) {
      if (!cancelled() && caught instanceof ChatApiError && (caught.status === 401 || caught.status === 403)) {
        clearPrivateState(t('Your messaging session is no longer available.'));
      } else if (!cancelled()) {
        setError(t('Could not load messages.'));
      }
    } finally {
      if (!cancelled()) setLoadingInbox(false);
    }
  }, [clearPrivateState, loadInbox, loadThread]);

  useEffect(() => {
    let cancelled = false;
    void loadEverything(() => cancelled);

    return () => {
      cancelled = true;
    };
  }, [loadEverything]);

  useEffect(() => {
    let cancelled = false;
    // Back/Forward can restore this page from memory after sign-out, an account switch, an expiry or a block.
    // Hide every conversation and attachment until the server confirms what this session may still see.
    const restore = (event: PageTransitionEvent): void => {
      if (!event.persisted) return;
      cancelled = false;
      selectedIdRef.current = initialConversationId();
      setSelectedId(selectedIdRef.current);
      setConversations([]);
      setRequests([]);
      setMessages([]);
      setOlderCursor(null);
      setOpened(null);
      setError(null);
      setLoadingInbox(true);
      void loadEverything(() => cancelled);
    };
    const leave = (): void => { cancelled = true; };

    window.addEventListener('pageshow', restore);
    window.addEventListener('pagehide', leave);
    return () => {
      cancelled = true;
      window.removeEventListener('pageshow', restore);
      window.removeEventListener('pagehide', leave);
    };
  }, [loadEverything]);

  useEffect(() => {
    const restoreConversation = (): void => {
      const conversationId = initialConversationId();
      selectedIdRef.current = conversationId;
      setSelectedId(conversationId);
      setMessages([]);
      setOlderCursor(null);
      if (conversationId) void loadThread(conversationId);
    };

    window.addEventListener('popstate', restoreConversation);
    return () => window.removeEventListener('popstate', restoreConversation);
  }, [loadThread]);

  const pollInbox = useCallback(async (): Promise<void> => {
    try {
      const sync = await chatApi.sync(syncEtagRef.current);
      syncEtagRef.current = sync.etag;
      if (sync.changed) await loadInbox();
      setError(null);
    } catch (caught) {
      if (caught instanceof ChatApiError && (caught.status === 401 || caught.status === 403)) {
        clearPrivateState(t('Your messaging session is no longer available.'));
        return;
      }
      throw caught;
    }
  }, [clearPrivateState, loadInbox]);

  const pollThread = useCallback(async (): Promise<void> => {
    const conversationId = selectedIdRef.current;
    if (!conversationId) return;

    const latest = [...messagesRef.current]
      .reverse()
      .find((message) => message.local_status !== 'pending' && message.local_status !== 'failed');
    try {
      const mediaOnly = galleryRef.current;
      const ids = messagesRef.current.filter((item) => !item.local_status || item.local_status === 'sent').map((item) => item.id);
      const watch = watchedIds(ids, watchOffset.current, opened);
      const response = await chatApi.messages(conversationId, latest ? { after: latest.id, watch, gallery: mediaOnly } : { gallery: mediaOnly });
      if (selectedIdRef.current !== conversationId) return;
      if (galleryRef.current !== mediaOnly) return;
      if (response.watched) {
        watchOffset.current = watchOffset.current + 50 >= ids.length - 49 ? 0 : watchOffset.current + 50;
        const status = new Map(response.watched.map((item) => [item.id, item]));
        setMessages((items) => items.flatMap((item) => {
          if (!watch.includes(item.id)) return [item];
          const state = status.get(item.id);
          return state ? [{ ...item, saved: state.saved, expires_at: state.expires_at, can_unsend: item.is_mine && state.unopened }] : [];
        }));
      }
      const incoming = latest ? response.data : [...response.data].reverse();
      if (incoming.length === 0) return;
      setMessages((current) => mergeMessages(current, incoming));
      setAnnouncement(tc(':count new message.|:count new messages.', incoming.length));
      if (!mediaOnly) requestAnimationFrame(() => endRef.current?.scrollIntoView({ block: 'end' }));
    } catch (caught) {
      if (selectedIdRef.current !== conversationId) return;
      if (caught instanceof ChatApiError && caught.status === 422 && latest) {
        // A purge may have removed the last message used as the cursor.
        await loadThread(conversationId, galleryRef.current);
        return;
      }
      if (caught instanceof ChatApiError && caught.status === 404) {
        setConversations((current) => current.filter((conversation) => conversation.id !== conversationId));
        setMessages([]);
        setSelectedId(null);
        window.history.replaceState({}, '', '/messages');
        setError(t('That conversation is unavailable.'));
        return;
      }
      if (caught instanceof ChatApiError && (caught.status === 401 || caught.status === 403)) {
        clearPrivateState(t('Your messaging session is no longer available.'));
        return;
      }
      throw caught;
    }
  }, [clearPrivateState, loadThread, opened]);

  const { pollNow: retryInbox } = useAdaptivePolling({ enabled: true, intervalMs: INBOX_POLL_MS, onPoll: pollInbox });
  useAdaptivePolling({ enabled: selectedId !== null, intervalMs: ACTIVE_THREAD_POLL_MS, onPoll: pollThread });

  const selectConversation = (conversationId: string): void => {
    selectedIdRef.current = conversationId;
    setSelectedId(conversationId);
    setMessages([]);
    window.history.pushState({}, '', `/messages/${encodeURIComponent(conversationId)}`);
    void loadThread(conversationId);
  };

  const closeConversation = (): void => {
    setSelectedId(null);
    setMessages([]);
    setOlderCursor(null);
    window.history.pushState({}, '', '/messages');
  };

  const loadOlder = async (): Promise<void> => {
    if (!selectedId || !olderCursor) return;
    try {
      const response = await chatApi.messages(selectedId, { cursor: olderCursor, gallery });
      if (selectedIdRef.current !== selectedId || galleryRef.current !== gallery) return;
      setMessages((current) => mergeMessages([...response.data].reverse(), current));
      setOlderCursor(response.next_cursor);
    } catch {
      setError(t('Could not load older messages.'));
    }
  };

  const sendWithKey = async (body: string, clientMessageId: string, photo?: string): Promise<void> => {
    if (!selectedId) return;
    setSending(true);
    setAnnouncement(t('Sending message.'));
    const optimisticId = `pending:${clientMessageId}`;
    setMessages((current) => {
      const withoutPreviousAttempt = current.filter((message) => message.client_message_id !== clientMessageId);
      return [...withoutPreviousAttempt, {
        id: optimisticId,
        sender_id: null,
        body,
        created_at: new Date().toISOString(),
        is_mine: true,
        client_message_id: clientMessageId,
        pending_photo: photo,
        local_status: 'pending',
      }];
    });

    try {
      const response = await (photo ? chatApi.send(selectedId, clientMessageId, body, photo) : chatApi.send(selectedId, clientMessageId, body));
      if (selectedIdRef.current !== selectedId) return;
      if (galleryRef.current && !photo) return;
      setMessages((current) => mergeMessages(current, [response.data]));
      if (photo) setOpened(response.data.id);
      setConversations((current) => current.map((conversation) => conversation.id === selectedId
        ? { ...conversation, latest_message: response.data, last_activity_at: response.data.created_at }
        : conversation));
      setAnnouncement(t('Message sent.'));
    } catch (caught) {
      setMessages((current) => current.map((message) => message.client_message_id === clientMessageId
        ? { ...message, local_status: 'failed' }
        : message));
      setAnnouncement(t('Message failed. Retry when you are ready.'));
      if (caught instanceof ChatApiError && caught.status === 422) {
        setConversations((current) => current.map((conversation) => conversation.id === selectedId
          ? { ...conversation, may_send: false }
          : conversation));
      }
    } finally {
      setSending(false);
    }
  };

  const sendPhoto = async (source: File | string): Promise<SendOutcome> => {
    if (!selectedId || sending) return 'failed';
    setSending(true);
    setUploadCanceled(false);
    const upload = new AbortController();
    uploadRef.current = typeof source === 'string' ? null : upload;
    let uploaded = typeof source === 'string';
    try {
      const photo = typeof source === 'string' ? source : await uploadAttachment(selectedId, source, setProgress, upload.signal);
      // Past this point the transfer is complete, so cancelling could no longer stop delivery.
      uploadRef.current = null;
      uploaded = true;
      if (selectedIdRef.current !== selectedId) return 'failed';
      // Once uploaded, the message's Retry action owns the attachment and its idempotency key.
      setProgress(t('Sending…'));
      await sendWithKey('', crypto.randomUUID(), photo);
      return 'sent';
    } catch {
      if (!uploaded && upload.signal.aborted) {
        setUploadCanceled(true);
        setAnnouncement(t('Upload canceled. No message sent.'));
        return 'canceled';
      }
      return 'failed';
    } finally {
      uploadRef.current = null;
      setSending(false);
      setProgress('');
    }
  };

  const submit = (event: FormEvent<HTMLFormElement>): void => {
    event.preventDefault();
    const body = composer.trim();
    if (body === '' || body.length > 5000 || !selected?.may_send || sending) return;
    setComposer('');
    void sendWithKey(body, crypto.randomUUID());
  };

  const tiles = gallery ? messages.filter((item) => item.has_photo || item.needs_view).reverse() : [];
  const expanded = tiles.some((item) => item.id === opened);

  return (
    <div className={`${BROWSING_PAGE_WIDTH} px-0 sm:px-4`}>
      <div className="mb-5 px-4 sm:px-0">
        <h1 className="text-2xl font-bold">{t('Messages')}</h1>
        <ChatPrivacy />
      </div>
      {!online && (
        <Alert className="mb-4"><AlertDescription>{t('You are offline. Messages will refresh when you reconnect.')}</AlertDescription></Alert>
      )}
      {error && (
        <Alert className="mb-4">
          <AlertDescription className="flex items-center justify-between gap-3">
            <span>{error}</span>
            <Button variant="outline" size="sm" onClick={() => { setError(null); retryInbox(); }}>{t('Retry')}</Button>
          </AlertDescription>
        </Alert>
      )}
      <Card className="min-h-[36rem] overflow-hidden p-0">
        <div className="grid min-h-[36rem] grid-cols-1 lg:grid-cols-[22rem_minmax(0,1fr)]">
          <aside
            aria-label={t('Conversations')}
            className={`border-r border-border ${selectedId ? 'hidden lg:block' : 'block'}`}
          >
            {requests.length > 0 && <section aria-label={t('Message requests')} className="border-b p-4">
              <h2 className="text-sm font-semibold">{t('Message requests')}</h2>
              {requests.map((person) => <div className="mt-3 space-y-2" key={person.id}>
                <p className="text-sm">{t(':name would like to chat and share photos.', { name: person.display_name })}</p>
                {(['accept', 'decline'] as const).map((action) => <Button key={action} aria-label={action === 'accept' ? t('Accept request from :name', { name: person.display_name }) : t('Decline request from :name', { name: person.display_name })} size="sm" className="min-h-11" variant={action === 'accept' ? 'default' : 'ghost'} onClick={async () => {
                  try {
                    const { data } = await chatApi.connection(person.id, action);
                    await loadInbox();
                    if (data.conversation) selectConversation(data.conversation);
                  } catch {
                    setError(t('Could not respond. Refresh and try again.'));
                  }
                }}>{action === 'accept' ? t('Accept') : t('Decline')}</Button>)}
              </div>)}
            </section>}
            {loadingInbox ? (
              <p className="p-4 text-sm text-muted-foreground" role="status">{t('Loading conversations…')}</p>
            ) : conversations.length === 0 ? (
              <div className="p-8 text-center">
                <MessageCircle className="mx-auto mb-3 h-8 w-8 text-muted-foreground" aria-hidden="true" />
                <p className="font-medium">{t('No conversations yet')}</p>
                <p className="mt-1 text-sm text-muted-foreground">{moduleEnabled('events') && t('Request a chat from an attendee page.')} {moduleEnabled('following') && t('You can message mutual followers from their profiles.')}</p>
              </div>
            ) : (
              <div>
                {conversations.map((conversation) => {
                  const name = conversation.other_user?.display_name ?? t('Unavailable account');
                  return (
                    <button
                      key={conversation.id}
                      type="button"
                      aria-current={selectedId === conversation.id ? 'page' : undefined}
                      onClick={() => selectConversation(conversation.id)}
                      className="flex w-full items-center gap-3 border-b border-border px-4 py-3 text-left hover:bg-muted/60 aria-[current=page]:bg-muted"
                    >
                      <Avatar name={name} src={conversation.other_user?.avatar_url} crop={conversation.other_user?.avatar_crop} sizeClassName="h-10 w-10" />
                      <span className="min-w-0 flex-1">
                        <span className="flex items-center justify-between gap-2">
                          <span className="truncate text-sm font-medium">{name}</span>
                          <span className="shrink-0 text-xs text-muted-foreground">{displayTime(conversation.last_activity_at)}</span>
                        </span>
                        <span className="mt-0.5 flex items-center justify-between gap-2">
                          <span className="truncate text-xs text-muted-foreground">
                            {conversation.latest_message ? t('Private message') : t('Conversation started')}
                          </span>
                          {conversation.unread_count > 0 && (
                            <span className="rounded-full bg-foreground px-1.5 py-0.5 text-[11px] font-medium text-background">
                              <span className="sr-only">{t('Unread messages:')} </span>{conversation.unread_count}
                            </span>
                          )}
                        </span>
                      </span>
                    </button>
                  );
                })}
                {nextConversationCursor && (
                  <div className="p-3 text-center">
                    <Button variant="outline" size="sm" onClick={() => void loadInbox(nextConversationCursor)}>
                      {t('Load more conversations')}
                    </Button>
                  </div>
                )}
              </div>
            )}
          </aside>

          <section
            aria-labelledby="conversation-heading"
            className={`${selectedId ? 'flex' : 'hidden lg:flex'} min-w-0 flex-col`}
          >
            {!selectedId ? (
              <div className="flex flex-1 items-center justify-center p-8 text-center text-muted-foreground">
                {t('Select a conversation to read your messages.')}
              </div>
            ) : (
              <>
                <header className="flex flex-wrap items-center gap-3 border-b border-border px-4 py-3">
                  <Button variant="ghost" size="icon" className="lg:hidden" onClick={closeConversation} aria-label={t('Back to conversations')}>
                    <ArrowLeft className="h-4 w-4" />
                  </Button>
                  <Avatar
                    name={selected?.other_user?.display_name ?? t('Unavailable account')}
                    src={selected?.other_user?.avatar_url} crop={selected?.other_user?.avatar_crop}
                    sizeClassName="h-9 w-9"
                  />
                  <h2 ref={headingRef} id="conversation-heading" tabIndex={-1} className="min-w-0 flex-1 basis-24 wrap-anywhere font-semibold outline-none">
                    {selected?.other_user?.display_name ?? t('Conversation')}
                  </h2>
                  <Button type="button" className="ml-auto" size="sm" variant="outline" disabled={loadingThread} onClick={() => {
                    setMessages([]);
                    void loadThread(selectedId, !gallery);
                  }}>{gallery ? t('Back to chat') : t('Shared gallery')}</Button>
                </header>

                <div className="flex-1 overflow-y-auto p-4" role="log" aria-live="polite" aria-relevant="additions text">
                  {gallery && <>
                    <h3 className="font-medium">{t('Your shared gallery')}</h3>
                    <p className="mb-3 text-xs text-muted-foreground">{t('You both can add photos and videos. Each person owns their uploads. Saving in chat keeps an item here for both of you.')}</p>
                    <WindowedTileList layout="gallery" count={tiles.length} itemKey={(index) => tiles[index]!.id}>
                      {(index) => {
                        const message = tiles[index]!;
                        if (expanded && message.needs_view) return null;
                        return message.needs_view ? <Reveal thread={selectedId} id={message.id} onView={reveal} /> :
                          <button type="button" aria-pressed={message.id === opened} className="relative h-full w-full aria-pressed:ring-2 aria-pressed:ring-inset" onClick={() => setOpened(message.id === opened ? null : message.id)}>
                            <img className="h-full w-full object-cover" alt={message.is_mine ? t('Your upload') : t('Shared with you')} loading="lazy" src={'/api/chat/messages/' + message.id + '/photo?size=tile'} />
                            {message.saved && <span className="absolute bottom-1 left-1 rounded bg-black/75 px-1 text-xs text-white">{t('Saved')}</span>}
                          </button>;
                      }}
                    </WindowedTileList>
                  </>}
                  {olderCursor && (
                    <div className="mb-4 text-center">
                      <Button variant="outline" size="sm" onClick={() => void loadOlder()}>{gallery ? t('Load older photos and videos') : t('Load older messages')}</Button>
                    </div>
                  )}
                  {loadingThread ? (
                    <p className="text-center text-sm text-muted-foreground" role="status">{t('Loading messages…')}</p>
                  ) : messages.length === 0 ? (
                    <p className="text-center text-sm text-muted-foreground">{gallery ? t('No shared photos or videos yet.') : t('No messages yet. Say hello when you are ready.')}</p>
                  ) : (
                    <ol className="space-y-3">
                      {messages.filter((message) => !gallery || message.id === opened || !!message.local_status && message.local_status !== 'sent').map((message) => (
                        <MessageFrame key={message.id} expanded={gallery && message.id === opened} mine={message.is_mine} close={() => setOpened(null)}>
                          <div className={`${gallery ? 'w-full' : 'max-w-[85%]'} rounded-lg px-3 py-2 ${message.is_mine ? 'bg-foreground text-background' : 'bg-muted text-foreground'}`}>
                            <p className="sr-only">{message.is_mine ? t('You said:') : t(':name said:', { name: selected?.other_user?.display_name ?? t('Other participant') })}</p>
                            {message.needs_view && selectedId ? <Reveal thread={selectedId} id={message.id} onView={reveal} /> : <>
                              {message.has_photo && <PrivatePhoto id={message.id} />}
                              {(!message.has_photo || !['Private photo', ATTACHMENT_BODY].includes(message.body)) && <p className="whitespace-pre-wrap wrap-anywhere text-sm text-inherit">{message.body}</p>}
                              {selectedId && message.local_status !== 'pending' && message.local_status !== 'failed' && <div className="flex flex-wrap items-center gap-x-3 text-xs">
                                <button type="button" className="py-2 underline" onClick={() => void chatApi.keep(selectedId, message.id, !message.saved)
                                  .then(({ data }) => updateMessage(message.id, data))
                                  .catch(() => setError(t('Could not update this message. Refresh to check its status.')))}>
                                  {message.saved ? t('Unsave for both') : t('Save in chat for both')}
                                </button>
                                {message.saved ? t('Saved for both') : message.expires_at ? t('Expires :expires_at', { expires_at: displayTime(message.expires_at) }) : null}
                                {message.can_unsend && <button type="button" className="py-2 underline" onClick={() => void chatApi.unsend(selectedId, message.id)
                                  .then(() => updateMessage(message.id))
                                  .catch(() => setError(t('Could not unsend. The recipient may have opened it.')))}>{t('Unsend')}</button>}
                              </div>}
                            </>}
                            <p className={`mt-1 text-[11px] ${message.is_mine ? 'text-background/70' : 'text-muted-foreground'}`}>
                              {displayTime(message.created_at)}{message.is_mine ? ` · ${message.local_status === 'pending' ? t('Sending') : message.local_status === 'failed' ? t('Failed') : message.can_unsend ? t('Unopened') : t('Sent')}` : ''}
                            </p>
                            {!message.is_mine && !message.needs_view && message.local_status !== 'pending' && (
                              <ReportButton type="chat_message" id={message.id} label={t('Report message')} variant="ghost" />
                            )}
                            {message.local_status === 'failed' && message.client_message_id && (
                              <Button
                                type="button"
                                variant="link"
                                className="h-auto p-0 text-xs text-background underline"
                                onClick={() => void sendWithKey(message.body, message.client_message_id as string, message.pending_photo)}
                              >
                                {t('Retry')}
                              </Button>
                            )}
                          </div>
                        </MessageFrame>
                      ))}
                    </ol>
                  )}
                  <div ref={endRef} />
                </div>

                <form onSubmit={submit} className="border-t border-border p-4">
                  {selected?.may_send && selected.other_user && <AttachPhoto key={selectedId} recipient={selected.other_user.display_name} onSend={sendPhoto} disabled={sending} />}
                  {progress && <div className="flex flex-wrap items-center gap-2">
                    <p role="status">{progress}</p>
                    {progress !== t('Sending…') && <Button type="button" variant="outline" className="min-h-11" onClick={() => uploadRef.current?.abort()}>{t('Cancel upload')}</Button>}
                  </div>}
                  {!progress && uploadCanceled && <p aria-hidden="true" className="text-sm text-muted-foreground">{t('Upload canceled. No message sent.')}</p>}
                  {gallery ? null : selected?.may_send ? (
                    <div className="flex items-end gap-2">
                      <div className="min-w-0 flex-1">
                        <label htmlFor="chat-message" className="sr-only">{t('Message')}</label>
                        <Textarea
                          id="chat-message"
                          value={composer}
                          maxLength={5000}
                          rows={2}
                          placeholder={t('Write a message')}
                          onChange={(event) => setComposer(event.target.value)}
                          onKeyDown={(event) => {
                            if (event.key === 'Enter' && !event.shiftKey) {
                              event.preventDefault();
                              event.currentTarget.form?.requestSubmit();
                            }
                          }}
                        />
                        <p className="mt-1 text-right text-xs text-muted-foreground">{composer.length}/5000</p>
                      </div>
                      <Button type="submit" disabled={sending || composer.trim() === ''} aria-label={t('Send message')}>
                        {sending ? <RefreshCw className="h-4 w-4 animate-spin" /> : <Send className="h-4 w-4" />}
                      </Button>
                    </div>
                  ) : (
                    <p className="text-sm text-muted-foreground">{t('Messaging is unavailable. Your existing history remains here.')}</p>
                  )}
                </form>
              </>
            )}
          </section>
        </div>
      </Card>
      <p className="sr-only" aria-live="polite">{announcement}</p>
    </div>
  );
}
