import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import Navbar from '@/components/navbar';
import { fetchWrapper } from '@/fetchWrapper';
import { hydrateIdentityStore } from '@/identity';

import { FollowProfilePage } from './follow-profile';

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
    get: jest.fn((url: string) => Promise.resolve(
      url.includes('content-counts')
        ? { data: { media: 0, stories: 0, posts: 0, favorites: 0 } }
        : { data: [] },
    )),
    post: jest.fn(() => Promise.resolve({})),
    patch: jest.fn(() => Promise.resolve({})),
    delete: jest.fn(() => Promise.resolve({})),
  },
}));

jest.mock('@/community/NotificationBell', () => ({ NotificationBell: () => null }));
jest.mock('sonner', () => ({ Toaster: () => null, toast: { success: jest.fn(), error: jest.fn() } }));

// The tab bodies and profile dialog are heavy, separately-tested trees; this suite is
// about the page chrome (header, identity rail, persona affordances, tabs).
jest.mock('@/media/OwnerMediaManager', () => ({
  OwnerMediaManager: ({ identity }: { identity: number | null }) => (
    <div data-testid="owner-media-manager" data-identity={identity ?? 'human'} />
  ),
}));
jest.mock('@/stories/OwnerStoriesManager', () => ({ OwnerStoriesManager: () => null }));
jest.mock('@/user/profile-identity-editor', () => ({ ProfileIdentityEditor: () => null }));
// Stands in for the location form: shows the settings it was opened with and
// "saves" a new city with narrower audiences.
jest.mock('@/location/LocationEditor', () => ({
  LocationEditor: ({ initial, onSaved }: {
    initial: { place: { label: string } | null; city_audience: string };
    onSaved: (settings: unknown) => void;
  }) => (
    <div>
      <p data-testid="location-editor-initial">{initial.place?.label ?? 'none'} / {initial.city_audience}</p>
      <button type="button" onClick={() => onSaved({
        place: { id: 1, name: 'Salem', region: 'Oregon', country_code: 'US', country_name: 'United States', label: 'Salem, Oregon, United States' },
        country_audience: 'followers',
        city_audience: 'mutuals',
      })}>Fake save location</button>
    </div>
  ),
}));
jest.mock('@/community/PostCard', () => ({ PostCard: () => null }));
jest.mock('@/explore/StoryGrid', () => ({ StoryGrid: () => null }));
jest.mock('@/media/MediaGrid', () => ({ MediaGrid: () => null }));
jest.mock('@/components/favorite-button', () => ({ FavoriteButton: () => null }));

interface ProfileOverrides { characters?: { id: number; ulid?: string; display_name: string; avatar_url?: string | null }[] }

function ownerInitialData(overrides: ProfileOverrides = {}, extra: Record<string, unknown> = {}): Record<string, unknown> {
  return {
    followProfile: {
      id: 7,
      public_id: '01PUBLICUSER00000000000000',
      is_self: true,
      display_name: 'Ben',
      avatar_url: null,
      restricted: false,
      bio: 'Hello there.',
      pronouns: 'he/him',
      user_type: 'human',
      gender: 'male',
      mutual_interests: [],
      follow_request: null,
      can_follow_back: false,
      can_message: false,
      characters: overrides.characters ?? [],
    },
    profileEditable: null,
    profileMedia: { characters: [], last_interest_ids: [] },
    profileCharacters: (overrides.characters ?? []).map((c) => ({
      id: c.id,
      ulid: c.ulid,
      display_name: c.display_name,
      profile_picture: null,
    })),
    profileIdentityCounts: null,
    ...extra,
  };
}

function setInitialData(data: Record<string, unknown>): void {
  document.body.innerHTML = '<script id="initial-data" type="application/json"></script>';
  const el = document.getElementById('initial-data');
  if (el) el.textContent = JSON.stringify(data);
  const navbar = data.navbar as { identities?: []; activeIdentityId?: number | null } | undefined;
  hydrateIdentityStore(navbar?.identities ?? [], navbar?.activeIdentityId ?? null);
}

