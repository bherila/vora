import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { EventFormPage } from '@/events/form-page';
import { eventFormHref, eventFormReturnPath, openPage } from '@/events/links';
import type { EventProfile } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/initialData', () => ({
  readInitialData: () => {
    const el = document.getElementById('initial-data');
    return el?.textContent ? JSON.parse(el.textContent) : {};
  },
}));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(), put: jest.fn(), delete: jest.fn() } }));
jest.mock('@/events/links', () => ({ ...jest.requireActual<typeof import('@/events/links')>('@/events/links'), openPage: jest.fn() }));

const attendees = [{ id: 3, display_name: 'Alex' }, { id: 7, display_name: 'Sam' }];
const event: EventProfile = { ulid: '01JEVENTFORMPAGE000000000A', name: 'Welcome', description: 'Gathering', timezone: 'UTC', starts_at: null, ends_at: null, visibility: 'everyone', can_manage: true, can_edit: true, original_downloads: 'everyone', member_ids: [] };

function setInitialData(eventForm: { event: EventProfile | null; attendees: typeof attendees } | null, path = '/events/new'): void {
  window.history.replaceState({}, '', path);
  document.body.innerHTML = '<script id="initial-data" type="application/json"></script>';
  const el = document.getElementById('initial-data');
  if (el && eventForm) el.textContent = JSON.stringify({ eventForm });
}

function clickBack(): boolean {
  // fireEvent returns false when a handler called preventDefault.
  return fireEvent.click(screen.getByRole('link', { name: /^← Back/ }));
}

function unloadPrevented(): boolean {
  const unload = new Event('beforeunload', { cancelable: true });
  window.dispatchEvent(unload);
  return unload.defaultPrevented;
}

describe('Event form page', () => {
  beforeEach(() => {
    jest.resetAllMocks();
    window.confirm = jest.fn(() => false);
  });

  it('creates an event and then opens it', async () => {
    setInitialData({ event: null, attendees });
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true, data: { ...event, name: 'Shower' } });
    render(<EventFormPage />);
    expect(screen.getByRole('heading', { level: 1, name: 'Create event' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: '← Back to Events' })).toHaveAttribute('href', '/events');
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Shower' } });
    expect(unloadPrevented()).toBe(true);
    fireEvent.click(screen.getByRole('button', { name: 'Save event' }));
    await waitFor(() => expect(openPage).toHaveBeenCalledWith(`/events?event_ulid=${event.ulid}`));
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/events', expect.objectContaining({ name: 'Shower' }));
    // Leaving for the new event is not an unsaved change.
    expect(unloadPrevented()).toBe(false);
  });

  it('edits an event and returns to the view it was opened from', async () => {
    setInitialData({ event, attendees }, `/events/${event.ulid}/edit?from=${encodeURIComponent(`/events?event_ulid=${event.ulid}`)}`);
    jest.mocked(fetchWrapper.patch).mockResolvedValue({ success: true, data: event });
    render(<EventFormPage />);
    expect(screen.getByRole('heading', { level: 1, name: 'Edit event' })).toBeInTheDocument();
    expect(screen.getByLabelText('Name')).toHaveValue('Welcome');
    expect(screen.getByRole('link', { name: '← Back to Events' })).toHaveAttribute('href', `/events?event_ulid=${event.ulid}`);
    expect(screen.getByRole('link', { name: 'Cancel' })).toHaveAttribute('href', `/events?event_ulid=${event.ulid}`);
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Welcome back' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save event' }));
    await waitFor(() => expect(openPage).toHaveBeenCalledWith(`/events?event_ulid=${event.ulid}`));
    expect(fetchWrapper.patch).toHaveBeenCalledWith(`/api/admin/events/${event.ulid}`, expect.objectContaining({ name: 'Welcome back' }));
  });

  it('leaves without asking when nothing changed, and asks once something has', () => {
    setInitialData({ event, attendees }, `/events/${event.ulid}/edit?from=%2Fevents%2Forganizer`);
    render(<EventFormPage />);
    expect(screen.getByRole('link', { name: '← Back to Manage attendees' })).toHaveAttribute('href', '/events/organizer');
    expect(unloadPrevented()).toBe(false);
    expect(clickBack()).toBe(true);
    expect(window.confirm).not.toHaveBeenCalled();

    fireEvent.change(screen.getByLabelText('Who can access this event?'), { target: { value: 'specific' } });
    expect(unloadPrevented()).toBe(true);
    expect(clickBack()).toBe(false);
    expect(window.confirm).toHaveBeenCalledWith('Discard your unsaved event changes?');

    jest.mocked(window.confirm).mockReturnValue(true);
    expect(clickBack()).toBe(true);
  });

  it('treats a save in flight as unsaved, and lets an untouched form go after it fails', async () => {
    setInitialData({ event, attendees }, `/events/${event.ulid}/edit`);
    let fail: (reason: unknown) => void = () => undefined;
    jest.mocked(fetchWrapper.patch).mockImplementation(() => new Promise((_, reject) => { fail = reject; }));
    render(<EventFormPage />);
    fireEvent.click(screen.getByRole('button', { name: 'Save event' }));
    expect(unloadPrevented()).toBe(true);
    expect(clickBack()).toBe(false);

    await act(async () => { fail('The event could not be saved.'); });
    expect(await screen.findByRole('alert')).toHaveTextContent('The event could not be saved.');
    // Nothing was changed, so a failed save of an untouched form can be left.
    expect(unloadPrevented()).toBe(false);
    expect(openPage).not.toHaveBeenCalled();
  });

  it('shows an error instead of the form when the page has no event data', () => {
    setInitialData(null);
    render(<EventFormPage />);
    expect(screen.getByRole('alert')).toHaveTextContent('This event could not be loaded.');
    expect(screen.queryByLabelText('Name')).toBeNull();
  });
});

describe('Event form links', () => {
  const origin = 'http://localhost';

  it('carries the page to return to unless it is the Events page', () => {
    expect(eventFormHref(null)).toBe('/events/new');
    expect(eventFormHref('01JEVENT', '/events')).toBe('/events/01JEVENT/edit');
    expect(eventFormHref('01JEVENT', '/events?section=events')).toBe('/events/01JEVENT/edit?from=%2Fevents%3Fsection%3Devents');
  });

  it('returns only to the Events views and the organizer page', () => {
    expect(eventFormReturnPath('/events?section=events', '', origin)).toBe('/events?section=events');
    expect(eventFormReturnPath('/attendees/12?event_ulid=x', '', origin)).toBe('/attendees/12?event_ulid=x');
    expect(eventFormReturnPath('/events/organizer', '', origin)).toBe('/events/organizer');
    expect(eventFormReturnPath(null, `${origin}/events?event_ulid=abc`, origin)).toBe('/events?event_ulid=abc');
    for (const unsafe of ['https://evil.example/events', '//evil.example/events', '/\\evil.example', 'javascript:alert(1)', '/admin/users', '/events/new', '/events/abc/edit', '/library']) {
      expect(eventFormReturnPath(unsafe, '', origin)).toBe('/events');
    }
    expect(eventFormReturnPath(null, 'https://evil.example/events?x=1', origin)).toBe('/events');
    expect(eventFormReturnPath(null, '', origin)).toBe('/events');
  });
});
