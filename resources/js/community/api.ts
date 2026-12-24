import { fetchWrapper } from '@/fetchWrapper';
import { t } from '@/lib/i18n';

import type { CommunityPost, Envelope, FeedResponse, FeedScope, PostAttachmentPage, PostComment } from './types';

export class CommentApiError extends Error {
  constructor(message: string, public readonly status: number) {
    super(message);
    this.name = 'CommentApiError';
  }
}

/** Numeric post ID or the selected event media ULID. */
export type DiscussionTarget = number | string;

function commentsUrl(target: DiscussionTarget): string {
  return typeof target === 'number' ? `/api/posts/${target}/comments` : `/api/events/media/${encodeURIComponent(target)}/comments`;
}

export interface CommentThreadResponse {
  changed: boolean;
  etag: string | null;
  data?: PostComment[];
}

export interface PostInput {
  body: string;
  audience: string;
  discoverable: boolean;
  audience_user_ids: number[];
  character_id: number | null;
  context_interest_slug: string | null;
  attachments: Array<{ type: string; id: number }>;
}

export const communityApi = {
  dismissOnboarding: (): Promise<{ success: boolean }> =>
    fetchWrapper.post('/api/onboarding/dismiss', {}) as Promise<{ success: boolean }>,
  feed: (scope: FeedScope, cursor?: string | null, interest?: string | null): Promise<FeedResponse> => {
    const params = new URLSearchParams({ scope });
    if (cursor) params.set('cursor', cursor);
    if (interest) params.set('interest', interest);

    return fetchWrapper.get(`/api/feed?${params.toString()}`) as Promise<FeedResponse>;
  },
  postByUlid: (ulid: string): Promise<CommunityPost> =>
    fetchWrapper.get(`/api/posts/by-ulid/${encodeURIComponent(ulid)}`).then((r) => (r as Envelope<CommunityPost>).data),
  /** One page of a post's attachments; page 1 is what listings already carry. */
  postAttachments: (ulid: string, page: number): Promise<PostAttachmentPage> =>
    fetchWrapper.get(`/api/posts/by-ulid/${encodeURIComponent(ulid)}/attachments?page=${page}`) as Promise<PostAttachmentPage>,
  createPost: (input: PostInput): Promise<CommunityPost> =>
    fetchWrapper.post('/api/posts', input).then((r) => (r as Envelope<CommunityPost>).data),
  react: (postId: number): Promise<{ reaction_count: number; viewer_reacted: boolean }> =>
    fetchWrapper.post(`/api/posts/${postId}/reactions`, { type: 'like' }).then((r) => (r as Envelope<{ reaction_count: number; viewer_reacted: boolean }>).data),
  unreact: (postId: number): Promise<{ reaction_count: number; viewer_reacted: boolean }> =>
    fetchWrapper.delete(`/api/posts/${postId}/reactions`, { type: 'like' }).then((r) => (r as Envelope<{ reaction_count: number; viewer_reacted: boolean }>).data),
  comments: async (postId: DiscussionTarget, etag: string | null = null): Promise<CommentThreadResponse> => {
    const response = await fetch(commentsUrl(postId), {
      credentials: 'include',
      headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(etag ? { 'If-None-Match': etag } : {}),
      },
    });

    if (response.status === 304) {
      return { changed: false, etag: response.headers.get('ETag') ?? etag };
    }
    if (!response.ok) {
      throw new CommentApiError(response.statusText || t('Could not refresh comments.'), response.status);
    }

    const payload = await response.json() as Envelope<PostComment[]>;
    return { changed: true, etag: response.headers.get('ETag'), data: payload.data };
  },
  comment: (postId: DiscussionTarget, body: string, parentId: number | null = null): Promise<PostComment> =>
    fetchWrapper.post(commentsUrl(postId), { body, parent_id: parentId }).then((r) => (r as Envelope<PostComment>).data),
  deleteComment: (postId: DiscussionTarget, commentId: number): Promise<void> =>
    fetchWrapper.delete(`${commentsUrl(postId)}/${commentId}`).then(() => undefined),
};
