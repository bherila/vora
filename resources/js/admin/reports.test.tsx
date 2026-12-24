import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { AdminReportsPage } from './reports';

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: { get: jest.fn(), post: jest.fn() },
}));

function lastListRequest(): string {
  return String(jest.mocked(fetchWrapper.get).mock.calls.at(-1)?.[0]);
}

beforeEach(() => {
  window.history.replaceState(null, '', '/admin/reports');
  jest.mocked(fetchWrapper.get).mockReset().mockResolvedValue({ data: [], meta: { has_more: false } });
});

it('opens the filter a link names, and records the one chosen', async () => {
  window.history.replaceState(null, '', '/admin/reports?status=dismissed&from=queue');
  render(<AdminReportsPage />);

  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/reports?page=1&status=dismissed'));
  expect(screen.getByRole('button', { name: 'Dismissed' })).toHaveAttribute('aria-pressed', 'true');

  fireEvent.click(screen.getByRole('button', { name: 'All' }));
  expect(window.location.search).toBe('?status=all&from=queue');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/reports?page=1'));

  fireEvent.click(screen.getByRole('button', { name: 'Open' }));
  expect(window.location.search).toBe('?from=queue');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/reports?page=1&status=open'));
});

it('falls back to open reports for an unknown filter', async () => {
  window.history.replaceState(null, '', '/admin/reports?status=bogus');
  render(<AdminReportsPage />);

  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/reports?page=1&status=open'));
});

const report = {
  id: 5, reason: 'harassment', reason_label: 'Harassment', details: null, status: 'dismissed', resolution: 'Dismissed', created_at: '2026-12-20T10:00:00Z', reviewed_at: null,
  evidence: null, moment_frame_url: null, adjacent_context: [], reporter: { id: 12, display_name: 'Ben', email: 'ben@example.test' }, reviewer: null,
  reportable: { type: 'user', id: 7, label: 'Ada', href: '/users/7', deleted: false, owner: { id: 7, display_name: 'Ada', email: null, is_banned: false, is_on_legal_hold: false } },
};

it('keeps one account’s reports through filters and paging, links both people, and can show everyone’s again', async () => {
  window.history.replaceState(null, '', '/admin/reports?status=all&user_id=7');
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [report], meta: { has_more: true }, filtered_user: { id: 7, name: 'Ada Lovelace' } });
  render(<AdminReportsPage />);

  expect(await screen.findByRole('link', { name: 'Ada Lovelace' })).toHaveAttribute('href', '/admin/users#user-7');
  expect(lastListRequest()).toBe('/api/admin/reports?page=1&user_id=7');
  expect(screen.getByRole('link', { name: 'Ben' })).toHaveAttribute('href', '/admin/users#user-12');
  fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/reports?page=2&user_id=7'));
  fireEvent.click(screen.getByRole('button', { name: 'Dismissed' }));
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/reports?page=1&status=dismissed&user_id=7'));
  expect(window.location.search).toBe('?status=dismissed&user_id=7');

  fireEvent.click(screen.getByRole('button', { name: 'Show everyone’s' }));
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/reports?page=1&status=dismissed'));
  expect(window.location.search).toBe('?status=dismissed');
  expect(screen.queryByText(/Reports about/)).toBeNull();
});

it('lists the reports one account sent, and names it by number when it is gone', async () => {
  window.history.replaceState(null, '', '/admin/reports?status=all&reporter_id=12');
  render(<AdminReportsPage />);
  expect(await screen.findByText(/Reports sent by/)).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'User #12' })).toHaveAttribute('href', '/admin/users#user-12');
  expect(lastListRequest()).toBe('/api/admin/reports?page=1&reporter_id=12');
});

it('drops a slow answer to a filter that is no longer chosen', async () => {
  let answer: (value: unknown) => void = () => undefined;
  jest.mocked(fetchWrapper.get).mockReturnValueOnce(new Promise((resolve) => { answer = resolve; }));
  render(<AdminReportsPage />);
  fireEvent.click(screen.getByRole('button', { name: 'All' }));
  expect(await screen.findByText('No reports in this view.')).toBeInTheDocument();
  await act(async () => { answer({ data: [report], meta: { has_more: false } }); });
  expect(screen.queryByText('Harassment')).toBeNull();
});
