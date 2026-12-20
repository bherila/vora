import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { AdminStoriesPage } from './stories';

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: { get: jest.fn(), post: jest.fn() },
}));

function lastListRequest(): string {
  return String(jest.mocked(fetchWrapper.get).mock.calls.at(-1)?.[0]);
}

beforeEach(() => {
  window.history.replaceState(null, '', '/admin/stories');
  jest.mocked(fetchWrapper.get).mockReset().mockResolvedValue({ data: [], meta: { has_more: false } });
});

it('opens the filter a link names, and records the one chosen', async () => {
  window.history.replaceState(null, '', '/admin/stories?status=rejected&from=queue');
  render(<AdminStoriesPage />);

  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/stories?page=1&status=rejected'));
  expect(screen.getByRole('button', { name: 'Rejected' })).toHaveAttribute('aria-pressed', 'true');

  fireEvent.click(screen.getByRole('button', { name: 'Approved' }));
  expect(window.location.search).toBe('?status=approved&from=queue');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/stories?page=1&status=approved'));

  fireEvent.click(screen.getByRole('button', { name: 'Pending' }));
  expect(window.location.search).toBe('?from=queue');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/stories?page=1&status=pending'));
});

it('falls back to pending stories for an unknown filter', async () => {
  window.history.replaceState(null, '', '/admin/stories?status=bogus');
  render(<AdminStoriesPage />);

  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/stories?page=1&status=pending'));
});
