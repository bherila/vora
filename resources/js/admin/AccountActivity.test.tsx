import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { AccountActivity } from '@/admin/AccountActivity';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn() } }));

const viewed = { id: 9, kind: 'view', bytes_sent: null, completed: null, at: '2026-12-20T10:00:00Z', media: { ulid: '01JITEMCAKE000000000000000', title: 'Cake', event_ulid: '01JEVENTSHOWER0000000000AA', deleted: false } };
const downloaded = { id: 8, kind: 'download', bytes_sent: 1024 ** 2, completed: true, at: '2026-12-20T09:00:00Z', media: { ulid: '01JITEMGONE000000000000000', title: 'Gone', event_ulid: null, deleted: true } };
const older = { id: 7, kind: 'play', bytes_sent: null, completed: null, at: '2026-12-19T09:00:00Z', media: { ulid: '01JITEMCLIP000000000000000', title: null, event_ulid: null, deleted: false } };

function page(data: unknown[], current: number, hasMore: boolean) {
  return { user: { id: 7, name: 'Ada' }, retention_days: 90, data, meta: { current_page: current, last_page: 2, per_page: 50, total: 3, has_more: hasMore } };
}

describe('AccountActivity', () => {
  beforeEach(() => {
    jest.mocked(fetchWrapper.get).mockReset().mockResolvedValue(page([viewed, downloaded], 1, true));
  });

  it('lists what the person did, links items that still exist, and adds the next page once', async () => {
    render(<AccountActivity userId={7} />);
    expect(await screen.findByRole('heading', { name: 'What Ada viewed and downloaded' })).toBeInTheDocument();
    expect(fetchWrapper.get).toHaveBeenLastCalledWith('/api/admin/media-stats/users/7/access?page=1');
    expect(screen.getByText(/Records are kept 90 days/)).toBeInTheDocument();
    const rows = screen.getAllByRole('listitem');
    expect(within(rows[0]!).getByRole('link', { name: 'Cake' })).toHaveAttribute('href', '/events?event_ulid=01JEVENTSHOWER0000000000AA&item=01JITEMCAKE000000000000000');
    expect(rows[1]).toHaveTextContent('Downloaded · 1.00 MBGone deleted');
    expect(within(rows[1]!).queryByRole('link')).toBeNull();

    // A view recorded meanwhile pushed a row already shown onto page 2.
    jest.mocked(fetchWrapper.get).mockResolvedValue(page([downloaded, older], 2, false));
    fireEvent.click(screen.getByRole('button', { name: 'Show more' }));
    expect(await screen.findByRole('link', { name: 'Untitled' })).toHaveAttribute('href', '/m/01JITEMCLIP000000000000000');
    expect(screen.getAllByRole('listitem')).toHaveLength(3);
    expect(screen.queryByRole('button', { name: 'Show more' })).toBeNull();
  });

  it('narrows to one kind and marks the choice', async () => {
    render(<AccountActivity userId={7} />);
    await screen.findByRole('link', { name: 'Cake' });
    jest.mocked(fetchWrapper.get).mockResolvedValue(page([], 1, false));
    fireEvent.click(screen.getByRole('button', { name: 'Plays' }));
    expect(await screen.findByText('Nothing recorded.')).toBeInTheDocument();
    expect(fetchWrapper.get).toHaveBeenLastCalledWith('/api/admin/media-stats/users/7/access?page=1&kind=play');
    expect(screen.getByRole('button', { name: 'Plays' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: 'All' })).toHaveAttribute('aria-pressed', 'false');
  });

  it('keeps the rows and offers the failed page again', async () => {
    render(<AccountActivity userId={7} />);
    await screen.findByRole('link', { name: 'Cake' });
    jest.mocked(fetchWrapper.get).mockRejectedValueOnce('Offline');
    fireEvent.click(screen.getByRole('button', { name: 'Show more' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Offline');
    expect(screen.getByRole('link', { name: 'Cake' })).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Try again' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenLastCalledWith('/api/admin/media-stats/users/7/access?page=2'));
  });
});
