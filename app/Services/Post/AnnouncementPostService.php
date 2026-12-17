<?php

namespace App\Services\Post;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Enums\StoryStatus;
use App\Jobs\NotifyFollowersOfPost;
use App\Models\Character;
use App\Models\Media;
use App\Models\Post;
use App\Models\PostAttachment;
use App\Models\Story;
use App\Models\StoryAuthor;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use WeakMap;

/**
 * Creates and synchronizes the feed post that announces reviewed content.
 *
 * The attached item owns the privacy policy. The post stores a literal copy so
 * the hot feed query can continue using Post::scopeViewableBy() without a
 * polymorphic privacy join.
 */
class AnnouncementPostService
{
    /** Uploads by one identity this close together share one feed update. */
    public const BATCH_WINDOW_MINUTES = 15;

    /**
     * Most items one feed update gathers by upload time alone; later ones
     * start another.
     */
    public const MAX_BATCH_ITEMS = 100;

    /**
     * Most items one feed update holds for a single upload batch. A batch is
     * one upload session, submitted in chunks of at most 100, and announces
     * once however many chunks it took; its attachments are served a page at
     * a time (Post::ATTACHMENT_PAGE_SIZE). The ceiling only keeps one update
     * bounded: an implausibly large batch starts another update past it.
     */
    public const MAX_UPLOAD_BATCH_ITEMS = 2000;

    /** @var WeakMap<Media, bool>|null Exact instances being submitted and whether an observer ran. */
    private ?WeakMap $submitting = null;

    /**
     * Submit already holds the user lock and ordered media locks. Wait for
     * the last save and membership change before publishing. Existing posts
     * and discussions still synchronize immediately through their usual path.
     *
     * @param  list<Media>  $drafts
     */
    public function duringSubmit(array $drafts, Closure $apply): void
    {
        if ($drafts === [] || $this->submitting !== null) {
            $apply();

            return;
        }

        $pending = new WeakMap;
        foreach ($drafts as $draft) {
            if ($draft->canonical_post_id === null && $draft->announcement_post_id === null) {
                $pending[$draft] = false;
            }
        }
        $this->submitting = $pending;
        try {
            $apply();
        } finally {
            $this->submitting = null;
        }

        $ids = [];
        foreach ($pending as $draft => $changed) {
            if ($changed && ($draft->canonical_post_id !== null || $draft->announcement_post_id !== null || $this->isPublishable($draft))) {
                $ids[] = $draft->getKey();
            }
        }
        if ($ids === []) {
            return;
        }

        // Read the final state in one pass. In particular, a loaded allowlist
        // from before Submit can be stale, and a different model instance can
        // have published a discussion during the callback.
        $rows = Media::withTrashed()->whereKey($ids)->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $rows->filter(fn (Media $item): bool => $item->audience === Audience::SpecificPeople)
            ->load('audienceMembers:privacyable_id,user_id');

        $groups = [];
        foreach ($ids as $id) {
            $item = $rows->get($id);
            if (! $item) {
                continue;
            }
            if ($item->canonical_post_id !== null || $item->announcement_post_id !== null || $item->upload_batch === null) {
                $this->synchronize($item);

                continue;
            }
            if (! $this->isPublishable($item)) {
                continue;
            }

            $key = json_encode([
                $item->user_id, $this->characterId($item), $item->upload_batch,
                $item->privacySnapshot($item->audience === Audience::SpecificPeople
                    ? $item->audienceMembers->pluck('user_id')->map('intval')->sort()->values()->all()
                    : []),
            ], JSON_THROW_ON_ERROR);
            $groups[$key][] = $item;
        }

        foreach ($groups as $items) {
            foreach ($this->appendToUpdates($items) as $post) {
                NotifyFollowersOfPost::dispatch($post)->afterCommit();
            }
        }
    }

