<?php

namespace App\Services\Events;

use App\Models\EventMediaPin;
use App\Models\Media;
use App\Models\User;
use App\Services\Favorites\FavoriteService;
use App\Support\InstanceFeatures;
use Illuminate\Support\Collection;

/**
 * Event media as every listing returns it. The per-viewer facts are looked up
 * once for the whole page. Callers have already decided what the viewer sees.
 */
final class EventMediaItems
{
    public function __construct(
        private readonly EventPresenter $presenter,
        private readonly FavoriteService $favorites,
        private readonly EventPhotoVersions $photoVersions,
        private readonly EventDiscussions $discussions,
    ) {}

    /**
     * @param  Collection<int, Media>  $media
     * @param  string|null  $exceptHide  The viewer's hide of an item that is being shown once
     * @return list<array<string, mixed>>
     */
    public function present(User $viewer, Collection $media, bool $resolveHls = false, ?string $exceptHide = null): array
    {
        if ($media->isEmpty()) {
            return [];
        }
        $ids = $media->pluck('id')->all();
        $counts = $this->discussions->counts($viewer, $media);
        $versions = $this->photoVersions->summaries($viewer, $media, exceptHide: $exceptHide);
        $saved = $viewer->libraryItems()->whereIn('media_id', $ids)->pluck('ulid', 'media_id');
        $favorited = InstanceFeatures::enabled('favorites')
            ? array_flip($this->favorites->favoritedIdsFor($viewer, 'media', $ids)) : [];
        $pinnedIn = EventMediaPin::query()->whereIn('media_id', $ids)->pluck('event_id', 'media_id');

        return $media->map(fn (Media $item): array => $this->presenter->media($item, $viewer, isset($favorited[$item->id]),
            resolveHls: $resolveHls, libraryItemUlid: $saved[$item->id] ?? null, photoVersions: $versions[$item->id] ?? null,
            discussionCount: $counts[$item->id] ?? null,
            pinned: isset($pinnedIn[$item->id]) && $pinnedIn[$item->id] === $item->event_id))->values()->all();
    }
}
