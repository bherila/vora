import { Copy, Printer } from 'lucide-react';
import { type FormEvent, useState } from 'react';
import { createRoot } from 'react-dom/client';
import { toast, Toaster } from 'sonner';

import { AdminPage } from '@/admin/AdminPage';
import { ConfirmDestructive } from '@/components/confirm-destructive';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { eventGuestsHref } from '@/events/links';
import { eventError } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { formatLocale, formatNumber, t, tc } from '@/lib/i18n';
import { qrCode } from '@/lib/qr-code';

type GuestState = 'joined' | 'removed' | 'needs_birth_date' | 'waiting';

interface JoinedGuest {
  id: number;
  display_name: string;
  joined_at: string | null;
  state: GuestState;
}

export interface GuestLinkData {
  event: { ulid: string; name: string; timezone: string };
  /** Null when the Event has no link that works. */
  link: { id: number; url: string; max_uses: number; uses: number; expires_at: string } | null;
  /** What the form starts from; `last_day` is a date in the Event's timezone. */
  defaults: { max_uses: number; last_day: string };
  max_guests: number;
  /** Everyone who used a link of this Event; `guests` has the latest of them. */
  total: number;
  guests: JoinedGuest[];
}

const STATES: Record<Exclude<GuestState, 'joined'>, string> = {
  removed: t('Removed from the guest list'),
  needs_birth_date: t('Needs a birth date'),
  waiting: t('Account not ready yet'),
};

function lastDay(value: string, timeZone: string): string {
  return new Date(value).toLocaleDateString(formatLocale(), { weekday: 'long', year: 'numeric', month: 'long', day: 'numeric', timeZone });
}

/** "5 minutes ago", in the page's language. */
export function ago(value: string, now: number = Date.now()): string {
  const minutes = Math.round((new Date(value).getTime() - now) / 60_000);
  const format = new Intl.RelativeTimeFormat(formatLocale(), { numeric: 'auto' });
  if (Math.abs(minutes) < 60) return format.format(Math.min(0, minutes), 'minute');
  const hours = Math.round(minutes / 60);
  return Math.abs(hours) < 24 ? format.format(hours, 'hour') : format.format(Math.round(hours / 24), 'day');
}

interface QrCodeImageProps {
  url: string;
}

function QrCodeImage({ url }: QrCodeImageProps) {
  const { size, path } = qrCode(url);
  // White in the dark theme too: cameras need dark squares on a light ground.
  return <svg role="img" aria-label={t('QR code for the guest link')} viewBox={`0 0 ${size} ${size}`} shapeRendering="crispEdges" className="size-48 shrink-0 rounded-lg border bg-white">
    <path d={path} className="fill-black" />
  </svg>;
}

interface LinkFormProps {
  data: GuestLinkData;
  submitLabel: string;
  onMade: (data: GuestLinkData) => void;
  onFailed: (message: string) => Promise<void>;
}

function LinkForm({ data, submitLabel, onMade, onFailed }: LinkFormProps) {
  const [guests, setGuests] = useState(String(data.defaults.max_uses));
  const [day, setDay] = useState(data.defaults.last_day);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const make = async (submit: FormEvent): Promise<void> => {
    submit.preventDefault();
    if (busy) return;
    setBusy(true);
    setError('');
    try {
      const response = await fetchWrapper.post(`/api/events/${encodeURIComponent(data.event.ulid)}/guest-link`, { max_uses: Number(guests), last_day: day, replaces: data.link?.id ?? null }) as { data: GuestLinkData };
      onMade(response.data);
    } catch (failure) {
      setError(eventError(failure));
      await onFailed(eventError(failure));
    } finally {
      setBusy(false);
    }
  };

  return <form className="grid gap-5" onSubmit={(submit) => void make(submit)}>
    <div className="grid gap-5 sm:grid-cols-2">
      <div className="grid content-start gap-2">
        <Label htmlFor="guest-link-guests">{t('How many guests can join')}</Label>
        <Input id="guest-link-guests" type="number" inputMode="numeric" required min={1} max={data.max_guests} step={1} value={guests} disabled={busy} onChange={(change) => setGuests(change.target.value)} />
      </div>
      <div className="grid content-start gap-2">
        <Label htmlFor="guest-link-day">{t('Works until the end of')}</Label>
        <Input id="guest-link-day" type="date" required value={day} disabled={busy} onChange={(change) => setDay(change.target.value)} />
      </div>
    </div>
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    <div><Button type="submit" disabled={busy}>{busy ? t('Making the link…') : submitLabel}</Button></div>
  </form>;
}

