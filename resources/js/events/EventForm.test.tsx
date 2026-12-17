import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { EventForm } from '@/events/EventForm';
import type { EventProfile } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(), put: jest.fn(), delete: jest.fn() } }));

const attendees = [{ id: 3, display_name: 'Alex' }, { id: 7, display_name: 'Sam' }];
const event: EventProfile = { ulid: 'event-one', name: 'Welcome', description: 'Gathering', timezone: 'UTC', starts_at: '2026-12-01T14:00:00+00:00', ends_at: null, visibility: 'specific', can_manage: true, original_downloads: 'everyone', member_ids: [3] };

describe('Event form', () => {
  beforeEach(() => { jest.resetAllMocks(); });

  it('creates selected-attendee events with local date inputs and an event timezone', async () => {
    const created = { ...event, ulid: 'event-new', name: 'Shower' };
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true, data: created });
    const saved = jest.fn();
    render(<EventForm event={null} attendees={attendees} onSaved={saved} />);
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Shower' } });
    fireEvent.change(screen.getByLabelText('Timezone'), { target: { value: 'Europe/London' } });
    fireEvent.change(screen.getByLabelText('Starts at (optional)'), { target: { value: '2026-12-01T14:00:00' } });
    fireEvent.change(screen.getByLabelText('Who can access this event?'), { target: { value: 'specific' } });
    fireEvent.click(screen.getByRole('checkbox', { name: 'Sam' }));
    fireEvent.click(screen.getByRole('button', { name: 'Save event' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/events', { name: 'Shower', description: null, timezone: 'Europe/London', starts_at: new Date('2026-12-01T14:00:00').toISOString(), ends_at: null, visibility: 'specific', original_downloads: 'everyone', discussions_enabled: true, member_ids: [7] }));
    await waitFor(() => expect(saved).toHaveBeenCalledWith(created));
    // The page moves on; the form does not invite a second submission.
    expect(screen.getByRole('button', { name: 'Saving…' })).toBeDisabled();
  });

  it('preserves a failed event edit and clears hidden selected attendees for all-attendee access', async () => {
    jest.mocked(fetchWrapper.patch).mockRejectedValue('Please correct the event.');
    const saved = jest.fn();
    render(<EventForm event={event} attendees={attendees} onSaved={saved} />);
    expect(screen.getByRole('checkbox', { name: 'Alex' })).toBeChecked();
    fireEvent.change(screen.getByLabelText('Name'), { target: { value: 'Updated welcome' } });
    fireEvent.change(screen.getByLabelText('Who can access this event?'), { target: { value: 'everyone' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save event' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Please correct the event.');
    expect(screen.getByLabelText('Name')).toHaveValue('Updated welcome');
    expect(screen.getByRole('button', { name: 'Save event' })).toBeEnabled();
    expect(fetchWrapper.patch).toHaveBeenCalledWith('/api/admin/events/event-one', expect.objectContaining({ visibility: 'everyone', member_ids: [] }));
    expect(saved).not.toHaveBeenCalled();
  });

  it('lets organizers limit original downloads to uploaders and organizers', async () => {
    jest.mocked(fetchWrapper.patch).mockResolvedValue({ success: true, data: event });
    render(<EventForm event={event} attendees={attendees} onSaved={jest.fn()} />);
    expect(screen.getByLabelText('Who can download original files?')).toHaveValue('everyone');
    fireEvent.change(screen.getByLabelText('Who can download original files?'), { target: { value: 'owners_and_organizers' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save event' }));
    await waitFor(() => expect(fetchWrapper.patch).toHaveBeenCalledWith('/api/admin/events/event-one', expect.objectContaining({ original_downloads: 'owners_and_organizers' })));
  });

  it('preserves available selected attendees and explicitly removes unavailable members when saving', async () => {
    jest.mocked(fetchWrapper.patch).mockResolvedValue({ success: true, data: event });
    render(<EventForm event={{ ...event, member_ids: [3, 99] }} attendees={attendees} onSaved={jest.fn()} />);
    expect(screen.getByText('Unavailable attendees will be removed when you save.')).toBeInTheDocument();
    expect(screen.getByRole('checkbox', { name: 'Alex' })).toBeChecked();
    expect(screen.getByRole('checkbox', { name: 'Sam' })).not.toBeChecked();
    fireEvent.click(screen.getByRole('button', { name: 'Save event' }));
    await waitFor(() => expect(fetchWrapper.patch).toHaveBeenCalledWith('/api/admin/events/event-one', expect.objectContaining({ member_ids: [3] })));
  });

  it('reports unsaved changes until they are undone, and while a save is in flight', async () => {
    let finish: (value: unknown) => void = () => undefined;
    jest.mocked(fetchWrapper.patch).mockImplementation(() => new Promise((resolve) => { finish = resolve; }));
    const dirty = jest.fn();
    const busy = jest.fn();
    render(<EventForm event={event} attendees={attendees} onSaved={jest.fn()} onDirtyChange={dirty} onBusyChange={busy} />);
    expect(dirty).toHaveBeenLastCalledWith(false);
    fireEvent.click(screen.getByRole('checkbox', { name: 'Sam' }));
    expect(dirty).toHaveBeenLastCalledWith(true);
    fireEvent.click(screen.getByRole('checkbox', { name: 'Sam' }));
    expect(dirty).toHaveBeenLastCalledWith(false);
    fireEvent.change(screen.getByLabelText('Description'), { target: { value: 'Changed' } });
    expect(dirty).toHaveBeenLastCalledWith(true);
    expect(busy).toHaveBeenLastCalledWith(false);
    fireEvent.click(screen.getByRole('button', { name: 'Save event' }));
    expect(busy).toHaveBeenLastCalledWith(true);
    await act(async () => { finish({ success: true, data: event }); });
  });
});
