import { type FormEvent, useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { AdminPage } from '@/admin/AdminPage';
import { Avatar } from '@/components/avatar';
import { ConfirmDestructive } from '@/components/confirm-destructive';
import { READING_PAGE_WIDTH } from '@/components/page-width';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { eventGuestLinkHref } from '@/events/links';
import { type EventAttendee, eventError, type EventProfile } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';
import { t, tc } from '@/lib/i18n';
import type { PageMeta } from '@/media/types';

interface EventGuest extends EventAttendee {
  is_host: boolean;
  can_remove: boolean;
}

interface GuestsResponse {
  data: EventGuest[];
  meta: PageMeta;
}

interface AddGuestFormProps {
  url: string;
  disabled: boolean;
  onAdded: (name: string) => void;
}

function AddGuestForm({ url, disabled, onAdded }: AddGuestFormProps) {
  const [email, setEmail] = useState('');
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');

  const add = async (submit: FormEvent): Promise<void> => {
    submit.preventDefault();
    if (busy) return;
    setBusy(true);
    setError('');
    try {
      const { data } = await fetchWrapper.post(url, { email: email.trim() }) as { data: { display_name: string } };
      setEmail('');
      onAdded(data.display_name);
    } catch (failure) {
      setError(eventError(failure));
    } finally {
      setBusy(false);
    }
  };

  return <form className="grid gap-2" onSubmit={(submit) => void add(submit)}>
    <Label htmlFor="guest-email">{t('Add a guest by email')}</Label>
    <div className="flex flex-wrap gap-2">
      <Input id="guest-email" type="email" required maxLength={255} autoComplete="off" className="min-w-48 flex-1" value={email} disabled={busy || disabled}
        aria-describedby="guest-email-help" onChange={(event) => setEmail(event.target.value)} />
      <Button type="submit" disabled={busy || disabled}>{busy ? t('Adding…') : t('Add guest')}</Button>
    </div>
    <p id="guest-email-help" className="text-xs text-muted-foreground">{t('Use the address they sign in with. They need an account here first; adding them does not send an invitation.')}</p>
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
  </form>;
}

interface GuestListProps {
  event: EventProfile;
}

/** One Event's guest list. An Event open to everyone lists only its hosts. */
function GuestList({ event }: GuestListProps) {
  const [draftSearch, setDraftSearch] = useState('');
  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);
  const [data, setData] = useState<GuestsResponse | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const [removing, setRemoving] = useState<EventGuest | null>(null);
  const [removal, setRemoval] = useState<{ busy: boolean; error: string }>({ busy: false, error: '' });
  const heading = useRef<HTMLHeadingElement>(null);
  const requestVersion = useRef(0);
  const url = `/api/events/${encodeURIComponent(event.ulid)}/guests`;
  const everyone = event.visibility === 'everyone';

  const load = useCallback(async (): Promise<void> => {
    const version = ++requestVersion.current;
    setLoading(true);
    setError('');
    const params = new URLSearchParams({ page: String(page) });
    if (search) params.set('search', search);
    try {
      const response = await fetchWrapper.get(`${url}?${params}`) as GuestsResponse;
      if (version !== requestVersion.current) return;
      // Removing the last guest of the last page leaves it empty.
      if (page > response.meta.last_page) setPage(Math.max(1, response.meta.last_page));
      else setData(response);
    } catch (failure) {
      if (version === requestVersion.current) setError(eventError(failure));
    } finally {
      if (version === requestVersion.current) setLoading(false);
    }
  }, [page, search, url]);

  useEffect(() => {
    void load();
    return () => { requestVersion.current += 1; };
  }, [load]);

  const submitSearch = (submit: FormEvent): void => {
    submit.preventDefault();
    setPage(1);
    setSearch(draftSearch.trim());
  };

  const remove = async (): Promise<void> => {
    if (!removing) return;
    setRemoval({ busy: true, error: '' });
    try {
      await fetchWrapper.delete(`${url}/${removing.id}`, {});
      setNotice(t(':name is no longer on the guest list.', { name: removing.display_name }));
      setRemoving(null);
      setRemoval({ busy: false, error: '' });
      // The button that opened the dialog goes with its row.
      heading.current?.focus();
      void load();
    } catch (failure) {
      setRemoval({ busy: false, error: eventError(failure) });
    }
  };

  const total = data?.meta.total ?? 0;
  return <Card><CardContent className="grid gap-5">
    {everyone
      ? <p className="text-sm text-muted-foreground">{t('Everyone with an approved account can see this event, so it has no guest list to look after. Its hosts are shown here.')}</p>
      : <AddGuestForm url={url} disabled={removal.busy} onAdded={(name) => {
        setNotice(t(':name is on the guest list.', { name }));
        void load();
      }} />}
    <section className="grid gap-3" aria-labelledby="guest-list-heading">
      <div className="flex flex-wrap items-baseline justify-between gap-2">
        <h2 id="guest-list-heading" ref={heading} tabIndex={-1} className="font-semibold outline-none">{everyone ? t('Hosts') : t('Guests')}</h2>
        {data && !everyone && <span className="text-sm text-muted-foreground">{tc(':count guest|:count guests', total)}</span>}
      </div>
      {!everyone && (search !== '' || total > 10) && <form role="search" className="flex flex-wrap items-end gap-2" onSubmit={submitSearch}>
        <div className="grid min-w-48 flex-1 gap-1"><Label htmlFor="guest-search">{t('Search guests by name')}</Label><Input id="guest-search" type="search" maxLength={100} value={draftSearch} onChange={(change) => setDraftSearch(change.target.value)} /></div>
        <Button type="submit" variant="outline">{t('Search')}</Button>
      </form>}
      <p role="status" className="text-sm empty:hidden">{notice}</p>
      {error && <div role="alert" className="flex flex-wrap items-center gap-3 text-sm text-destructive"><p>{error}</p><Button variant="outline" onClick={() => void load()}>{t('Try again')}</Button></div>}
      {loading && !data && <p className="text-sm text-muted-foreground">{t('Loading guests…')}</p>}
      {data?.data.length === 0 && <p className="text-sm text-muted-foreground">{search ? t('No guests match this search.') : everyone ? t('This event has no hosts yet.') : t('Nobody is on the guest list yet.')}</p>}
      {data && data.data.length > 0 && <ul className="divide-y" aria-labelledby="guest-list-heading" aria-busy={loading}>
        {data.data.map((guest) => <li key={guest.id} className="flex items-center gap-3 py-2">
          <Avatar name={guest.display_name} src={guest.avatar_url} crop={guest.avatar_crop} sizeClassName="h-9 w-9" />
          <span className="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 gap-y-1"><span className="min-w-0 break-words text-foreground">{guest.display_name}</span>{guest.is_host && <Badge variant="secondary">{t('Host')}</Badge>}</span>
          {!everyone && guest.can_remove && <Button size="sm" variant="outline" aria-label={t('Remove :name', { name: guest.display_name })} onClick={() => { setNotice(''); setRemoval({ busy: false, error: '' }); setRemoving(guest); }}>{t('Remove')}</Button>}
        </li>)}
      </ul>}
      {data && data.meta.last_page > 1 && <nav aria-label={t('Guest list pages')} className="flex items-center justify-between gap-3">
        <Button variant="outline" disabled={loading || page <= 1} onClick={() => setPage((value) => value - 1)}>{t('Previous')}</Button>
        <span className="text-sm">{t('Page :page of :pages', { page: data.meta.current_page, pages: data.meta.last_page })}</span>
        <Button variant="outline" disabled={loading || !data.meta.has_more} onClick={() => setPage((value) => value + 1)}>{t('Next')}</Button>
      </nav>}
    </section>
    <ConfirmDestructive
      open={removing !== null}
      title={t('Remove :name from the guest list?', { name: removing?.display_name ?? '' })}
      description={<>{t('They can no longer open this event. What they uploaded stays in it, and items they already saved stay available to them, privately.')}{removing?.is_host && ` ${t('This also ends their role as host.')}`}</>}
      confirmLabel={t('Remove guest')}
      busy={removal.busy}
      onConfirm={() => void remove()}
      onCancel={() => setRemoving(null)}
    >
      {removal.error && <p role="alert" className="text-sm text-destructive">{removal.error}</p>}
    </ConfirmDestructive>
  </CardContent></Card>;
}

