<?php

namespace App\Services\Events;

use App\Enums\Audience;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Support\InstanceFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Each original owns its roots and replies. A group is a viewer-specific
 * projection, so splitting or regrouping versions never rewrites a comment.
 */
final class EventDiscussions
{
    public function __construct(private readonly EventPhotoVersions $versions, private readonly EventAccess $access) {}

    /** @return Builder<Media> */
    private function visible(User $viewer): Builder
    {
        // Even uploaders must still belong to the event to see discussions.
        return $this->versions->publishedMedia($viewer)
            ->whereHas('event', fn (Builder $events) => $this->access->visibleTo($events, $viewer)->where('discussions_enabled', true));
    }

    public function anchor(User $viewer, string $ulid, bool $lock = false): Media
    {
        $query = $this->visible($viewer)->where('ulid', $ulid);

        return ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
    }

    private function grouped(Media $item): bool
    {
        return $item->type === MediaType::Photo && EventPhotoVersions::supportsMime($item->mime_type);
    }

    /** @return Collection<int, Post> keyed by post id */
    public function posts(User $viewer, Media $anchor): Collection
    {
        $ids = $this->grouped($anchor)
            ? $this->versions->inGroup($this->versions->visiblePhotos($viewer), $anchor)->select('media.id')
            : [$anchor->id];

        return Post::query()->whereIn('event_media_id', $ids)->where('moderation_status', ModerationStatus::Approved)
            ->orderBy('id')->get()->keyBy('id');
    }

    /** Caller holds the media row lock. Never copy event privacy onto a feed post. */
    public function rootPost(Media $anchor): Post
    {
        $post = Post::withTrashed()->where('event_media_id', $anchor->id)->first();
        if ($post !== null) {
            abort_unless(! $post->trashed() && $post->isApprovedContent(), 404);

            return $post;
        }

        $post = new Post([
            'user_id' => $anchor->user_id, 'ulid' => (string) Str::ulid(),
            'body' => 'Discuss this media.', 'audience' => Audience::SpecificPeople,
            'discoverable' => false, 'is_feed_hidden' => true, 'is_announcement' => false,
        ]);
        $post->event_media_id = $anchor->id;
        $post->moderation_status = ModerationStatus::Approved;
        $post->save();

        return $post;
    }

    private function key(Media $item): string
    {
        return $this->grouped($item)
            ? $item->event_id.':'.($item->version_group_ulid === null ? $item->user_id : 0).':'.EventPhotoVersions::groupKey($item)
            : 'item:'.$item->id;
    }

    /** @param Collection<int, Media> $items
     * @return array<int, int> Missing entries mean the composer is unavailable.
     */
    public function counts(User $viewer, Collection $items): array
    {
        if (! InstanceFeatures::enabled('discussions')) {
            return [];
        }
        $eligible = $items->filter(fn (Media $item) => $item->isReady() && $item->isApprovedContent()
            && $item->event?->discussions_enabled && $this->access->canView($viewer, $item->event));
        if ($eligible->isEmpty()) {
            return [];
        }
        $sources = $this->visible($viewer)->where(function (Builder $query) use ($eligible): void {
            $query->whereIn('media.id', $eligible->pluck('id'));
            foreach ($eligible as $item) {
                if ($this->grouped($item)) {
                    $query->orWhere(fn (Builder $group) => $this->versions->inGroup($group, $item));
                }
            }
        })->whereIn('media.id', Post::query()->select('event_media_id')->whereNotNull('event_media_id'))
            ->get(['id', 'type', 'mime_type', 'event_id', 'user_id', 'ulid', 'version_group_ulid', 'photo_group_ulid'])->keyBy('id');
        $totals = [];
        if ($sources->isNotEmpty()) {
            $posts = Post::query()->whereIn('event_media_id', $sources->keys())->where('moderation_status', ModerationStatus::Approved)
                ->withCount(['comments' => fn (Builder $comments) => $comments->threadVisibleTo($viewer)])->get();
            foreach ($posts as $post) {
                $key = $this->key($sources[$post->event_media_id]);
                $totals[$key] = ($totals[$key] ?? 0) + $post->comments_count;
            }
        }

        return $eligible->mapWithKeys(fn (Media $item) => [$item->id => $totals[$this->key($item)] ?? 0])->all();
    }
}
