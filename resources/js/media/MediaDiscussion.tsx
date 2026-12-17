import { CommentThread } from '@/community/CommentThread';
import { type CanonicalPostRef, StartDiscussion } from '@/community/StartDiscussion';
import { moduleEnabled } from '@/instance';

import type { MediaItem } from './types';

type Props = { media: MediaItem } & (
  | { eventCount: number; onStarted?: never }
  | { eventCount?: never; onStarted: (post: CanonicalPostRef) => void }
);

export function MediaDiscussion({ media, eventCount, onStarted }: Props) {
  if (!moduleEnabled('discussions')) return null;
  if (eventCount === undefined && !moduleEnabled('community')) return null;
  const post = media.canonical_post;
  if (eventCount === undefined && !post) {
    return <StartDiscussion endpoint={`/api/media/by-ulid/${encodeURIComponent(media.ulid)}/discussion`} onStarted={onStarted} />;
  }

  return (
    <section className="mx-auto w-full max-w-3xl">
      <h2 className="mb-3 text-lg font-semibold">Discussion</h2>
      <CommentThread postId={eventCount === undefined && post ? post.id : media.ulid} initialCount={eventCount ?? post?.comment_count ?? 0} />
    </section>
  );
}
