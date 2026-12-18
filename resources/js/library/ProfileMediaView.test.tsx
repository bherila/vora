import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { fetchWrapper } from '@/fetchWrapper';
import type { MediaItem } from '@/media/types';

import { ProfileMediaView } from './ProfileMediaView';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { get: jest.fn(), patch: jest.fn(), delete: jest.fn() } }));
jest.mock('@/components/protected-image', () => ({ ProtectedImage: ({ alt }: { alt: string }) => <img alt={alt} /> }));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() } }));
const mockModules: Record<string, boolean> = {};
jest.mock('@/instance', () => ({ moduleEnabled: (name: string) => mockModules[name] ?? name !== 'events' }));

const get = jest.mocked(fetchWrapper.get);
const patch = jest.mocked(fetchWrapper.patch);
const destroy = jest.mocked(fetchWrapper.delete);

function media(id: number, title: string, overrides: Partial<MediaItem> = {}): MediaItem {
  return {
    id, ulid: `01M${id}`, character_id: null, type: 'photo', purpose: 'gallery', title, mime_type: 'image/jpeg',
    size_bytes: 1, audience: 'everyone', discoverable: true, upload_status: 'ready', url: null, thumbnail_url: null,
    video: null, interests: [], character: null, created_at: null, audience_member_count: 0, ...overrides,
  };
}

const items = [
  media(1, 'Beach draft', { audience: 'specific', audience_member_count: 0, under_review: true }),
  media(2, 'Birthday clip', { audience: 'specific', audience_member_count: 2 }),
  media(3, 'Cosplay', { audience: 'followers', character_id: 9, character: { id: 9, display_name: 'Kira' } }),
];
const counts = { only_me: 1, specific: 1, mutuals: 0, followers: 1, everyone: 0 };

beforeEach(() => {
  jest.clearAllMocks();
  for (const key of Object.keys(mockModules)) delete mockModules[key];
  get.mockResolvedValue({ data: items, meta: { current_page: 1, last_page: 1, per_page: 24, total: 3, has_more: false, audience_counts: counts } });
  patch.mockResolvedValue({ success: true });
});

it('shows who can see each item and how many items each audience holds', async () => {
  render(<ProfileMediaView characters={[{ id: 9, display_name: 'Kira' }]} />);

  expect(await screen.findByText('Only me')).toBeInTheDocument();
  expect(screen.getByText('Chosen people (2)')).toBeInTheDocument();
  expect(screen.getByText('In review')).toBeInTheDocument();
  const audiences = screen.getByRole('group', { name: 'Who can see it' });
  expect(within(audiences).getByRole('button', { name: 'All 3' })).toHaveAttribute('aria-pressed', 'true');
  expect(within(audiences).getByRole('button', { name: 'Only me 1' })).toBeInTheDocument();
  expect(within(audiences).getByRole('button', { name: 'Everyone 0' })).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Upload media' })).toHaveAttribute('href', '/upload');
});

it('sends the chosen filters and sort to the owner listing', async () => {
  render(<ProfileMediaView characters={[{ id: 9, display_name: 'Kira' }]} />);
  await screen.findByText('Beach draft');

  fireEvent.click(screen.getByRole('button', { name: 'Only me 1' }));
  fireEvent.change(screen.getByLabelText('Posted as'), { target: { value: 'account' } });
  fireEvent.change(screen.getByLabelText('Type'), { target: { value: 'video' } });
  fireEvent.change(screen.getByLabelText('Review'), { target: { value: 'in_review' } });
  fireEvent.change(screen.getByLabelText('Submitted'), { target: { value: 'not_submitted' } });
  fireEvent.change(screen.getByLabelText('Sort'), { target: { value: 'oldest' } });
  fireEvent.change(screen.getByLabelText('Search titles'), { target: { value: 'beach' } });

  await waitFor(() => {
    const url = new URL(String(get.mock.calls.at(-1)?.[0]), 'https://vora.example');
    expect(url.pathname).toBe('/api/media');
    expect(Object.fromEntries(url.searchParams)).toEqual({
      page: '1', type: 'video', audience: 'only_me', posted_as: 'account', review: 'in_review', submitted: 'not_submitted', sort: 'oldest', q: 'beach', sharing_counts: '1',
    });
  });
});