interface ActiveLinkProps {
  data: GuestLinkData;
  link: NonNullable<GuestLinkData['link']>;
  onChange: (data: GuestLinkData) => void;
  onFailed: (message: string) => Promise<void>;
}

function ActiveLink({ data, link, onChange, onFailed }: ActiveLinkProps) {
  const [replacing, setReplacing] = useState(false);
  const [turningOff, setTurningOff] = useState(false);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const left = Math.max(0, link.max_uses - link.uses);

  const copy = async (): Promise<void> => {
    try {
      await navigator.clipboard.writeText(link.url);
      toast.success(t('Link copied.'));
    } catch {
      toast.error(t('Your browser didn’t allow copying. Select the link and copy it yourself.'));
    }
  };

  const turnOff = async (): Promise<void> => {
    setBusy(true);
    setError('');
    try {
      const response = await fetchWrapper.delete(`/api/events/${encodeURIComponent(data.event.ulid)}/guest-link`, { link: link.id }) as { data: GuestLinkData };
      onChange(response.data);
    } catch (failure) {
      setError(eventError(failure));
      setTurningOff(false);
      await onFailed(eventError(failure));
      setBusy(false);
    }
  };

  return <Card><CardContent className="grid gap-6">
    <div className="flex flex-wrap items-center gap-6">
      <QrCodeImage url={link.url} />
      <div className="grid min-w-0 flex-[1_1_16rem] gap-3">
        <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
          {left > 0 ? <Badge>{t('On')}</Badge> : <Badge variant="outline">{t('Full')}</Badge>}
          {t('Works until :day', { day: lastDay(link.expires_at, data.event.timezone) })}
        </p>
        <div className="grid gap-2">
          <Label htmlFor="guest-link-url">{t('Link')}</Label>
          <Input id="guest-link-url" readOnly value={link.url} onFocus={(event) => event.target.select()} />
        </div>
        <div className="flex flex-wrap gap-2">
          <Button type="button" onClick={() => void copy()}><Copy aria-hidden="true" />{t('Copy link')}</Button>
          <Button asChild variant="outline"><a href={`/events/${encodeURIComponent(data.event.ulid)}/guest-link/card`}><Printer aria-hidden="true" />{t('Print QR code')}</a></Button>
        </div>
      </div>
    </div>
    <div className="grid gap-2">
      <div className="flex flex-wrap justify-between gap-x-4 text-sm">
        <strong className="font-semibold">{tc(':count of :max place taken|:count of :max places taken', link.uses, { max: formatNumber(link.max_uses) })}</strong>
        <span className="text-muted-foreground">{left > 0 ? tc(':count place left|:count places left', left) : t('Every place is taken')}</span>
      </div>
      <progress className="h-2.5 w-full overflow-hidden rounded-full [&::-moz-progress-bar]:bg-primary [&::-webkit-progress-bar]:bg-muted [&::-webkit-progress-value]:bg-primary" max={link.max_uses} value={Math.min(link.uses, link.max_uses)} aria-label={t('Places taken')} />
    </div>
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    <div className="flex flex-wrap items-center gap-x-4 gap-y-3 border-t pt-5">
      <div className="flex flex-wrap gap-2">
        <Button type="button" variant="outline" onClick={() => setReplacing(true)}>{t('Replace link')}</Button>
        <Button type="button" variant="outline" className="text-destructive" onClick={() => setTurningOff(true)}>{t('Turn off')}</Button>
      </div>
      <p className="flex-[1_1_16rem] text-sm text-muted-foreground">{t('Both stop this link and its QR code at once. Guests who already joined stay on the list.')}</p>
    </div>
    <Dialog open={replacing} onOpenChange={setReplacing}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('Replace the guest link?')}</DialogTitle>
          <DialogDescription>{t('You get a new link and QR code, and the ones you have shared or printed stop working. The new link starts counting guests from zero.')}</DialogDescription>
        </DialogHeader>
        <LinkForm data={data} submitLabel={t('Replace link')} onMade={onChange} onFailed={onFailed} />
      </DialogContent>
    </Dialog>
    <ConfirmDestructive open={turningOff} busy={busy} title={t('Turn off the guest link?')} confirmLabel={t('Turn off')}
      description={t('Nobody else can join with this link or its QR code. Guests who already joined stay on the list. You can make a new link at any time.')}
      onConfirm={() => void turnOff()} onCancel={() => setTurningOff(false)} />
  </CardContent></Card>;
}

