import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { communityApi } from '@/community/api';
import { PostCard, relativeTime } from '@/community/PostCard';
import type { CommunityPost } from '@/community/types';

jest.mock('@/components/report-button', () => ({
  ReportButton: () => <button type="button">Report post</button>,
}));
let mockFavoritesEnabled = true;
jest.mock('@/instance', () => ({ moduleEnabled: (module: string) => module !== 'favorites' || mockFavoritesEnabled }));
jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { post: jest.fn(() => Promise.resolve({ success: true })), delete: jest.fn() } }));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() } }));
let mockRestrictions: Array<{ capability: string; label: string; reason: string | null; expires_at: string | null }> = [];
jest.mock('@/initialData', () => ({ readInitialData: () => ({ restrictions: mockRestrictions }) }));
jest.mock('@/community/api', () => ({
  communityApi: {
    comments: jest.fn(() => Promise.resolve({ changed: true, etag: '"post-card"', data: [] })),
    comment: jest.fn(),
    deleteComment: jest.fn(),
    react: jest.fn(),
    unreact: jest.fn(),
    postAttachments: jest.fn(),
  },
}));

const post: CommunityPost = {
  id: 12,
  ulid: '01POST',
  body: 'A visible post',
  audience: 'everyone',
  discoverable: true,
  author: null,
  as_character: { id: 9, display_name: 'Vex', ulid: '01PERSONA' },
  attachments: [
    { type: 'media', id: 21, ulid: '01MEDIA', label: 'Portrait' },
    { type: 'story', id: 22, ulid: '01STORY', label: 'A tale' },
  ],
  context_interest: null,
  reaction_count: 2,
  viewer_reacted: false,
  comment_count: 3,
  created_at: null,
  can_report: true,
};

