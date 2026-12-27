import { fireEvent, render, screen, waitFor } from '@testing-library/react';

import { chatApi } from '@/chat/api';
import { readInitialData } from '@/initialData';
import { GalleryRestriction } from '@/media/GalleryRestriction';

jest.mock('@/initialData', () => ({ readInitialData: jest.fn() }));
jest.mock('@/chat/api', () => ({
  ATTACHMENT_BODY: 'Private attachment',
  ChatApiError: class ChatApiError extends Error {
    constructor(message: string, public readonly status: number) { super(message); }
  },
  chatApi: { conversations: jest.fn(), send: jest.fn() },
}));

const item = { ulid: '01HIDDEN000000000000000000', type: 'photo' as const, character_id: null, title: 'After the vows', gallery_hidden: true, review_requested: false };

beforeEach(() => {
  jest.clearAllMocks();
  jest.mocked(readInitialData).mockReturnValue({ instance: { modules: { chat: true } } });
  jest.mocked(chatApi.conversations).mockResolvedValue({ success: true, data: [
    { id: 'a', may_send: true, other_user: { id: 'u1', display_name: 'Jules Park', avatar_url: null }, latest_message: null, unread_count: 0, last_activity_at: '2026-12-19T12:00:00.000Z' },
    { id: 'b', may_send: false, other_user: { id: 'u2', display_name: 'Dara Moon', avatar_url: null }, latest_message: null, unread_count: 0, last_activity_at: '2026-12-19T12:00:00.000Z' },
  ], next_cursor: null });
});

it('sends a hidden upload to a chosen eligible conversation after a named confirmation', async () => {
  jest.spyOn(globalThis.crypto, 'randomUUID').mockReturnValue('bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb');
  jest.mocked(chatApi.send).mockRejectedValueOnce(new Error('lost response')).mockResolvedValueOnce({ success: true, data: {} as never });
  render(<GalleryRestriction item={item} />);
  fireEvent.click(screen.getByRole('button', { name: 'Share privately' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Jules Park' }));
  expect(screen.queryByRole('button', { name: 'Dara Moon' })).toBeNull();
  expect(screen.getByText('Send “After the vows” privately?')).toBeInTheDocument();
  expect(chatApi.send).not.toHaveBeenCalled();

  fireEvent.click(screen.getByRole('button', { name: 'Send to Jules Park' }));
  fireEvent.click(await screen.findByRole('button', { name: 'Retry sending to Jules Park' }));
  expect(await screen.findByText(/Sent to Jules Park\. The gallery audience is unchanged\./)).toBeInTheDocument();
  expect(screen.getByRole('link', { name: 'Open conversation' })).toHaveAttribute('href', '/messages/a');
  expect(chatApi.send).toHaveBeenCalledTimes(2);
  expect(jest.mocked(chatApi.send).mock.calls[0]).toEqual(['a', 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb', 'Private attachment', item.ulid]);
  expect(jest.mocked(chatApi.send).mock.calls[1]).toEqual(jest.mocked(chatApi.send).mock.calls[0]);
});

it('cancels without sending and says when nobody can receive it', async () => {
  jest.mocked(chatApi.conversations).mockResolvedValueOnce({ success: true, data: [], next_cursor: null });
  render(<GalleryRestriction item={item} />);
  fireEvent.click(screen.getByRole('button', { name: 'Share privately' }));
  expect(await screen.findByText('You have no conversations you can send to yet.')).toBeInTheDocument();
  fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
  await waitFor(() => expect(screen.getByRole('button', { name: 'Share privately' })).toBeEnabled());
  expect(chatApi.send).not.toHaveBeenCalled();
});

it('offers private sharing only for account photos and videos with Messaging on', () => {
  const { rerender } = render(<GalleryRestriction item={{ ...item, character_id: 7 }} />);
  expect(screen.queryByRole('button', { name: 'Share privately' })).toBeNull();
  expect(screen.queryByText(/share it in a private chat/)).toBeNull();
  rerender(<GalleryRestriction item={{ ...item, type: 'text' as never }} />);
  expect(screen.queryByRole('button', { name: 'Share privately' })).toBeNull();
  jest.mocked(readInitialData).mockReturnValue({ instance: { modules: { chat: false } } });
  rerender(<GalleryRestriction item={{ ...item }} />);
  expect(screen.queryByRole('button', { name: 'Share privately' })).toBeNull();
  expect(screen.getByText('Hidden by admin')).toBeInTheDocument();
});
