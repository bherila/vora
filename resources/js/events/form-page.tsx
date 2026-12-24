import { type MouseEvent, useCallback, useEffect, useRef, useState } from 'react';
import { createRoot } from 'react-dom/client';

import { AdminPage } from '@/admin/AdminPage';
import { Card, CardContent } from '@/components/ui/card';
import { EventForm } from '@/events/EventForm';
import { eventFormReturnPath, openPage } from '@/events/links';
import type { EventAttendee, EventProfile } from '@/events/types';
import { readInitialData } from '@/initialData';
import { t } from '@/lib/i18n';

const DISCARD_PROMPT = t('Discard your unsaved event changes?');

interface EventFormData {
  event: EventProfile | null;
  attendees: EventAttendee[];
}

function backLabel(href: string): string {
  return href.startsWith('/events/organizer') ? t('Back to Manage attendees') : href.startsWith('/attendees') ? t('Back to attendees') : t('Back to Events');
}

/**
 * Create event (/events/new) and Edit event (/events/{ulid}/edit) as a page.
 * A new event opens once saved; an edited one returns to where the admin came
 * from. The page warns before leaving with unsaved changes or while saving.
 */
export function EventFormPage() {
  const [data] = useState<EventFormData | null>(() => readInitialData<{ eventForm?: EventFormData }>().eventForm ?? null);
  const [backHref] = useState(() => eventFormReturnPath(new URLSearchParams(window.location.search).get('from'), document.referrer, window.location.origin));
  const [dirty, setDirty] = useState(false);
  const [busy, setBusy] = useState(false);
  const unsavedRef = useRef(false);
  const leavingRef = useRef(false);
  const editing = data?.event ?? null;

  useEffect(() => { unsavedRef.current = dirty || busy; }, [dirty, busy]);

  useEffect(() => {
    const guard = (event: BeforeUnloadEvent): void => {
      if (leavingRef.current || !unsavedRef.current) return;
      event.preventDefault();
      event.returnValue = '';
    };
    window.addEventListener('beforeunload', guard);
    return () => window.removeEventListener('beforeunload', guard);
  }, []);

  // In-page links ask first, so leaving on purpose doesn't also hit the
  // browser's generic prompt.
  const confirmLeave = useCallback((event: MouseEvent<HTMLAnchorElement>): void => {
    if (leavingRef.current || !unsavedRef.current) return;
    if (window.confirm(DISCARD_PROMPT)) {
      leavingRef.current = true;
    } else {
      event.preventDefault();
    }
  }, []);

  const saved = (event: EventProfile): void => {
    leavingRef.current = true;
    openPage(editing ? backHref : `/events?event_ulid=${encodeURIComponent(event.ulid)}`);
  };

  return (
    <AdminPage
      title={editing ? t('Edit event') : t('Create event')}
      description={t('Organize attendee uploads with access controlled by this event.')}
      actions={<a className="text-sm underline underline-offset-4" href={backHref} onClick={confirmLeave}>← {backLabel(backHref)}</a>}
      width="reading"
    >
      <Card>
        <CardContent>
          {data ? (
            <EventForm
              event={data.event}
              attendees={data.attendees}
              onSaved={saved}
              onDirtyChange={setDirty}
              onBusyChange={setBusy}
              cancel={<a className="text-sm underline underline-offset-4" href={backHref} onClick={confirmLeave}>{t('Cancel')}</a>}
            />
          ) : (
            <p role="alert" className="text-sm text-destructive">{t('This event could not be loaded. Reload the page to try again.')}</p>
          )}
        </CardContent>
      </Card>
    </AdminPage>
  );
}

const mount = document.getElementById('event-form');
if (mount) createRoot(mount).render(<EventFormPage />);