    public function synchronize(Model $content): void
    {
        if (! $content instanceof Media && ! $content instanceof Story) {
            return;
        }

        if ($content instanceof Media && isset($this->submitting[$content])) {
            $this->submitting[$content] = true;

            return;
        }

        if ($content instanceof Media && $this->usesBatchedAnnouncement($content)) {
            $post = DB::transaction(fn (): ?Post => $this->synchronizeBatched($content));
            if ($post !== null) {
                NotifyFollowersOfPost::dispatch($post)->afterCommit();
            }

            return;
        }

        $post = DB::transaction(function () use ($content): ?Post {
            // Serialize approval/publication races on the content itself.
            $locked = $content::withTrashed()
                ->whereKey($content->getKey())
                ->lockForUpdate()
                ->first() ?? $content;

            if ($locked->canonical_post_id !== null) {
                $existing = Post::withTrashed()->lockForUpdate()->find($locked->canonical_post_id);
                // Only posts this system created mirror the content's privacy.
                // A user-authored post that merely claimed the canonical slot
                // keeps the audience its author chose; PostService already
                // clamped it against the attachment.
                $systemOwned = $existing !== null && ($existing->is_announcement || $existing->is_feed_hidden);
                if ($existing !== null && ! $existing->trashed() && $systemOwned) {
                    $available = $existing->is_announcement
                        ? $this->isPublishable($locked)
                        : $this->isDiscussionAvailable($locked);
                    if ($available) {
                        $this->copyPrivacy($existing, $locked);
                    } else {
                        $this->hide($existing);
                    }
                }

                if ($existing?->trashed()) {
                    $locked->forceFill(['canonical_post_id' => null])->save();
                } else {
                    return null;
                }
            }

            // A user already shared this item manually. That is its one feed
            // announcement; approving it must not add a duplicate post.
            if (! $this->isPublishable($locked)) {
                return null;
            }

            $post = $this->createAnnouncement($locked);
            $post->attachments()->create([
                'attachable_type' => $locked->getMorphClass(),
                'attachable_id' => $locked->getKey(),
                'position' => 0,
            ]);
            $locked->forceFill(['canonical_post_id' => $post->id])->save();
            $this->copyPrivacy($post, $locked);

            return $post;
        });

        if ($post !== null) {
            NotifyFollowersOfPost::dispatch($post)->afterCommit();
        }
    }

    /**
     * Media announced since uploads were batched carry announcement_post_id;
     * media that was never announced or discussed starts that way. An item
     * whose canonical post came first (an older single-item announcement, a
     * manual share or a discussion) keeps the original behaviour.
     */
    private function usesBatchedAnnouncement(Media $media): bool
    {
        return $media->announcement_post_id !== null || $media->canonical_post_id === null;
    }

    /**
     * Keep a gallery item's feed update in step with it. Items from one upload
     * batch, or uploaded by the same identity within BATCH_WINDOW_MINUTES of
     * each other, share one update while their privacy is identical: the
     * update's literal privacy copy must hold for every item it shows. An item
     * that stops being publishable leaves its update (the last one hides it, as
     * a single announcement always has), and one whose privacy changes moves to
     * an update of its own. Returns a newly created update to notify about.
     */
    private function synchronizeBatched(Media $content): ?Post
    {
        $locked = Media::withTrashed()->whereKey($content->getKey())->lockForUpdate()->first() ?? $content;
        $this->synchronizeOwnDiscussion($locked);

        $notify = true;
        if ($locked->announcement_post_id !== null) {
            $post = Post::withTrashed()->lockForUpdate()->find($locked->announcement_post_id);
            if (! $post instanceof Post || $post->trashed()) {
                // Its author removed the update; never announce these items again.
                return null;
            }

            $publishable = $this->isPublishable($locked);
            $attached = $this->attachmentQuery($post, $locked)->exists();
            $others = $this->otherItems($post, $locked);
            $othersShown = $others->filter(fn (Media $item): bool => $this->isPublishable($item));

            if ($othersShown->isEmpty()) {
                // Nothing else is shown: the update follows this item, as a
                // single announcement always has.
                if ($publishable) {
                    // Items no longer shown step out for now and rejoin when
                    // they are approved again.
                    foreach ($others as $other) {
                        $this->detach($post, $other, keepBatch: true);
                    }
                    if (! $attached) {
                        $this->attach($post, $locked);
                    }
                    $this->copyPrivacy($post, $locked);
                } else {
                    $this->hide($post);
                }

                return null;
            }

            if (! $publishable) {
                // Leave the shared update but stay in its batch, so approving
                // the item again brings it back.
                if ($attached) {
                    $this->detach($post, $locked, keepBatch: true);
                }

                return null;
            }

            if ($this->privacyMatches($post, $locked)) {
                if (! $attached) {
                    $this->attach($post, $locked);
                }

                return null;
            }

            // Its privacy no longer matches the others: give it its own update,
            // without announcing it to followers a second time.
            $this->detach($post, $locked, keepBatch: false);
            $notify = false;
        }

        if (! $this->isPublishable($locked)) {
            return null;
        }

        // Serialize grouping per account, so items approved together (a bulk
        // review, or several uploads finishing at once) join one update rather
        // than each starting their own.
        if ($locked->user_id !== null) {
            User::withTrashed()->whereKey($locked->user_id)->lockForUpdate()->first();
        }

        $created = $this->appendToUpdates([$locked]);

        return $notify ? ($created[0] ?? null) : null;
    }