it('changes who can see the selected items in one step', async () => {
  render(<ProfileMediaView characters={[]} />);
  await screen.findByText('Beach draft');

  fireEvent.click(screen.getByRole('checkbox', { name: /Beach draft/ }));
  fireEvent.click(screen.getByRole('checkbox', { name: /Birthday clip/ }));
  fireEvent.click(screen.getByRole('button', { name: 'Edit selected' }));

  const dialog = screen.getByRole('dialog', { name: 'Edit 2 selected' });
  expect(within(dialog).queryByLabelText('Persona')).toBeNull();
  fireEvent.change(within(dialog).getByLabelText('Who can see this?'), { target: { value: 'followers' } });
  fireEvent.click(within(dialog).getByRole('button', { name: 'Apply privacy' }));

  await waitFor(() => expect(patch).toHaveBeenCalledWith('/api/media/bulk', {
    media_ids: [1, 2], action: 'set_privacy', audience: 'followers', audience_user_ids: [], discoverable: true,
  }));
  await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
});

it('offers to clear filters when nothing matches', async () => {
  render(<ProfileMediaView characters={[]} />);
  await screen.findByText('Beach draft');
  get.mockResolvedValue({ data: [], meta: { current_page: 1, last_page: 1, per_page: 24, total: 0, has_more: false, audience_counts: counts } });

  fireEvent.click(screen.getByRole('button', { name: 'Mutuals 0' }));

  fireEvent.click(await screen.findByRole('button', { name: 'Clear filters' }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'All 3' })).toHaveAttribute('aria-pressed', 'true'));
});

describe('privacy check variant', () => {
  const sharing = { explore: 2, unlisted: 1, public_link: 1, in_review: 1 };
  const shared = [
    media(4, 'Sunset', { audience: 'everyone', discoverable: true, active_share_link_count: 1 }),
    media(5, 'Garden', { audience: 'everyone', discoverable: false, active_share_link_count: 0 }),
  ];

  beforeEach(() => {
    get.mockResolvedValue({
      data: shared,
      meta: { current_page: 1, last_page: 1, per_page: 24, total: 2, has_more: false, audience_counts: { ...counts, everyone: 3 }, sharing_counts: sharing },
    });
  });

  it('summarises who can see your media, widest first, and asks for the sharing counts', async () => {
    render(<ProfileMediaView characters={[]} variant="privacy" />);
    await screen.findByText('Sunset');

    const choices = within(screen.getByRole('group', { name: 'Who can see it' })).getAllByRole('button');
    expect(choices.map((button) => button.getAttribute('aria-pressed') === 'true' ? `[${button.textContent}]` : button.textContent?.split(/\d/)[0]))
      .toEqual(['[All6Every photo and video on your profile and personas.]', 'Public link', 'Everyone, in Explore', 'Everyone, not in Explore', 'Followers', 'Mutuals', 'Chosen people', 'Only me']);
    expect(screen.getByRole('button', { name: 'Public link 1' })).toHaveAccessibleDescription(/without signing in/);
    expect(screen.queryByRole('heading', { name: 'Profile media' })).toBeNull();

    const url = new URL(String(get.mock.calls.at(-1)?.[0]), 'https://vora.example');
    expect(url.searchParams.get('sharing_counts')).toBe('1');
  });

  it('marks Explore listing and live public links on each item', async () => {
    render(<ProfileMediaView characters={[]} variant="privacy" />);

    const card = (title: string): HTMLElement => screen.getByText(title).closest<HTMLElement>('[data-slot="card"]') ?? document.body;
    await screen.findByText('Sunset');
    const sunset = card('Sunset');
    expect(within(sunset).getByText('In Explore')).toBeInTheDocument();
    expect(within(sunset).getByText('Public link')).toBeInTheDocument();
    const garden = card('Garden');
    expect(within(garden).getByText('Not in Explore')).toBeInTheDocument();
    expect(within(garden).queryByText('Public link')).toBeNull();
  });

  it('filters by a sharing group and points out items still in review', async () => {
    render(<ProfileMediaView characters={[]} variant="privacy" />);
    await screen.findByText('Sunset');

    expect(screen.getByText(/1 item is waiting for review/)).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Public link 1' }));
    await waitFor(() => {
      const url = new URL(String(get.mock.calls.at(-1)?.[0]), 'https://vora.example');
      expect(url.searchParams.get('audience')).toBe('public_link');
    });

    fireEvent.click(screen.getByRole('button', { name: 'Show it' }));
    await waitFor(() => expect(screen.getByLabelText('Review')).toHaveValue('in_review'));
  });
});

