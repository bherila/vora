import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { PersonaFollowersPage } from './persona-followers';

const mockGet = jest.fn();

// Read the hydration script fresh on every call so each test can swap payloads
// (the real module caches the first parse for the lifetime of the page).
jest.mock('@/initialData', () => ({
  readInitialData: () => {
    const el = document.getElementById('initial-data');
    return el?.textContent ? JSON.parse(el.textContent) : {};
  },
}));

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: {
    get: (...args: unknown[]) => mockGet(...args),
  },
}));

jest.mock('sonner', () => ({ Toaster: () => null, toast: { success: jest.fn(), error: jest.fn() } }));

function follower(id: number, name: string, restricted = false): Record<string, unknown> {
  return { follower: { id, display_name: name, avatar_url: null, restricted }, followed_at: '2026-07-28T12:00:00Z' };
}

function meta(page: number, hasMore: boolean, total: number): Record<string, unknown> {
  return { current_page: page, last_page: hasMore ? page + 1 : page, per_page: 30, total, has_more: hasMore };
}

function setInitialData(data: Record<string, unknown>): void {
  document.body.innerHTML = '<script id="initial-data" type="application/json"></script>';
  const el = document.getElementById('initial-data');
  if (el) el.textContent = JSON.stringify(data);
}

function pageData(followers: Record<string, unknown>, extra: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    personaFollowers: {
      persona: { id: 9, ulid: '01HZX5PERSONA', display_name: 'Kira', avatar_url: null },
      followers,
    },
    profileViewAs: null,
    ...extra,
  };
}

describe('PersonaFollowersPage (/c/{ulid}/followers)', () => {
  beforeEach(() => {
    mockGet.mockReset();
  });

  it('renders the hydrated followers as generic rows with a way back to the persona', () => {
    setInitialData(pageData({
      count: 2,
      viewer_is_following: false,
      followers: [follower(11, 'Alice'), follower(12, 'Sam', true)],
      meta: meta(1, false, 2),
    }));
    render(<PersonaFollowersPage />);

    expect(screen.getByRole('heading', { level: 1, name: "Kira's followers" })).toBeInTheDocument();
    expect(screen.getByText('2 people follow Kira.')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: '← Back to Kira' })).toHaveAttribute('href', '/c/01HZX5PERSONA');
    const list = screen.getByRole('list', { name: "Kira's followers" });
    expect(within(list).getByRole('link', { name: 'Alice' })).toHaveAttribute('href', '/users/11');
    expect(within(list).getByText('Follower · Private profile')).toBeInTheDocument();
    expect(within(list).getAllByText(/^Follower/)).toHaveLength(2);
    // Rows never say which edge qualified the follower.
    expect(screen.queryByText(/directly/i)).toBeNull();
    expect(screen.queryByText(/linked account/i)).toBeNull();
    expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();
    expect(mockGet).not.toHaveBeenCalled();
  });

  it('shows an empty state', () => {
    setInitialData(pageData({ count: 0, viewer_is_following: false, followers: [], meta: meta(1, false, 0) }));
    render(<PersonaFollowersPage />);

    expect(screen.getByText('No followers yet.')).toBeInTheDocument();
    expect(screen.getByText('0 people follow Kira.')).toBeInTheDocument();
  });

  it('loads the next API page and appends it without repeating anyone', async () => {
    setInitialData(pageData({
      count: 3,
      viewer_is_following: true,
      followers: [follower(11, 'Alice'), follower(12, 'Sam')],
      meta: meta(1, true, 3),
    }));
    mockGet.mockResolvedValue({
      data: { count: 3, viewer_is_following: true, followers: [follower(12, 'Sam'), follower(13, 'Rin')], meta: meta(2, false, 3) },
    });
    render(<PersonaFollowersPage />);

    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));

    await waitFor(() => expect(mockGet).toHaveBeenCalledWith('/api/characters/9/followers?page=2'));
    expect(await screen.findByRole('link', { name: 'Rin' })).toBeInTheDocument();
    expect(screen.getAllByRole('link', { name: 'Sam' })).toHaveLength(1);
    expect(screen.queryByRole('button', { name: 'Load more' })).toBeNull();
  });

  it('keeps an owner preview on the same simulated viewer', async () => {
    setInitialData(pageData(
      { count: 2, viewer_is_following: true, followers: [follower(11, 'Alice')], meta: meta(1, true, 2) },
      { profileViewAs: { mode: 'follower', audience: 'someone who follows you' } },
    ));
    mockGet.mockResolvedValue({
      data: { count: 2, viewer_is_following: true, followers: [follower(13, 'Rin')], meta: meta(2, false, 2) },
    });
    render(<PersonaFollowersPage />);

    expect(screen.getByText('someone who follows you')).toBeInTheDocument();
    expect(screen.getByRole('link', { name: '← Back to Kira' })).toHaveAttribute('href', '/c/01HZX5PERSONA?view_as=follower');
    fireEvent.click(screen.getByRole('button', { name: 'Load more' }));
    await waitFor(() => expect(mockGet).toHaveBeenCalledWith('/api/characters/9/followers?page=2&view_as=follower'));
  });

  it('says so when nothing was hydrated', () => {
    setInitialData({});
    render(<PersonaFollowersPage />);

    expect(screen.getByRole('alert')).toHaveTextContent('These followers could not be loaded.');
  });
});
