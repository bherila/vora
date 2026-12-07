import '@testing-library/jest-dom';

import { fireEvent, render, screen } from '@testing-library/react';

import { MediaUploadDialog } from './MediaUploadDialog';

let mockRestrictions: Array<{ capability: string; label: string; reason: string | null; expires_at: string | null }> = [];
let mockSkipReview = false;

jest.mock('@/initialData', () => ({
  readInitialData: () => ({
    restrictions: mockRestrictions,
    uploadsSkipReview: mockSkipReview,
    navbar: {
      activeIdentityId: 17,
      identities: [
        { id: null, displayName: 'Human Name', avatarUrl: null },
        { id: 17, displayName: 'Kira', avatarUrl: null },
      ],
    },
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

describe('MediaUploadDialog identity and announcement defaults', () => {
  beforeEach(() => {
    mockRestrictions = [];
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

    render(<MediaUploadDialog characters={characters} lastInterestIds={[]} onUploaded={jest.fn()} />);

    expect(screen.queryByRole('button', { name: 'Upload media' })).not.toBeInTheDocument();
    expect(screen.getByText(/Media uploads restricted/)).toBeInTheDocument();
    expect(screen.getByText(/Unsafe uploads/)).toBeInTheDocument();
  });

  it('opens as the server-hydrated active identity and names its privacy setting', () => {
    render(
      <MediaUploadDialog
        characters={characters}
        lastInterestIds={[]}
        onUploaded={jest.fn()}
      />,
    );

    fireEvent.click(screen.getByRole('button', { name: 'Upload media' }));

    expect(screen.queryByRole('combobox', { name: 'Character' })).toBeNull();
    expect(screen.getByText('Uploading as Kira.')).toBeInTheDocument();
    expect(screen.getByText(/Kira's privacy setting applies: Followers\./)).toBeInTheDocument();
    expect(screen.queryByLabelText('Who can see this?')).toBeNull();
  });

  it('defaults posting to the feed on and says it does not change who can see the upload', async () => {
    render(
      <MediaUploadDialog
        characters={characters}
        lastInterestIds={[]}
        onUploaded={jest.fn()}
      />,
    );

    fireEvent.click(screen.getByRole('button', { name: 'Upload media' }));

    const feed = await screen.findByRole('checkbox', { name: 'Post to the feed' });
    expect(feed).toBeChecked();
    expect(feed).toHaveAccessibleDescription("Adds a feed post and notifies Kira's followers who can see it. This doesn't change who can see it.");
    expect(screen.getByText('After review, people who follow Kira can see this upload on Kira\'s profile. It is also posted to the feed.')).toBeInTheDocument();
  });

  it('leaves review out of the summary for an account exempt from upload review', () => {
    mockSkipReview = true;
    try {
      render(<MediaUploadDialog characters={characters} defaultCharacterId={null} lastInterestIds={[]} onUploaded={jest.fn()} />);
      fireEvent.click(screen.getByRole('button', { name: 'Upload media' }));

      expect(screen.getByText('Anyone signed in can see this upload on your profile. It is also posted to the feed. It is listed in Explore.')).toBeInTheDocument();
    } finally {
      mockSkipReview = false;
    }
  });

  it('summarizes sharing for the account and offers Only me as its own choice', () => {
    render(<MediaUploadDialog characters={characters} defaultCharacterId={null} lastInterestIds={[]} onUploaded={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Upload media' }));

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
    render(<MediaUploadDialog characters={characters} lastInterestIds={[1]} eventUlid="event-one" onUploaded={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Upload media' }));
    expect(screen.queryByRole('combobox', { name: 'Character' })).toBeNull();
    expect(screen.queryByRole('checkbox')).toBeNull();
    expect(screen.queryByText('Interests')).toBeNull();
    expect(screen.getByText(/Event access controls who can view them/)).toBeInTheDocument();
  });

});
