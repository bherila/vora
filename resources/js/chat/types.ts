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
