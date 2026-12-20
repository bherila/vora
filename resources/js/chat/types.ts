import type { BorderCrop } from '@/media/CroppedImage';

export interface ChatUser {
  id: string;
  display_name: string;
  avatar_url: string | null;
  avatar_crop?: BorderCrop | null;
}

export type LocalMessageStatus = 'failed' | 'pending' | 'sent';

export interface ChatMessage {
  id: string;
  sender_id: string | null;
  has_photo?: boolean;
  pending_photo?: string | undefined;
  saved?: boolean;
  expires_at?: string | null;
  needs_view?: boolean;
  can_unsend?: boolean;
  body: string;
  created_at: string;
  is_mine: boolean;
  client_message_id: string | null;
  local_status?: LocalMessageStatus;
}

export interface ChatConversation {
  id: string;
  other_user: ChatUser | null;
  latest_message: Pick<ChatMessage, "id"> | null;
  unread_count: number;
  may_send: boolean;
  last_activity_at: string;
  /** Present when listed for one of your Event uploads: whether this person can see that Event. */
  in_event?: boolean;
  /** Present when listed for one of your Event uploads: whether this chat already holds it. */
  media_sent?: boolean;
}

/** One of your sends of a photo or video, as `GET /api/chat/media/{ulid}/sends` lists it. */
export interface ChatMediaSend {
  id: string;
  conversation_id: string;
  other_user: ChatUser | null;
  can_unsend: boolean;
  /** Saved in chat by either person, so it does not disappear. */
  saved: boolean;
  /** Once viewed and unless saved: when it disappears for both people. */
  expires_at: string | null;
  sent_at: string;
}

export interface ChatPageResponse<T> {
  watched?: { id: string; saved: boolean; expires_at: string | null; unopened: boolean }[];
  requests?: Pick<ChatUser, "id" | "display_name">[];
  success: boolean;
  data: T[];
  next_cursor: string | null;
}

export interface ChatEnvelope<T> {
  success: boolean;
  data: T;
}
