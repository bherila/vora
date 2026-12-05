import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { ProfileSetupStep } from './ProfileSetupStep';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn() } }));
jest.mock('@/restrictions', () => ({ activeRestriction: () => null }));
jest.mock('@/components/media/FileDropzone', () => ({ FileDropzone: () => <p>Drop zone</p> }));

const setup = { display_name: 'Ada Guest', avatar_url: null, profile_audience: 'everyone' as const, audience_user_ids: [] };

beforeEach(() => {
  jest.clearAllMocks();
  jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true });
  jest.mocked(fetchWrapper.patch).mockResolvedValue({ success: true });
});

it('saves the name and profile audience, records the step, then continues', async () => {
  const onDone = jest.fn();
  render(<ProfileSetupStep setup={setup} onDone={onDone} />);

  expect(screen.getByLabelText('Your name')).toHaveValue('Ada Guest');
  expect(screen.getByText('Drop zone')).toBeInTheDocument();

  fireEvent.change(screen.getByLabelText('Your name'), { target: { value: '  Ada L.  ' } });
  fireEvent.click(screen.getByRole('button', { name: 'Continue to upload' }));

  await waitFor(() => expect(onDone).toHaveBeenCalled());
  expect(fetchWrapper.patch).toHaveBeenCalledWith('/api/account', {
    display_name: 'Ada L.',
    profile_audience: 'everyone',
    audience_user_ids: [],
  });
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/account/profile-setup', {});
});

it('stays on the step and says why when saving fails', async () => {
  jest.mocked(fetchWrapper.patch).mockRejectedValue('The display name may not be greater than 255 characters.');
  const onDone = jest.fn();
  render(<ProfileSetupStep setup={setup} onDone={onDone} />);

  fireEvent.click(screen.getByRole('button', { name: 'Continue to upload' }));

  expect(await screen.findByText('The display name may not be greater than 255 characters.')).toBeInTheDocument();
  expect(onDone).not.toHaveBeenCalled();
  expect(fetchWrapper.post).not.toHaveBeenCalled();
  expect(screen.getByRole('button', { name: 'Continue to upload' })).toBeEnabled();
});

it('requires a name', () => {
  render(<ProfileSetupStep setup={setup} onDone={jest.fn()} />);

  fireEvent.change(screen.getByLabelText('Your name'), { target: { value: '   ' } });
  fireEvent.submit(screen.getByLabelText('Your name').closest('form') as HTMLFormElement);

  expect(screen.getByText('Add the name people will see.')).toBeInTheDocument();
  expect(fetchWrapper.patch).not.toHaveBeenCalled();
});

it('lets someone skip straight to their upload even if recording the skip fails', async () => {
  jest.mocked(fetchWrapper.post).mockRejectedValue('Too many requests.');
  const onDone = jest.fn();
  render(<ProfileSetupStep setup={setup} onDone={onDone} />);

  fireEvent.click(screen.getByRole('button', { name: 'Skip' }));

  await waitFor(() => expect(onDone).toHaveBeenCalled());
  expect(fetchWrapper.patch).not.toHaveBeenCalled();
});
