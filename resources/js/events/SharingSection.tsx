import { ChevronDown, ChevronRight, Link2, MessageCircle } from 'lucide-react';
import { type ReactNode, useCallback, useEffect, useId, useState } from 'react';
import { toast } from 'sonner';

import { ATTACHMENT_BODY, chatApi, ChatApiError } from '@/chat/api';
import type { ChatConversation, ChatMediaSend } from '@/chat/types';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { eventError, type EventMediaItem, type OriginalDownloadOverride, type OriginalDownloads } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { moduleEnabled } from '@/instance';
import { formatList, formatLocale, t, tc } from '@/lib/i18n';
import { tx } from '@/lib/i18n-rich';
import { cn } from '@/lib/utils';

interface SharingSectionProps {
  item: EventMediaItem;
  /** Wide screens show the section inline; narrow ones open it as a sheet. */
  wide: boolean;
  disabled?: boolean;
  onChanged?: (() => void) | undefined;
}

const DOWNLOAD_CHOICES: { mode: OriginalDownloadOverride; label: string; hint: (eventDefault: OriginalDownloads) => string }[] = [
  { mode: 'inherit', label: t('Follow the Event'), hint: (eventDefault) => eventDefault === 'everyone' ? t('Right now: everyone who can see it') : t('Right now: only you and the organizers') },
  { mode: 'allow', label: t('Everyone who can see it'), hint: () => t('Even if the Event changes its default') },
  { mode: 'block', label: t('Only me and the organizers'), hint: () => t('Others can view it but not download the file') },
];

function downloadSummary(mode: OriginalDownloadOverride, eventDefault: OriginalDownloads): string {
  if (mode === 'allow') return t('Everyone who can see it can download');
  if (mode === 'block') return t('Only you and the organizers can download');
  return eventDefault === 'everyone' ? t('Follows the Event: everyone can download') : t('Follows the Event: only you and the organizers can download');
}

function canDownload(mode: OriginalDownloadOverride, eventDefault: OriginalDownloads): boolean {
  return mode === 'allow' || (mode === 'inherit' && eventDefault === 'everyone');
}

function initials(name: string): string {
  return name.split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0]?.toUpperCase() ?? '').join('');
}

function firstName(name: string): string {
  return name.split(/\s+/)[0] || name;
}

