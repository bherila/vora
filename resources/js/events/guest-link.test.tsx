import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { toast } from 'sonner';

import { ago, type GuestLinkData, GuestLinkPage } from '@/events/guest-link';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/initialData', () => ({
  readInitialData: () => JSON.parse(document.getElementById('initial-data')?.textContent || '{}'),
}));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), delete: jest.fn() } }));
jest.mock('sonner', () => ({ toast: { error: jest.fn(), success: jest.fn() }, Toaster: () => null }));

const URL = 'https://photos.example.test/join/event/7KQM-2VXD-9HTR';
const none: GuestLinkData = {
  event: { ulid: '01JGUESTLINKPAGE0000000000', name: 'Ana & Luis', timezone: 'America/New_York' },
  link: null, defaults: { max_uses: 150, last_day: '2027-06-19' }, max_guests: 500, total: 0, guests: [],
};
const made: GuestLinkData = { ...none, link: { id: 7, url: URL, max_uses: 150, uses: 84, expires_at: '2027-06-20T03:59:59+00:00' } };
const api = `/api/events/${none.event.ulid}/guest-link`;

function open(guestLink: GuestLinkData | null): void {
  document.body.innerHTML = '<script id="initial-data" type="application/json"></script>';
  const el = document.getElementById('initial-data');
  if (el && guestLink) el.textContent = JSON.stringify({ guestLink });
  render(<GuestLinkPage />);
}

describe('Guest link page', () => {
  beforeEach(() => jest.resetAllMocks());

  it('makes a link and shows it with its QR code', async () => {
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true, data: { ...made, link: { ...made.link, uses: 0 } } });
    open(none);
    expect(screen.queryByText('Joined by link')).not.toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Guest list' })).toHaveAttribute('href', `/events/${none.event.ulid}/guests`);
    fireEvent.change(screen.getByLabelText('How many guests can join'), { target: { value: '80' } });
    fireEvent.change(screen.getByLabelText('Works until the end of'), { target: { value: '2027-06-25' } });
    fireEvent.click(screen.getByRole('button', { name: 'Make guest link' }));

    expect(await screen.findByLabelText('Link')).toHaveValue(URL);
    expect(fetchWrapper.post).toHaveBeenCalledWith(api, { max_uses: 80, last_day: '2027-06-25', replaces: null });
    expect(screen.getByRole('img', { name: 'QR code for the guest link' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Print QR code' })).toHaveAttribute('href', `/events/${none.event.ulid}/guest-link/card`);
    // The Event's day, not the reader's or UTC's.
    expect(screen.getByText('Works until Saturday, June 19, 2027')).toBeInTheDocument();
  });

  it('says why a link could not be made and lets the organizer try again', async () => {
    jest.mocked(fetchWrapper.post).mockRejectedValue('Guest links aren’t set up yet.');
    open(none);
    fireEvent.click(screen.getByRole('button', { name: 'Make guest link' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Guest links aren’t set up yet.');
    expect(screen.getByRole('button', { name: 'Make guest link' })).toBeEnabled();
  });

  it('shows how many joined, and who still has to do something', () => {
    open({
      ...made, total: 84, guests: [
        { id: 1, display_name: 'Maya', joined_at: new Date(Date.now() - 120_000).toISOString(), state: 'joined' },
        { id: 2, display_name: 'Sam', joined_at: '2027-06-01T10:00:00Z', state: 'needs_birth_date' },
        { id: 3, display_name: 'Jon', joined_at: '2027-06-01T10:00:00Z', state: 'removed' },
      ],
    });
    expect(screen.getByText('84 of 150 places taken')).toBeInTheDocument();
    expect(screen.getByText('66 places left')).toBeInTheDocument();
    const [maya, sam, jon] = screen.getAllByRole('listitem') as [HTMLElement, HTMLElement, HTMLElement];
    expect(within(maya).getByText('2 minutes ago')).toBeInTheDocument();
    expect(within(sam).getByText('Needs a birth date')).toBeInTheDocument();
    expect(within(jon).getByText('Removed from the guest list')).toBeInTheDocument();
    expect(screen.getByText('And 81 more guests')).toBeInTheDocument();
  });

  it('copies the link', async () => {
    const writeText = jest.fn().mockResolvedValueOnce(undefined).mockRejectedValueOnce(new Error('denied'));
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });
    open(made);
    fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));
    await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Link copied.'));
    expect(writeText).toHaveBeenCalledWith(URL);
    fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));
    await waitFor(() => expect(toast.error).toHaveBeenCalled());
  });

  it('asks before replacing the link and shows the new one', async () => {
    const next = 'https://photos.example.test/join/event/NEW1-NEW2-NEW3';
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true, data: { ...made, link: { ...made.link, id: 8, url: next, uses: 0 } } });
    open(made);
    fireEvent.click(screen.getByRole('button', { name: 'Replace link' }));
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Replace link' }));
    await waitFor(() => expect(screen.getByLabelText('Link')).toHaveValue(next));
    expect(fetchWrapper.post).toHaveBeenCalledWith(api, { max_uses: 150, last_day: '2027-06-19', replaces: 7 });
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });

  it('turns the link off after a confirmation, and keeps it when that fails', async () => {
    jest.mocked(fetchWrapper.delete).mockRejectedValueOnce('The sign-in provider is unavailable.').mockResolvedValueOnce({ success: true, data: none });
    open(made);
    const turnOff = (): void => {
      fireEvent.click(screen.getByRole('button', { name: 'Turn off' }));
      fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Turn off' }));
    };
    turnOff();
    expect(await screen.findByRole('alert')).toHaveTextContent('The sign-in provider is unavailable.');
    expect(screen.getByLabelText('Link')).toHaveValue(URL);
    turnOff();
    expect(await screen.findByRole('button', { name: 'Make guest link' })).toBeInTheDocument();
    expect(fetchWrapper.delete).toHaveBeenLastCalledWith(api, { link: 7 });
  });

  it('stops showing a link that a failed replacement ended, and still says what went wrong', async () => {
    jest.mocked(fetchWrapper.post).mockRejectedValue('The sign-in provider is unavailable.');
    jest.mocked(fetchWrapper.get).mockResolvedValue({ success: true, data: none });
    open(made);
    fireEvent.click(screen.getByRole('button', { name: 'Replace link' }));
    fireEvent.click(within(screen.getByRole('dialog')).getByRole('button', { name: 'Replace link' }));
    expect(await screen.findByRole('button', { name: 'Make guest link' })).toBeEnabled();
    expect(screen.queryByLabelText('Link')).not.toBeInTheDocument();
    expect(screen.getByRole('alert')).toHaveTextContent('The sign-in provider is unavailable.');
    expect(fetchWrapper.get).toHaveBeenCalledWith(api);
  });

  it('can be used again when the link it made is already over', async () => {
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true, data: none });
    open(none);
    fireEvent.click(screen.getByRole('button', { name: 'Make guest link' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalled());
    await waitFor(() => expect(screen.getByRole('button', { name: 'Make guest link' })).toBeEnabled());
  });

  it('says so when the page has no data', () => {
    open(null);
    expect(screen.getByRole('alert')).toHaveTextContent('This page could not be loaded.');
  });

  it('writes times as people say them', () => {
    const now = Date.parse('2027-06-12T12:00:00Z');
    expect(ago('2027-06-12T12:00:30Z', now)).toBe('this minute');
    expect(ago('2027-06-12T09:00:00Z', now)).toBe('3 hours ago');
    expect(ago('2027-06-11T09:00:00Z', now)).toBe('yesterday');
  });
});