describe('PostCard', () => {
  beforeEach(() => {
    mockRestrictions = [];
    mockFavoritesEnabled = true;
  });

  it('suppresses every mutation affordance in a profile preview', () => {
    render(<PostCard post={post} readOnly />);

    expect(screen.queryByRole('link', { name: 'View post' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Vex' })).toBeNull();
    expect(screen.queryByRole('link', { name: 'Media: Portrait' })).toBeNull();
    expect(screen.queryByRole('link', { name: /A tale/ })).toBeNull();
    expect(screen.getByText('Vex')).toBeInTheDocument();
    expect(screen.getByText('Media: Portrait')).toBeInTheDocument();
    expect(screen.getByText('A tale')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Report post' })).toBeNull();
    expect(screen.queryByRole('button', { name: /Like/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /Comments/ })).toBeNull();
    expect(screen.queryByRole('button', { name: /Favorite/ })).toBeNull();
  });

  it('keeps comments readable while replacing creation controls for a restricted user', async () => {
    mockRestrictions = [{
      capability: 'comment.create',
      label: 'Commenting',
      reason: 'Repeated abuse',
      expires_at: null,
    }];

    render(<PostCard post={{ ...post, comment_count: 0 }} expanded />);

    await waitFor(() => expect(screen.queryByText('Loading comments...')).not.toBeInTheDocument());
    expect(screen.queryByText('No comments yet.')).not.toBeInTheDocument();
    expect(screen.queryByPlaceholderText(/^(Be the first to comment|Add a comment)…$/)).not.toBeInTheDocument();
    expect(screen.getByText(/Commenting restricted/)).toBeInTheDocument();
    expect(screen.getByText(/Repeated abuse/)).toBeInTheDocument();
  });

  it('shows media previews inline and stories as cards that open them', () => {
    render(<PostCard post={{
      ...post,
      attachments: [
        { type: 'media', id: 21, ulid: '01MEDIA', media_type: 'photo', label: 'Portrait', thumbnail_url: '/api/media/by-ulid/01MEDIA/asset/thumbnail' },
        { type: 'media', id: 23, ulid: '01VIDEO', media_type: 'video', label: 'Ridge', thumbnail_url: '/api/media/by-ulid/01VIDEO/asset/thumbnail' },
        { type: 'story', id: 22, ulid: '01STORY', label: 'A tale' },
      ],
    }} />);

    expect(screen.getByRole('img', { name: 'Portrait' })).toHaveAttribute('src', '/api/media/by-ulid/01MEDIA/asset/thumbnail');
    expect(screen.getByRole('link', { name: 'Open photo: Portrait' })).toHaveAttribute('href', '/m/01MEDIA');
    expect(screen.getByRole('link', { name: 'Open video: Ridge' })).toHaveAttribute('href', '/m/01VIDEO');
    expect(screen.queryByText('Media: Portrait')).toBeNull();
    expect(screen.getByRole('link', { name: /Story\s*A tale/ })).toHaveAttribute('href', '/s/01STORY');
  });

  it('shows a photo preview without its solid border', () => {
    render(<PostCard post={{
      ...post,
      attachments: [
        { type: 'media', id: 21, ulid: '01MEDIA', media_type: 'photo', label: 'Portrait', thumbnail_url: '/api/media/by-ulid/01MEDIA/asset/thumbnail', display_crop: { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 } },
      ],
    }} />);

    const tile = screen.getByTestId('cropped-image');
    expect(tile).toContainElement(screen.getByRole('img', { name: 'Portrait' }));
    expect(screen.getByRole('link', { name: 'Open photo: Portrait' })).toContainElement(tile);
  });

  it('shows the author avatar without its solid border', () => {
    const crop = { x: 0, y: 0.1, width: 1, height: 0.8, aspect_ratio: 2 };
    const { rerender } = render(<PostCard post={{ ...post, as_character: null, author: { id: 3, display_name: 'Sam', avatar_url: '/sam.jpg', avatar_crop: crop } }} />);
    expect(screen.getByTestId('cropped-image')).toContainElement(screen.getByRole('img', { name: 'Sam' }));

    // A persona's avatar is its picture's own payload; whole without a border.
    const avatar = { thumbnail_url: '/vex.jpg', url: '/vex-full.jpg', display_crop: null } as unknown as NonNullable<NonNullable<CommunityPost['as_character']>['avatar']>;
    rerender(<PostCard post={{ ...post, as_character: { ...post.as_character!, avatar } }} />);
    expect(screen.queryByTestId('cropped-image')).toBeNull();
    expect(screen.getByRole('img', { name: 'Vex' })).toHaveAttribute('src', '/vex.jpg');
  });

  it('falls back to a labelled chip for media without a preview yet', () => {
    render(<PostCard post={post} />);

    expect(screen.getByRole('link', { name: 'Media: Portrait' })).toHaveAttribute('href', '/m/01MEDIA');
    expect(screen.queryByRole('img', { name: 'Portrait' })).toBeNull();
  });

  it('offers Favorite only when the server reports favorited state and Favorites is on', () => {
    const { rerender } = render(<PostCard post={post} />);
    expect(screen.queryByRole('button', { name: /Favorite/ })).toBeNull();

    rerender(<PostCard post={{ ...post, favorited: true }} />);
    expect(screen.getByRole('button', { name: 'Favorited' })).toHaveAttribute('aria-pressed', 'true');

    mockFavoritesEnabled = false;
    rerender(<PostCard post={{ ...post, id: 13, favorited: false }} />);
    expect(screen.queryByRole('button', { name: /Favorite/ })).toBeNull();
  });

  it('puts the interest and a linked age in the byline', () => {
    render(<PostCard post={{ ...post, created_at: new Date(Date.now() - 3 * 3_600_000).toISOString(), context_interest: { name: 'Hiking', slug: 'hiking' } }} />);

    expect(screen.getByRole('link', { name: '3h' })).toHaveAttribute('href', '/p/01POST');
    expect(screen.getByRole('link', { name: 'Hiking' })).toHaveAttribute('href', '/interests/hiking');
    expect(screen.getByText('Persona')).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Like (2)' })).toHaveAttribute('aria-pressed', 'false');
  });
});

describe('relativeTime', () => {
  const now = Date.parse('2026-10-25T12:00:00Z');

  it('compacts recent ages and dates older posts', () => {
    expect(relativeTime(null, now)).toBe('');
    expect(relativeTime('2026-10-25T11:59:40Z', now)).toBe('now');
    expect(relativeTime('2026-10-25T11:15:00Z', now)).toBe('45m');
    expect(relativeTime('2026-10-25T07:00:00Z', now)).toBe('5h');
    expect(relativeTime('2026-10-22T12:00:00Z', now)).toBe('3d');
    expect(relativeTime('2026-09-01T12:00:00Z', now)).not.toMatch(/^\d+[mhd]$/);
  });

  describe('media tiles', () => {
    const many = (count: number): CommunityPost => ({
      ...post,
      attachments: Array.from({ length: count }, (_, index) => ({
        type: 'media' as const, id: 100 + index, ulid: `01MEDIA${index}`, label: `Photo ${index + 1}`, media_type: 'photo' as const, thumbnail_url: `/thumb/${index}`,
      })),
    });

    it('shows four tiles in the feed and sums up the rest on the last', () => {
      render(<PostCard post={many(7)} />);

      expect(screen.getAllByRole('link', { name: /^Open photo:/ })).toHaveLength(3);
      const more = screen.getByRole('link', { name: 'Show all 7 items' });
      expect(more).toHaveAttribute('href', '/p/01POST');
      expect(more).toHaveTextContent('+4');
    });

    it('shows exactly four items without a summary tile', () => {
      render(<PostCard post={many(4)} />);

      expect(screen.getAllByRole('link', { name: /^Open photo:/ })).toHaveLength(4);
      expect(screen.queryByRole('link', { name: /^Show all/ })).toBeNull();
    });

    it('shows every item on the post page', () => {
      render(<PostCard post={many(7)} expanded />);

      expect(screen.getAllByRole('link', { name: /^Open photo:/ })).toHaveLength(7);
      expect(screen.queryByRole('link', { name: /^Show all/ })).toBeNull();
    });

    it('counts the items a large update holds past its first page', () => {
      render(<PostCard post={{ ...many(48), attachment_count: 120 }} />);

      const more = screen.getByRole('link', { name: 'Show all 120 items' });
      expect(more).toHaveTextContent('+117');
      expect(screen.queryByRole('button', { name: /Show more/ })).toBeNull();
    });

    it('reads the rest of a large update a page at a time on the post page', async () => {
      const page = (from: number, count: number) => Array.from({ length: count }, (_, index) => ({
        type: 'media' as const, id: 100 + from + index, ulid: `01MEDIA${from + index}`, label: `Photo ${from + index + 1}`, media_type: 'photo' as const, thumbnail_url: `/thumb/${from + index}`,
      }));
      const postAttachments = communityApi.postAttachments as jest.Mock;
      postAttachments
        .mockResolvedValueOnce({ data: page(2, 2), meta: { current_page: 2, last_page: 3, per_page: 2, total: 5 } })
        .mockResolvedValueOnce({ data: page(4, 1), meta: { current_page: 3, last_page: 3, per_page: 2, total: 5 } });

      render(<PostCard post={{ ...many(2), attachment_count: 5 }} expanded />);
      expect(screen.getAllByRole('link', { name: /^Open photo:/ })).toHaveLength(2);

      fireEvent.click(screen.getByRole('button', { name: 'Show more (3 more)' }));
      await waitFor(() => expect(screen.getAllByRole('link', { name: /^Open photo:/ })).toHaveLength(4));
      expect(postAttachments).toHaveBeenLastCalledWith('01POST', 2);

      fireEvent.click(screen.getByRole('button', { name: 'Show more (1 more)' }));
      await waitFor(() => expect(screen.getAllByRole('link', { name: /^Open photo:/ })).toHaveLength(5));
      expect(postAttachments).toHaveBeenLastCalledWith('01POST', 3);
      expect(screen.queryByRole('button', { name: /Show more/ })).toBeNull();
    });
  });

  const privacyLabel = (): HTMLElement | null => document.querySelector<HTMLElement>('[data-test="privacy-label"]');

  it('tells the author inline who can see their own post', () => {
    const { rerender } = render(<PostCard post={{ ...post, created_at: new Date().toISOString(), owner_privacy: { audience: 'specific', discoverable: false, only_me: true } }} />);

    const label = privacyLabel();
    expect(label).toHaveTextContent('Only me');
    expect(label).toHaveAttribute('title', 'Only you can see this.');

    rerender(<PostCard post={{ ...post, owner_privacy: { audience: 'everyone', discoverable: true, only_me: false } }} />);
    expect(privacyLabel()).toHaveTextContent('Everyone');
    expect(privacyLabel()).toHaveAttribute('title', 'Anyone signed in can see this. Also shown in Explore.');
  });

  it('shows no audience on someone else\'s post', () => {
    render(<PostCard post={post} />);

    expect(privacyLabel()).toBeNull();
  });
});