function sentWhen(iso: string): string {
  const date = new Date(iso);
  return Number.isNaN(date.getTime()) ? '' : date.toLocaleString(formatLocale(), { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
}

/** Chat attachments come from the owner's own account uploads, never a persona's. */
function sendable(item: EventMediaItem): boolean {
  return moduleEnabled('chat') && item.owned && item.character_id === null && (item.type === 'photo' || item.type === 'video');
}

/**
 * Every way this upload reaches people: the Event's audience, who may download
 * the original, and the chats it was sent in. Settings are per version.
 */
export function SharingSection({ item, wide, disabled = false, onChanged }: SharingSectionProps) {
  if (!item.owned) return <AttendeeSharing item={item} />;
  if (!item.original_download) return null;
  return <OwnerSharing key={item.ulid} item={item} wide={wide} disabled={disabled} onChanged={onChanged} />;
}

function OwnerSharing({ item, wide, disabled, onChanged }: Required<Pick<SharingSectionProps, 'item' | 'wide' | 'disabled'>> & Pick<SharingSectionProps, 'onChanged'>) {
  const panelId = useId();
  const [open, setOpen] = useState(false);
  const [mode, setMode] = useState<OriginalDownloadOverride>(item.original_download ?? 'inherit');
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [sendsFailed, setSendsFailed] = useState(false);
  const [sends, setSends] = useState<ChatMediaSend[] | null>(null);
  const [olderSends, setOlderSends] = useState<string | null>(null);
  const eventDefault = item.event?.original_downloads ?? 'everyone';
  const chat = sendable(item);
  const ulid = item.ulid;
  const choose = async (next: OriginalDownloadOverride): Promise<void> => {
    if (saving || next === mode) return;
    const previous = mode;
    setMode(next); setSaving(true); setError('');
    try {
      await fetchWrapper.put(`/api/events/media/${encodeURIComponent(item.ulid)}/original-download`, { mode: next });
      onChanged?.();
    } catch (caught) { setMode(previous); setError(eventError(caught)); }
    finally { setSaving(false); }
  };

  const loadSends = useCallback(async (): Promise<void> => {
    try {
      const page = await chatApi.mediaSends(ulid);
      setSendsFailed(false);
      setSends(page.data);
      setOlderSends(page.next_cursor);
    } catch { setSendsFailed(true); setSends(null); setOlderSends(null); }
  }, [ulid]);
  const loadOlderSends = useCallback(async (): Promise<void> => {
    if (!olderSends) return;
    try {
      const page = await chatApi.mediaSends(ulid, olderSends);
      setSends((current) => [...(current ?? []), ...page.data]);
      setOlderSends(page.next_cursor);
    } catch { toast.error(t('Couldn’t load older sends.')); }
  }, [ulid, olderSends]);
  useEffect(() => { if (chat) void loadSends(); }, [chat, loadSends]);

  const several = (item.photo_versions?.visible_count ?? 0) > 1;
  const title = several ? t('Sharing · this version') : t('Sharing');
  const sentCount = sends ? `${sends.length}${olderSends ? '+' : ''}` : '';
  const summary = downloadSummary(mode, eventDefault) + (sends && sends.length > 0 ? ` · ${tc('sent in :count chat|sent in :count chats', sends.length + (olderSends ? 1 : 0), { count: sentCount })}` : '');
  const body = <SharingBody item={item} mode={mode} choose={choose} error={error} sendsFailed={sendsFailed} eventDefault={eventDefault} sends={sends} onSendsChanged={loadSends}
    onOlderSends={olderSends ? loadOlderSends : undefined} chat={chat} disabled={disabled || saving} />;

  if (wide) {
    return <section aria-label={title} className="grid gap-3 border-t pt-3">
      <button type="button" className="flex w-full min-w-0 items-center gap-2 text-left" aria-expanded={open} aria-controls={open ? panelId : undefined} onClick={() => setOpen(!open)}>
        <span className="text-sm font-medium">{title}</span>
        <span className="min-w-0 flex-1 truncate text-xs text-muted-foreground">{summary}</span>
        <ChevronDown aria-hidden="true" className={cn('size-4 shrink-0 transition-transform', open && 'rotate-180')} />
      </button>
      {open && <div id={panelId} className="grid gap-3">{body}</div>}
    </section>;
  }
  return <section aria-label={title} className="border-t pt-2">
    <button type="button" className="flex min-h-11 w-full min-w-0 items-center gap-2 text-left" aria-haspopup="dialog" onClick={() => setOpen(true)}>
      <span className="text-sm font-medium">{title}…</span>
      <span className="min-w-0 flex-1 truncate text-xs text-muted-foreground">{summary}</span>
      <ChevronRight aria-hidden="true" className="size-4 shrink-0" />
    </button>
    <Dialog open={open} onOpenChange={setOpen}>
      <DialogContent className="top-auto bottom-0 left-0 max-h-[85svh] w-full max-w-none translate-x-0 translate-y-0 overflow-y-auto rounded-b-none sm:max-w-none">
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{t('Changes save as you choose them.')}</DialogDescription>
        </DialogHeader>
        <div className="grid gap-4">{body}</div>
      </DialogContent>
    </Dialog>
  </section>;
}

interface SharingBodyProps {
  item: EventMediaItem;
  mode: OriginalDownloadOverride;
  choose: (mode: OriginalDownloadOverride) => Promise<void>;
  error: string;
  sendsFailed: boolean;
  eventDefault: OriginalDownloads;
  sends: ChatMediaSend[] | null;
  onSendsChanged: () => Promise<void>;
  /** Loads the next page of older sends, when there is one. */
  onOlderSends?: (() => Promise<void>) | undefined;
  chat: boolean;
  disabled: boolean;
}

function SharingBody({ item, mode, choose, error, sendsFailed, eventDefault, sends, onSendsChanged, onOlderSends, chat, disabled }: SharingBodyProps) {
  const name = useId();
  const details = item.photo_details;
  const includes = details?.metadata_known ? [
    details.has_capture_time && t('capture time'),
    details.has_camera && t('camera details'),
    details.has_gps && t('location'),
  ].filter((entry): entry is string => typeof entry === 'string') : [];

  return <>
    <p className="text-sm"><span className="font-medium">{t('Who can see it:')}</span> <span className="text-muted-foreground">{t('everyone with access to :name. The Event decides this.', { name: item.event?.name ?? t('the Event') })}</span></p>
    <fieldset className="grid gap-2" disabled={disabled}>
      <legend className="mb-2 text-sm font-medium">{t('Who can download the original')}</legend>
      {DOWNLOAD_CHOICES.map((choice) => <label key={choice.mode} className={cn('flex cursor-pointer items-start gap-3 rounded-md border bg-background px-3 py-2', mode === choice.mode && 'border-foreground')}>
        <input type="radio" name={name} className="mt-1 accent-foreground" checked={mode === choice.mode} onChange={() => void choose(choice.mode)} />
        <span className="grid gap-0.5"><span className="text-sm">{choice.label}</span><span className="text-xs text-muted-foreground">{choice.hint(eventDefault)}</span></span>
      </label>)}
      <p className="text-xs text-muted-foreground">{t('Everyone who can see it can still view and stream it. Nobody can download without signing in.')}</p>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    </fieldset>
    {includes.length > 0 && <section aria-label={t('What the original includes')} className="grid gap-1">
      <h3 className="text-sm font-medium">{t('What the original includes')}</h3>
      <p className="text-xs text-muted-foreground">{t('Its :details. Anyone who downloads the original gets these too.', { details: formatList(includes) })}</p>
    </section>}
    {chat && (sendsFailed ? <div role="status">
      {t('Couldn’t load sent messages.')}{' '}<Button variant="outline" type="button" onClick={() => void onSendsChanged()}>{t('Retry')}</Button>
    </div> : <SentInMessages disabled={disabled} item={item} sends={sends} onChanged={onSendsChanged} onOlder={onOlderSends} downloads={canDownload(mode, eventDefault)} />)}
  </>;
}

interface SentInMessagesProps {
  disabled: boolean;
  item: EventMediaItem;
  sends: ChatMediaSend[] | null;
  onChanged: () => Promise<void>;
  onOlder?: (() => Promise<void>) | undefined;
  downloads: boolean;
}

/** Where an opened send stands: chat keeps it if either person saved it, otherwise it leaves at expires_at. */
function openedState(send: ChatMediaSend): string {
  if (send.saved) return t('Opened · saved in chat');
  if (send.expires_at) return t('Opened · leaves the chat :expires_at', { expires_at: sentWhen(send.expires_at) });
  return t('Opened');
}

function SentInMessages({ disabled, item, sends, onChanged, onOlder, downloads }: SentInMessagesProps) {
  const [asking, setAsking] = useState<string | null>(null);
  const [busy, setBusy] = useState(false);
  const [picking, setPicking] = useState(false);

  const unsend = async (send: ChatMediaSend): Promise<void> => {
    setBusy(true);
    try {
      await chatApi.unsend(send.conversation_id, send.id);
      setAsking(null);
      await onChanged();
    } catch (caught) {
      toast.error(caught instanceof ChatApiError && caught.status === 409
        ? t(':name already opened it, so it can no longer be unsent.', { name: send.other_user?.display_name ?? t('They') })
        : t('Couldn’t unsend it. Try again.'));
      await onChanged();
    } finally { setBusy(false); }
  };

  return <section aria-label={t('Sent in Messages')} className="grid gap-2">
    <h3 className="text-sm font-medium">{t('Sent in Messages')}</h3>
    {sends === null ? <p role="status" className="text-xs text-muted-foreground">{t('Loading…')}</p>
      : sends.length === 0 ? <p className="text-xs text-muted-foreground">{t('Not sent to anyone yet.')}</p>
        : <ul className="grid gap-2">
          {sends.map((send) => {
            const person = send.other_user?.display_name ?? t('Someone');
            return <li key={send.id} className="grid gap-2 rounded-md border bg-background px-3 py-2">
              <div className="flex items-center gap-2">
                <span aria-hidden="true" className="grid size-7 shrink-0 place-items-center rounded-full bg-muted text-[11px] font-semibold">{initials(person)}</span>
                <span className="min-w-0 flex-1 text-sm">{person} <span className="text-muted-foreground">· {sentWhen(send.sent_at)}</span></span>
                {send.can_unsend
                  ? asking !== send.id && <Button type="button" variant="outline" size="sm" disabled={busy} aria-label={t('Unsend from your chat with :person', { person })} onClick={() => setAsking(send.id)}>{t('Unsend')}</Button>
                  : <span className="shrink-0 text-right text-xs text-muted-foreground">{openedState(send)}</span>}
              </div>
              {asking === send.id && <div className="grid gap-2">
                <p className="text-xs">{t('Unsend removes it from your chat with :person. If they saved it to their Library, they keep that copy.', { person: firstName(person) })}</p>
                <div className="flex justify-end gap-2">
                  <Button type="button" variant="outline" size="sm" disabled={busy} onClick={() => setAsking(null)}>{t('Keep')}</Button>
                  <Button type="button" variant="destructive" size="sm" disabled={busy} onClick={() => void unsend(send)}>{busy ? t('Unsending…') : t('Unsend')}</Button>
                </div>
              </div>}
            </li>;
          })}
        </ul>}
    {onOlder && <Button type="button" variant="ghost" size="sm" className="justify-self-start" onClick={() => void onOlder()}>{t('Show older sends')}</Button>}
    <Button type="button" variant="outline" size="sm" className="justify-self-start" aria-haspopup="dialog" disabled={disabled} onClick={() => setPicking(true)}>
      <MessageCircle aria-hidden="true" />{t('Send privately…')}
    </Button>
    {picking && <SendPrivatelyDialog item={item} downloads={downloads} sentTo={new Set((sends ?? []).map((send) => send.conversation_id))}
      onClose={() => setPicking(false)} onSent={() => void onChanged()} />}
  </section>;
}

interface SendPrivatelyDialogProps {
  item: EventMediaItem;
  downloads: boolean;
  /** Conversations this upload is already in. */
  sentTo: Set<string>;
  onClose: () => void;
  onSent: () => void;
}

type PickerStage =
  | { step: 'loading' }
  | { step: 'choose' }
  | { step: 'confirm'; thread: ChatConversation; key: string };

/** Choose one of your chats, then confirm what sending this upload there means. */
function SendPrivatelyDialog({ item, downloads, sentTo, onClose, onSent }: SendPrivatelyDialogProps) {
  const [stage, setStage] = useState<PickerStage>({ step: 'loading' });
  const [threads, setThreads] = useState<ChatConversation[]>([]);
  const [cursor, setCursor] = useState<string | null>(null);
  const [search, setSearch] = useState('');
  const [sending, setSending] = useState(false);
  const [error, setError] = useState('');
  const eventName = item.event?.name ?? t('the Event');
  const several = (item.photo_versions?.visible_count ?? 0) > 1;

  const load = useCallback(async (from: string | null, previous: ChatConversation[]): Promise<void> => {
    setError('');
    try {
      const page = await chatApi.conversations(from, item.ulid);
      setThreads([...previous, ...page.data.filter((thread) => thread.may_send && thread.other_user)]);
      setCursor(page.next_cursor);
      setStage({ step: 'choose' });
    } catch {
      setError(t('Could not load your chats.'));
      setStage({ step: 'choose' });
    }
  }, [item.ulid]);
  useEffect(() => { void load(null, []); }, [load]);

  const send = async (thread: ChatConversation, key: string): Promise<void> => {
    setSending(true);
    setError('');
    const person = thread.other_user?.display_name ?? 'them';
    try {
      // A retry keeps the same key, so a lost response cannot send it twice.
      await chatApi.send(thread.id, key, ATTACHMENT_BODY, item.ulid);
      toast.success(t('Sent to :person in Messages.', { person }));
      onSent();
      onClose();
    } catch (caught) {
      if (caught instanceof ChatApiError && caught.status === 404) setError(t('This upload can’t be sent in a chat yet. Photos can be sent once they pass review.'));
      else if (caught instanceof ChatApiError && caught.status === 422) setError(t('You can no longer send messages to :person.', { person }));
      else setError(t('Could not confirm delivery. Retry, or check Messages before sending again.'));
    } finally { setSending(false); }
  };

  const shown = threads.filter((thread) => (thread.other_user?.display_name ?? '').toLowerCase().includes(search.trim().toLowerCase()));
  let content: ReactNode;
  if (stage.step === 'confirm') {
    const person = stage.thread.other_user?.display_name ?? 'them';
    const first = firstName(person);
    content = <>
      <DialogHeader>
        <DialogTitle>{t('Send to :person?', { person })}</DialogTitle>
        <DialogDescription className="sr-only">{t('What sending this privately means')}</DialogDescription>
      </DialogHeader>
      <ul className="grid list-disc gap-2 pl-5 text-sm">
        {stage.thread.in_event === false && <li>{tx('<strong>:first isn’t in :event_name.</strong> This shares it outside the Event, with :first only.', { strong: (text) => <strong>{text}</strong>, first, event_name: eventName })}</li>}
        <li>{item.type === 'video' ? t('It shows in your chat’s photos. It’s the same video, not a copy: if you delete it, or it’s removed in review, it leaves the chat too.') : t('It shows in your chat’s photos. It’s the same photo, not a copy: if you delete it, or it’s removed in review, it leaves the chat too.')}</li>
        <li>{downloads ? t(':first can see it and download the original, as your download setting allows.', { first }) : t(':first sees the display copy. The original stays with you and the organizers, as your download setting says.', { first })}</li>
        <li>{t('You can unsend it until :first opens it. After they view it, it disappears from the chat in 12 hours unless one of you saves it there.', { first })}</li>
        <li>{t(':first can save it to their Library. A saved copy stays with them, even after it leaves the chat.', { first })}</li>
        {several && <li>{t('It sends the version on screen.')}</li>}
      </ul>
      {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
      <div className="flex flex-wrap justify-end gap-2">
        <Button type="button" variant="outline" disabled={sending} onClick={() => { setError(''); setStage({ step: 'choose' }); }}>{t('Back')}</Button>
        <Button type="button" disabled={sending} onClick={() => void send(stage.thread, stage.key)}>{sending ? t('Sending…') : error ? t('Retry sending to :first', { first }) : t('Send to :first', { first })}</Button>
      </div>
    </>;
  } else {
    content = <>
      <DialogHeader>
        <DialogTitle>{t('Send privately')}</DialogTitle>
        <DialogDescription>{t('Choose a chat. Only that person sees it there.')}</DialogDescription>
      </DialogHeader>
      {stage.step === 'loading' ? <p role="status" className="text-sm text-muted-foreground">{t('Loading your chats…')}</p> : <>
        {threads.length > 5 && <Input type="search" aria-label={t('Search chats')} placeholder={t('Search chats')} value={search} onChange={(event) => setSearch(event.target.value)} />}
        {threads.length === 0 && !cursor && !error && <p className="text-sm text-muted-foreground">{t('You have no chats you can send to yet. You can message people you follow who follow you back.')}</p>}
        <ul className="grid gap-1">
          {shown.map((thread) => {
            const person = thread.other_user?.display_name ?? '';
            // The server knows every chat holding it; the loaded list may be only the newest page.
            const already = thread.media_sent ?? sentTo.has(thread.id);
            return <li key={thread.id}>
              <button type="button" disabled={already} className="flex min-h-12 w-full items-center gap-3 rounded-md px-2 py-1 text-left hover:bg-muted disabled:cursor-default disabled:opacity-70"
                onClick={() => setStage({ step: 'confirm', thread, key: crypto.randomUUID() })}>
                <span aria-hidden="true" className="grid size-9 shrink-0 place-items-center rounded-full bg-muted text-xs font-semibold">{initials(person)}</span>
                <span className="min-w-0 flex-1 text-sm wrap-anywhere">{person}</span>
                {thread.in_event === false && <span className="shrink-0 rounded-full bg-amber-100 px-2 py-0.5 text-xs text-amber-900 dark:bg-amber-950 dark:text-amber-200">{t('Not in :event_name', { event_name: eventName })}</span>}
                {already && <span className="shrink-0 text-xs text-muted-foreground">{t('Already sent')}</span>}
              </button>
            </li>;
          })}
        </ul>
        {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
        <div className="flex flex-wrap justify-end gap-2">
          {cursor && <Button type="button" variant="ghost" onClick={() => void load(cursor, threads)}>{t('More chats')}</Button>}
          <Button type="button" variant="outline" onClick={onClose}>{t('Cancel')}</Button>
        </div>
      </>}
    </>;
  }

  return <Dialog open onOpenChange={(open) => { if (!open && !sending) onClose(); }}>
    <DialogContent className="max-h-[85svh] overflow-y-auto">{content}</DialogContent>
  </Dialog>;
}

/** Attendees who did not upload it can share the link with people who already see the Event. */
function AttendeeSharing({ item }: { item: EventMediaItem }) {
  const [copied, setCopied] = useState(false);
  const eventName = item.event?.name ?? t('the Event');
  const copy = async (): Promise<void> => {
    const url = new URL('/events', window.location.origin);
    if (item.event) url.searchParams.set('event_ulid', item.event.ulid);
    url.searchParams.set('item', item.ulid);
    try {
      await navigator.clipboard.writeText(url.toString());
      setCopied(true);
      window.setTimeout(() => setCopied(false), 2000);
    } catch {
      toast.error(t('Couldn’t copy the link.'));
    }
  };
  return <section aria-label={t('Sharing')} className="grid gap-1 border-t pt-3">
    <div className="flex items-center gap-2">
      <span className="text-sm font-medium">{t('Sharing')}</span>
      <span className="min-w-0 flex-1 text-xs text-muted-foreground">{t('Link works for people in :event_name', { event_name: eventName })}</span>
      <Button type="button" variant="outline" size="sm" onClick={() => void copy()}><Link2 aria-hidden="true" />{copied ? t('Copied') : t('Copy link')}</Button>
    </div>
    {moduleEnabled('chat') && <p className="text-xs text-muted-foreground">{t('Only :name can send this outside the Event.', { name: item.uploader.display_name })}</p>}
  </section>;
}
