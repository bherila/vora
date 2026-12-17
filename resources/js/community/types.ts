import type { Audience } from '@/lib/audience';
import type { BorderCrop } from '@/media/CroppedImage';
import type { MediaItem } from '@/media/types';

export type AttachmentType = 'character' | 'media' | 'story';
export type FeedScope = 'following' | 'mixed';

export interface UserOption {
  id: number;
  display_name: string;
  restricted?: boolean;
}

export interface PostAttachment {
  type: AttachmentType;
  id: number;
  ulid?: string;
  media_type?: string;
  label: string;
  /** Viewer-checked preview for media attachments; null until one exists. */
  thumbnail_url?: string | null;
  thumbnail_url_fallback?: string | null;
  /** The picture inside the photo's solid border, when photo borders are on. */
  display_crop?: BorderCrop | null;
}

export interface PostAuthor {
  id: number;
  display_name: string;
  avatar_url?: string | null;
  avatar_url_fallback?: string | null;
  avatar_crop?: BorderCrop | null;
}

export interface CharacterRef {
  id: number;
  display_name: string;
  /** Null when the viewer fails the persona's audience — render unlinked. */
  ulid?: string | null;
  avatar?: MediaItem | null;
}

export interface CommunityPost {
  id: number;
  ulid: string;
  body: string;
  audience: Audience;
  discoverable: boolean;
  /** Null for persona posts: the human author never reaches the client. */
  author: PostAuthor | null;
  as_character: CharacterRef | null;
  /** The first page of attachments; a large feed update holds more. */
  attachments: PostAttachment[];
  /** How many attachments the post has for this viewer, beyond the first page too. */
  attachment_count?: number;
  context_interest: InterestRef | null;
  reaction_count: number;
  viewer_reacted: boolean;
  comment_count: number;
  created_at: string | null;
  /** Whether the current viewer may report this post (not the author). */
  can_report?: boolean;
  /** Present only on the viewer's own posts: who can see it. */
  owner_privacy?: { audience: Audience; discoverable: boolean; only_me: boolean };
  /** Saved state; absent when the instance has no Favorites module. */
  favorited?: boolean;
}

export interface InterestRef {
  name: string;
  slug: string;
  description?: string | null;
}

export interface PostComment {
  id: number;
  ulid: string;
  parent_id: number | null;
  body: string | null;
  author: PostAuthor | null;
  created_at: string | null;
  deleted: boolean;
  can_delete?: boolean;
}

export interface FeedResponse {
  success: boolean;
  data: CommunityPost[];
  next_cursor: string | null;
}

export interface Envelope<T> {
  success: boolean;
  data: T;
  message?: string;
}

export interface PostAttachmentPage {
  data: PostAttachment[];
  meta: { current_page: number; last_page: number; per_page: number; total: number };
}
