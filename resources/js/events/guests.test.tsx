import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { EventGuestsPage } from '@/events/guests';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';

jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), delete: jest.fn() } }));

const event = { ulid: 'event-one', name: 'Wedding', visibility: 'specific' };
const ana = { id: 3, display_name: 'Ana', is_host: true, can_remove: false };
const sam = { id: 7, display_name: 'Sam', is_host: false, can_remove: true };
const meta = { current_page: 1, last_page: 1, total: 2, per_page: 30, has_more: false };
const url = '/api/events/event-one/guests';

function visit(change: Partial<typeof event> = {}) {
  jest.mocked(readInitialData).mockReturnValue({ eventGuests: { event: { ...event, ...change } } });
  return render(<EventGuestsPage />);
}

describe('Event guest list', () => {
  beforeEach(() => {
    jest.resetAllMocks();
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [ana, sam], meta });
  });

  it('lists hosts and guests, and offers to remove only those this viewer may remove', async () => {
    visit();
    expect(screen.getByRole('heading', { name: 'Guests of Wedding' })).toBeInTheDocument();
    const rows = within(await screen.findByRole('list', { name: 'Guests' })).getAllByRole('listitem');
    expect(rows[0]).toHaveTextContent('AnaHost');
    expect(rows[1]).not.toHaveTextContent('Host');
    expect(screen.getAllByRole('button', { name: /^Remove/ })).toEqual([screen.getByRole('button', { name: 'Remove Sam' })]);
    expect(screen.getByRole('link', { name: 'Guest link and QR code' })).toHaveAttribute('href', '/events/event-one/guest-link');
    expect(screen.getByRole('link', { name: 'Review uploads' })).toHaveAttribute('href', '/events?event_ulid=event-one&review=1');
    expect(screen.getByRole('link', { name: /Back to the event/ })).toHaveAttribute('href', '/events?event_ulid=event-one');
  });

  it('adds a guest by email, and keeps the address when the server refuses it', async () => {
    jest.mocked(fetchWrapper.post).mockRejectedValueOnce('No account with that email can be added yet.').mockResolvedValue({ data: { id: 9, display_name: 'Kim' } });
    visit();
    await screen.findByText('Sam');
    const email = screen.getByLabelText('Add a guest by email');
    fireEvent.change(email, { target: { value: ' kim@example.test ' } });
    fireEvent.submit(email.closest('form')!);
    expect(await screen.findByRole('alert')).toHaveTextContent('No account with that email can be added yet.');
    expect(email).toHaveDisplayValue('kim@example.test');
    fireEvent.submit(email.closest('form')!);
    expect(await screen.findByText('Kim is on the guest list.')).toBeInTheDocument();
    expect(fetchWrapper.post).toHaveBeenLastCalledWith(url, { email: 'kim@example.test' });
    expect(email).toHaveDisplayValue('');
    expect(fetchWrapper.get).toHaveBeenCalledTimes(2);
  });

  it('asks before removing a guest, and says why when it fails', async () => {
    jest.mocked(fetchWrapper.delete).mockRejectedValueOnce('Not found.').mockResolvedValue({ success: true });
    visit();
    fireEvent.click(await screen.findByRole('button', { name: 'Remove Sam' }));
    const dialog = screen.getByRole('alertdialog', { name: 'Remove Sam from the guest list?' });
    expect(fetchWrapper.delete).not.toHaveBeenCalled();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Remove guest' }));
    expect(await within(dialog).findByRole('alert')).toHaveTextContent('Not found.');
    fireEvent.click(within(dialog).getByRole('button', { name: 'Remove guest' }));
    expect(await screen.findByText('Sam is no longer on the guest list.')).toBeInTheDocument();
    expect(fetchWrapper.delete).toHaveBeenLastCalledWith(`${url}/7`, {});
    expect(screen.queryByRole('alertdialog')).toBeNull();
  });

  it('searches by name from the first page once the list is long', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [sam], meta: { ...meta, total: 40, last_page: 2, has_more: true } });
    visit();
    fireEvent.click(await screen.findByRole('button', { name: 'Next' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenLastCalledWith(`${url}?page=2`));
    fireEvent.change(screen.getByLabelText('Search guests by name'), { target: { value: 'sam' } });
    fireEvent.click(screen.getByRole('button', { name: 'Search' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenLastCalledWith(`${url}?page=1&search=sam`));
  });

  it('only shows the hosts of an event that is open to everyone', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [{ ...ana, can_remove: true }], meta: { ...meta, total: 1 } });
    visit({ visibility: 'everyone' });
    expect(await screen.findByRole('list', { name: 'Hosts' })).toHaveTextContent('Ana');
    expect(screen.getByText(/has no guest list to look after/)).toBeInTheDocument();
    expect(screen.queryByLabelText('Add a guest by email')).toBeNull();
    expect(screen.queryByRole('button', { name: /^Remove/ })).toBeNull();
  });
});
