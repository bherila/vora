import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';
import type { MediaTypeFilter } from '@/media/types';

import { ExplorePage } from './explore';

const listing = (items: unknown[] = []) => ({
  items, loading: false, loadingMore: false, hasMore: false, error: null, loadMore: jest.fn(), reload: jest.fn(), removeLocal: jest.fn(),
});

const mediaFilters: Array<{ type: MediaTypeFilter; interestIds: number[] }> = [];
let mediaItems: unknown[] = [];

jest.mock('@/initialData', () => ({
  readInitialData: () => ({ explore: { default_interest_ids: [1, 2] } }),
}));
let mockProfilesEnabled = true;
jest.mock('@/instance', () => ({ moduleEnabled: (module: string) => module !== 'profiles' || mockProfilesEnabled }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn() } }));
jest.mock('@/media/useMediaListing', () => ({
  useMediaListing: (_endpoint: string, filters: { type: MediaTypeFilter; interestIds: number[] }) => {
    mediaFilters.push(filters);
    return listing(mediaItems);
  },
}));
jest.mock('@/explore/useStoryListing', () => ({ useStoryListing: () => listing() }));
jest.mock('@/explore/usePersonaListing', () => ({ usePersonaListing: () => listing() }));
jest.mock('@/media/MediaGrid', () => ({ MediaGrid: () => <p>Media results</p> }));
jest.mock('@/explore/StoryGrid', () => ({ StoryGrid: () => null }));
jest.mock('@/explore/PersonaGrid', () => ({ PersonaGrid: () => null }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => <p>Interest picker</p> }));

const lastFilters = () => mediaFilters[mediaFilters.length - 1];

beforeEach(() => {
  mediaFilters.length = 0;
  mockProfilesEnabled = true;
  mediaItems = [{ id: 1 }];
  window.sessionStorage.clear();
  jest.mocked(fetchWrapper.get).mockImplementation(async (url: string) => {
    if (url === '/api/interests') {
      return { data: [{ id: 1, name: 'Illustration', parent_interest_id: null }, { id: 2, name: 'Travel', parent_interest_id: null }, { id: 3, name: 'Cosplay', parent_interest_id: null }] };
    }
    if (url === '/api/side-rail') {
      return { data: { pending_actions: [{ label: 'Follow requests', count: 2, href: '/users/follow-requests' }], suggested_people: [], recently_visited: [] } };
    }
    throw new Error(`Unexpected request: ${url}`);
  });
});

it('puts the title, tabs and filters in a compact header without the side rail', async () => {
  render(<ExplorePage />);

  expect(screen.getByRole('heading', { level: 1, name: 'Explore' })).toBeInTheDocument();
  const tabs = screen.getByRole('tablist', { name: 'Explore content type' });
  expect(within(tabs).getByRole('tab', { name: 'Media' })).toHaveAttribute('aria-selected', 'true');
  expect(screen.getByRole('group', { name: 'Filter by type' })).toBeInTheDocument();
  expect(screen.queryByText('Interest picker')).toBeNull();
  expect(screen.queryByRole('complementary', { name: 'Account overview' })).toBeNull();
  expect(screen.queryByText('Needs you')).toBeNull();

  const chips = await screen.findByRole('list', { name: 'Selected interests' });
  expect(within(chips).getAllByRole('button').map((button) => button.textContent)).toEqual(['Illustration', 'Travel']);
  expect(screen.getByRole('button', { name: /^Interests/ })).toHaveTextContent('2');
});

it('narrows by type on Media only and hides the type toggle on other tabs', () => {
  render(<ExplorePage />);

  fireEvent.click(screen.getByRole('button', { name: 'Videos' }));
  expect(lastFilters()?.type).toBe('video');

  fireEvent.click(screen.getByRole('tab', { name: 'Stories' }));
  expect(screen.getByRole('tab', { name: 'Stories' })).toHaveAttribute('aria-selected', 'true');
  expect(screen.queryByRole('group', { name: 'Filter by type' })).toBeNull();
});

it('removes an interest from its chip, then offers to reset to the profile interests', async () => {
  render(<ExplorePage />);

  fireEvent.click(await screen.findByRole('button', { name: 'Remove Travel' }));
  expect(lastFilters()?.interestIds).toEqual([1]);

  fireEvent.click(screen.getByRole('button', { name: 'Reset to my interests' }));
  expect(lastFilters()?.interestIds).toEqual([1, 2]);
  expect(screen.queryByRole('button', { name: 'Reset to my interests' })).toBeNull();
});

it('opens the interest picker in a popover', async () => {
  render(<ExplorePage />);

  fireEvent.click(screen.getByRole('button', { name: /^Interests/ }));
  expect(await screen.findByText('Interest picker')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Clear all' }));
  expect(lastFilters()?.interestIds).toEqual([]);
});

it('offers to show everything when the interest filter matches nothing', async () => {
  mediaItems = [];
  render(<ExplorePage />);

  expect(screen.getByText(/Nothing matches these interests yet/)).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Show everything' }));
  await waitFor(() => expect(lastFilters()?.interestIds).toEqual([]));
  expect(screen.getByText(/Nothing shared here yet/)).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Find people to follow' })).toHaveAttribute('href', '/users');
});

it('leaves out the People pointer when the instance has no profiles', () => {
  mediaItems = [];
  mockProfilesEnabled = false;
  render(<ExplorePage />);
  fireEvent.click(screen.getByRole('button', { name: 'Show everything' }));

  expect(screen.getByText('Nothing shared here yet.')).toBeInTheDocument();
  expect(screen.queryByRole('link', { name: 'Find people to follow' })).toBeNull();
});
