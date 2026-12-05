import { render, screen } from '@testing-library/react';

import { PostComposer } from './PostComposer';

// A persona-free account: the navbar sends no switcher identities, only the account menu.
jest.mock('@/initialData', () => ({
  readInitialData: () => ({
    navbar: { activeIdentityId: null, identities: [], accountMenu: { label: 'Ada Guest', avatarUrl: null } },
  }),
}));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(() => Promise.resolve({ success: true, data: [] })) } }));
jest.mock('./api', () => ({ communityApi: { createPost: jest.fn() } }));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() } }));

it('shows the account it posts as when the account has no personas', () => {
  render(<PostComposer onCreated={jest.fn()} />);

  expect(screen.getByPlaceholderText("What's on your mind, Ada?")).toBeInTheDocument();
  expect(screen.getByText('AG')).toBeInTheDocument();
  expect(screen.queryByText('YO')).not.toBeInTheDocument();
});
