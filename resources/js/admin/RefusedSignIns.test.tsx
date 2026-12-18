import '@testing-library/jest-dom';

import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { type RefusedSignIn, RefusedSignIns } from '@/admin/RefusedSignIns';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: jest.fn(),
    delete: jest.fn(),
  },
}));

const refusal: RefusedSignIn = {
  id: 3,
  provider: 'example',
  subject: 'subject-42',
  purged_user_id: 17,
  refused_by: 'Admin',
  refused_at: '2026-12-01T10:00:00+00:00',
};

function listResponse(data: RefusedSignIn[]) {
  return { success: true, data, meta: { current_page: 1, last_page: 1, per_page: 25, total: data.length, has_more: false } };
}

describe('RefusedSignIns', () => {
  beforeEach(() => jest.resetAllMocks());

  it('renders nothing when no sign-in is refused', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue(listResponse([]));
    const { container } = render(<RefusedSignIns refreshKey={0} />);

    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/admin/refused-sign-ins?page=1'));
    await waitFor(() => expect(container).toBeEmptyDOMElement());
  });

  it('lists refused identities and allows one again', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(listResponse([refusal])).mockResolvedValueOnce(listResponse([]));
    jest.mocked(fetchWrapper.delete).mockResolvedValue({ success: true, message: 'This person can sign in again. They will get a new, empty account.' });
    render(<RefusedSignIns refreshKey={0} />);

    expect(await screen.findByRole('heading', { name: 'Refused sign-ins' })).toBeInTheDocument();
    expect(screen.getByText('example · subject-42')).toBeInTheDocument();
    expect(screen.getByText(/Former account #17/)).toHaveTextContent('by Admin');

    fireEvent.click(screen.getByRole('button', { name: 'Allow again' }));

    await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/admin/refused-sign-ins/3', {}));
    expect(await screen.findByRole('status')).toHaveTextContent('This person can sign in again.');
    expect(screen.queryByRole('heading', { name: 'Refused sign-ins' })).not.toBeInTheDocument();
  });

  it('keeps the refusal listed when lifting it fails', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue(listResponse([refusal]));
    jest.mocked(fetchWrapper.delete).mockRejectedValue('Too many attempts.');
    render(<RefusedSignIns refreshKey={0} />);

    fireEvent.click(await screen.findByRole('button', { name: 'Allow again' }));

    expect(await screen.findByRole('alert')).toHaveTextContent('Too many attempts.');
    expect(screen.getByText('example · subject-42')).toBeInTheDocument();
  });

  it('reloads when a purge changes the refresh key', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue(listResponse([]));
    const { rerender } = render(<RefusedSignIns refreshKey={0} />);
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledTimes(1));

    rerender(<RefusedSignIns refreshKey={1} />);

    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledTimes(2));
  });
});