interface JoinedGuestsProps {
  data: GuestLinkData;
}

function JoinedGuests({ data }: JoinedGuestsProps) {
  const more = data.total - data.guests.length;
  return <Card>
    <CardHeader><CardTitle>{t('Joined by link')}</CardTitle></CardHeader>
    <CardContent>
      {data.guests.length === 0 ? <p className="text-sm text-muted-foreground">{t('Nobody yet. Guests appear here once they join.')}</p> : <ul className="divide-y">
        {data.guests.map((guest) => <li key={guest.id} className="flex items-baseline justify-between gap-4 py-3 text-sm first:pt-0">
          <span className="min-w-0 font-medium break-words">{guest.display_name}</span>
          <span className="shrink-0 text-muted-foreground">{guest.state === 'joined' ? guest.joined_at && ago(guest.joined_at) : STATES[guest.state]}</span>
        </li>)}
      </ul>}
      {more > 0 && <p className="pt-3 text-sm text-muted-foreground">{tc('And :count more guest|And :count more guests', more)}</p>}
    </CardContent>
  </Card>;
}

/** /events/{ulid}/guest-link: one link that signs guests up and adds them to the Event. */
export function GuestLinkPage() {
  const [data, setData] = useState<GuestLinkData | null>(() => readInitialData<{ guestLink?: GuestLinkData }>().guestLink ?? null);
  const [notice, setNotice] = useState('');
  if (!data) return <p role="alert" className="text-sm text-destructive">{t('This page could not be loaded. Reload it to try again.')}</p>;
  const { event, link } = data;

  const change = (next: GuestLinkData): void => {
    setNotice('');
    setData(next);
  };
  // A change that failed may still have ended the old link, or someone else changed it first.
  const recheck = async (message: string): Promise<void> => {
    try {
      const response = await fetchWrapper.get(`/api/events/${encodeURIComponent(event.ulid)}/guest-link`) as { data: GuestLinkData };
      if (response.data.link?.id === link?.id) return;
      setNotice(message);
      setData(response.data);
    } catch {
      // The form already says what went wrong.
    }
  };

  return <div className="mx-auto w-full max-w-5xl">
    <AdminPage
      title={t('Guest link')}
      description={t('One link for everyone invited to :event. Guests who open it sign up and are added to the guest list automatically.', { event: event.name })}
      actions={<div className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
        <a className="underline underline-offset-4" href={eventGuestsHref(event.ulid)}>{t('Guest list')}</a>
        <a className="underline underline-offset-4" href={`/events?event_ulid=${encodeURIComponent(event.ulid)}`}>← {t('Back to the event')}</a>
      </div>}
    >
      {notice && <p role="alert" className="text-sm text-destructive">{notice}</p>}
      <div className="grid items-start gap-6 lg:grid-cols-[minmax(0,5fr)_minmax(0,3fr)]">
        {link ? <ActiveLink key={link.id} data={data} link={link} onChange={change} onFailed={recheck} /> : <Card>
          <CardHeader>
            <CardTitle>{t('Make a guest link')}</CardTitle>
            <CardDescription>{t('Share it in a message, or print its QR code for the tables. Anyone with the link can see the event’s name and date, and join.')}</CardDescription>
          </CardHeader>
          <CardContent><LinkForm data={data} submitLabel={t('Make guest link')} onMade={change} onFailed={recheck} /></CardContent>
        </Card>}
        {(link || data.total > 0) && <JoinedGuests data={data} />}
      </div>
    </AdminPage>
    <Toaster richColors />
  </div>;
}

const mount = document.getElementById('guest-link');
if (mount) createRoot(mount).render(<GuestLinkPage />);
