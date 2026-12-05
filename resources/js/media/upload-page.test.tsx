import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { MediaUploadPage } from './upload-page';

let mockProfileSetup: object | null = null;

jest.mock('@/initialData', () => ({
  readInitialData: () => ({
    profileSetup: mockProfileSetup,
    navbar: {
      activeIdentityId: 17,
      identities: [
        { id: null, displayName: 'Human Name', avatarUrl: null },
        { id: 17, displayName: 'Kira', avatarUrl: null },
      ],
    },
    mediaUpload: {
      characters: [{ id: 17, display_name: 'Kira', audience: 'followers', audience_user_ids: [] }],
      last_interest_ids: [],
    },
  }),
}));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn() } }));
jest.mock('@/restrictions', () => ({ activeRestriction: () => null }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));
jest.mock('@/components/media/FileDropzone', () => ({ FileDropzone: () => <p>Drop zone</p> }));

beforeEach(() => {
  mockProfileSetup = null;
  jest.mocked(fetchWrapper.post).mockResolvedValue({ data: {} });
});

it('lays the uploader out inline with sharing in its own panel', () => {
  render(<MediaUploadPage />);

  expect(screen.getByRole('heading', { level: 1, name: 'Upload photos & videos' })).toBeInTheDocument();
  expect(screen.queryByRole('dialog')).toBeNull();
  expect(screen.getByText('Drop zone')).toBeInTheDocument();
  expect(screen.getByText('Tips for large batches and iCloud photos')).toBeInTheDocument();

  const sharing = screen.getByRole('region', { name: 'Sharing' });
  expect(within(sharing).getByRole('button', { name: 'Upload' })).toBeDisabled();
  expect(within(sharing).getByText("Kira's privacy setting applies: Followers. Change it on Kira's profile.")).toBeInTheDocument();
  expect(within(sharing).queryByLabelText('Who can see this?')).toBeNull();
});

it('switches "Creating as" from the Post as chips and follows it', async () => {
  render(<MediaUploadPage />);

  const group = screen.getByRole('group', { name: 'Post as' });
  expect(within(group).getByRole('button', { name: 'Kira' })).toHaveAttribute('aria-pressed', 'true');

  fireEvent.click(within(group).getByRole('button', { name: 'Human Name' }));

  await waitFor(() => expect(within(group).getByRole('button', { name: 'Human Name' })).toHaveAttribute('aria-pressed', 'true'));
  expect(fetchWrapper.post).toHaveBeenCalledWith('/api/identity', { character_id: null });
  expect(screen.getByLabelText('Who can see this?')).toBeInTheDocument();
  expect(screen.getByText('After review, anyone signed in can see this upload on your profile. It is also posted to the feed. It is listed in Explore.')).toBeInTheDocument();
});

it('asks for the profile before uploading, and skipping goes to the uploader', async () => {
  mockProfileSetup = { display_name: 'Human Name', avatar_url: null, profile_audience: 'everyone', audience_user_ids: [] };
  render(<MediaUploadPage />);

  expect(screen.getByRole('region', { name: 'How people will see you' })).toBeInTheDocument();
  expect(screen.queryByRole('region', { name: 'Sharing' })).toBeNull();

  fireEvent.click(screen.getByRole('button', { name: 'Skip for now' }));

  expect(await screen.findByRole('region', { name: 'Sharing' })).toBeInTheDocument();
  expect(fetchWrapper.post).not.toHaveBeenCalledWith('/api/account/profile-setup', {});
  expect(fetchWrapper.patch).not.toHaveBeenCalled();
});