describe('uploads not submitted yet', () => {
  const draft = media(4, 'Unsent', { audience: 'specific', audience_member_count: 0, under_review: true, submitted: false });
  const sharing = { explore: 0, unlisted: 0, public_link: 0, in_review: 2, not_submitted: 2 };

  beforeEach(() => {
    get.mockResolvedValue({ data: [draft, ...items], meta: { current_page: 1, last_page: 1, per_page: 24, total: 4, has_more: false, audience_counts: counts, sharing_counts: sharing } });
  });

  it('labels them apart from review and offers to show them', async () => {
    render(<ProfileMediaView characters={[]} />);

    const notice = await screen.findByText(/2 uploads haven\u2019t been submitted/);
    expect(notice).toHaveTextContent('Only you can see them until you submit them from Upload or change who can see them.');
    const unsent = screen.getByText('Unsent').closest('[data-slot="card"]') as HTMLElement;
    expect(within(unsent).getByText('Not submitted')).toBeInTheDocument();
    expect(within(unsent).queryByText('In review')).toBeNull();
    expect(screen.getByText('In review')).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Show them' }));
    await waitFor(() => expect(new URL(String(get.mock.calls.at(-1)?.[0]), 'https://vora.example').searchParams.get('submitted')).toBe('not_submitted'));
    expect(screen.getByLabelText('Submitted')).toHaveValue('not_submitted');
  });

  it('deletes all of them after a confirmation, a server page at a time', async () => {
    destroy.mockResolvedValueOnce({ success: true, deleted_count: 500, remaining: 3 }).mockResolvedValueOnce({ success: true, deleted_count: 3, remaining: 0 });
    render(<ProfileMediaView characters={[]} />);
    await screen.findByText('Unsent');
    const calls = get.mock.calls.length;

    fireEvent.click(screen.getByRole('button', { name: 'Delete all not submitted' }));
    const dialog = await screen.findByRole('alertdialog', { name: 'Delete 2 uploads you haven\u2019t submitted?' });
    expect(destroy).not.toHaveBeenCalled();
    fireEvent.click(within(dialog).getByRole('button', { name: 'Delete 2 uploads' }));

    await waitFor(() => expect(destroy).toHaveBeenCalledTimes(2));
    expect(destroy).toHaveBeenCalledWith('/api/uploads/unsubmitted', undefined);
    await waitFor(() => expect(get.mock.calls.length).toBeGreaterThan(calls));
  });

  it('opens the bell link filtered to unsubmitted uploads from the first request without profiles', async () => {
    mockModules.galleries = false;
    const previous = window.location.href;
    window.history.replaceState(null, '', '/me/media?submitted=not_submitted');
    try {
      render(<ProfileMediaView characters={[]} variant="uploads" />);
      await screen.findByText('Unsent');
      expect(screen.getByLabelText('Submitted')).toHaveValue('not_submitted');
      expect(get.mock.calls[0]?.[0]).toContain('submitted=not_submitted');
      expect(screen.queryByRole('button', { name: 'Show them' })).toBeNull();
    } finally {
      window.history.replaceState(null, '', previous);
    }
  });

  it('lists and deletes without privacy edits when the instance has no profiles', async () => {
    mockModules.galleries = false;
    render(<ProfileMediaView characters={[]} variant="uploads" />);

    expect(await screen.findByText(/Only you can see them until you submit them from Upload\./)).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Edit selected' })).toBeNull();
    expect(screen.queryByRole('checkbox')).toBeNull();
    expect(screen.getByRole('button', { name: 'Delete all not submitted' })).toBeInTheDocument();
    expect(screen.queryByRole('heading', { name: 'Profile media' })).toBeNull();
  });
});
