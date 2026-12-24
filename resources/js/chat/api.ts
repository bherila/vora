import type { ChatConversation, ChatEnvelope, ChatMediaSend, ChatMessage, ChatPageResponse } from '@/chat/types';
import { t } from '@/lib/i18n';

/** The stored text of a message that is only an attachment. Kept in English; pages show the attachment instead. */
export const ATTACHMENT_BODY = 'Private attachment';

export class ChatApiError extends Error {
  constructor(
    message: string,
    public readonly status: number,
  ) {
    super(message);
    this.name = 'ChatApiError';
  }
}

function csrfToken(): string {
  return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

async function requestJson<T>(url: string, init: RequestInit = {}): Promise<T> {
  const response = await fetch(url, {
    ...init,
    credentials: 'include',
    headers: {
      Accept: 'application/json',
      'X-Requested-With': 'XMLHttpRequest',
      'X-CSRF-TOKEN': csrfToken(),
      ...(init.body ? { 'Content-Type': 'application/json' } : {}),
      ...Object.fromEntries(new Headers(init.headers)),
    },
  });
  const text = await response.text();
  let payload: unknown = null;
  if (text !== '') {
    try {
      payload = JSON.parse(text) as unknown;
    } catch {
      payload = null;
    }
  }

  if (!response.ok) {
    const message = typeof payload === 'object' && payload !== null && 'message' in payload
      ? String(payload.message)
      : response.statusText || t('Request failed.');
    throw new ChatApiError(message, response.status);
  }

  return payload as T;
}

function encodedPath(value: string): string {
  return encodeURIComponent(value);
}

export const chatApi = {
  /** With `media`, one of your Event uploads, each conversation says whether the other person can see its Event. */
  conversations(cursor?: string | null, media?: string): Promise<ChatPageResponse<ChatConversation>> {
    const params = new URLSearchParams();
    if (cursor) params.set('cursor', cursor);
    if (media) params.set('media', media);
    const query = params.toString();

    return requestJson(`/api/chat/conversations${query ? `?${query}` : ''}`);
  },

  conversation(id: string): Promise<ChatEnvelope<ChatConversation>> {
    return requestJson(`/api/chat/conversations/${encodedPath(id)}`);
  },

  connection(id: string, action: 'ask' | 'accept' | 'decline'): Promise<ChatEnvelope<{ conversation?: string; status?: string }>> {
    return requestJson(`/api/chat/requests/${encodedPath(id)}/${action}`, { method: 'POST' });
  },

  createConversation(recipientId: string): Promise<ChatEnvelope<ChatConversation>> {
    return requestJson('/api/chat/conversations', {
      method: 'POST',
      body: JSON.stringify({ recipient_id: recipientId }),
    });
  },

  messages(id: string, options: { cursor?: string; after?: string; watch?: string[]; gallery?: boolean } = {}): Promise<ChatPageResponse<ChatMessage>> {
    const params = new URLSearchParams();
    if (options.cursor) params.set('cursor', options.cursor);
    if (options.gallery) params.set('gallery', '1');
    options.watch?.forEach((id) => params.append('watch[]', id));
    if (options.after) params.set('after', options.after);
    const query = params.toString();

    return requestJson(`/api/chat/conversations/${encodedPath(id)}/messages${query ? `?${query}` : ''}`);
  },

  photos(page: number): Promise<{ data: { id: string; title: string; video: boolean }[]; more: boolean }> {
    return requestJson('/api/chat/photos?page=' + page);
  },

  photoLinks(id: string): Promise<ChatEnvelope<{ links: Record<string, string>; can_save: boolean; video: boolean }>> {
    return requestJson('/api/chat/messages/' + encodedPath(id) + '/links');
  },

  copyPhoto(id: string): Promise<ChatEnvelope<{ url: string }>> {
    return requestJson('/api/chat/messages/' + encodedPath(id) + '/library', { method: 'POST' });
  },

  send(id: string, clientMessageId: string, body: string, photo?: string): Promise<ChatEnvelope<ChatMessage>> {
    return requestJson(`/api/chat/conversations/${encodedPath(id)}/messages`, {
      method: 'POST',
      body: JSON.stringify({ client_message_id: clientMessageId, body: body || (photo ? ATTACHMENT_BODY : body), photo }),
    });
  },

  keep(id: string, message: string, save: boolean): Promise<ChatEnvelope<ChatMessage>> {
    return requestJson(`/api/chat/conversations/${encodedPath(id)}/messages/${encodedPath(message)}/saved`, { method: save ? 'PUT' : 'DELETE' });
  },

  /** Where you sent one of your photos or videos that is still in the chat, newest first. */
  mediaSends(media: string, cursor?: string | null): Promise<{ data: ChatMediaSend[]; next_cursor: string | null }> {
    const query = cursor ? `?${new URLSearchParams({ cursor }).toString()}` : '';
    return requestJson(`/api/chat/media/${encodedPath(media)}/sends${query}`);
  },

  unsend(id: string, message: string): Promise<void> {
    return requestJson(`/api/chat/conversations/${encodedPath(id)}/messages/${encodedPath(message)}`, { method: 'DELETE' });
  },

  markRead(id: string, messageId: string): Promise<ChatEnvelope<{ unread_count: number; message: ChatMessage }>> {
    return requestJson(`/api/chat/conversations/${encodedPath(id)}/read`, {
      method: 'POST',
      body: JSON.stringify({ message_id: messageId }),
    });
  },

  unreadCount(): Promise<ChatEnvelope<{ count: number }>> {
    return requestJson('/api/chat/unread-count');
  },

  async sync(etag: string | null, signal?: AbortSignal): Promise<{ changed: boolean; etag: string | null }> {
    const response = await fetch('/api/chat/sync', {
      credentials: 'include',
      ...(signal ? { signal } : {}),
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(etag ? { 'If-None-Match': etag } : {}),
      },
    });

    if (response.status === 304) {
      return { changed: false, etag: etag ?? response.headers.get('ETag') };
    }
    if (!response.ok) {
      throw new ChatApiError(response.statusText || t('Could not refresh messages.'), response.status);
    }

    return { changed: true, etag: response.headers.get('ETag') };
  },
};
