import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { ReviewPanel } from '@/events/ReviewPanel';
import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { post: jest.fn() } }));
jest.mock('@/admin/HeifOriginalReview', () => ({
  HeifOriginalReview: ({ item, onVerified }: { item: { download_url: string | null; size_bytes: number | null }; onVerified: () => void }) => <button type="button" data-url={item.download_url} data-size={item.size_bytes} onClick={onVerified}>Check original</button>,
}));

function pending(review: Partial<NonNullable<EventMediaItem['review']>> = {}): EventMediaItem & { review: NonNullable<EventMediaItem['review']> } {
  return {
    id: 41, ulid: 'pending', type: 'photo', mime_type: 'image/jpeg', url: '/preview', title: 'Toast',
    review: { pending: true, review_url: '/api/admin/media/41/moderate', rejects_copies: true, review_version: 'v1', requires_original_check: false, original_url: null, original_size_bytes: 8, original_filename: 'toast.jpg', ...review },
  } as EventMediaItem & { review: NonNullable<EventMediaItem['review']> };
}

describe('ReviewPanel', () => {
  beforeEach(() => jest.resetAllMocks());

  it('approves, or rejects with a note, through the admin moderation endpoint', async () => {
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true });
    const onModerated = jest.fn();
    render(<ReviewPanel item={pending()} onModerated={onModerated} />);
    fireEvent.click(screen.getByRole('button', { name: 'Approve' }));
    await waitFor(() => expect(onModerated).toHaveBeenCalledWith('approve'));
    expect(fetchWrapper.post).toHaveBeenLastCalledWith('/api/admin/media/41/moderate', { action: 'approve', notes: null, review_version: 'v1' });

    fireEvent.click(screen.getByRole('button', { name: 'Add a note' }));
    fireEvent.change(screen.getByLabelText(/Note for the review record/), { target: { value: '  Blurry  ' } });
    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    expect(screen.getByRole('alertdialog')).toHaveTextContent('same verified original');
    fireEvent.click(screen.getByRole('button', { name: 'Confirm rejection' }));
    await waitFor(() => expect(onModerated).toHaveBeenLastCalledWith('reject'));
    expect(fetchWrapper.post).toHaveBeenLastCalledWith('/api/admin/media/41/moderate', { action: 'reject', notes: 'Blurry', review_version: 'v1' });
  });

  it('sends an Event host’s decision to the event, and says that only this upload is rejected', async () => {
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true });
    const onModerated = jest.fn();
    render(<ReviewPanel item={pending({ review_url: '/api/events/media/pending/review', rejects_copies: false })} onModerated={onModerated} />);
    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    expect(screen.getByRole('alertdialog')).not.toHaveTextContent('same verified original');
    fireEvent.click(screen.getByRole('button', { name: 'Confirm rejection' }));
    await waitFor(() => expect(onModerated).toHaveBeenCalledWith('reject'));
    expect(fetchWrapper.post).toHaveBeenCalledWith('/api/events/media/pending/review', { action: 'reject', notes: null, review_version: 'v1' });
  });

  it('cancels rejection without submitting or discarding the review note', () => {
    render(<ReviewPanel item={pending()} onModerated={jest.fn()} />);
    fireEvent.click(screen.getByRole('button', { name: 'Add a note' }));
    fireEvent.change(screen.getByLabelText(/Note for the review record/), { target: { value: 'Check crop' } });
    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    expect(screen.getByLabelText(/Reason for rejection/)).toHaveValue('Check crop');
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(fetchWrapper.post).not.toHaveBeenCalled();
    expect(screen.getByLabelText(/Note for the review record/)).toHaveValue('Check crop');
  });

  it('shows the display copy attendees will see, unless the HEIC check already shows it', () => {
    const { unmount } = render(<ReviewPanel item={pending({ display_url: '/display' })} onModerated={jest.fn()} />);
    expect(screen.getByRole('img', { name: 'Display copy of toast.jpg' })).toHaveAttribute('src', '/display');
    unmount();
    render(<ReviewPanel item={pending({ display_url: '/display', requires_original_check: true, original_url: '/original' })} onModerated={jest.fn()} />);
    expect(screen.queryByRole('img', { name: 'Display copy of toast.jpg' })).toBeNull();
  });

  it('keeps Approve disabled while a video is being prepared for review, and still allows Reject', async () => {
    jest.mocked(fetchWrapper.post).mockResolvedValue({ success: true });
    const onModerated = jest.fn();
    render(<ReviewPanel item={pending({ preparing: true })} onModerated={onModerated} />);
    expect(screen.getByText(/Preparing this video for review/)).toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Approve' })).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: 'Reject' }));
    expect(screen.getByRole('alertdialog')).toHaveTextContent('same verified original');
    fireEvent.click(screen.getByRole('button', { name: 'Confirm rejection' }));
    await waitFor(() => expect(onModerated).toHaveBeenCalledWith('reject'));
  });

  it('keeps Approve disabled until a HEIC original has been checked, and reports failures', async () => {
    jest.mocked(fetchWrapper.post).mockRejectedValue('Media could not be copied into reviewed storage.');
    const onModerated = jest.fn();
    render(<ReviewPanel item={pending({ requires_original_check: true, original_url: 'https://storage.example.test/original', original_size_bytes: 1234 })} onModerated={onModerated} />);
    expect(screen.getByRole('button', { name: 'Approve' })).toBeDisabled();
    expect(screen.getByRole('button', { name: 'Check original' })).toHaveAttribute('data-size', '1234');
    fireEvent.click(screen.getByRole('button', { name: 'Check original' }));
    expect(screen.getByRole('button', { name: 'Approve' })).toBeEnabled();
    fireEvent.click(screen.getByRole('button', { name: 'Approve' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('could not be copied');
    expect(onModerated).not.toHaveBeenCalled();
  });
});
