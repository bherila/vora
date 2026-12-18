import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';
import type { MediaTypeFilter } from '@/media/types';

import { ExplorePage } from './explore';

let mockPage = 1;
const mockLoadMore = jest.fn();
const mediaReload = jest.fn();
const listing = (items: unknown[] = [], reload: () => void = jest.fn()) => ({
  items, loading: false, loadingMore: false, hasMore: false, error: null, loadMore: jest.fn(), reload, removeLocal: jest.fn(),
});

const mediaFilters: Array<{ type: MediaTypeFilter; interestIds: number[] }> = [];
const storyInterestIds: number[][] = [];
let mediaItems: unknown[] = [];

let mockInitial: { default_interest_ids: number[]; interest_ids?: number[] } = { default_interest_ids: [1, 2] };
jest.mock('@/initialData', () => ({
  readInitialData: () => ({ explore: mockInitial }),
}));
let mockProfilesEnabled = true;
jest.mock('@/instance', () => ({ moduleEnabled: (module: string) => !['galleries', 'following'].includes(module) || mockProfilesEnabled }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), post: jest.fn(), patch: jest.fn() } }));
jest.mock('@/media/useMediaListing', () => ({
  useMediaListing: (_endpoint: string, filters: { type: MediaTypeFilter; interestIds: number[] }) => {
    mediaFilters.push(filters);
    return { ...listing(mediaItems, mediaReload), page: mockPage, hasMore: mockPage < 3, loadMore: mockLoadMore };
  },
}));
jest.mock('@/explore/useStoryListing', () => ({
  useStoryListing: (interestIds: number[]) => {
    storyInterestIds.push(interestIds);
    return listing();
  },
}));
jest.mock('@/explore/usePersonaListing', () => ({ usePersonaListing: () => listing() }));
jest.mock('@/media/MediaGrid', () => ({ MediaGrid: () => <p>Media results</p> }));
jest.mock('@/explore/StoryGrid', () => ({ StoryGrid: () => null }));
jest.mock('@/explore/PersonaGrid', () => ({ PersonaGrid: () => null }));
jest.mock('@/components/interest-picker', () => ({ InterestPicker: () => <p>Interest picker</p> }));

const lastFilters = () => mediaFilters[mediaFilters.length - 1];

