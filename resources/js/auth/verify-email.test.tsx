import { act, render, screen } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { VerifyEmailPage } from './verify-email';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn() } }));
jest.mock('./event-joining', () => ({ EventJoiningNotice: () => null, getEventJoiningUrl: () => null }));

type Delivery = { status: string; sent_at: string } | null;
const status = (email: string, delivery: Delivery) => ({ data: { email, verified: false, delivery } });
const sent = { sent_at: '2026-10-26T18:00:00Z' };

async function flush(): Promise<void> {
  await act(async () => { await Promise.resolve(); });
}

describe('VerifyEmailPage delivery status', () => {
  beforeEach(() => { jest.useFakeTimers(); jest.resetAllMocks(); });
  afterEach(() => jest.useRealTimers());

  it.each(['bounced', 'delivered', 'deferred', 'failed', 'blocked'])('keeps the same address guidance for a legacy %s response', async (outcome) => {
    jest.mocked(fetchWrapper.get).mockResolvedValueOnce(status('guest@example.test', { status: outcome, ...sent }));
    render(<VerifyEmailPage />);
    await flush();
    expect(screen.getByText('guest@example.test')).toBeInTheDocument();
    expect(screen.getByText(/correct it in your sign-in account/)).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.queryByText(/bounced|delivered|deferred|failed|blocked|delaying delivery/i)).toBeNull();
    expect(screen.queryByRole('textbox')).toBeNull();
    expect(screen.queryByLabelText(/password/i)).toBeNull();
    expect(fetchWrapper.patch).not.toHaveBeenCalled();
    await act(async () => { jest.advanceTimersByTime(180000); });
    expect(fetchWrapper.get).toHaveBeenCalledTimes(1);
  });

  it('keeps resend available when the address hint fails', async () => {
    jest.mocked(fetchWrapper.get).mockRejectedValueOnce(new Error('unavailable'));
    render(<VerifyEmailPage />);
    await flush();
    expect(screen.getByRole('button', { name: 'Resend Verification Email' })).toBeEnabled();
  });
});
