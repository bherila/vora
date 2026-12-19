import { fireEvent, render, screen } from '@testing-library/react';

import { MediaTagSettings } from '@/admin/MediaTagSettings';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), put: jest.fn(), delete: jest.fn() } }));

it('loads the shared list on demand and protects the built-in Official tag', async () => {
  const tag = { id: 2, name: 'Ceremony', slug: 'ceremony', promoted: true };
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [{ ...tag, id: 1, slug: 'official', name: 'Official' }] });
  jest.mocked(fetchWrapper.post).mockResolvedValue({ data: tag });
  render(<MediaTagSettings />);
  expect(fetchWrapper.get).not.toHaveBeenCalled();
  fireEvent.click(screen.getByText('Media tags'));
  expect(await screen.findByText('Official')).toBeInTheDocument();
  expect(screen.queryByRole('button', { name: 'Edit Official' })).toBeNull();
  fireEvent.change(screen.getByLabelText('Tag name'), { target: { value: 'Ceremony' } });
  fireEvent.click(screen.getByLabelText('Gallery shortcut'));
  fireEvent.click(screen.getByRole('button', { name: 'Create tag' }));
  expect(await screen.findByRole('button', { name: 'Edit Ceremony' })).toBeInTheDocument();
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/media-tags', { name: 'Ceremony', promoted: true });
  jest.mocked(fetchWrapper.delete).mockRejectedValueOnce('Still in use');
  fireEvent.click(screen.getByRole('button', { name: 'Delete Ceremony' }));
  fireEvent.click(screen.getByRole('button', { name: 'Delete unused tag' }));
  expect(await screen.findByRole('alert')).toHaveTextContent('Still in use');
});
