import { fireEvent, render, screen, waitFor } from '@testing-library/react';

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
