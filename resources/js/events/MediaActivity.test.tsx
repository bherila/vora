import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { MediaActivity } from '@/events/MediaActivity';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn() } }));

const page = (data: unknown[], current: number, hasMore: boolean) => ({
  totals: { views: 3, plays: 1, downloads: 2, bytes_sent: 5 * 1024 ** 2 },
  retention_days: 90,
  data,
  meta: { current_page: current, last_page: hasMore ? current + 1 : current, per_page: 50, total: 4, has_more: hasMore },
});

describe('MediaActivity', () => {
  beforeEach(() => { jest.mocked(fetchWrapper.get).mockReset(); });

  it('ignores an earlier page arriving after a filter change', async () => {
    let finish!: (value: unknown) => void;
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce(page([{ id: 1, kind: 'view', user: null, at: '2026-12-19T09:00:00Z' }], 1, true))
      .mockImplementationOnce(() => new Promise((resolve) => { finish = resolve; }))
      .mockResolvedValueOnce(page([], 1, false));
    render(<MediaActivity ulid="photo" />);
    fireEvent.click(screen.getByRole('button', { name: /Activity/ }));
    fireEvent.click(await screen.findByRole('button', { name: 'Show more' }));
    fireEvent.click(screen.getByRole('button', { name: 'Downloads' }));
    await screen.findByText('Nobody yet.');
    await act(async () => finish(page([{ id: 2, kind: 'view', user: null, at: '2026-12-18T09:00:00Z' }], 2, false)));
    expect(screen.queryByText('Viewed')).toBeNull();
    expect(screen.getByText('Nobody yet.')).toBeInTheDocument();
  });

  it('says names are kept when they are never deleted', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce({ ...page([], 1, false), retention_days: null });
    render(<MediaActivity ulid="photo" />);
    fireEvent.click(screen.getByRole('button', { name: /Activity/ }));
    expect(await screen.findByText(/Names are kept\.$/)).toBeInTheDocument();
  });

  it('loads only when opened, names who did what, filters and pages', async () => {
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce(page([
        { id: 3, kind: 'download', user: { id: 7, name: 'Sam Rivera' }, bytes_sent: 5 * 1024 ** 2, completed: true, at: '2026-12-20T10:00:00Z' },
        { id: 2, kind: 'archive_download', user: { id: 8, name: 'Alex Kim' }, bytes_sent: 1024, completed: false, at: '2026-12-20T09:00:00Z' },
      ], 1, true))
      .mockResolvedValueOnce(page([{ id: 1, kind: 'view', user: null, bytes_sent: null, completed: null, at: '2026-12-19T09:00:00Z' }], 2, false))
      .mockResolvedValueOnce(page([], 1, false));
    render(<MediaActivity ulid="photo" />);
    expect(fetchWrapper.get).not.toHaveBeenCalled();

    fireEvent.click(screen.getByRole('button', { name: /Activity/ }));
    expect(await screen.findByText('Sam Rivera')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Sam Rivera' })).toHaveAttribute('href', '/admin/users#user-7');
    expect(screen.getByText('Downloaded · 5.00 MB')).toBeInTheDocument();
    expect(screen.getByText(/Downloaded in a ZIP, stopped at/)).toBeInTheDocument();
    expect(screen.getByText(/3 views · 1 plays · 2 downloads · 5.00 MB sent\. Names are kept 90 days\./)).toBeInTheDocument();
    expect(fetchWrapper.get).toHaveBeenCalledWith('/api/admin/media/photo/access?page=1');

    fireEvent.click(screen.getByRole('button', { name: 'Show more' }));
    expect(await screen.findByText('Deleted account')).toBeInTheDocument();
    expect(fetchWrapper.get).toHaveBeenLastCalledWith('/api/admin/media/photo/access?page=2');

    fireEvent.click(screen.getByRole('button', { name: 'Downloads' }));
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenLastCalledWith('/api/admin/media/photo/access?page=1&kind=download'));
    expect(await screen.findByText('Nobody yet.')).toBeInTheDocument();
  });
});
