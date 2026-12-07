# Posts, discussions, and Interest contexts

## Post is the single discussion root

There is one discussion model. `Post` is it. There are no separate
media-comment, story-comment, or Interest-comment models, and adding one would
fragment moderation, privacy, and deletion into parallel implementations that
drift.

Every discussion in the product is comments on a Post:

| Conversation | Representation |
| --- | --- |
| Standalone update | Post with no context and no attachments |
| Interest post | Post with a primary Interest context |
| Media/story discussion | The content's **canonical** Post |
| Direct message | The chat system — separate, see `ChatConversation` |

Chat and posts are genuinely different systems. Do not merge them.

## Comments

- Plain text. No inline media — a user who wants to share media creates a post
  and links it. Inline media in comments would drag in upload, moderation,
  privacy clamping, preview, and deletion complexity for little gain.
- **One level of threading.** A reply's parent is always a top-level comment.
- Comments have **no independent audience**. They inherit the parent Post's
  current effective visibility, re-evaluated on every request. A relationship or
  audience change revokes access immediately.
- `PostComment::scopeThreadVisibleTo` is the visibility source of truth: a
  comment the viewer may see whose parent the viewer may also see. It exists so a
  moderated-away parent also hides its orphaned replies.
- Comment counts must use the same scope as the listing — see
  `Post::scopeWithEngagementCounts`.

Deletion and tombstone semantics are in
[conventions/moderation.md](../conventions/moderation.md#removal-paths-are-distinct-and-must-stay-distinct).

## Attachments are content payload only

`post_attachments` carries the content a post displays: a Character profile card,
Media, or a Story. Every attachment type is ownership-checked, privacy-clamped,
and identity-boundary-checked — uniformly, with no per-type exceptions.

Two things that are *not* attachments and must not be modelled as such:

- **The byline.** `posts.character_id` is the persona a post is published *as*
  ("Post as" in the composer). Attaching a character means *sharing that
  character's profile card*. Different relationships, both valid, never merged.
- **Topic.** An Interest is not content payload — it has no owner, no privacy
  policy, and no identity. It is the post's *context*, carried by
  `posts.context_interest_id`, not by an attachment row.

A post may carry several media attachments ordered by `position`; the clamp
already intersects N policies correctly, so galleries need no new model.

**The clamp is the final word on a post's audience.** Nothing downstream of
`PostService::clampPrivacy` may reassign the audience of a post a user wrote —
not attachment approval, not a later privacy change on attached content. Only
posts this codebase generates on the user's behalf (the feed announcement and
the lazy discussion post) mirror their content's privacy, because they have no
author-chosen audience of their own. See
`AnnouncementPostService::synchronize`, and #198 for what breaks when that
distinction is lost.

## Interest as context

An Interest is a **place a post is made in**, not a decorative tag.

- **At most one primary context per post**, held in a single nullable FK column.
  The cardinality invariant is enforced by construction — see
  [schema-portability.md](../conventions/schema-portability.md#do-not-use-partial-or-filtered-unique-indexes)
  for why this is a column and not a pivot with an `is_primary` flag.
- Interests are addressed by an **immutable slug**, generated at creation and
  never regenerated on rename, so links survive. The slug is also the only
  Interest identifier that crosses the wire: routes bind on it
  (`Interest::getRouteKeyName`), and the post API reads and writes
  `context_interest_slug`. `context_interest_id` is internal storage — see
  [schema-portability.md](../conventions/schema-portability.md#opaque-public-identifiers).
- Filtering is **exact-Interest only**. A post in a child Interest does not
  appear under its parent.
- The Interest page and the main feed share one query builder. They must not
  become two visibility paths.
- **Interest context never grants access** — see
  [privacy-and-visibility.md](../conventions/privacy-and-visibility.md#context-never-grants-access).

## Canonical media/story discussions

Each media or story item has **at most one** canonical discussion Post, held as
`canonical_post_id` on the content. The column being single-valued *is* the
invariant — it needs no unique index, and adding one asserts the converse
("one post is canonical for at most one item"), which a gallery post rightly
violates. The feed announcement card and the content detail page resolve to the
same thread.

- First claim wins. `AnnouncementPostService` creates it on approval when
  announcements are on; a manual share claims it first if there is one.
- Content whose owner declined the announcement still gets a discussion, created
  lazily on first comment and flagged `is_feed_hidden` so it never produces a
  feed card.
- A second post attaching the same content is a valid post — it just is not
  canonical. This deliberately leaves room for reshare without letting a reshare
  fragment the discussion.
- A gallery post is the canonical discussion for **every** item it carries. One
  post, one thread, several media.
- Attached-content privacy continues to clamp the discussion's visibility.

### Batched feed updates

Gallery uploads announced since batching share **one feed update per batch**.
The update is linked from each item as `announcement_post_id`, separate from
`canonical_post_id`:

- Items join an update when they were sent in the same upload batch (the dialog
  sends one `upload_batch` id per batch) or were uploaded by the same identity
  within `AnnouncementPostService::BATCH_WINDOW_MINUTES` of an item already in
  it. Joining also needs identical privacy (audience, Specific-people list,
  Explore listing, persona) and fewer than `MAX_BATCH_ITEMS` items. Only the
  first item to be approved notifies followers. Items approved later join the
  existing update without bumping it.
- Likes and comments on the update are about the whole update. The first item
  alone uses the update as its discussion, as before. When a second item joins,
  the first gets a thread of its own. Once people have commented on the first
  item alone, its update is never shared: later items start their own update,
  so those comments keep following that item's privacy. The others start with
  their own lazily created, feed-hidden discussions.
- An item that stops being publishable (rejected, deleted, announcement turned
  off) leaves the update and rejoins if it is approved again. When nothing in
  the update is shown, the update is hidden, like a single announcement. An item
  whose privacy changes moves to an update of its own, without a second
  notification.
- If the author deletes an update, its items are never announced again.
- Announcements made before batching keep `canonical_post_id` alone and keep
  their original behaviour. They are not backfilled.
- Feed cards show four tiles, with "+N" on the last, which opens the post page
  where every item is shown.

## Author-scoped control

Losing access to a discussion must not strand what you wrote there. *Your
activity* lists a user's own posts, comments, and replies **queried by authorship
alone**, never joined against parent visibility, with author-scoped deletion
routes that do not require a readable parent.

Authorization there proves ownership of the contribution itself — bypassing
parent visibility must never bypass ownership. Responses are neutral: when the
parent is unavailable, no parent, Interest, media, persona, or relationship
metadata appears. See
[privacy-and-visibility.md](../conventions/privacy-and-visibility.md#neutral-failure).

Named *Your activity*, not "Activity Log" — the latter is the admin audit log.

## See also

- [Privacy and visibility](../conventions/privacy-and-visibility.md)
- [Moderation and account states](../conventions/moderation.md)
- [Polling and freshness](../frontend/polling-and-freshness.md)
