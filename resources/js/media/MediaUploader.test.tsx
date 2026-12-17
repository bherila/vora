import '@testing-library/jest-dom';

import { fireEvent, render, screen, within } from '@testing-library/react';

import { hydrateIdentityStore } from '@/identity';

import { UploaderHarness } from './mediaUploaderTestUtils';

let mockRestrictions: Array<{ capability: string; label: string; reason: string | null; expires_at: string | null }> = [];
let mockSkipReview = false;

jest.mock('@/initialData', () => ({
  readInitialData: () => ({
    restrictions: mockRestrictions,
    uploadsSkipReview: mockSkipReview,
  }),
}));

jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => null }));
jest.mock('@/components/media/FileDropzone', () => ({ FileDropzone: () => null }));

const characters = [{
  id: 17,
  display_name: 'Kira',
  audience: 'followers' as const,
  audience_user_ids: [],
}];
const profile = { characters, last_interest_ids: [] };
const identities = [
  { id: null, displayName: 'Human Name', avatarUrl: null },
  { id: 17, displayName: 'Kira', avatarUrl: null },
];

describe('MediaUploader identity and announcement defaults', () => {
  beforeEach(() => {
    mockRestrictions = [];
    hydrateIdentityStore(identities, 17);
    globalThis.fetch = jest.fn().mockResolvedValue({
      ok: true,
      status: 200,
      text: async () => '{"data":[]}',
    } as Response);
  });

  it('replaces the upload control with a transparent restriction notice', () => {
    mockRestrictions = [{
      capability: 'media.upload',
      label: 'Media uploads',
      reason: 'Unsafe uploads',
      expires_at: null,
    }];

    render(<UploaderHarness profile={profile} />);

    expect(screen.queryByRole('button', { name: 'Upload' })).not.toBeInTheDocument();
    expect(screen.getByText(/Media uploads restricted/)).toBeInTheDocument();
    expect(screen.getByText(/Unsafe uploads/)).toBeInTheDocument();
  });

  it('opens as the server-hydrated active identity and names its privacy setting', () => {
    render(<UploaderHarness profile={profile} />);

    expect(screen.queryByRole('combobox')).toBeNull();
    expect(within(screen.getByRole('group', { name: 'Post as' })).getByRole('button', { name: 'Kira' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByText("Kira's privacy setting applies: Followers. Change it on Kira's profile.")).toBeInTheDocument();
    expect(screen.queryByLabelText('Who can see this?')).toBeNull();
  });

  it('defaults posting to the feed on and says it does not change who can see the upload', async () => {
    render(<UploaderHarness profile={profile} />);

    const feed = await screen.findByRole('checkbox', { name: 'Post to the feed' });
    expect(feed).toBeChecked();
    expect(feed).toHaveAccessibleDescription("Adds a feed post and notifies Kira's followers who can see it. This doesn't change who can see it.");
    expect(screen.getByText('After review, people who follow Kira can see this upload on Kira\'s profile. It is also posted to the feed.')).toBeInTheDocument();
  });

  it('leaves review out of the summary for an account exempt from upload review', () => {
    mockSkipReview = true;
    hydrateIdentityStore(identities, null);
    try {
      render(<UploaderHarness profile={profile} />);

      expect(screen.getByText('Anyone signed in can see this upload on your profile. It is also posted to the feed. It is listed in Explore.')).toBeInTheDocument();
    } finally {
      mockSkipReview = false;
    }
  });

  it('summarizes sharing for the account and offers Only me as its own choice', () => {
    hydrateIdentityStore(identities, null);
    render(<UploaderHarness profile={profile} />);

    expect(screen.getByRole('checkbox', { name: 'Show in Explore' })).toHaveAccessibleDescription('Otherwise people find it on your profile or by direct link.');
    expect(screen.getByText('After review, anyone signed in can see this upload on your profile. It is also posted to the feed. It is listed in Explore.')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('checkbox', { name: 'Post to the feed' }));
    fireEvent.change(screen.getByLabelText('Who can see this?'), { target: { value: 'followers' } });
    expect(screen.getByText('After review, people who follow you can see this upload on your profile. It is not posted to the feed. It is listed in Explore.')).toBeInTheDocument();

    fireEvent.change(screen.getByLabelText('Who can see this?'), { target: { value: 'only-me' } });
    expect(screen.getByLabelText('Who can see this?')).toHaveValue('only-me');
    expect(screen.queryByRole('checkbox', { name: 'Post to the feed' })).toBeNull();
    expect(screen.queryByRole('checkbox', { name: 'Show in Explore' })).toBeNull();
    expect(screen.getByText('Only you can see this upload. Nothing is posted to the feed.')).toBeInTheDocument();
  });

  it('hides identity and publication settings when uploads inherit event access', () => {
    render(<UploaderHarness profile={{ characters, last_interest_ids: [1] }} destination={{ kind: 'event', ulid: 'event-one' }}
      events={[{ ulid: 'event-one', name: 'Reception', visibility: 'everyone' }]} />);
    expect(screen.getByLabelText('Upload to')).toHaveValue('event:event-one');
    expect(screen.queryByRole('group', { name: 'Post as' })).toBeNull();
    expect(screen.queryByRole('checkbox')).toBeNull();
    expect(screen.queryByText('Interests')).toBeNull();
    expect(screen.getByText('Reception: All approved attendees can view uploads.')).toBeInTheDocument();
    expect(screen.getByText(/Event access controls who can view them/)).toBeInTheDocument();
  });

  it('switches between the profile, Events and the Library from one picker', () => {
    const onDestinationChange = jest.fn();
    render(<UploaderHarness profile={profile} onDestinationChange={onDestinationChange}
      events={[{ ulid: 'event-one', name: 'Reception', visibility: 'specific' }]}
      collections={[{ ulid: 'family', name: 'Family', shared: true }, { ulid: 'archive', name: 'Archive', shared: false }]} />);
    const picker = screen.getByLabelText('Upload to');
    expect(within(picker).getAllByRole('option').map((option) => option.textContent)).toEqual(['Your profile', 'Reception', 'My Library (no collection)', 'Family', 'Archive']);
    expect(screen.getByRole('group', { name: 'Post as' })).toBeInTheDocument();

    fireEvent.change(picker, { target: { value: 'collection:family' } });
    expect(onDestinationChange).toHaveBeenLastCalledWith({ kind: 'collection', ulid: 'family' });
    expect(screen.getByText(/This collection is shared/)).toBeInTheDocument();
    expect(screen.queryByRole('group', { name: 'Post as' })).toBeNull();
    expect(screen.queryByLabelText('Who can see this?')).toBeNull();

    fireEvent.change(picker, { target: { value: 'library' } });
    expect(onDestinationChange).toHaveBeenLastCalledWith({ kind: 'library' });
    expect(screen.getByText('Only you can see these uploads in your private Library.')).toBeInTheDocument();

    fireEvent.change(picker, { target: { value: 'event:event-one' } });
    expect(onDestinationChange).toHaveBeenLastCalledWith({ kind: 'event', ulid: 'event-one' });
    expect(screen.getByText('Reception: Only selected attendees can view uploads.')).toBeInTheDocument();
  });

  it('shows no picker when the profile is the only destination', () => {
    render(<UploaderHarness profile={profile} />);
    expect(screen.queryByLabelText('Upload to')).toBeNull();
  });
});