    private function createAnnouncement(Media|Story $content): Post
    {
        $post = new Post([
            'user_id' => $content->user_id,
            'character_id' => $this->characterId($content),
            'ulid' => (string) Str::ulid(),
            'body' => $content instanceof Media ? 'Shared new media.' : 'Published a new story.',
            'audience' => $content->audience,
            'discoverable' => (bool) $content->discoverable,
            'is_announcement' => true,
        ]);
        $post->moderation_status = ModerationStatus::Approved;
        $post->save();

        return $post;
    }

    /**
     * The first item must pass the normal join checks, including the lower
     * time-only limit. Once attached, the rest qualify by upload batch.
     *
     * @param  list<Media>  $items  Locked, publishable, with the same identity, privacy and batch.
     * @return list<Post> Newly created updates.
     */
    private function appendToUpdates(array $items): array
    {
        $created = [];
        while ($items !== []) {
            $first = $items[0];
            $existing = $this->joinableUpdate($first);
            $post = $existing ?? $this->createAnnouncement($first);
            $room = self::MAX_UPLOAD_BATCH_ITEMS - (int) ($existing?->attachments_count ?? 0);
            $chunk = array_splice($items, 0, $room);
            if (count($chunk) === 1) {
                $this->attach($post, $first);
                if (! $existing && $first->canonical_post_id === null) {
                    // Alone, the item's discussion is its update's.
                    $first->forceFill(['canonical_post_id' => $post->id])->saveQuietly();
                }
            } else {
                $this->attachMany($post, $chunk);
            }

            if ($existing) {
                $this->releaseFirstItemDiscussion($post);
            } else {
                $this->copyPrivacy($post, $first);
                $created[] = $post;
            }
        }

        return $created;
    }

    /** @param list<Media> $items */
    private function attachMany(Post $post, array $items): void
    {
        $position = $this->nextPosition($post);
        $attachments = [];
        foreach ($items as $item) {
            $attachments[] = [
                'post_id' => $post->id, 'attachable_type' => $item->getMorphClass(),
                'attachable_id' => $item->getKey(), 'position' => $position++,
            ];
        }

        PostAttachment::query()->fillAndInsert($attachments);
        // These locked drafts have no prior canonical discussion to release.
        Media::whereKey(array_column($attachments, 'attachable_id'))->update(['announcement_post_id' => $post->id]);
    }

    private function nextPosition(Post $post): int
    {
        $max = $post->attachments()->max('position');

        return $max === null ? 0 : (int) $max + 1;
    }

