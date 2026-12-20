import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { AdminPostsPage } from './posts';

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: { get: jest.fn(), post: jest.fn() },
}));

function lastListRequest(): string {
  return String(jest.mocked(fetchWrapper.get).mock.calls.at(-1)?.[0]);
}

beforeEach(() => {
  window.history.replaceState(null, '', '/admin/posts');
  jest.mocked(fetchWrapper.get).mockReset().mockResolvedValue({ success: true, data: [], meta: { has_more: false } });
});

it('opens the tab and filter a link names, and records the ones chosen', async () => {
  window.history.replaceState(null, '', '/admin/posts?tab=comments&status=approved');
  render(<AdminPostsPage />);

  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/post-comments?page=1&status=approved'));
  expect(screen.getByRole('button', { name: 'Comments' })).toHaveAttribute('aria-pressed', 'true');
  expect(screen.getByRole('button', { name: 'Approved' })).toHaveAttribute('aria-pressed', 'true');

  fireEvent.click(screen.getByRole('button', { name: 'Rejected' }));
  expect(window.location.search).toBe('?tab=comments&status=rejected');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/post-comments?page=1&status=rejected'));

  fireEvent.click(screen.getByRole('button', { name: 'Posts' }));
  expect(window.location.search).toBe('?status=rejected');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/posts?page=1&status=rejected'));

  fireEvent.click(screen.getByRole('button', { name: 'Pending' }));
  expect(window.location.search).toBe('');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/posts?page=1&status=pending'));
});

it('falls back to pending posts for unknown values', async () => {
  window.history.replaceState(null, '', '/admin/posts?tab=bogus&status=bogus');
  render(<AdminPostsPage />);

  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/posts?page=1&status=pending'));
});
