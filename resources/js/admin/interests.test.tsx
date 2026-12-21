import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { AdminInterestsPage } from './interests';

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: { get: jest.fn(), post: jest.fn(), put: jest.fn(), delete: jest.fn() },
}));

const interest = { id: 4, name: 'Hiking', description: null, parent_interest_id: null, parent_name: null, created_at: '2026-01-01T00:00:00Z', updated_at: '2026-01-01T00:00:00Z' };
const request = { id: 8, name: 'Kayaking', description: null, parent_interest_id: null, parent_name: null, requested_by: null, requested_by_id: 2, requested_by_name: 'Sam', requested_at: '2026-01-02', status: 'pending' };

beforeEach(() => {
  jest.mocked(fetchWrapper.get).mockReset().mockImplementation(async (url) => ({
    success: true,
    data: url === '/api/admin/interests' ? [interest] : [request],
  }));
  jest.mocked(fetchWrapper.delete).mockReset().mockResolvedValue({ success: true });
});

it('asks before deleting an interest; cancel deletes nothing', async () => {
  render(<AdminInterestsPage />);
  const hierarchy = await screen.findByRole('region', { name: 'Interest hierarchy' });

  fireEvent.click(within(hierarchy).getByRole('button', { name: 'Delete' }));
  const dialog = screen.getByRole('alertdialog', { name: 'Delete interest?' });
  expect(dialog).toHaveTextContent('Delete Hiking? This cannot be undone.');
  fireEvent.click(within(dialog).getByRole('button', { name: 'Cancel' }));

  await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
  expect(fetchWrapper.delete).not.toHaveBeenCalled();
});

it('deletes the interest once confirmed', async () => {
  render(<AdminInterestsPage />);
  const hierarchy = await screen.findByRole('region', { name: 'Interest hierarchy' });

  fireEvent.click(within(hierarchy).getByRole('button', { name: 'Delete' }));
  fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Delete' }));

  await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/admin/interests/4'));
  await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
});

it('asks before deleting an interest request, and deletes it once confirmed', async () => {
  render(<AdminInterestsPage />);
  const row = (await screen.findByText('Kayaking')).closest('tr') as HTMLElement;

  fireEvent.click(within(row).getByRole('button', { name: 'Delete' }));
  const dialog = screen.getByRole('alertdialog', { name: 'Delete interest request?' });
  expect(dialog).toHaveTextContent('Delete request Kayaking? This cannot be undone.');
  expect(fetchWrapper.delete).not.toHaveBeenCalled();
  fireEvent.click(within(dialog).getByRole('button', { name: 'Delete' }));

  await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/admin/interest-requests/8'));
});
