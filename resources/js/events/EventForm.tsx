import { type FormEvent, type ReactNode, useEffect, useState } from 'react';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Textarea } from '@/components/ui/textarea';
import { type EventAttendee, eventError, type EventProfile, type OriginalDownloads } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';
import { moduleEnabled } from '@/instance';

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
      {attendees.length === 0 && <p className="text-sm text-muted-foreground">No attendees available.</p>}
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
  const [initial] = useState(() => JSON.stringify({ name, description, timezone, startsAt, endsAt, visibility, originalDownloads, discussions, members: [...members].sort((a, b) => a - b) }));
  const [busy, setBusy] = useState(false);
  const [error, setError] = useState('');
  const dirty = JSON.stringify({ name, description, timezone, startsAt, endsAt, visibility, originalDownloads, discussions, members: [...members].sort((a, b) => a - b) }) !== initial;

  useEffect(() => { onDirtyChange?.(dirty); }, [dirty, onDirtyChange]);
  useEffect(() => { onBusyChange?.(busy); }, [busy, onBusyChange]);

  const save = async (submit: FormEvent): Promise<void> => {
    submit.preventDefault();
    setBusy(true);
    setError('');
    try {
      const body = { name: name.trim(), description: description.trim() || null, timezone: timezone.trim(), starts_at: startsAt ? new Date(startsAt).toISOString() : null, ends_at: endsAt ? new Date(endsAt).toISOString() : null, visibility, original_downloads: originalDownloads, discussions_enabled: discussions, member_ids: visibility === 'specific' ? members : [] };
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
    <div className="grid gap-1"><Label htmlFor="event-name">Name</Label><Input id="event-name" required maxLength={255} value={name} onChange={(event) => setName(event.target.value)} disabled={busy} /></div>
    <div className="grid gap-1"><Label htmlFor="event-description">Description</Label><Textarea id="event-description" value={description} onChange={(event) => setDescription(event.target.value)} disabled={busy} /></div>
    <div className="grid gap-1"><Label htmlFor="event-timezone">Timezone</Label><Input id="event-timezone" placeholder="Europe/London" required value={timezone} onChange={(event) => setTimezone(event.target.value)} disabled={busy} /></div>
    <div className="grid gap-1"><Label htmlFor="event-start">Starts at (optional)</Label><Input id="event-start" type="datetime-local" step="1" value={startsAt} onChange={(event) => setStartsAt(event.target.value)} disabled={busy} /></div>
    <div className="grid gap-1"><Label htmlFor="event-end">Ends at (optional)</Label><Input id="event-end" type="datetime-local" step="1" value={endsAt} onChange={(event) => setEndsAt(event.target.value)} disabled={busy} /><p className="text-xs text-muted-foreground">Enter times in your device timezone ({Intl.DateTimeFormat().resolvedOptions().timeZone}). The timezone above controls how the event is displayed.</p></div>
    <div className="grid gap-1"><Label htmlFor="event-visibility">Who can access this event?</Label><select id="event-visibility" className="rounded border bg-background p-2" value={visibility} disabled={busy} onChange={(event) => setVisibility(event.target.value as EventProfile['visibility'])}><option value="everyone">All attendees</option><option value="specific">Selected attendees</option></select></div>
    {moduleEnabled('discussions') && <Label><input type="checkbox" checked={discussions} disabled={busy} onChange={(e) => setDiscussions(e.target.checked)} /> Allow comments on photos and videos</Label>}
    <div className="grid gap-1"><Label htmlFor="event-original-downloads">Who can download original files?</Label><select id="event-original-downloads" className="rounded border bg-background p-2" value={originalDownloads} disabled={busy} onChange={(event) => setOriginalDownloads(event.target.value as OriginalDownloads)}><option value="everyone">Everyone who can see an item</option><option value="owners_and_organizers">Only the uploader and organizers</option></select><p className="text-xs text-muted-foreground">Uploaders can allow or block downloads of their own items either way. Viewing and streaming are not affected, and nobody can download without signing in.</p></div>
    {unavailableMembers && <p className="text-sm text-muted-foreground">Unavailable attendees will be removed when you save.</p>}
    {visibility === 'specific' && <AttendeePicker attendees={attendees} selected={members} onChange={setMembers} disabled={busy} label="Selected attendees" />}
    <div className="flex flex-wrap items-center gap-3"><Button type="submit" disabled={busy}>{busy ? 'Saving…' : 'Save event'}</Button>{cancel}</div>
  </form>;
}
