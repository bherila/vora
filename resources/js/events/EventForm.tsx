import { type FormEvent, type ReactNode, useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { type EventAttendee, eventError, type EventProfile, type OriginalDownloads } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { moduleEnabled } from '@/instance';
import { t } from '@/lib/i18n';

interface AttendeePickerProps {
  attendees: EventAttendee[];
  selected: number[];
  onChange: (ids: number[]) => void;
  disabled: boolean;
  label: string;
}

export function AttendeePicker({ attendees, selected, onChange, disabled, label }: AttendeePickerProps) {
  return <fieldset className="grid gap-2" disabled={disabled}>
    <legend className="mb-2 text-sm font-medium">{label}</legend>
    <div className="grid max-h-48 gap-2 overflow-y-auto rounded border p-3">
      {attendees.length === 0 && <p className="text-sm text-muted-foreground">{t('No attendees available.')}</p>}
      {attendees.map((attendee) => <label key={attendee.id} className="flex items-center gap-2 text-sm">
        <input type="checkbox" checked={selected.includes(attendee.id)} onChange={(event) => onChange(event.target.checked ? [...selected, attendee.id] : selected.filter((id) => id !== attendee.id))} />
        {attendee.display_name}
      </label>)}
    </div>
  </fieldset>;
}

function localDateTime(value: string | null | undefined): string {
  if (!value) return '';
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return '';
  const part = (number: number): string => String(number).padStart(2, '0');
  return `${date.getFullYear()}-${part(date.getMonth() + 1)}-${part(date.getDate())}T${part(date.getHours())}:${part(date.getMinutes())}:${part(date.getSeconds())}`;
}

/** The margin suggested when the rule is turned on (EventCaptureWindow::DEFAULT_HOURS). */
const DEFAULT_CAPTURE_HOURS = 3;
/** EventCaptureWindow::MAX_HOURS. */
const MAX_CAPTURE_HOURS = 48;

interface CaptureWindowFieldProps {
  enabled: boolean;
  hours: string;
  /** Whether the Event has both a start and an end. */
  available: boolean;
  disabled: boolean;
  onEnabledChange: (enabled: boolean) => void;
  onHoursChange: (hours: string) => void;
}

/** The per-Event capture-time rule: refuse attendees' files taken outside the Event's dates. */
export function CaptureWindowField({ enabled, hours, available, disabled, onEnabledChange, onHoursChange }: CaptureWindowFieldProps) {
  return <fieldset className="grid gap-2" disabled={disabled}>
    <Label><input type="checkbox" checked={enabled} disabled={!available} aria-describedby="event-capture-help" onChange={(change) => onEnabledChange(change.target.checked)} />{' '}{t('Only accept photos and videos taken during the Event')}</Label>
    {enabled && <div className="flex flex-wrap items-center gap-2 pl-6 text-sm">
      <span aria-hidden="true">{t('Hours allowed before and after:')}</span>
      <Input id="event-capture-hours" type="number" inputMode="numeric" className="w-20" required min={0} max={MAX_CAPTURE_HOURS} step={1} value={hours}
        aria-label={t('Hours allowed before and after the Event')} onChange={(change) => onHoursChange(change.target.value)} />
    </div>}
    <p id="event-capture-help" className="text-xs text-muted-foreground">{available
      ? t('Uploads taken outside the Event’s dates are refused. Files without a capture time are still accepted, and organizers are not limited. Media already in the Event stay.')
      : t('Set both a start and an end to use this.')}</p>
  </fieldset>;
}

interface EventFormProps {
  /** The event to edit, or null to create one. */
  event: EventProfile | null;
  attendees: EventAttendee[];
  /** Called with the saved event once the API accepts it; the form stays disabled after that. */
  onSaved: (saved: EventProfile) => void;
  /** Reports whether any field differs from what was loaded. */
  onDirtyChange?: (dirty: boolean) => void;
  /** Reports while a save is in flight. */
  onBusyChange?: (busy: boolean) => void;
  /** Shown beside the save button, such as a link back. */
  cancel?: ReactNode;
}

/** The create/edit event form; it saves through /api/admin/events. */
export function EventForm({ event, attendees, onSaved, onDirtyChange, onBusyChange, cancel }: EventFormProps) {
  const [name, setName] = useState(event?.name ?? '');
  const [description, setDescription] = useState(event?.description ?? '');
  const [timezone, setTimezone] = useState(event?.timezone ?? Intl.DateTimeFormat().resolvedOptions().timeZone);
  const [startsAt, setStartsAt] = useState(localDateTime(event?.starts_at));
  const [endsAt, setEndsAt] = useState(localDateTime(event?.ends_at));
  const [visibility, setVisibility] = useState(event?.visibility ?? 'everyone');
  const [discussions, setDiscussions] = useState(event?.discussions_enabled ?? true);
  const [originalDownloads, setOriginalDownloads] = useState<OriginalDownloads>(event?.original_downloads ?? 'everyone');
  const availableIds = new Set(attendees.map((attendee) => attendee.id));
  const unavailableMembers = event?.member_ids?.some((id) => !availableIds.has(id)) ?? false;
  const [members, setMembers] = useState(() => (event?.member_ids ?? []).filter((id) => availableIds.has(id)));
  const unavailableHosts = event?.host_ids?.some((id) => !availableIds.has(id)) ?? false;
  const [hosts, setHosts] = useState(() => (event?.host_ids ?? []).filter((id) => availableIds.has(id)));
  const [limitCapture, setLimitCapture] = useState(event?.capture_window_hours != null);
  const [captureHours, setCaptureHours] = useState(String(event?.capture_window_hours ?? DEFAULT_CAPTURE_HOURS));
  // The rule compares capture times with both dates, so it needs them.
  const hasDates = startsAt !== '' && endsAt !== '';
  // Anything but a whole number goes as typed, for the server to explain.
  const captureWindow = limitCapture && hasDates ? (/^\d+$/.test(captureHours.trim()) ? Number(captureHours) : captureHours) : null;
  const fields = (): string => JSON.stringify({ name, description, timezone, startsAt, endsAt, visibility, originalDownloads, discussions, members: [...members].sort((a, b) => a - b), hosts: [...hosts].sort((a, b) => a - b), captureWindow });
  const [initial] = useState(fields);
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const dirty = fields() !== initial;

  useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);
  useEffect(() => { onBusyChange?.(busy); }, [busy, onBusyChange]);

  const save = async (submit: FormEvent): Promise<void> => {
    submit.preventDefault();
    setBusy(true);
    setError('');
    try {
      const body = { name: name.trim(), description: description.trim() || null, timezone: timezone.trim(), starts_at: startsAt ? new Date(startsAt).toISOString() : null, ends_at: endsAt ? new Date(endsAt).toISOString() : null, visibility, original_downloads: originalDownloads, discussions_enabled: discussions, member_ids: visibility === 'specific' ? members : [], ...(event && { known_member_ids: event.member_ids ?? [] }), host_ids: hosts, capture_window_hours: captureWindow };
      const response = (event
        ? await fetchWrapper.patch(`/api/admin/events/${encodeURIComponent(event.ulid)}`, body)
        : await fetchWrapper.post('/api/admin/events', body)) as { data: EventProfile };
      // Stay disabled: the page moves on to the saved event.
      onSaved(response.data);
    } catch (error) {
      setError(eventError(error));
      setBusy(false);
    }
  };

  return <form className="grid gap-4" onSubmit={(submit) => void save(submit)}>
    {error && <p role="alert" className="text-sm text-destructive">{error}</p>}
    <div className="grid gap-1"><Label htmlFor="event-name">{t('Name')}</Label><Input id="event-name" required maxLength={255} value={name} onChange={(event) => setName(event.target.value)} disabled={busy} /></div>
    <div className="grid gap-1"><Label htmlFor="event-description">{t('Description')}</Label><Textarea id="event-description" value={description} onChange={(event) => setDescription(event.target.value)} disabled={busy} /></div>
    <div className="grid gap-1"><Label htmlFor="event-timezone">{t('Timezone')}</Label><Input id="event-timezone" placeholder={t('Europe/London')} required value={timezone} onChange={(event) => setTimezone(event.target.value)} disabled={busy} /></div>
    <div className="grid gap-1"><Label htmlFor="event-start">{t('Starts at (optional)')}</Label><Input id="event-start" type="datetime-local" step="1" value={startsAt} onChange={(event) => setStartsAt(event.target.value)} disabled={busy} /></div>
    <div className="grid gap-1"><Label htmlFor="event-end">{t('Ends at (optional)')}</Label><Input id="event-end" type="datetime-local" step="1" value={endsAt} onChange={(event) => setEndsAt(event.target.value)} disabled={busy} /><p className="text-xs text-muted-foreground">{t('Enter times in your device timezone (:time_zone). The timezone above controls how the event is displayed.', { time_zone: Intl.DateTimeFormat().resolvedOptions().timeZone })}</p></div>
    <div className="grid gap-1"><Label htmlFor="event-visibility">{t('Who can access this event?')}</Label><select id="event-visibility" className="w-full min-w-0 rounded border bg-background p-2" value={visibility} disabled={busy} onChange={(event) => setVisibility(event.target.value as EventProfile['visibility'])}><option value="everyone">{t('All attendees')}</option><option value="specific">{t('Selected attendees')}</option></select></div>
    {moduleEnabled('discussions') && <Label><input type="checkbox" checked={discussions} disabled={busy} onChange={(e) => setDiscussions(e.target.checked)} />{' '}{t('Allow comments on photos and videos')}</Label>}
    <div className="grid gap-1"><Label htmlFor="event-original-downloads">{t('Who can download original files?')}</Label><select id="event-original-downloads" className="w-full min-w-0 rounded border bg-background p-2" value={originalDownloads} disabled={busy} onChange={(event) => setOriginalDownloads(event.target.value as OriginalDownloads)}><option value="everyone">{t('Everyone who can see an item')}</option><option value="owners_and_organizers">{t('Only the uploader and organizers')}</option></select><p className="text-xs text-muted-foreground">{t('Uploaders can allow or block downloads of their own items either way. Viewing and streaming are not affected, and nobody can download without signing in.')}</p></div>
    <CaptureWindowField enabled={limitCapture && hasDates} hours={captureHours} available={hasDates} disabled={busy} onEnabledChange={setLimitCapture} onHoursChange={setCaptureHours} />
    {(unavailableMembers || unavailableHosts) && <p className="text-sm text-muted-foreground">{t('Unavailable attendees will be removed when you save.')}</p>}
    {visibility === 'specific' && <AttendeePicker attendees={attendees} selected={members} onChange={setMembers} disabled={busy} label={t('Selected attendees')} />}
    <div className="grid gap-1">
      <AttendeePicker attendees={attendees} selected={hosts} onChange={setHosts} disabled={busy} label={t('Hosts (optional)')} />
      <p className="text-xs text-muted-foreground">{t('Hosts look after this event only: they manage its guest list, approve or reject its uploads and pin its media. They are always on the guest list. Choose people you trust: what they approve appears in the event right away.')}</p>
    </div>
    <div className="flex flex-wrap items-center gap-3"><Button type="submit" disabled={busy}>{busy ? t('Saving…') : t('Save event')}</Button>{cancel}</div>
  </form>;
}