/** An Event's guest list (/events/{ulid}/guests), for its hosts and administrators. */
export function EventGuestsPage() {
  const [event] = useState<EventProfile | null>(() => readInitialData<{ eventGuests?: { event: EventProfile } }>().eventGuests?.event ?? null);
  const eventHref = event ? `/events?event_ulid=${encodeURIComponent(event.ulid)}` : '/events';

  return <div className={READING_PAGE_WIDTH}><AdminPage
    title={event ? t('Guests of :name', { name: event.name }) : t('Guest list')}
    width="reading"
    actions={<div className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
      {event && <a className="underline underline-offset-4" href={eventGuestLinkHref(event.ulid)}>{t('Guest link and QR code')}</a>}
      {event && <a className="underline underline-offset-4" href={`${eventHref}&review=1`}>{t('Review uploads')}</a>}
      <a className="underline underline-offset-4" href={eventHref}>← {event ? t('Back to the event') : t('Back to Events')}</a>
    </div>}
  >
    {event ? <GuestList event={event} /> : <p role="alert" className="text-sm text-destructive">{t('This event could not be loaded. Reload the page to try again.')}</p>}
  </AdminPage></div>;
}

const mount = document.getElementById('event-guests');
if (mount) createRoot(mount).render(<EventGuestsPage />);
