import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { profileSetupPending, resetProfileSetupGate, useProfileSetupGate } from './profile-setup-gate';

let mockInitialData: Record<string, unknown> = {};
jest.mock('@/initialData', () => ({ readInitialData: () => mockInitialData }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn() } }));
jest.mock('@/restrictions', () => ({ activeRestriction: () => null }));
jest.mock('@/components/media/FileDropzone', () => ({ FileDropzone: () => <p>Drop zone</p> }));

const setup = { display_name: 'Ada Guest', avatar_url: null, profile_audience: 'everyone' as const, audience_user_ids: [] };

interface HarnessProps {
  action: () => void;
}

function Harness({ action }: HarnessProps) {
  const { gate, dialog } = useProfileSetupGate('Post comment');
  return (
    <>
      <button type="button" onClick={() => gate(action)}>Share</button>
      {dialog}
    </>
  );
}

beforeEach(() => {
  jest.clearAllMocks();
  resetProfileSetupGate();
  mockInitialData = { profileSetupNeeded: true };
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: setup });
  jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true });
  jest.mocked(fetchWrapper.patch).mockResolvedValue({ success: true });
});

it('goes straight on when the account has saved its profile', () => {
  mockInitialData = { profileSetupNeeded: false };
  const action = jest.fn();
  render(<Harness action={action} />);

  fireEvent.click(screen.getByRole('button', { name: 'Share' }));

  expect(action).toHaveBeenCalledTimes(1);
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  expect(fetchWrapper.get).not.toHaveBeenCalled();
});

it('asks first, then saves once for every later share on the page', async () => {
  const action = jest.fn();
  render(<Harness action={action} />);

  fireEvent.click(screen.getByRole('button', { name: 'Share' }));

  expect(await screen.findByRole('dialog', { name: 'How people will see you' })).toBeInTheDocument();
  expect(fetchWrapper.get).toHaveBeenCalledWith('/api/account/profile-setup');
  expect(await screen.findByLabelText('Your name')).toHaveValue('Ada Guest');
  expect(action).not.toHaveBeenCalled();

  fireEvent.click(screen.getByRole('button', { name: 'Post comment' }));

  await waitFor(() => expect(action).toHaveBeenCalledTimes(1));
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/account/profile-setup', {});
  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  expect(profileSetupPending()).toBe(false);

  fireEvent.click(screen.getByRole('button', { name: 'Share' }));
  expect(action).toHaveBeenCalledTimes(2);
  expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
});

it('goes on without saving on skip, and asks again only on the next page load', async () => {
  const action = jest.fn();
  render(<Harness action={action} />);

  fireEvent.click(screen.getByRole('button', { name: 'Share' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Skip for now' }));

  expect(action).toHaveBeenCalledTimes(1);
  expect(fetchWrapper.patch).not.toHaveBeenCalled();
  expect(fetchWrapper.post).not.toHaveBeenCalled();

  fireEvent.click(screen.getByRole('button', { name: 'Share' }));
  expect(action).toHaveBeenCalledTimes(2);

  // A new page load starts from the server's flag again.
  resetProfileSetupGate();
  expect(profileSetupPending()).toBe(true);
});

it('cancels the share when the dialog is closed', async () => {
  const action = jest.fn();
  render(<Harness action={action} />);

  fireEvent.click(screen.getByRole('button', { name: 'Share' }));
  await screen.findByLabelText('Your name');
  fireEvent.click(screen.getByRole('button', { name: 'Close' }));

  await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
  expect(action).not.toHaveBeenCalled();
  expect(profileSetupPending()).toBe(true);
});

it('goes on when the profile was saved elsewhere since the page loaded', async () => {
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: null });
  const action = jest.fn();
  render(<Harness action={action} />);

  fireEvent.click(screen.getByRole('button', { name: 'Share' }));

  await waitFor(() => expect(action).toHaveBeenCalledTimes(1));
  expect(profileSetupPending()).toBe(false);
});

it('never blocks the share when the profile cannot be loaded', async () => {
  jest.mocked(fetchWrapper.get).mockRejectedValue('Server error');
  const action = jest.fn();
  render(<Harness action={action} />);

  fireEvent.click(screen.getByRole('button', { name: 'Share' }));

  await waitFor(() => expect(action).toHaveBeenCalledTimes(1));
});
