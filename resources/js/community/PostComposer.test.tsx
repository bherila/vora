import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { resetProfileSetupGate } from '@/user/profile-setup-gate';

import { communityApi } from './api';
import { PostComposer } from './PostComposer';

let mockProfileSetupNeeded = false;
jest.mock('@/initialData', () => ({
  readInitialData: () => ({
    profileSetupNeeded: mockProfileSetupNeeded,
    navbar: {
      activeIdentityId: 17,
      identities: [
        { id: null, displayName: 'Human Name', avatarUrl: null },
        { id: 17, displayName: 'Kira', avatarUrl: null },
      ],
    },
  }),
}));

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: jest.fn((url: string) => {
      if (url === '/api/characters') {
        return Promise.resolve({ success: true, data: [{ id: 17, display_name: 'Kira' }] });
      }

      if (url === '/api/account/profile-setup') {
        return Promise.resolve({
          data: { display_name: 'Human Name', avatar_url: null, profile_audience: 'everyone', audience_user_ids: [] },
        });
      }

      if (url === '/api/interests') {
        return Promise.resolve({
          success: true,
          data: [
            { id: 1, name: 'Hiking', slug: 'hiking' },
            { id: 2, name: 'Books', slug: 'books' },
          ],
        });
      }

      return Promise.resolve({ success: true, data: [] });
    }),
  },
}));

jest.mock('./api', () => ({
  communityApi: {
    createPost: jest.fn(() => Promise.resolve({ id: 1 })),
  },
}));

jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() } }));

beforeEach(() => {
  jest.clearAllMocks();
  mockProfileSetupNeeded = false;
  resetProfileSetupGate();
});

describe('PostComposer identity default', () => {
  it('defaults a new post to the server-hydrated active identity', async () => {
    render(<PostComposer onCreated={jest.fn()} />);

    await waitFor(() => expect(screen.getByRole('button', { name: /As Kira/i })).toBeInTheDocument());
    fireEvent.change(screen.getByLabelText('Share an update'), { target: { value: 'Hello' } });
    fireEvent.submit(screen.getByLabelText('Share an update').closest('form') as HTMLFormElement);

    await waitFor(() => expect(communityApi.createPost).toHaveBeenCalledWith(expect.objectContaining({
      character_id: 17,
    })));
  });

  it('updates the seeded context when the general-feed filter changes', async () => {
    const { rerender } = render(
      <PostComposer onCreated={jest.fn()} contextInterest={{ name: 'Hiking', slug: 'hiking' }} />,
    );
    fireEvent.click(screen.getByRole('button', { name: /In Hiking/i }));
    await waitFor(() => expect(screen.getByLabelText('Interest context')).toHaveValue('hiking'));

    rerender(<PostComposer onCreated={jest.fn()} contextInterest={{ name: 'Books', slug: 'books' }} />);

    expect(screen.getByLabelText('Interest context')).toHaveValue('books');
    expect(screen.getByLabelText('Interest context')).not.toBeDisabled();
  });
});

describe('PostComposer profile setup', () => {
  beforeEach(() => {
    mockProfileSetupNeeded = true;
  });

  it('asks for the profile before a first post from the account, and posts after a skip', async () => {
    render(<PostComposer onCreated={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: /Posting as Kira/i }));
    fireEvent.click(await screen.findByRole('menuitemradio', { name: /Human Name/i }));

    fireEvent.change(screen.getByLabelText('Share an update'), { target: { value: 'Hello' } });
    fireEvent.submit(screen.getByLabelText('Share an update').closest('form') as HTMLFormElement);

    expect(await screen.findByRole('dialog', { name: 'How people will see you' })).toBeInTheDocument();
    expect(communityApi.createPost).not.toHaveBeenCalled();

    fireEvent.click(await screen.findByRole('button', { name: 'Skip for now' }));

    await waitFor(() => expect(communityApi.createPost).toHaveBeenCalledWith(expect.objectContaining({
      body: 'Hello',
      character_id: null,
    })));
  });

  it('does not ask before a post from a persona', async () => {
    render(<PostComposer onCreated={jest.fn()} />);

    await waitFor(() => expect(screen.getByRole('button', { name: /As Kira/i })).toBeInTheDocument());
    fireEvent.change(screen.getByLabelText('Share an update'), { target: { value: 'Hello' } });
    fireEvent.submit(screen.getByLabelText('Share an update').closest('form') as HTMLFormElement);

    await waitFor(() => expect(communityApi.createPost).toHaveBeenCalledWith(expect.objectContaining({ character_id: 17 })));
    expect(screen.queryByRole('dialog')).not.toBeInTheDocument();
  });
});
