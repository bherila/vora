import '@testing-library/jest-dom';

import { fireEvent, render, screen } from '@testing-library/react';

import { BannedPage } from '@/auth/banned';
import { RestrictedAccountPage } from '@/auth/restrictions';
import { fetchWrapper } from '@/fetchWrapper';
import { readInitialData } from '@/initialData';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { post: jest.fn() } }));
jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));

const sent = { appeal_message: 'Please look again.', appeal_at: '2026-12-01T10:00:00Z' };
const pages = [
  { name: 'ban', Page: BannedPage, stays: /The ban stays in place/, data: (reviewed: string | null) => ({ banned: { reason: null, ...sent, appeal_reviewed_at: reviewed } }) },
  { name: 'restriction', Page: RestrictedAccountPage, stays: /The restrictions below stay in place/, data: (reviewed: string | null) => ({ restrictionAppeal: { restrictions: [], ...sent, appeal_reviewed_at: reviewed } }) },
];

describe.each(pages)('$name notice after an appeal', ({ Page, data, stays }) => {
  beforeEach(() => {
    jest.clearAllMocks();
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true });
  });

  it('says the appeal was reviewed and when, until a new one is sent', async () => {
    jest.mocked(readInitialData).mockReturnValue(data('2026-12-05T12:00:00Z'));
    render(<Page />);

    expect(screen.getByText(stays)).toHaveTextContent(new Date('2026-12-05T12:00:00Z').toLocaleDateString(undefined, { dateStyle: 'long' }));
    expect(screen.queryByText(/An administrator will review it/)).not.toBeInTheDocument();

    fireEvent.change(screen.getByLabelText('Appeal to the administrator'), { target: { value: 'There is more to say.' } });
    fireEvent.click(screen.getByRole('button', { name: 'Send new appeal' }));

    expect(await screen.findByText(/An administrator will review it/)).toBeInTheDocument();
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/account/appeal', { message: 'There is more to say.' });
    expect(screen.queryByText(stays)).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Update appeal' })).toBeInTheDocument();
  });

  it('offers to change an appeal that still waits', () => {
    jest.mocked(readInitialData).mockReturnValue(data(null));
    render(<Page />);

    expect(screen.queryByText(stays)).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Update appeal' })).toBeInTheDocument();
  });
});
