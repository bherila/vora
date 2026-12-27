import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';

import { chatApi } from '@/chat/api';
import { ChatPage, watchedIds } from '@/chat/ChatPage';
import { uploadAttachment } from '@/chat/Photos';
import type { ChatConversation, ChatMessage } from '@/chat/types';

jest.mock('@/chat/Photos', () => ({
  ...jest.requireActual<typeof import('@/chat/Photos')>('@/chat/Photos'),
  uploadAttachment: jest.fn(),
}));

jest.mock('@/chat/api', () => ({
  ATTACHMENT_BODY: 'Private attachment',
  ChatApiError: class ChatApiError extends Error {
    constructor(message: string, public readonly status: number) { super(message); }
  },
  chatApi: {
    sync: jest.fn(),
    conversations: jest.fn(),
    conversation: jest.fn(),
    messages: jest.fn(),
    photoLinks: jest.fn(),
    photos: jest.fn(),
    send: jest.fn(),
    keep: jest.fn(),
    markRead: jest.fn(),
  },
}));

jest.mock('@/lib/useAdaptivePolling', () => ({
  ACTIVE_THREAD_POLL_MS: 12_000,
  INBOX_POLL_MS: 45_000,
  useAdaptivePolling: jest.fn(() => ({ pollNow: jest.fn() })),
}));

const conversation: ChatConversation = {
  id: '01J00000000000000000000001',
  other_user: { id: '01OTHERACCOUNT0000000000000', display_name: 'Aria', avatar_url: null },
  latest_message: null,
  unread_count: 1,
  may_send: true,
  last_activity_at: '2026-07-31T12:00:00.000Z',
};

const incoming: ChatMessage = {
  id: '01MESSAGE00000000000000000',
  sender_id: conversation.other_user?.id ?? null,
  body: 'See you later',
  created_at: '2026-07-31T12:00:00.000Z',
  is_mine: false,
  client_message_id: null,
};

