import { fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { toast } from 'sonner';

import { chatApi, ChatApiError } from '@/chat/api';
import type { ChatConversation, ChatMediaSend } from '@/chat/types';
import { SharingSection } from '@/events/SharingSection';
import type { EventMediaItem } from '@/events/types';
import { fetchWrapper } from '@/fetchWrapper';

jest.mock('@/fetchWrapper', () => ({ fetchWrapper: { put: jest.fn() } }));
jest.mock('@/instance', () => ({ ...jest.requireActual('@/instance'), moduleEnabled: () => true }));
jest.mock('sonner', () => ({ toast: { success: jest.fn(), error: jest.fn() } }));
jest.mock('@/chat/api', () => {
  class MockChatApiError extends Error {
    constructor(public status: number) { super('chat error'); }
  }
  return { ATTACHMENT_BODY: 'Private attachment', ChatApiError: MockChatApiError, chatApi: { mediaSends: jest.fn(), unsend: jest.fn(), conversations: jest.fn(), send: jest.fn() } };
});

const item: EventMediaItem = {
  id: 12, ulid: 'photo', character_id: null, type: 'photo', purpose: 'event', title: 'IMG_9270', mime_type: 'image/jpeg', size_bytes: 5,
  audience: 'specific', discoverable: false, upload_status: 'ready', url: '/asset', thumbnail_url: null, video: null, interests: [], character: null,
  created_at: null, event: { ulid: 'event', name: 'Shower', original_downloads: 'everyone' }, uploader: { id: 3, display_name: 'Ben' },
  owned: true, original_download: 'inherit', download_url: '/download', favorited: false,
  photo_details: { width: 3024, height: 4032, metadata_known: true, has_gps: true, has_capture_time: true, has_camera: false },
};
const sam = { id: 'sam', display_name: 'Sam Rivera', avatar_url: null };
const alex = { id: 'alex', display_name: 'Alex Kim', avatar_url: null };
const sends: ChatMediaSend[] = [
  { id: 'm1', conversation_id: 'c-sam', other_user: sam, can_unsend: true, saved: false, expires_at: null, sent_at: '2026-12-18T10:00:00Z' },
  { id: 'm2', conversation_id: 'c-jordan', other_user: { id: 'jordan', display_name: 'Jordan Lee', avatar_url: null }, can_unsend: false, saved: false, expires_at: '2026-12-18T22:00:00Z', sent_at: '2026-12-17T10:00:00Z' },
];
function thread(id: string, other: typeof sam, inEvent: boolean, sent = false): ChatConversation {
  return { id, other_user: other, latest_message: null, unread_count: 0, may_send: true, last_activity_at: '2026-12-18T10:00:00Z', in_event: inEvent, media_sent: sent };
}

describe('SharingSection', () => {
  beforeEach(() => {
    jest.resetAllMocks();
    jest.mocked(chatApi.mediaSends).mockResolvedValue({ data: sends, next_cursor: null });
  });

  it('waits for the download setting even if sharing is closed and reopened', async () => {
    let fail!: (reason: string) => void;
    jest.mocked(fetchWrapper.put).mockReturnValueOnce(new Promise((_, reject) => { fail = reject; }));
    render(<SharingSection item={item} wide />);
    const toggle = await screen.findByRole('button', { name: /sent in 2 chats/ });
    fireEvent.click(toggle);
    fireEvent.click(screen.getByRole('radio', { name: /Only me and the organizers/ }));
    fireEvent.click(toggle);
    fireEvent.click(toggle);
    expect(screen.getByRole('button', { name: 'Send privately…' })).toBeDisabled();
    fail('Offline');
    await screen.findByRole('alert');
    expect(screen.getByRole('radio', { name: /Follow the Event/ })).toBeChecked();
    expect(screen.getByRole('button', { name: 'Send privately…' })).toBeEnabled();
  });

  it('offers retry instead of reporting no sends when the list fails', async () => {
    jest.mocked(chatApi.mediaSends).mockRejectedValueOnce(new Error('Offline'));
    render(<SharingSection item={item} wide />);
    fireEvent.click(screen.getByRole('button', { name: /Sharing/ }));
    fireEvent.click(await screen.findByRole('button', { name: 'Retry' }));
    expect(await screen.findByText('Sam Rivera')).toBeInTheDocument();
  });

  it('summarises and lists where the photo was sent, and unsends after asking', async () => {
    jest.mocked(chatApi.unsend).mockResolvedValue(undefined);
    render(<SharingSection item={item} wide />);
    const toggle = await screen.findByRole('button', { name: /sent in 2 chats/ });
    fireEvent.click(toggle);
    expect(screen.getByText(/Its capture time and location/)).toBeInTheDocument();
    const list = screen.getByRole('region', { name: 'Sent in Messages' });
    expect(within(list).getByText(/^Opened · leaves the chat /)).toBeInTheDocument();
    fireEvent.click(within(list).getByRole('button', { name: 'Unsend from your chat with Sam Rivera' }));
    expect(within(list).getByText(/If they saved it to their Library, they keep that copy/)).toBeInTheDocument();
    jest.mocked(chatApi.mediaSends).mockResolvedValue({ data: [sends[1]!], next_cursor: null });
    fireEvent.click(within(list).getByRole('button', { name: 'Unsend' }));
    await waitFor(() => expect(chatApi.unsend).toHaveBeenCalledWith('c-sam', 'm1'));
    await waitFor(() => expect(within(list).queryByText(/Sam Rivera/)).toBeNull());
  });

  it('explains when the recipient already opened it', async () => {
    jest.mocked(chatApi.unsend).mockRejectedValue(new (ChatApiError as unknown as new (status: number) => Error)(409));
    render(<SharingSection item={item} wide />);
    fireEvent.click(await screen.findByRole('button', { name: /^Sharing/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Unsend from your chat with Sam Rivera' }));
    fireEvent.click(screen.getByRole('button', { name: 'Unsend' }));
    await waitFor(() => expect(toast.error).toHaveBeenCalledWith('Sam Rivera already opened it, so it can no longer be unsent.'));
  });

  it('sends privately after a confirm step that says who is outside the Event and what follows', async () => {
    jest.mocked(chatApi.conversations).mockResolvedValue({ success: true, data: [thread('c-sam', sam, true, true), thread('c-alex', alex, false)], next_cursor: null });
    jest.mocked(chatApi.send).mockResolvedValue({} as never);
    render(<SharingSection item={{ ...item, photo_versions: { visible_count: 2, preferred_ulid: 'photo', is_preferred: true } }} wide />);
    fireEvent.click(await screen.findByRole('button', { name: /^Sharing · this version/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Send privately…' }));
    const picker = await screen.findByRole('dialog', { name: 'Send privately' });
    expect(chatApi.conversations).toHaveBeenCalledWith(null, 'photo');
    expect(within(picker).getByRole('button', { name: /Sam Rivera.*Already sent/ })).toBeDisabled();
    fireEvent.click(within(picker).getByRole('button', { name: /Alex Kim.*Not in Shower/ }));
    const confirm = await screen.findByRole('dialog', { name: 'Send to Alex Kim?' });
    expect(confirm).toHaveTextContent('Alex isn’t in Shower. This shares it outside the Event, with Alex only.');
    expect(confirm).toHaveTextContent('It’s the same photo, not a copy');
    expect(confirm).toHaveTextContent('Alex can see it and download the original');
    expect(confirm).toHaveTextContent('You can unsend it until Alex opens it.');
    expect(confirm).toHaveTextContent('It sends the version on screen.');
    fireEvent.click(within(confirm).getByRole('button', { name: 'Send to Alex' }));
    await waitFor(() => expect(chatApi.send).toHaveBeenCalledWith('c-alex', expect.any(String), 'Private attachment', 'photo'));
    expect(toast.success).toHaveBeenCalledWith('Sent to Alex Kim in Messages.');
    await waitFor(() => expect(screen.queryByRole('dialog')).toBeNull());
    expect(chatApi.mediaSends).toHaveBeenCalledTimes(2);
  });

  it('pages through older sends and says when a send was saved in chat', async () => {
    jest.mocked(chatApi.mediaSends)
      .mockResolvedValueOnce({ data: [sends[0]!], next_cursor: 'older' })
      .mockResolvedValueOnce({ data: [{ ...sends[1]!, saved: true, expires_at: null }], next_cursor: null });
    render(<SharingSection item={item} wide />);
    fireEvent.click(await screen.findByRole('button', { name: /sent in 1\+ chats/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Show older sends' }));
    expect(await screen.findByText('Opened · saved in chat')).toBeInTheDocument();
    expect(chatApi.mediaSends).toHaveBeenLastCalledWith('photo', 'older');
    expect(screen.queryByRole('button', { name: 'Show older sends' })).toBeNull();
  });

  it('marks a chat as already sent from the server, beyond the loaded sends', async () => {
    jest.mocked(chatApi.mediaSends).mockResolvedValue({ data: [], next_cursor: null });
    jest.mocked(chatApi.conversations).mockResolvedValue({ success: true, data: [thread('c-alex', alex, true, true)], next_cursor: null });
    render(<SharingSection item={item} wide />);
    fireEvent.click(await screen.findByRole('button', { name: /^Sharing/ }));
    fireEvent.click(screen.getByRole('button', { name: 'Send privately…' }));
    expect(await screen.findByRole('button', { name: /Alex Kim.*Already sent/ })).toBeDisabled();
  });

  it('opens as a sheet on a phone and keeps the setting per version', async () => {
    render(<SharingSection item={item} wide={false} />);
    fireEvent.click(await screen.findByRole('button', { name: /^Sharing…/ }));
    const sheet = await screen.findByRole('dialog', { name: 'Sharing' });
    expect(within(sheet).getByRole('radio', { name: /^Follow the Event/ })).toBeChecked();
    expect(within(sheet).getByRole('button', { name: 'Send privately…' })).toBeInTheDocument();
  });

  it('gives attendees a link to copy and says who can share it further', async () => {
    const writeText = jest.fn().mockResolvedValue(undefined);
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } });
    render(<SharingSection item={{ ...item, owned: false, original_download: null }} wide />);
    expect(chatApi.mediaSends).not.toHaveBeenCalled();
    expect(screen.getByText('Only Ben can send this outside the Event.')).toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: 'Copy link' }));
    await waitFor(() => expect(writeText).toHaveBeenCalledWith(expect.stringContaining('/events?event_ulid=event&item=photo')));
    expect(await screen.findByRole('button', { name: 'Copied' })).toBeInTheDocument();
  });
});
