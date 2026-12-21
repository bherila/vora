import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { toast } from 'sonner';

import { fetchWrapper } from '@/fetchWrapper';

import { AdminPostsPage } from './posts';

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: { get: jest.fn(), post: jest.fn() },
}));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() }, Toaster: () => null }));

function lastListRequest(): string {
  return String(jest.mocked(fetchWrapper.get).mock.calls.at(-1)?.[0]);
}

beforeEach(() => {
  window.history.replaceState(null, '', '/admin/posts');
  jest.mocked(fetchWrapper.get).mockReset().mockResolvedValue({ success: true, data: [], meta: { has_more: false } });
});

it('opens the tab and filter a link names, and records the ones chosen', async () => {
  window.history.replaceState(null, '', '/admin/posts?tab=comments&status=approved');
  render(<AdminPostsPage />);

  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/post-comments?page=1&status=approved'));
  expect(screen.getByRole('button', { name: 'Comments' })).toHaveAttribute('aria-pressed', 'true');
  expect(screen.getByRole('button', { name: 'Approved' })).toHaveAttribute('aria-pressed', 'true');

  fireEvent.click(screen.getByRole('button', { name: 'Rejected' }));
  expect(window.location.search).toBe('?tab=comments&status=rejected');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/post-comments?page=1&status=rejected'));

  fireEvent.click(screen.getByRole('button', { name: 'Posts' }));
  expect(window.location.search).toBe('?status=rejected');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/posts?page=1&status=rejected'));

  fireEvent.click(screen.getByRole('button', { name: 'Pending' }));
  expect(window.location.search).toBe('');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/posts?page=1&status=pending'));
});

it('falls back to pending posts for unknown values', async () => {
  window.history.replaceState(null, '', '/admin/posts?tab=bogus&status=bogus');
  render(<AdminPostsPage />);

  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/posts?page=1&status=pending'));
});

const post = {
  id: 7, ulid: '01POST', body: 'A post to review', audience: 'followers', discoverable: true,
  author: { id: 3, display_name: 'Riley' }, as_character: null, attachments: [], context_interest: null,
  reaction_count: 0, viewer_reacted: false, comment_count: 0, created_at: null,
  moderation_status: 'pending', moderation_notes: null,
};

describe('reviewing', () => {
  beforeEach(() => {
    jest.mocked(toast.success).mockClear();
    jest.mocked(toast.error).mockClear();
    jest.mocked(fetchWrapper.post).mockReset().mockResolvedValue({ success: true });
  });

  it('shows a loading indicator, then the empty state only once the queue has loaded', async () => {
    let finish: (value: unknown) => void = () => {};
    jest.mocked(fetchWrapper.get).mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
    render(<AdminPostsPage />);

    expect(screen.getByRole('status')).toHaveTextContent('Loading…');
    expect(screen.queryByText('No posts to review.')).not.toBeInTheDocument();
    await act(async () => { finish({ success: true, data: [], meta: { has_more: false } }); });
    expect(screen.getByText('No posts to review.')).toBeInTheDocument();
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
  });

  it('asks before rejecting, sends the reason as the note, and drops the post from the pending list', async () => {
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce({ success: true, data: [post], meta: { has_more: false } })
      .mockResolvedValueOnce({ success: true, data: [], meta: { has_more: false } });
    render(<AdminPostsPage />);
    await screen.findByText('A post to review');
    expect(screen.getByText('Pending', { selector: '[data-slot="badge"]' })).toBeInTheDocument();

    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    const dialog = screen.getByRole('alertdialog', { name: 'Reject this post?' });
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    fireEvent.change(within(dialog).getByLabelText('Reason for rejection (optional)'), { target: { value: ' Spam ' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'Confirm rejection' }));

    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/posts/7/moderate', { action: 'reject', notes: 'Spam' }));
    await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Post rejected.'));
    await waitFor(() => expect(screen.queryByText('A post to review')).not.toBeInTheDocument());
    expect(screen.getByText('No posts to review.')).toBeInTheDocument();
  });

  it('cancelling the rejection sends nothing', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ success: true, data: [post], meta: { has_more: false } });
    render(<AdminPostsPage />);
    await screen.findByText('A post to review');

    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    expect(fetchWrapper.post).not.toHaveBeenCalled();
  });

  it('approves a comment with its note, and says so when moderation fails', async () => {
    window.history.replaceState(null, '', '/admin/posts?tab=comments');
    const comment = { id: 9, ulid: '01COMMENT', parent_id: null, body: 'A comment to review', author: { id: 4, display_name: 'Sam' }, created_at: null, deleted: false, post: null, moderation_status: 'pending', moderation_notes: null };
    jest.mocked(fetchWrapper.get).mockResolvedValue({ success: true, data: [comment], meta: { has_more: false } });
    jest.mocked(fetchWrapper.post).mockRejectedValueOnce('The comment changed.');
    render(<AdminPostsPage />);
    await screen.findByText('A comment to review');

    fireEvent.click(screen.getByRole('button', { name: 'Add a note' }));
    fireEvent.change(screen.getByLabelText('Note for the review record (optional)'), { target: { value: 'Context checked' } });
    fireEvent.click(screen.getByRole('button', { name: 'Approve' }));

    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/post-comments/9/moderate', { action: 'approve', notes: 'Context checked' }));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('The comment changed.'));
    expect(toast.success).not.toHaveBeenCalled();
    expect(screen.getByText('A comment to review')).toBeInTheDocument();
  });
});
