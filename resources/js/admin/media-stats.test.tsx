import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { MediaStatsPage } from '@/admin/media-stats';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn() } }));

const events = {
  range: { from: '2026-11-21', to: '2026-12-20' },
  totals: { views: 41, plays: 3, downloads: 5, bytes_sent: 12 * 1024 ** 2, items: 9 },
  data: [
    { event: { ulid: '01JEVENTSHOWER0000000000AA', name: 'Shower' }, views: 40, plays: 3, downloads: 5, bytes_sent: 12 * 1024 ** 2, items: 8 },
    { event: null, views: 1, plays: 0, downloads: 0, bytes_sent: 0, items: 1 },
  ],
};
const items = {
  event: { ulid: '01JEVENTSHOWER0000000000AA', name: 'Shower' },
  data: [{ ulid: '01JITEMCAKE000000000000000', title: 'Cake', type: 'photo', uploader: { id: 3, name: 'Ben' }, views: 30, plays: 0, downloads: 4, bytes_sent: 9 * 1024 ** 2 }],
};

describe('MediaStatsPage', () => {
  beforeEach(() => {
    jest.mocked(fetchWrapper.get).mockReset().mockImplementation((url: string) => Promise.resolve(url.includes('/items') ? items : events));
  });

  it('shows totals and Events for the range, and an Event’s top items linking to the viewer', async () => {
    render(<MediaStatsPage />);
    expect(await screen.findByText('41')).toBeInTheDocument();
    expect(screen.getByText('12.00 MB', { selector: 'dd' })).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Not in an Event' })).toBeInTheDocument();
    expect(jest.mocked(fetchWrapper.get).mock.calls[0]![0]).toMatch(/^\/api\/admin\/media-stats\/events\?from=\d{4}-\d{2}-\d{2}&to=\d{4}-\d{2}-\d{2}&sort=views$/);

    fireEvent.click(screen.getByRole('button', { name: 'Shower' }));
    const top = await screen.findByRole('table', { name: 'Top items in Shower' });
    expect(within(top).getByRole('link', { name: 'Cake' })).toHaveAttribute('href', '/events?event_ulid=01JEVENTSHOWER0000000000AA&item=01JITEMCAKE000000000000000');
    expect(within(top).getByText('Ben')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Shower' })).toHaveAttribute('aria-expanded', 'true');
  });

  it('sorts and changes the range', async () => {
    render(<MediaStatsPage />);
    await screen.findByText('41');
    fireEvent.change(screen.getByLabelText('Sort by'), { target: { value: 'bytes' } });
    await waitFor(() => expect(jest.mocked(fetchWrapper.get)).toHaveBeenLastCalledWith(expect.stringContaining('sort=bytes')));
    fireEvent.click(screen.getByRole('button', { name: '7 days' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledTimes(3));
    const last = new URL(`https://example.test${jest.mocked(fetchWrapper.get).mock.calls[2]![0] as string}`);
    const from = new Date(`${last.searchParams.get('from')}T00:00:00Z`);
    const to = new Date(`${last.searchParams.get('to')}T00:00:00Z`);
    expect((to.getTime() - from.getTime()) / 86_400_000).toBe(6);
  });

  it('clears previous totals when the new range fails', async () => {
    render(<MediaStatsPage />);
    await screen.findByText('41');
    jest.mocked(fetchWrapper.get).mockRejectedValueOnce('Offline');
    fireEvent.click(screen.getByRole('button', { name: '7 days' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Offline');
    expect(screen.queryByText('41')).toBeNull();
    expect(screen.queryByText('Shower')).toBeNull();
  });

  it('says when nothing happened in the range', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ ...events, totals: { views: 0, plays: 0, downloads: 0, bytes_sent: 0, items: 0 }, data: [] });
    render(<MediaStatsPage />);
    expect(await screen.findByText('Nothing was viewed or downloaded in this range.')).toBeInTheDocument();
  });
});