describe('FollowProfilePage (/me)', () => {
  beforeAll(() => {
    Object.defineProperty(window, 'matchMedia', {
      writable: true,
      value: jest.fn().mockReturnValue({
        matches: false,
        addEventListener: jest.fn(),
        removeEventListener: jest.fn(),
      }),
    });
  });

  beforeEach(() => {
    jest.clearAllMocks();
    (fetchWrapper.post as jest.Mock).mockResolvedValue({});
    window.confirm = jest.fn(() => true);
  });

  it('reopens the profile editor with the location settings saved last', async () => {
    setInitialData(ownerInitialData({}, {
      profileEditable: {
        name: 'Ben', email: 'ben@example.com', display_name: 'Ben', bio: null, pronouns: null,
        gender: null, gender_other: null, user_type: null, user_type_other: null,
        preferred_user_types: [], preferred_genders: [], profile_audience: 'everyone', audience_user_ids: [],
        can_manage_interests: false,
        location: { place: null, country_audience: 'everyone', city_audience: 'everyone' },
      },
    }));
    render(<FollowProfilePage />);

    fireEvent.click(await screen.findByRole('button', { name: 'Edit profile' }));
    expect(await screen.findByTestId('location-editor-initial')).toHaveTextContent('none / everyone');
    fireEvent.click(screen.getByRole('button', { name: 'Fake save location' }));
    expect(screen.getByTestId('profile-location')).toHaveTextContent('Salem, Oregon, United States');

    fireEvent.keyDown(document.activeElement ?? document.body, { key: 'Escape' });
    await waitFor(() => expect(screen.queryByTestId('location-editor-initial')).toBeNull());
    fireEvent.click(screen.getByRole('button', { name: 'Edit profile' }));
    expect(await screen.findByTestId('location-editor-initial')).toHaveTextContent('Salem, Oregon, United States / mutuals');
  });

  it('uses the full browsing width with a responsive summary and action layout', async () => {
    setInitialData(ownerInitialData());
    render(<FollowProfilePage />);

    await waitFor(() => expect(screen.getByTestId('owner-media-manager')).toBeInTheDocument());

    const page = document.querySelector('[data-page-width="full-browsing"]');
    expect(page).toHaveClass('w-full');
    expect(page).not.toHaveClass('max-w-7xl');
    expect(screen.getByRole('complementary', { name: 'Account overview' })).toBeInTheDocument();
    expect(page?.querySelector('[data-profile-layout="summary-and-content"]')).toHaveClass(
      'lg:grid-cols-[minmax(16rem,22rem)_minmax(0,1fr)]',
    );
    expect(page?.querySelector('[data-profile-actions]')).toHaveClass('flex-wrap');
  });

  it('offers View as once the profile has something others could see', async () => {
    (fetchWrapper.get as jest.Mock).mockImplementation((url: string) => Promise.resolve(
      url.includes('content-counts')
        ? { data: { media: 2, stories: 0, posts: 0, favorites: 0 } }
        : { data: [] },
    ));
    setInitialData(ownerInitialData());
    render(<FollowProfilePage />);

    expect(await screen.findByRole('button', { name: 'View as' })).toBeInTheDocument();
  });

  it('renders a persona-free owner with no persona affordances beyond the single quiet entry point', async () => {
    setInitialData(ownerInitialData());
    render(<FollowProfilePage />);

    // The owner lands on their own work (media tab), not a feed.
    await waitFor(() => expect(screen.getByTestId('owner-media-manager')).toBeInTheDocument());
    expect(screen.queryByRole('button', { name: /home/i })).toBeNull();
    expect(screen.queryByText(/get started/i)).toBeNull();

    // No identity rail at all — not an empty or one-tab rail.
    expect(screen.queryByRole('navigation', { name: 'Identities' })).toBeNull();
    expect(screen.queryByText('New persona')).toBeNull();

    // Exactly one entry point: the quiet "Create a persona" button and its
    // help hint. No other control on the page mentions personas.
    expect(screen.getByRole('link', { name: 'Create a persona' })).toHaveAttribute('href', '/personas/new');
    expect(screen.getAllByRole('button', { name: /persona/i })).toHaveLength(1);
    // Nothing shared yet, so nothing to preview.
    expect(screen.queryByRole('button', { name: 'View as' })).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Personas' }));
    expect(await screen.findByText(
      'Personas are characters you create — for fiction, art, and role-play. Each gets its own page, its own followers, and its own media. Your real profile stays separate. Most people never need one.',
    )).toBeInTheDocument();
  });

  it('shows the avatar, Latest strip and favorites without solid borders', async () => {
    const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
    (fetchWrapper.get as jest.Mock).mockImplementation((url: string) => Promise.resolve(
      url.includes('content-counts')
        ? { data: { media: 2, stories: 0, posts: 0, favorites: 2 } }
        : url.includes('recent-content')
          ? {
              data: [
                { type: 'media', id: 1, title: 'Scan', thumbnail_url: '/scan.jpg', display_crop: crop, href: '/m/scan', created_at: null },
                { type: 'media', id: 2, title: 'Beach', thumbnail_url: '/beach.jpg', display_crop: null, href: '/m/beach', created_at: null },
              ],
            }
          : url.includes('/favorites')
            ? {
                data: [
                  { type: 'media', id: 1, label: 'Saved scan', subtitle: 'Photo', href: '/m/scan', thumbnail_url: '/scan.jpg', display_crop: crop },
                  { type: 'user', id: 9, label: 'Sam', subtitle: 'Profile', href: '/users/9', thumbnail_url: '/sam.jpg', display_crop: null },
                ],
              }
            : { data: [] },
    ));
    setInitialData(ownerInitialData({}, {
      followProfile: { ...ownerInitialData().followProfile as Record<string, unknown>, avatar_url: '/ben.jpg', avatar_crop: crop },
    }));
    render(<FollowProfilePage />);

    // The header avatar.
    expect(await screen.findByRole('img', { name: 'Ben' })).toHaveAttribute('src', '/ben.jpg');
    expect(screen.getByRole('img', { name: 'Ben' }).closest('[data-testid="cropped-image"]')).not.toBeNull();

    // The Latest strip: the bordered photo cropped, the other whole.
    const latest = await screen.findByRole('region', { name: 'Latest' });
    expect(within(latest).getByRole('img', { name: 'Scan' }).closest('[data-testid="cropped-image"]')).toHaveClass('h-28', 'w-28');
    expect(within(latest).getByRole('img', { name: 'Beach' }).closest('[data-testid="cropped-image"]')).toBeNull();

    fireEvent.click(screen.getByRole('button', { name: 'Favorites 2' }));
    const scan = (await screen.findByText('Saved scan')).closest('a');
    const sam = screen.getByText('Sam').closest('a');
    expect(within(scan as HTMLElement).getByTestId('cropped-image')).toHaveClass('h-12', 'w-12');
    expect(within(sam as HTMLElement).queryByTestId('cropped-image')).toBeNull();
    expect((sam as HTMLElement).querySelector('img')).toHaveAttribute('src', '/sam.jpg');
  });

  it('renders public preview through read-only visitor surfaces with the exact persistent copy', async () => {
    (fetchWrapper.get as jest.Mock).mockImplementation((url: string) => Promise.resolve(
      url.includes('content-counts')
        ? { data: { media: 0, stories: 0, posts: 0, favorites: 1 } }
        : url.includes('/favorites')
          ? {
              data: [{
                type: 'media',
                id: 21,
                label: 'Saved portrait',
                subtitle: 'Media',
                href: '/m/01MEDIA',
                thumbnail_url: null,
              }],
            }
          : { data: [] },
    ));
    setInitialData(ownerInitialData(
      { characters: [{ id: 5, display_name: 'Kira', avatar_url: null }] },
      {
        followProfile: {
          ...ownerInitialData().followProfile as Record<string, unknown>,
          is_self: false,
          characters: [{ id: 5, display_name: 'Kira', avatar_url: null }],
        },
        profileViewAs: { mode: 'public', audience: "someone who doesn't follow you" },
      },
    ));
    render(<FollowProfilePage />);

    expect(await screen.findByText((_, element) => (
      element?.textContent === "Viewing your profile as someone who doesn't follow you. This is exactly what they see."
    ))).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'View as' })).toBeInTheDocument();
    expect(screen.getByRole('link', { name: 'Exit preview' })).toHaveAttribute('href', '/me');
    expect(screen.queryByRole('button', { name: 'Edit profile' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Account settings' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Create a persona' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Edit persona' })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Delete' })).toBeNull();
    expect(screen.queryByTestId('owner-media-manager')).toBeNull();

    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith(
      '/api/users/7/content-counts?view_as=public',
    ));
    expect(fetchWrapper.get).toHaveBeenCalledWith('/api/users/7/media?view_as=public');

    fireEvent.click(screen.getByRole('button', { name: 'Favorites 1' }));
    const favoriteLabel = await screen.findByText('Saved portrait');
    expect(favoriteLabel.closest('a')).toBeNull();
  });

  it('renders an active persona preview as the visitor persona page without mutation controls', async () => {
    setInitialData({
      personaProfile: {
        id: 5,
        ulid: '01PERSONA',
        display_name: 'Vex',
        description: 'A separate identity.',
        avatar_url: null,
        user_type: null,
        gender: null,
        is_owner: false,
        is_linked: false,
        owner: null,
        interests: [],
        viewer_favorited: false,
        can_report: false,
      },
      profileViewAs: { mode: 'follower', audience: 'someone who follows you' },
      navbar: {
        identities: [
          { id: null, displayName: 'Ben', avatarUrl: null },
          { id: 5, displayName: 'Vex', avatarUrl: null },
        ],
        activeIdentityId: 5,
      },
    });
    render(<FollowProfilePage />);

    expect(await screen.findByRole('heading', { name: 'Vex' })).toBeInTheDocument();
    expect(screen.getByText((_, element) => (
      element?.textContent === 'Viewing your profile as someone who follows you. This is exactly what they see.'
    ))).toBeInTheDocument();
    expect(screen.queryByRole('link', { name: /manage on your profile/i })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Follow Vex' })).toBeNull();
    expect(screen.queryByRole('button', { name: /save/i })).toBeNull();
    expect(screen.queryByRole('button', { name: /report/i })).toBeNull();
    expect(screen.queryByRole('button', { name: 'Message' })).toBeNull();

    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith(
      '/api/c/01PERSONA/counts?view_as=follower',
    ));
    expect(fetchWrapper.get).toHaveBeenCalledWith(
      '/api/characters/5/followers?view_as=follower',
    );
  });

  it('offers messaging only for an eligible account profile', async () => {
    const initial = ownerInitialData();
    setInitialData({
      ...initial,
      followProfile: {
        ...initial.followProfile as Record<string, unknown>,
        is_self: false,
        public_id: '01PUBLICRECIPIENT000000000',
        can_message: true,
        viewer_muted: false,
        viewer_block_id: null,
      },
    });
    (fetchWrapper.post as jest.Mock).mockImplementation(() => new Promise(() => undefined));

    render(<FollowProfilePage />);
    const messageButton = await screen.findByRole('button', { name: 'Message' });
    expect(messageButton.parentElement).toHaveClass('flex-wrap');
    fireEvent.click(messageButton);

    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/chat/conversations', {
      recipient_id: '01PUBLICRECIPIENT000000000',
    });
    expect(screen.getByRole('button', { name: 'Message' })).toBeDisabled();
  });

  it('shows bio and pronouns in the header', async () => {
    setInitialData(ownerInitialData());
    render(<FollowProfilePage />);

    await waitFor(() => expect(screen.getByText('Hello there.')).toBeInTheDocument());
    expect(screen.getByText('he/him')).toBeInTheDocument();
  });

  it('clears follow and message capabilities on block and refreshes visibility on unblock', async () => {
    const initial = ownerInitialData();
    const visitorProfile = {
      ...initial.followProfile as Record<string, unknown>,
      is_self: false,
      can_message: true,
      can_follow_back: true,
      follow_request: { status: 'accepted', can_retry: false },
      viewer_muted: false,
      viewer_block_id: null,
      location: { level: 'city', label: 'Portland, Oregon, United States', city: 'Portland', region: 'Oregon', country_code: 'US', country_name: 'United States' },
    };
    setInitialData({ ...initial, followProfile: visitorProfile });
    (fetchWrapper.post as jest.Mock).mockResolvedValue({ data: { block_id: 91 } });
    (fetchWrapper.get as jest.Mock).mockImplementation((url: string) => Promise.resolve(
      url === '/api/users/7'
        ? { data: { ...visitorProfile, can_message: false, can_follow_back: false, follow_request: null } }
        : url.includes('content-counts')
          ? { data: { media: 0, stories: 0, posts: 0, favorites: 0 } }
          : { data: [] },
    ));
    render(<FollowProfilePage />);
    expect(screen.getByRole('button', { name: 'Message' })).toBeInTheDocument();
    expect(screen.getByText('accepted')).toBeInTheDocument();
    expect(screen.getByTestId('profile-location')).toHaveTextContent('Portland, Oregon, United States');

    fireEvent.click(screen.getByRole('button', { name: 'Open block confirmation for Ben' }));
    fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Block Ben' }));
    await screen.findByRole('button', { name: 'Open unblock confirmation for Ben' });
    expect(screen.queryByRole('button', { name: /^(Message|Follow back|Send follow request)$/ })).toBeNull();
    expect(screen.queryByText('accepted')).toBeNull();
    expect(screen.queryByText('Hello there.')).toBeNull();
    expect(screen.queryByRole('tablist', { name: 'Profile content' })).toBeNull();
    expect(screen.getByRole('heading', { name: 'You blocked this account' })).toBeInTheDocument();
    expect(screen.queryByTestId('profile-location')).toBeNull();
    expect(fetchWrapper.get).not.toHaveBeenCalledWith('/api/users/7'); // Blocked profiles return 404.

    fireEvent.click(screen.getByRole('button', { name: 'Open unblock confirmation for Ben' }));
    fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Unblock Ben' }));
    await screen.findByRole('button', { name: 'Send follow request' });
    await waitFor(() => expect(fetchWrapper.get).toHaveBeenCalledWith('/api/users/7'));
    expect(screen.getByText('Hello there.')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: /^(Message|Follow back)$/ })).toBeNull();
    expect(screen.queryByText('accepted')).toBeNull();
  });

  it('renders the identity rail with per-identity counts once a persona exists', async () => {
    setInitialData(ownerInitialData(
      { characters: [{ id: 5, ulid: '01HZX5KIRA', display_name: 'Kira', avatar_url: null }] },
      {
        profileIdentityCounts: { self: 3, characters: { '5': 2 } },
        navbar: {
          identities: [
            { id: null, displayName: 'Ben', avatarUrl: null },
            { id: 5, displayName: 'Kira', avatarUrl: null },
          ],
          activeIdentityId: null,
        },
      },
    ));
    render(<FollowProfilePage />);

    const rail = await screen.findByRole('navigation', { name: 'Identities' });
    expect(rail).toHaveTextContent('Ben');
    expect(rail).toHaveTextContent('Kira');
    expect(rail).toHaveTextContent('3');
    expect(rail).toHaveTextContent('2');
    // The entry point moves into the rail; the quiet one disappears.
    expect(screen.getByRole('link', { name: /new persona/i })).toHaveAttribute('href', '/personas/new');
    expect(screen.queryByRole('link', { name: 'Create a persona' })).toBeNull();
    fireEvent.click(within(rail).getByRole('button', { name: /Kira/ }));
    expect(await screen.findByRole('link', { name: 'Edit persona' })).toHaveAttribute(
      'href',
      '/c/01HZX5KIRA/edit',
    );
  });

  it('keeps the navbar, profile rail, and upload listing on one live identity in both directions', async () => {
    const characters = [
      { id: 5, display_name: 'Kira', avatar_url: null },
      { id: 6, display_name: 'Vex', avatar_url: null },
    ];
    setInitialData(ownerInitialData(
      { characters },
      {
        navbar: {
          identities: [
            { id: null, displayName: 'Ben', avatarUrl: null },
            { id: 5, displayName: 'Kira', avatarUrl: null },
            { id: 6, displayName: 'Vex', avatarUrl: null },
          ],
          activeIdentityId: 5,
        },
      },
    ));

    render(<Navbar authenticated navItems={[]} adminMenu={null} accountMenu={null} guestMenuItems={[]} />);
    render(<FollowProfilePage />);

    const rail = await screen.findByRole('navigation', { name: 'Identities' });
    expect(within(rail).getByRole('button', { name: 'Kira' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByTestId('owner-media-manager')).toHaveAttribute('data-identity', '5');

    fireEvent.click(within(rail).getByRole('button', { name: 'Vex' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/identity', { character_id: 6 }));
    expect(await screen.findByRole('heading', { name: /Creating as Vex\./ })).toBeInTheDocument();
    expect(screen.getByTestId('owner-media-manager')).toHaveAttribute('data-identity', '6');

    fireEvent.click(screen.getByRole('button', { name: 'Account and identity menu (currently Vex)' }));
    fireEvent.click(screen.getByRole('menuitemradio', { name: 'Kira' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/identity', { character_id: 5 }));
    expect(within(rail).getByRole('button', { name: 'Kira' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByTestId('owner-media-manager')).toHaveAttribute('data-identity', '5');
  });

  it('deleting the active persona clears the server identity and removes its live option', async () => {
    const characters = [
      { id: 5, display_name: 'Kira', avatar_url: null },
      { id: 6, display_name: 'Vex', avatar_url: null },
    ];
    setInitialData(ownerInitialData(
      { characters },
      {
        navbar: {
          identities: [
            { id: null, displayName: 'Ben', avatarUrl: null },
            { id: 5, displayName: 'Kira', avatarUrl: null },
            { id: 6, displayName: 'Vex', avatarUrl: null },
          ],
          activeIdentityId: 5,
        },
      },
    ));
    render(<Navbar authenticated navItems={[]} adminMenu={null} accountMenu={null} guestMenuItems={[]} />);
    render(<FollowProfilePage />);

    fireEvent.click(await screen.findByRole('button', { name: 'Delete' }));

    await waitFor(() => expect(fetchWrapper.delete).toHaveBeenCalledWith('/api/characters/5'));
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/identity', { character_id: null });
    expect(screen.queryByRole('heading', { name: /Creating as Kira\./ })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Account and identity menu (currently Ben)' }));
    expect(screen.queryByRole('menuitemradio', { name: 'Kira' })).toBeNull();
    expect(screen.getByRole('menuitemradio', { name: 'Vex' })).toBeInTheDocument();
  });
});
