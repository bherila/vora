import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';

import { MediaUploadPage } from './upload-page';

let mockProfileSetup: object | null = null;
let mockDestination: object = { kind: 'profile' };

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
    upload: {
      destination: mockDestination,
      profile: {
        characters: [{ id: 17, display_name: 'Kira', audience: 'followers', audience_user_ids: [] }],
        last_interest_ids: [],
      },
      events: [{ ulid: 'party', name: 'Party', visibility: 'everyone' }],
      event_uploads_require_review: true,
      collections: [{ ulid: 'family', name: 'Family', shared: false }],
    },
  }),
}));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn(), delete: jest.fn() } }));
jest.mock('@/restrictions', () => ({ activeRestriction: () => null }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));

beforeEach(() => {
  mockProfileSetup = null;
  mockDestination = { kind: 'profile' };
  window.history.replaceState({}, '', '/upload');
  jest.mocked(fetchWrapper.post).mockResolvedValue({ data: {} });
  // No earlier uploads waiting to be submitted.
  jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [] });
});

it('lays the page out as an empty grid, with Tips in a dialog and sharing in its own panel', async () => {
  render(<MediaUploadPage />);

  expect(screen.getByRole('heading', { level: 1, name: 'Upload photos & videos' })).toBeInTheDocument();
  expect(screen.queryByRole('dialog')).toBeNull();
  const files = screen.getByRole('region', { name: 'Files' });
  expect(within(files).getByText('Drop photos, videos or folders here')).toBeInTheDocument();
  expect(within(files).getByRole('button', { name: 'Choose files' })).toBeInTheDocument();
  await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/uploads/batches'));

  fireEvent.click(screen.getByRole('button', { name: 'Tips' }));
  const tips = await screen.findByRole('dialog', { name: 'Tips for large batches and iCloud photos' });
  expect(within(tips).getByText(/Choose the same files again/)).toBeInTheDocument();
  fireEvent.click(within(tips).getByRole('button', { name: 'Got it' }));
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());

  const sharing = screen.getByRole('region', { name: 'Sharing' });
  expect(within(sharing).getByRole('button', { name: 'Post 0 files' })).toBeDisabled();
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
  expect(screen.getByText('After review, anyone signed in can see these uploads on your profile. They are also posted to the feed. They are listed in Explore.')).toBeInTheDocument();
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

it('opens on Events with nothing chosen and uploads nothing until an event is picked', () => {
  mockDestination = { kind: 'event', ulid: null };
  mockProfileSetup = { display_name: 'Human Name', avatar_url: null, profile_audience: 'everyone', audience_user_ids: [] };
  window.history.replaceState({}, '', '/upload?to=event');
  render(<MediaUploadPage />);

  // Never the profile: no setup step, no Post as, and no event preselected.
  expect(screen.getByRole('heading', { level: 1, name: 'Add photos & videos to an event' })).toBeInTheDocument();
  expect(screen.getByRole('link', { name: /Back to Events/ })).toHaveAttribute('href', '/events');
  expect(screen.queryByRole('region', { name: 'How people will see you' })).toBeNull();
  expect(screen.queryByRole('group', { name: 'Post as' })).toBeNull();
  const picker = screen.getByLabelText('Upload to');
  expect(picker).toHaveValue('');
  expect(screen.getByRole('option', { name: 'Choose an event' })).toBeInTheDocument();
  expect(screen.getByText('Choose where these photos and videos belong.')).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Add 0 files to an event' })).toBeDisabled();

  fireEvent.change(picker, { target: { value: 'event:party' } });
  expect(window.location.search).toBe('?event=party');
  expect(screen.getByText('Everyone at Party, after review. Event access decides this.')).toBeInTheDocument();
  expect(screen.getByText('Submitting adds these to Party. Everyone at the event can see them after review.')).toBeInTheDocument();
});

it('opens on the Library with nothing chosen until a collection or My Library (no collection) is picked', () => {
  mockDestination = { kind: 'collection', ulid: null };
  window.history.replaceState({}, '', '/upload?to=library&from=%2Flibrary%3Fsection%3Dall');
  render(<MediaUploadPage />);

  expect(screen.getByRole('heading', { level: 1, name: 'Upload to Library' })).toBeInTheDocument();
  expect(screen.getByRole('link', { name: /Back to Library/ })).toHaveAttribute('href', '/library?section=all');
  const picker = screen.getByLabelText('Upload to');
  expect(picker).toHaveValue('');
  expect(screen.getByRole('option', { name: 'Choose a collection or My Library (no collection)' })).toBeInTheDocument();
  expect(screen.getByText(/Choose one of your collections, or My Library \(no collection\)/)).toBeInTheDocument();
  expect(screen.getByRole('button', { name: 'Add 0 files to Library' })).toBeDisabled();
  expect(screen.queryByRole('group', { name: 'Post as' })).toBeNull();

  fireEvent.change(picker, { target: { value: 'library' } });
  expect(window.location.search).toBe('?from=%2Flibrary%3Fsection%3Dall&to=my-library');
  expect(screen.getByText('Only you. Share the collection to let others view them.')).toBeInTheDocument();
  expect(screen.getByText('Submitting adds these to your Library. Only you can see them.')).toBeInTheDocument();

  fireEvent.change(picker, { target: { value: 'collection:family' } });
  expect(screen.getByRole('heading', { level: 1, name: 'Upload to Family' })).toBeInTheDocument();
  expect(window.location.search).toBe('?from=%2Flibrary%3Fsection%3Dall&collection=family');
  fireEvent.change(picker, { target: { value: 'profile' } });
  expect(window.location.search).toBe('?from=%2Flibrary%3Fsection%3Dall');
  // The profile step is only asked when the page opens on the profile.
  expect(screen.getByRole('group', { name: 'Post as' })).toBeInTheDocument();
});

it('opens on My Library (no collection) when that is the destination asked for', () => {
  mockDestination = { kind: 'library' };
  window.history.replaceState({}, '', '/upload?to=my-library');
  render(<MediaUploadPage />);

  expect(screen.getByLabelText('Upload to')).toHaveValue('library');
  expect(screen.getByRole('option', { name: 'My Library (no collection)' })).toBeInTheDocument();
  expect(screen.getByText('Only you. Share the collection to let others view them.')).toBeInTheDocument();
});
