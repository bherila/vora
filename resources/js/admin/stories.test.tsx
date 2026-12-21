import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { toast } from 'sonner';

import { fetchWrapper } from '@/fetchWrapper';

import { AdminStoriesPage } from './stories';

jest.mock('@/fetchWrapper', () => ({
  fetchWrapper: { get: jest.fn(), post: jest.fn() },
}));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() }, Toaster: () => null }));

function lastListRequest(): string {
  return String(jest.mocked(fetchWrapper.get).mock.calls.at(-1)?.[0]);
}

beforeEach(() => {
  window.history.replaceState(null, '', '/admin/stories');
  jest.mocked(fetchWrapper.get).mockReset().mockResolvedValue({ data: [], meta: { has_more: false } });
});

it('opens the filter a link names, and records the one chosen', async () => {
  window.history.replaceState(null, '', '/admin/stories?status=rejected&from=queue');
  render(<AdminStoriesPage />);

  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/stories?page=1&status=rejected'));
  expect(screen.getByRole('button', { name: 'Rejected' })).toHaveAttribute('aria-pressed', 'true');

  fireEvent.click(screen.getByRole('button', { name: 'Approved' }));
  expect(window.location.search).toBe('?status=approved&from=queue');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/stories?page=1&status=approved'));

  fireEvent.click(screen.getByRole('button', { name: 'Pending' }));
  expect(window.location.search).toBe('?from=queue');
  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/stories?page=1&status=pending'));
});

it('falls back to pending stories for an unknown filter', async () => {
  window.history.replaceState(null, '', '/admin/stories?status=bogus');
  render(<AdminStoriesPage />);

  await waitFor(() => expect(lastListRequest()).toBe('/api/admin/stories?page=1&status=pending'));
});

const story = {
  id: 5, ulid: '01STORY', title: 'The lantern', type: 'long_form', status: 'published', audience: 'followers', discoverable: true,
  owner: { id: 2, display_name: 'Alice' }, moderation_status: 'pending', moderation_notes: null, node_count: null,
};

describe('reviewing', () => {
  beforeEach(() => {
    jest.mocked(toast.success).mockClear();
    jest.mocked(toast.error).mockClear();
    jest.mocked(fetchWrapper.post).mockReset().mockResolvedValue({ success: true });
  });

  it('shows a loading indicator, not "no stories", until the list arrives', async () => {
    let finish: (value: unknown) => void = () => {};
    jest.mocked(fetchWrapper.get).mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
    render(<AdminStoriesPage />);

    expect(screen.getByRole('status')).toHaveTextContent('Loading…');
    expect(screen.queryByText('No stories to review.')).not.toBeInTheDocument();
    await act(async () => { finish({ data: [], meta: { has_more: false } }); });
    expect(screen.getByText('No stories to review.')).toBeInTheDocument();
  });

  it('names the empty list after the filter', async () => {
    window.history.replaceState(null, '', '/admin/stories?status=rejected');
    render(<AdminStoriesPage />);
    expect(await screen.findByText('No rejected stories.')).toBeInTheDocument();
  });

  it('shows plain words for the story and review status', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [story], meta: { has_more: false } });
    render(<AdminStoriesPage />);
    const row = (await screen.findByRole('link', { name: 'The lantern' })).closest('tr') as HTMLElement;
    expect(within(row).getByText('Published')).toBeInTheDocument();
    expect(within(row).getByText('Pending')).toBeInTheDocument();
  });

  it('asks for the rejection reason in a dialog, sends it, confirms with a toast and drops the story', async () => {
    jest.mocked(fetchWrapper.get)
      .mockResolvedValueOnce({ data: [story], meta: { has_more: false } })
      .mockResolvedValueOnce({ data: [], meta: { has_more: false } });
    const prompt = jest.spyOn(window, 'prompt');
    render(<AdminStoriesPage />);
    await screen.findByText('The lantern');

    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    const dialog = screen.getByRole('alertdialog', { name: 'Reject this story?' });
    fireEvent.change(within(dialog).getByLabelText('Reason for rejection (optional)'), { target: { value: 'Private story review note' } });
    fireEvent.click(within(dialog).getByRole('button', { name: 'Confirm rejection' }));

    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/stories/5/moderate', { action: 'reject', notes: 'Private story review note' }));
    await waitFor(() => expect(toast.success).toHaveBeenCalledWith('Story rejected.'));
    await waitFor(() => expect(screen.queryByText('The lantern')).not.toBeInTheDocument());
    expect(screen.getByText('No stories to review.')).toBeInTheDocument();
    expect(prompt).not.toHaveBeenCalled();
    prompt.mockRestore();
  });

  it('cancelling the rejection sends nothing', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [story], meta: { has_more: false } });
    render(<AdminStoriesPage />);
    await screen.findByText('The lantern');

    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    fireEvent.click(within(screen.getByRole('alertdialog')).getByRole('button', { name: 'Cancel' }));
    await waitFor(() => expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument());
    expect(fetchWrapper.post).not.toHaveBeenCalled();
  });

  it('approves, and reports a failure in a toast', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [story], meta: { has_more: false } });
    jest.mocked(fetchWrapper.post).mockRejectedValueOnce('Story changed.');
    render(<AdminStoriesPage />);
    await screen.findByText('The lantern');

    fireEvent.click(screen.getByRole('button', { name: 'Approve' }));
    await waitFor(() => expect(fetchWrapper.post).toHaveBeenCalledWith('/api/admin/stories/5/moderate', { action: 'approve', notes: null }));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Story changed.'));
    expect(screen.getByText('The lantern')).toBeInTheDocument();
  });

  it('does not offer to approve an approved story again', async () => {
    jest.mocked(fetchWrapper.get).mockResolvedValue({ data: [{ ...story, moderation_status: 'approved' }], meta: { has_more: false } });
    render(<AdminStoriesPage />);
    await screen.findByText('The lantern');
    expect(screen.getByRole('button', { name: 'Approve' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Reject' })).toBeEnabled();
  });
});
