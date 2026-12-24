import '@testing-library/jest-dom';

import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { useState } from 'react';

import { type AppealedAccount, AppealReview } from '@/admin/AppealReview';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { postResponse: jest.fn() } }));

const account: AppealedAccount = {
  id: 8,
  name: 'Alex Example',
  display_name: 'Alex',
  is_banned: true,
  ban_appeal_message: 'Please look again.',
  ban_appeal_at: '2026-12-01T10:00:00Z',
  appeal_waiting: true,
  appeal_version: 'version-1',
  appeal_reviewed_at: null,
  appeal_reviewed_by: null,
  appeal_review_note: null,
};
const onReviewed = jest.fn();

interface HostProps {
  initial: AppealedAccount;
}

/** Keeps the account the way Admin → Users does. */
function Host({ initial }: HostProps) {
  const [current, setCurrent] = useState(initial);
  return <AppealReview account={current} busy={false} onAccount={setCurrent} onReviewed={onReviewed} />;
}

describe('AppealReview', () => {
  beforeEach(() => jest.clearAllMocks());

  it('closes the appeal that was read, with the note', async () => {
    jest.mocked(fetchWrapper.postResponse).mockResolvedValue({
      ok: true,
      status: 200,
      data: { success: true, data: { ...account, appeal_waiting: false, appeal_reviewed_at: '2026-12-02T10:00:00Z', appeal_reviewed_by: 'Sam', appeal_review_note: 'Third warning' } },
    });
    render(<Host initial={account} />);

    fireEvent.click(screen.getByRole('button', { name: 'Keep suspension…' }));
    const dialog = await screen.findByRole('dialog', { name: 'Keep the suspension?' });
    expect(within(dialog).getByText('Please look again.')).toBeInTheDocument();
    fireEvent.change(within(dialog).getByLabelText('Note for admins (optional)'), { target: { value: ' Third warning ' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'Mark reviewed, keep suspension' }));

    await waitFor(() => expect(onReviewed).toHaveBeenCalledTimes(1));
    expect(fetchWrapper.postResponse).toHaveBeenCalledWith('/api/admin/users/8/appeal/uphold', { appeal_version: 'version-1', note: 'Third warning' });
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(screen.getByText(/by Sam\. The suspension was kept/)).toBeInTheDocument();
    expect(screen.getByText('Third warning')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Keep suspension…' })).not.toBeInTheDocument();
  });

  it('shows a changed appeal instead of closing it, and keeps the note', async () => {
    jest.mocked(fetchWrapper.postResponse).mockResolvedValueOnce({
      ok: false,
      status: 409,
      data: { success: false, message: 'This person has changed their appeal.', data: { ...account, ban_appeal_message: 'New words.', appeal_version: 'version-2' } },
    });
    render(<Host initial={{ ...account, is_banned: false }} />);

    fireEvent.click(screen.getByRole('button', { name: 'Keep restriction…' }));
    const dialog = await screen.findByRole('dialog');
    fireEvent.change(within(dialog).getByLabelText('Note for admins (optional)'), { target: { value: 'My note' } });
    fireEvent.click(within(dialog).getByRole('button', { name: /^Mark reviewed/ }));

    expect(await within(dialog).findByRole('alert')).toHaveTextContent('This person has changed their appeal.');
    expect(within(dialog).getByLabelText('Their appeal')).toHaveTextContent('New words.');
    expect(within(dialog).getByLabelText('Note for admins (optional)')).toHaveValue('My note');
    expect(onReviewed).not.toHaveBeenCalled();

    // Deciding again answers the appeal now on screen.
    jest.mocked(fetchWrapper.postResponse).mockResolvedValueOnce({ ok: true, status: 200, data: { success: true, data: { ...account, appeal_waiting: false } } });
    fireEvent.click(within(dialog).getByRole('button', { name: /^Mark reviewed/ }));
    await waitFor(() => expect(fetchWrapper.postResponse).toHaveBeenLastCalledWith('/api/admin/users/8/appeal/uphold', { appeal_version: 'version-2', note: 'My note' }));
  });

  it('refreshes the queue when another admin already answered the appeal', async () => {
    jest.mocked(fetchWrapper.postResponse).mockResolvedValueOnce({
      ok: false,
      status: 409,
      data: { success: false, message: 'No appeal is waiting.', data: { ...account, appeal_waiting: false, appeal_reviewed_at: '2026-12-02T10:00:00Z', appeal_reviewed_by: 'Sam' } },
    });
    render(<Host initial={account} />);
    fireEvent.click(screen.getByRole('button', { name: 'Keep suspension…' }));
    fireEvent.click(await screen.findByRole('button', { name: /^Mark reviewed/ }));
    await waitFor(() => expect(onReviewed).toHaveBeenCalledTimes(1));
    expect(screen.getByText(/by Sam\. The suspension was kept/)).toBeInTheDocument();
  });

  it('reports a failed request and shows nothing without an appeal', async () => {
    jest.mocked(fetchWrapper.postResponse).mockRejectedValue(new TypeError('offline'));
    const { unmount } = render(<Host initial={account} />);
    fireEvent.click(screen.getByRole('button', { name: 'Keep suspension…' }));
    fireEvent.click(await screen.findByRole('button', { name: /^Mark reviewed/ }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Check your connection');
    unmount();

    const { container } = render(<Host initial={{ ...account, ban_appeal_at: null, ban_appeal_message: null }} />);
    expect(container).toBeEmptyDOMElement();
  });
});
