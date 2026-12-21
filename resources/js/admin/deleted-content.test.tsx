import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { toast } from 'sonner';

import { fetchWrapper } from '@/fetchWrapper';

import { AdminDeletedContentPage } from './deleted-content';

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: { get: jest.fn(), post: jest.fn(), delete: jest.fn() },
}));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() }, Toaster: () => null }));

const post = {
  id: 12, ulid: '01POST', body: 'A deleted post', audience: 'followers', discoverable: true,
  author: { id: 3, display_name: 'Riley' }, comment_count: 0, reaction_count: 0, deleted_at: '2026-12-01T00:00:00Z',
};

async function openPosts(rows: unknown[]): Promise<void> {
  jest.mocked(fetchWrapper.get).mockImplementation(async (url) => ({
    data: String(url).includes('type=posts') ? rows : [],
    meta: { current_page: 1, has_more: false },
  }));
  render(<AdminDeletedContentPage />);
  fireEvent.click(await screen.findByRole('button', { name: 'Posts' }));
  await screen.findByText(rows.length > 0 ? 'A deleted post' : 'No deleted posts.');
}

beforeEach(() => {
  jest.mocked(fetchWrapper.get).mockReset();
  jest.mocked(fetchWrapper.delete).mockReset().mockResolvedValue({ message: 'Deleted permanently.' });
  jest.mocked(toast.success).mockClear();
});

it('asks in a dialog before deleting forever, and cancelling deletes nothing', async () => {
  const confirm = jest.spyOn(window, 'confirm');
  await openPosts([post]);

  fireEvent.click(screen.getByRole('button', { name: 'Delete forever' }));
  const dialog = screen.getByRole('alertdialog', { name: 'Delete forever?' });
  expect(dialog).toHaveTextContent('Permanently delete this item? This removes the retained record and cannot be undone.');
  fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));

  await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
  expect(fetchWrapper.delete).not.toHaveBeenCalled();
  expect(confirm).not.toHaveBeenCalled();
  confirm.mockRestore();
});

it('deletes forever once confirmed', async () => {
  await openPosts([post]);

  fireEvent.click(screen.getByRole('button', { name: 'Delete forever' }));
  fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Delete forever' }));

  await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/admin/deleted-content/posts/12'));
  await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Deleted permanently.'));
});

it('explains that removing saved access keeps the retained files', async () => {
  await openPosts([{ ...post, library_reference_count: 2 }]);

  fireEvent.click(screen.getByRole('button', { name: 'Remove saved access' }));
  const dialog = screen.getByRole('alertdialog', { name: 'Remove saved access?' });
  expect(dialog).toHaveTextContent('Remove access from all saved Library items? Files remain retained until their last Library reference is removed.');
  fireEvent.click(within(dialog).getByRole('button', { name: 'Remove saved access' }));

  await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/admin/deleted-content/posts/12'));
});