    /**
     * An update this item can join: the same identity and privacy, still
     * shown, and holding an item from the same upload batch (below
     * MAX_UPLOAD_BATCH_ITEMS) or uploaded within BATCH_WINDOW_MINUTES of this
     * one (below MAX_BATCH_ITEMS).
     *
     * Never an update people have already discussed as one item's own
     * discussion: those comments must keep following that item's privacy,
     * which a shared update cannot once the item's privacy changes.
     */
    private function joinableUpdate(Media $media): ?Post
    {
        $uploadedAt = $media->created_at ?? now();
        $from = $uploadedAt->copy()->subMinutes(self::BATCH_WINDOW_MINUTES);
        $until = $uploadedAt->copy()->addMinutes(self::BATCH_WINDOW_MINUTES);

        $candidates = Post::query()
            ->select('posts.*')
            ->when($media->upload_batch !== null, fn ($query) => $query->selectSub(
                fn ($same) => $same->selectRaw('1')
                    ->from('media')
                    ->whereColumn('media.announcement_post_id', 'posts.id')
                    ->where('media.id', '!=', $media->id)
                    ->whereNull('media.deleted_at')
                    ->where('media.upload_batch', $media->upload_batch)
                    ->limit(1),
                'holds_same_batch',
            ))
            ->where('is_announcement', true)
            ->where('user_id', $media->user_id)
            ->where('character_id', $this->characterId($media))
            ->where('audience', $media->audience->value)
            ->where('discoverable', (bool) $media->discoverable)
            ->where('moderation_status', ModerationStatus::Approved->value)
            ->whereExists(fn ($items) => $items->selectRaw('1')
                ->from('media')
                ->whereColumn('media.announcement_post_id', 'posts.id')
                ->where('media.id', '!=', $media->id)
                ->whereNull('media.deleted_at')
                ->where(fn ($near) => $near
                    ->whereBetween('media.created_at', [$from, $until])
                    ->when($media->upload_batch !== null, fn ($same) => $same->orWhere('media.upload_batch', $media->upload_batch))))
            ->withCount('attachments')
            ->orderByDesc('id')
            ->limit(5)
            ->lockForUpdate()
            ->get();

        return $candidates->first(fn (Post $post): bool => $post->attachments_count < ($post->getAttribute('holds_same_batch') !== null ? self::MAX_UPLOAD_BATCH_ITEMS : self::MAX_BATCH_ITEMS)
            && $this->privacyMatches($post, $media)
            && ! $this->isDiscussedAsOneItem($post));
    }

    private function isDiscussedAsOneItem(Post $post): bool
    {
        return $post->comments()->exists()
            && Media::withTrashed()->where('canonical_post_id', $post->id)->exists();
    }

    /**
     * The other items an update currently shows.
     *
     * @return Collection<int, Media>
     */
    private function otherItems(Post $post, Media $media): Collection
    {
        $ids = $post->attachments()
            ->where('attachable_type', $media->getMorphClass())
            ->where('attachable_id', '!=', $media->getKey())
            ->pluck('attachable_id');

        return Media::withTrashed()->whereIn('id', $ids)->get();
    }

    private function privacyMatches(Post $post, Media $media): bool
    {
        if ($post->audience !== $media->audience
            || (bool) $post->discoverable !== (bool) $media->discoverable
            || ($post->character_id === null ? null : (int) $post->character_id) !== $this->characterId($media)) {
            return false;
        }

        if ($media->audience !== Audience::SpecificPeople) {
            return true;
        }

        $postMembers = $post->audienceMembers()->pluck('user_id')->map('intval')->sort()->values()->all();
        $mediaMembers = $media->audienceMembers()->pluck('user_id')->map('intval')->sort()->values()->all();

        return $postMembers === $mediaMembers;
    }

    /** @return HasMany<PostAttachment, Post> */
    private function attachmentQuery(Post $post, Media $media)
    {
        return $post->attachments()
            ->where('attachable_type', $media->getMorphClass())
            ->where('attachable_id', $media->getKey());
    }

    private function attach(Post $post, Media $media): void
    {
        $post->attachments()->create([
            'attachable_type' => $media->getMorphClass(),
            'attachable_id' => $media->getKey(),
            'position' => $this->nextPosition($post),
        ]);
        // Quietly: these links are this service's own bookkeeping, and a
        // saved event would re-enter synchronization half way through.
        $media->forceFill(['announcement_post_id' => $post->id])->saveQuietly();
    }

    /**
     * Take an item out of its update. While it stays in the batch (it was
     * rejected, hidden or removed for now) it keeps its links, so approving it
     * again puts it back where it was. Leaving for good, its discussion stays
     * with the update if the two were one; the item starts its own later.
     */
    private function detach(Post $post, Media $media, bool $keepBatch): void
    {
        $this->attachmentQuery($post, $media)->delete();
        if ($keepBatch) {
            return;
        }

        $attributes = ['announcement_post_id' => null];
        if ((int) $media->canonical_post_id === $post->id) {
            $attributes['canonical_post_id'] = null;
        }
        $media->forceFill($attributes)->saveQuietly();
    }