describe('ChatPage', () => {
  beforeEach(() => {
    jest.clearAllMocks();
    window.history.replaceState({}, '', '/messages');
    window.requestAnimationFrame = (callback: FrameRequestCallback): number => {
      callback(0);
      return 1;
    };
    Element.prototype.scrollIntoView = jest.fn();
    (chatApi.sync as jest.Mock).mockResolvedValue({ changed: true, etag: '"1"' });
    (chatApi.conversations as jest.Mock).mockResolvedValue({ success: true, data: [conversation], next_cursor: null });
    (chatApi.conversation as jest.Mock).mockResolvedValue({ success: true, data: conversation });
    (chatApi.messages as jest.Mock).mockResolvedValue({ success: true, data: [incoming], next_cursor: null });
    (chatApi.markRead as jest.Mock).mockResolvedValue({ success: true, data: { unread_count: 0, message: incoming } });
  });

  it('renders unread inbox state and opens a selected thread in reading order', async () => {
    (chatApi.messages as jest.Mock).mockResolvedValueOnce({ success: true, data: [{ ...incoming, body: '', needs_view: true }], next_cursor: null });
    render(<ChatPage />);

    const row = await screen.findByRole('button', { name: /Aria/ });
    expect(row).toHaveTextContent('Unread messages: 1');
    fireEvent.click(row);

    const open = await screen.findByText('Open private message');
    expect(chatApi.markRead).not.toHaveBeenCalled();
    fireEvent.click(open);
    expect(await screen.findByText('See you later')).toBeInTheDocument();
    expect(chatApi.messages).toHaveBeenCalledWith(conversation.id);
    await waitFor(() => expect(chatApi.markRead).toHaveBeenCalledWith(conversation.id, incoming.id));
  });

  it('opens a gallery attachment in place and closes it without starting another view', async () => {
    (chatApi.photoLinks as jest.Mock).mockResolvedValue({ data: { links: {}, can_save: false, video: false } });
    render(<ChatPage />);
    fireEvent.click(await screen.findByRole('button', { name: /Aria/ }));
    await screen.findByText('See you later');
    (chatApi.messages as jest.Mock).mockResolvedValueOnce({ data: [{ ...incoming, has_photo: true }], next_cursor: null });
    fireEvent.click(screen.getByRole('button', { name: 'Shared gallery' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Shared with you' }));
    const dialog = await screen.findByRole('dialog');
    expect(await within(dialog).findByAltText('Private photo')).toBeInTheDocument();
    fireEvent.keyDown(dialog, { key: 'Escape' });
    await waitFor(() => expect(screen.queryByRole('dialog')).not.toBeInTheDocument());
    expect(chatApi.markRead).not.toHaveBeenCalled();
  });

  async function attachFromDevice(): Promise<void> {
    fireEvent.click(await screen.findByRole('button', { name: /Aria/ }));
    await screen.findByText('See you later');
    fireEvent.click(screen.getByText('Share a photo or video'));
    fireEvent.change(screen.getByLabelText('From device'), { target: { files: [new File(['photo'], 'photo.jpg')] } });
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Send to Aria' }));
    });
    expect(uploadAttachment).toHaveBeenCalledTimes(1);
  }

  it('can cancel an existing upload without sending or starting another upload', async () => {
    jest.mocked(chatApi.photos).mockResolvedValueOnce({ data: [{ id: 'photo', title: 'Flowers', video: false }], more: false });
    render(<ChatPage />);
    fireEvent.click(await screen.findByRole('button', { name: /Aria/ }));
    await screen.findByText('See you later');
    fireEvent.click(screen.getByText('Share a photo or video'));
    fireEvent.click(screen.getByRole('button', { name: 'My uploads' }));
    fireEvent.click(await screen.findByRole('button', { name: 'Flowers' }));
    expect(screen.getByRole('button', { name: 'Send to Aria' })).toBeEnabled();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel' }));
    expect(screen.queryByRole('button', { name: 'Send to Aria' })).toBeNull();
    expect(uploadAttachment).not.toHaveBeenCalled();
    expect(chatApi.send).not.toHaveBeenCalled();
  });

  it('cancels a device upload in progress without sending a message', async () => {
    jest.mocked(uploadAttachment).mockImplementationOnce((_thread, _file, progress, signal) => {
      progress('Uploading 40%');
      return new Promise((_resolve, reject) => signal?.addEventListener('abort', () => reject(new DOMException('Aborted', 'AbortError'))));
    });
    render(<ChatPage />);
    await attachFromDevice();
    expect(screen.getByRole('status')).toHaveTextContent('Uploading 40%');
    await act(async () => {
      fireEvent.click(screen.getByRole('button', { name: 'Cancel upload' }));
    });
    expect(await screen.findByText('Upload canceled. No message sent.', { selector: '[aria-hidden]' })).toBeVisible();
    expect(screen.getByText('Upload canceled. No message sent.', { selector: '[aria-live]' })).toBeInTheDocument();
    expect(screen.queryByRole('alert')).toBeNull();
    expect(screen.queryByText('photo.jpg')).toBeNull();
    expect(jest.mocked(uploadAttachment).mock.calls[0]?.[3]?.aborted).toBe(true);
    expect(chatApi.send).not.toHaveBeenCalled();
  });

  it('offers no upload cancel once the message itself is being sent', async () => {
    jest.mocked(uploadAttachment).mockResolvedValueOnce('finished-upload');
    jest.mocked(chatApi.send).mockReturnValueOnce(new Promise(() => {}));
    render(<ChatPage />);
    await attachFromDevice();
    await waitFor(() => expect(chatApi.send).toHaveBeenCalledTimes(1));
    expect(screen.queryByRole('button', { name: 'Cancel upload' })).toBeNull();
  });

  it('keeps a failed selection for retry and hands off to message retry only after upload', async () => {
    jest.mocked(uploadAttachment).mockRejectedValueOnce(new Error('offline')).mockResolvedValueOnce('finished-upload');
    jest.mocked(chatApi.send).mockRejectedValueOnce(new Error('lost response'));
    render(<ChatPage />);
    await attachFromDevice();
    expect(screen.getByText('photo.jpg')).toBeInTheDocument();
    expect(chatApi.send).not.toHaveBeenCalled();
    fireEvent.click(screen.getByRole('button', { name: 'Retry sending to Aria' }));
    expect(await screen.findByRole('button', { name: 'Retry' })).toBeEnabled();
    expect(screen.queryByText('photo.jpg')).toBeNull();
    expect(uploadAttachment).toHaveBeenCalledTimes(2);
    expect(jest.mocked(uploadAttachment).mock.calls[1]?.[1]).toBe(jest.mocked(uploadAttachment).mock.calls[0]?.[1]);
    expect(chatApi.send).toHaveBeenCalledTimes(1);
  });

  it('names the invitation and explains who can see or keep a copy', async () => {
    jest.mocked(chatApi.conversations).mockResolvedValueOnce({
      success: true, data: [], requests: [{ id: 'request', display_name: 'Avery' }], next_cursor: null,
    });
    render(<ChatPage />);
    expect(await screen.findByRole('button', { name: 'Accept request from Avery' })).toBeEnabled();
    expect(screen.getByRole('button', { name: 'Decline request from Avery' })).toBeEnabled();
    fireEvent.click(screen.getByText('Saving, copies and privacy'));
    expect(screen.getByText(/Unsaving a viewed message restarts the 12 hours/)).toBeVisible();
    expect(screen.getByText(/moderators can review/)).toHaveTextContent(/attachment and nearby text.*original audience unchanged.*Screenshots and downloads.*private copy in Library/);
  });

  it('shows withdrawable messages as unopened and labels shared saves', async () => {
    const sent = { ...incoming, is_mine: true, can_unsend: true };
    jest.mocked(chatApi.messages).mockResolvedValueOnce({ success: true, data: [sent], next_cursor: null });
    jest.mocked(chatApi.keep).mockResolvedValueOnce({ success: true, data: { ...sent, saved: true } });
    render(<ChatPage />);
    fireEvent.click(await screen.findByRole('button', { name: /Aria/ }));
    expect(await screen.findByText(/Unopened$/)).toBeVisible();
    fireEvent.click(screen.getByRole('button', { name: 'Save in chat for both' }));
    expect(await screen.findByRole('button', { name: 'Unsave for both' })).toBeEnabled();
    expect(screen.getByRole('button', { name: 'Unsend' })).toBeEnabled();
  });

  it('leaves the finished upload unsent when the user changes conversations', async () => {
    const other = { ...conversation, id: 'other', other_user: { id: 'ben', display_name: 'Ben', avatar_url: null } };
    jest.mocked(chatApi.conversations).mockResolvedValueOnce({ success: true, data: [conversation, other], next_cursor: null });
    let finish!: (id: string) => void;
    jest.mocked(uploadAttachment).mockReturnValueOnce(new Promise((resolve) => { finish = resolve; }));
    render(<ChatPage />);
    await attachFromDevice();
    fireEvent.click(screen.getByRole('button', { name: /Ben/ }));
    await act(async () => { finish('finished-upload'); });
    expect(chatApi.send).not.toHaveBeenCalled();
  });

  it('offers retry after a failed send and does not send the upload automatically on reload', async () => {
    jest.mocked(uploadAttachment).mockResolvedValueOnce('finished-upload');
    jest.mocked(chatApi.send).mockRejectedValueOnce(new Error('offline'));
    const page = render(<ChatPage />);
    await attachFromDevice();
    expect(await screen.findByRole('button', { name: 'Retry' })).toBeEnabled();
    expect(chatApi.send).toHaveBeenCalledWith(conversation.id, expect.any(String), '', 'finished-upload');
    page.unmount();
    render(<ChatPage />);
    expect(await screen.findByText('See you later')).toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Retry' })).toBeNull();
    expect(chatApi.send).toHaveBeenCalledTimes(1);
  });

  it('reconciles an optimistic send by one idempotency key and labels it Sent', async () => {
    const committed: ChatMessage = {
      id: '01COMMITTED000000000000000',
      sender_id: '01ME000000000000000000000',
      body: 'Hello asynchronously',
      created_at: '2026-07-31T12:01:00.000Z',
      is_mine: true,
      client_message_id: 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa',
    };
    jest.spyOn(globalThis.crypto, 'randomUUID').mockReturnValue('aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa');
    (chatApi.send as jest.Mock).mockResolvedValue({ success: true, data: committed });
    render(<ChatPage />);
    fireEvent.click(await screen.findByRole('button', { name: /Aria/ }));
    await screen.findByText('See you later');

    fireEvent.change(screen.getByLabelText('Message'), { target: { value: committed.body } });
    fireEvent.click(screen.getByRole('button', { name: 'Send message' }));

    await waitFor(() => expect(chatApi.send).toHaveBeenCalledWith(
      conversation.id,
      committed.client_message_id,
      committed.body,
    ));
    expect(await screen.findByText(/Sent$/)).toBeInTheDocument();
    expect(screen.queryByText(/Delivered|Read/)).toBeNull();
    expect(within(screen.getByRole('log')).getAllByText(committed.body)).toHaveLength(1);
  });

  it('retains history but disables composing when eligibility is lost', async () => {
    (chatApi.conversation as jest.Mock).mockResolvedValue({
      success: true,
      data: { ...conversation, may_send: false },
    });
    render(<ChatPage />);
    fireEvent.click(await screen.findByRole('button', { name: /Aria/ }));

    expect(await screen.findByText('See you later')).toBeInTheDocument();
    expect(screen.getByText('Messaging is unavailable. Your existing history remains here.')).toBeInTheDocument();
    expect(screen.queryByLabelText('Message')).toBeNull();
  });

  it('hides a page restored from memory until the server confirms access again', async () => {
    window.history.replaceState({}, '', `/messages/${conversation.id}`);
    render(<ChatPage />);
    expect(await screen.findByText('See you later')).toBeInTheDocument();

    let refuse!: (reason: unknown) => void;
    jest.mocked(chatApi.sync).mockReturnValueOnce(new Promise((_resolve, reject) => { refuse = reject; }));
    const restored = new Event('pageshow');
    Object.defineProperty(restored, 'persisted', { value: true });
    act(() => { window.dispatchEvent(restored); });
    expect(screen.queryByText('See you later')).toBeNull();
    expect(screen.queryByRole('button', { name: /Aria/ })).toBeNull();

    const { ChatApiError } = jest.requireMock<{ ChatApiError: new (message: string, status: number) => Error }>('@/chat/api');
    await act(async () => { refuse(new ChatApiError('Signed out', 401)); });
    expect(await screen.findByText('Your messaging session is no longer available.')).toBeInTheDocument();
    expect(screen.queryByText('See you later')).toBeNull();
  });

  it('ignores an ordinary page show', async () => {
    window.history.replaceState({}, '', `/messages/${conversation.id}`);
    render(<ChatPage />);
    expect(await screen.findByText('See you later')).toBeInTheDocument();
    act(() => { window.dispatchEvent(new Event('pageshow')); });
    expect(screen.getByText('See you later')).toBeInTheDocument();
    expect(chatApi.sync).toHaveBeenCalledTimes(1);
  });

  it('restores the inbox and selected thread when browser history changes', async () => {
    render(<ChatPage />);
    fireEvent.click(await screen.findByRole('button', { name: /Aria/ }));
    await screen.findByText('See you later');

    window.history.replaceState({}, '', '/messages');
    fireEvent.popState(window);

    await waitFor(() => expect(screen.queryByLabelText('Message')).toBeNull());
    expect(screen.queryByRole('log')).toBeNull();
    expect(screen.getByRole('button', { name: /Aria/ })).not.toHaveAttribute('aria-current');

    window.history.replaceState({}, '', `/messages/${conversation.id}`);
    fireEvent.popState(window);

    expect(await screen.findByText('See you later')).toBeInTheDocument();
    expect(chatApi.messages).toHaveBeenLastCalledWith(conversation.id);
    expect(screen.getByLabelText('Message')).toBeInTheDocument();
  });
});

it('refreshes long scrollback in bounded polls and always watches the open item', () => {
  const ids = Array.from({ length: 181 }, (_, i) => String(i));
  const pages = [0, 50, 100].map((offset) => watchedIds(ids, offset, '27'));
  expect(new Set(pages.flat())).toEqual(new Set(ids));
  for (const page of pages) {
    expect(page.length).toBeLessThanOrEqual(100);
    expect(page).toEqual(expect.arrayContaining(['27', '180']));
  }
});