beforeEach(() => {
  // Base UI forwards checkbox clicks as PointerEvent, which jsdom lacks.
  Object.defineProperty(window, 'PointerEvent', { configurable: true, value: MouseEvent });
  mediaFilters.length = 0;
  storyInterestIds.length = 0;
  mockInitial = { default_interest_ids: [1, 2] };
  window.history.replaceState(null, '', '/explore');
  mockPage = 1;
  mockLoadMore.mockReset();
  mediaReload.mockReset();
  jest.mocked(fetchWrapper.patch).mockReset();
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

it('saves the Show my media preference before reloading the media listing', async () => {
  jest.mocked(fetchWrapper.patch).mockResolvedValue({ success: true, data: { explore_include_own: false } });
  render(<ExplorePage />);

  const toggle = screen.getByRole('checkbox', { name: 'Show my media' });
  expect(toggle).toHaveAttribute('aria-checked', 'true');
  fireEvent.click(toggle);

  await waitFor(() => expect(mediaReload).toHaveBeenCalledTimes(1));
  expect(fetchWrapper.patch).toHaveBeenCalledWith('/api/account', { explore_include_own: false });
  expect(screen.getByRole('checkbox', { name: 'Show my media' })).toHaveAttribute('aria-checked', 'false');

  fireEvent.click(screen.getByRole('tab', { name: 'Stories' }));
  expect(screen.queryByRole('checkbox', { name: 'Show my media' })).toBeNull();
});

it('keeps the Show my media preference and listing when the save fails', async () => {
  jest.mocked(fetchWrapper.patch).mockRejectedValue('Too many requests.');
  render(<ExplorePage />);

  fireEvent.click(screen.getByRole('checkbox', { name: 'Show my media' }));

  await waitFor(() => expect(fetchWrapper.patch).toHaveBeenCalled());
  await waitFor(() => expect(screen.getByRole('checkbox', { name: 'Show my media' })).not.toHaveAttribute('data-disabled'));
  expect(screen.getByRole('checkbox', { name: 'Show my media' })).toHaveAttribute('aria-checked', 'true');
  expect(mediaReload).not.toHaveBeenCalled();
});

const currentUrl = () => `${window.location.pathname}${window.location.search}`;

it('opens on the view the URL names', async () => {
  window.history.replaceState(null, '', '/explore?tab=stories&type=video&interests=3');
  render(<ExplorePage />);

  expect(screen.getByRole('tab', { name: 'Stories' })).toHaveAttribute('aria-selected', 'true');
  expect(lastFilters()).toEqual({ type: 'video', interestIds: [3] });
  expect(storyInterestIds[storyInterestIds.length - 1]).toEqual([3]);
  const chips = await screen.findByRole('list', { name: 'Selected interests' });
  expect(within(chips).getAllByRole('button').map((button) => button.textContent)).toEqual(['Cosplay']);
  expect(currentUrl()).toBe('/explore?tab=stories&type=video&interests=3');
});

it('uses the interests the server applied, which drop ids that no longer exist', () => {
  window.history.replaceState(null, '', '/explore?interests=3,999');
  mockInitial = { default_interest_ids: [1, 2], interest_ids: [3] };
  render(<ExplorePage />);

  expect(lastFilters()?.interestIds).toEqual([3]);
  expect(currentUrl()).toBe('/explore?interests=3');
});

it('replaces an unknown tab, type and interests with defaults and tidies the URL', () => {
  window.history.replaceState(null, '', '/explore?tab=admin&type=gif&interests=x,-1&ref=mail');
  render(<ExplorePage />);

  expect(screen.getByRole('tab', { name: 'Media' })).toHaveAttribute('aria-selected', 'true');
  // A present but unusable interests param is still an explicit (empty) selection.
  expect(lastFilters()).toEqual({ type: 'all', interestIds: [] });
  expect(currentUrl()).toBe('/explore?ref=mail&interests=');
});

it('keeps the plain URL for the default view', () => {
  render(<ExplorePage />);

  expect(lastFilters()).toEqual({ type: 'all', interestIds: [1, 2] });
  expect(currentUrl()).toBe('/explore');
});

it('mirrors tab and filter changes into the URL without adding history entries', async () => {
  const pushState = jest.spyOn(window.history, 'pushState');
  const historyLength = window.history.length;
  render(<ExplorePage />);

  fireEvent.click(screen.getByRole('button', { name: 'Videos' }));
  expect(currentUrl()).toBe('/explore?type=video');

  fireEvent.click(await screen.findByRole('button', { name: 'Remove Travel' }));
  expect(currentUrl()).toBe('/explore?type=video&interests=1');

  fireEvent.click(screen.getByRole('tab', { name: 'Personas' }));
  expect(currentUrl()).toBe('/explore?tab=personas&type=video&interests=1');

  fireEvent.click(screen.getByRole('button', { name: 'Reset to my interests' }));
  expect(currentUrl()).toBe('/explore?tab=personas&type=video');

  fireEvent.click(screen.getByRole('tab', { name: 'Media' }));
  fireEvent.click(screen.getByRole('button', { name: 'All' }));
  expect(currentUrl()).toBe('/explore');

  expect(pushState).not.toHaveBeenCalled();
  expect(window.history.length).toBe(historyLength);
  pushState.mockRestore();
});

it('records clearing every interest as an explicit empty selection', async () => {
  render(<ExplorePage />);

  fireEvent.click(screen.getByRole('button', { name: /^Interests/ }));
  fireEvent.click(await screen.findByRole('button', { name: 'Clear all' }));
  expect(currentUrl()).toBe('/explore?interests=');
});

it('rebuilds Explore from the API on Back, saving only the query, page and position', async () => {
  mockPage = 2;
  window.scrollTo = jest.fn();
  Object.defineProperty(window, 'scrollY', { configurable: true, value: 1800 });
  const first = render(<ExplorePage />);
  window.dispatchEvent(new Event('pagehide'));
  const saved = window.history.state.explorePosition;
  expect(Object.keys(saved).sort()).toEqual(['key', 'page', 'y']);
  first.unmount();
  mockPage = 1;
  const restored = render(<ExplorePage />);
  await waitFor(() => expect(mockLoadMore).toHaveBeenCalledTimes(1));
  mockPage = 2;
  restored.rerender(<ExplorePage />);
  await waitFor(() => expect(window.scrollTo).toHaveBeenCalledWith(0, 1800));
});

it.each([true, false])('returns to the heading after a viewport of scrolling (reduced motion %s)', async (reduced) => {
  const { scrollY, scrollTo, matchMedia } = window;
  const scroll = (value: number): void => {
    Object.defineProperty(window, 'scrollY', { configurable: true, value });
    fireEvent.scroll(window);
  };
  try {
    window.scrollTo = jest.fn();
    window.matchMedia = jest.fn((query: string) => ({ matches: reduced && query === '(prefers-reduced-motion: reduce)' }) as MediaQueryList);
    scroll(0);
    render(<ExplorePage />);
    await screen.findByRole('list', { name: 'Selected interests' });
    expect(screen.queryByRole('button', { name: 'Back to top' })).toBeNull();

    scroll(window.innerHeight + 1);
    fireEvent.click(screen.getByRole('button', { name: 'Back to top' }));
    expect(window.scrollTo).toHaveBeenCalledWith({ top: 0, behavior: reduced ? 'instant' : 'smooth' });
    expect(screen.getByRole('heading', { name: 'Explore' })).toHaveFocus();
    scroll(0);
    expect(screen.queryByRole('button', { name: 'Back to top' })).toBeNull();
    expect(mockLoadMore).not.toHaveBeenCalled();
  } finally {
    Object.defineProperty(window, 'scrollY', { configurable: true, value: scrollY });
    window.scrollTo = scrollTo;
    window.matchMedia = matchMedia;
  }
});