    /**
     * The first item of an update took the update as its discussion. Once a
     * second joins, the update speaks for the batch, so the first item gets a
     * thread of its own. (An update already commented on as one item's
     * discussion is never joined; see joinableUpdate.)
     */
    private function releaseFirstItemDiscussion(Post $post): void
    {
        Media::query()
            ->where('announcement_post_id', $post->id)
            ->where('canonical_post_id', $post->id)
            ->update(['canonical_post_id' => null]);
    }

    /**
     * The item's own discussion (a feed-hidden post) mirrors its privacy, as
     * before batching. Its update is synchronized separately.
     */
    private function synchronizeOwnDiscussion(Media $media): void
    {
        if ($media->canonical_post_id === null || (int) $media->canonical_post_id === (int) $media->announcement_post_id) {
            return;
        }

        $existing = Post::withTrashed()->lockForUpdate()->find($media->canonical_post_id);
        if (! $existing instanceof Post || $existing->trashed()) {
            $media->forceFill(['canonical_post_id' => null])->saveQuietly();

            return;
        }

        if ($existing->is_feed_hidden && ! $existing->is_announcement) {
            $this->isDiscussionAvailable($media) ? $this->copyPrivacy($existing, $media) : $this->hide($existing);
        }
    }

    /**
     * The common last-moment gate used by creation, synchronization, and queued
     * notification fan-out.
     */
    public function isPublishable(Media|Story $content): bool
    {
        if ($content->trashed()
            || ! (bool) $content->announce_on_approval
            || ! $content->isApprovedContent()) {
            return false;
        }

        if ($content instanceof Media) {
            // An upload waiting for Submit is never announced, whatever else it says.
            return $content->purpose === MediaPurpose::Gallery && $content->isReady() && $content->isSubmitted();
        }

        return $content->status === StoryStatus::Published
            && ! $this->ownerUsesSeparatePersona($content);
    }

    private function isDiscussionAvailable(Media|Story $content): bool
    {
        if ($content->trashed() || ! $content->isApprovedContent()) {
            return false;
        }

        return $content instanceof Media
            ? $content->purpose === MediaPurpose::Gallery && $content->isReady()
            : $content->status === StoryStatus::Published;
    }

    public function copyPrivacy(Post $post, Media|Story $content): void
    {
        $attributes = [
            'audience' => $content->audience,
            'discoverable' => (bool) $content->discoverable,
            'character_id' => $this->characterId($content),
        ];
        if (! $post->isRejected()) {
            $attributes['moderation_status'] = ModerationStatus::Approved;
        }
        $post->forceFill($attributes)->save();

        $post->syncAudienceMembers(
            $content->audience === Audience::SpecificPeople
                ? $content->audienceMembers()->pluck('user_id')->map('intval')->all()
                : [],
        );
    }

    private function characterId(Media|Story $content): ?int
    {
        if ($content instanceof Media) {
            return $content->character_id !== null ? (int) $content->character_id : null;
        }

        // Story privacy has no persona context in HasPrivacyPolicy. A persona
        // byline here would apply Followers/Mutuals to a different follow scope
        // than the attached story, so stories announce as their owning account.
        return null;
    }

    private function hide(Post $post): void
    {
        if (! $post->isPendingReview() && ! $post->isRejected()) {
            $post->forceFill(['moderation_status' => ModerationStatus::Pending])->save();
        }
    }

    /**
     * Story privacy is account-scoped, but a Separate owner persona deliberately
     * hides that account in public presentation. Until posts can carry distinct
     * byline and privacy identities, announcing it as the account would leak the
     * private owner relationship.
     */
    private function ownerUsesSeparatePersona(Story $story): bool
    {
        $ownerAuthor = $story->authors()
            ->where('user_id', $story->user_id)
            ->where('role', StoryAuthor::ROLE_OWNER)
            ->where('status', StoryAuthor::STATUS_ACCEPTED)
            ->first();

        if (! $ownerAuthor instanceof StoryAuthor) {
            return true;
        }

        if ($ownerAuthor->character_id === null) {
            return false;
        }

        $character = Character::withTrashed()->find($ownerAuthor->character_id);

        return $character === null || ! $character->is_linked;
    }
}
