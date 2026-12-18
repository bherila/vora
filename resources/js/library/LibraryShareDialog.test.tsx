import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { LibraryShareDialog } from './LibraryDialogs';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), put: jest.fn() } }));
jest.mock('@/instance', () => ({ moduleEnabled: (module: string) => module === 'events' }));
jest.mock('sonner', () => ({ toast: { success: jest.fn() } }));

const get = jest.mocked(fetchWrapper.get);
const put = jest.mocked(fetchWrapper.put);

beforeEach(() => {
  jest.clearAllMocks();
  get.mockImplementation((url: string) => Promise.resolve(url === '/api/events/settings'
    ? { data: { viewer_id: 1 } }
    : { data: [{ id: 1, display_name: 'Me' }, { id: 2, display_name: 'Shared guest' }] }));
  put.mockResolvedValue({ success: true });
});

test('keeps existing recipients the attendee list no longer offers', async () => {
  render(<LibraryShareDialog target={{ kind: 'items', ulid: 'item', title: 'Toast', member_ids: [2, 9] }} onClose={jest.fn()} onChanged={jest.fn()} />);
  expect(await screen.findByLabelText('Shared guest')).toBeChecked();
  expect(screen.queryByLabelText('Me')).not.toBeInTheDocument();
  expect(screen.getByText(/1 person you already share with is not listed here\. They keep access\./)).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Save sharing' }));
  await waitFor(() => expect(put).toHaveBeenCalledWith('/api/library/items/item/sharing', { user_ids: [2, 9] }));
});

test('does not mention unlisted recipients when everyone is listed', async () => {
  render(<LibraryShareDialog target={{ kind: 'items', ulid: 'item', title: 'Toast', member_ids: [2] }} onClose={jest.fn()} onChanged={jest.fn()} />);
  expect(await screen.findByLabelText('Shared guest')).toBeChecked();
  expect(screen.queryByText(/not listed here/)).not.toBeInTheDocument();
});
