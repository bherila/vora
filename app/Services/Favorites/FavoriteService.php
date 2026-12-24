<?php

namespace App\Services\Favorites;

use App\Enums\MediaPurpose;
use App\Enums\RestrictionCapability;
use App\Models\Character;
use App\Models\Favorite;
use App\Models\Media;
use App\Models\Post;
use App\Models\Story;
use App\Models\User;
use App\Services\Media\MediaResponseService;
use App\Services\Media\PdqImageService;
use App\Services\Moderation\RestrictionGate;
use App\Services\Privacy\ProfileGate;
use App\Support\HideGraph;
use App\Support\InstanceFeatures;
use App\Support\UserPresenter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Favorites are bookmarks that never widen access. This service owns the two
 * privacy-sensitive concerns: resolving a client-supplied {type,id} to a model,
 * and deciding whether a given viewer may see a favorited item — so a favorites
 * list only ever shows entries the viewer could already reach on their own.
 */
class FavoriteService
{
    /**
     * Client type keys → model classes. The stored favoritable_type uses each
     * model's getMorphClass() (which honours the morph map), so reads and writes
     * stay consistent regardless of these keys.
     *
     * @var array<string, class-string<Model>>
     */
    private const TYPES = [
        'media' => Media::class,
        'story' => Story::class,
        'post' => Post::class,
        'user' => User::class,
        'character' => Character::class,
    ];

    public function __construct(
        private readonly MediaResponseService $responder,
        private readonly ProfileGate $profileGate,
        private readonly RestrictionGate $restrictions,
    ) {}

    /**
     * Resolve a client {type,id} to its model, or null if the type is unknown or
     * the row does not exist.
     */
    public function resolve(string $type, int $id): ?Model
    {
        $class = self::TYPES[$type] ?? null;
        if ($class === null) {
            return null;
        }

        return $class::query()->find($id);
    }

    /**
     * May this viewer see this favoritable item? Delegates to the item's own
     * privacy policy (media/story/post) or audience rules (user/character), so a
     * favorite never bypasses privacy.
     */
    public function canViewerSee(User $viewer, Model $item): bool
    {
        $module = match (true) {
            $item instanceof Post => 'feed',
            $item instanceof Story => 'stories',
            $item instanceof Character => 'personas',
            $item instanceof User => 'galleries',
            default => null,
        };
        if (! InstanceFeatures::enabled('favorites') || ($module !== null && ! InstanceFeatures::enabled($module))) {
            return false;
        }

        if ($item instanceof Media
            && $item->user_id !== $viewer->id
            && $this->restrictions->denies($viewer, RestrictionCapability::MediaView)) {
            return false;
        }

        return match (true) {
            $item instanceof Media,
            $item instanceof Post,
            $item instanceof Story => Gate::forUser($viewer)->allows('view', $item),
            $item instanceof User => $this->canSeeUser($viewer, $item),
            $item instanceof Character => $item->isViewableBy($viewer),
            default => false,
        };
    }

    /**
     * The owner's favorites that the viewer may see, newest first, as uniform
     * card payloads. Entries the viewer cannot see are dropped entirely.
     *
     * @return list<array<string, mixed>>
     */
    public function visibleFor(User $owner, User $viewer): array
    {
        return $owner->favorites()
            ->with(['favoritable' => fn (MorphTo $relation) => $relation->morphWith([Media::class => ['event.members', 'user']])])
            ->latest()
            ->get()
            ->map(fn ($favorite): ?Model => $favorite->favoritable)
            ->filter()
            // A self-favorited Separate persona would otherwise correlate the
            // persona to its human through /users/{owner}/favorites. The owner
            // and admins retain their complete administrative view.
            ->filter(fn (Model $item): bool => ! (
                $item instanceof Character
                && ! $item->is_linked
                && $item->user_id === $owner->id
                && $viewer->id !== $owner->id
                && ! $viewer->isAdmin()
            ))
            ->filter(fn (Model $item): bool => $this->canViewerSee($viewer, $item))
            ->pipe(fn (Collection $items): Collection => $this->withoutHidden($items, $viewer))
            ->map(fn (Model $item): array => $this->present($item, $viewer))
            ->values()
            ->all();
    }

    /**
     * Media the viewer hid from their own view leaves their view of every
     * favorites list, their own included.
     *
     * @param  Collection<int, Model>  $items
     * @return Collection<int, Model>
     */
    private function withoutHidden(Collection $items, User $viewer): Collection
    {
        $ids = $items->filter(fn (Model $item): bool => $item instanceof Media)->map(fn (Model $item): int => (int) $item->getKey());
        if ($ids->isEmpty()) {
            return $items;
        }
        $hidden = HideGraph::onlyHidden(Media::query()->whereKey($ids->all()), $viewer->id)->pluck('media.id')->flip();

        return $items->reject(fn (Model $item): bool => $item instanceof Media && $hidden->has($item->id));
    }

    /**
     * The user who owns a favoritable item — its recipient for a "saved your
     * content" notification. A favorited user owns itself; media/story/post/
     * character all belong to their user.
     */
    public function ownerOf(Model $item): ?User
    {
        return match (true) {
            $item instanceof User => $item,
            $item instanceof Media,
            $item instanceof Post,
            $item instanceof Story,
            $item instanceof Character => $item->user,
            default => null,
        };
    }

    /**
     * How many users have favorited this item. An aggregate count only — it
     * names no one — so it is safe to show to anyone who can already see the
     * item.
     */
    public function countFor(Model $item): int
    {
        return Favorite::query()
            ->where('favoritable_type', $item->getMorphClass())
            ->where('favoritable_id', $item->getKey())
            ->count();
    }

    /**
     * Of the given ids for one favoritable type, the subset the viewer has
     * favorited — one query, so a listing can be annotated with a `favorited`
     * flag without an N+1.
     *
     * @param  list<int>  $ids
     * @return list<int>
     */
    public function favoritedIdsFor(?User $viewer, string $type, array $ids): array
    {
        $class = self::TYPES[$type] ?? null;
        if (! $viewer instanceof User || $class === null || $ids === []) {
            return [];
        }

        return Favorite::query()
            ->where('user_id', $viewer->id)
            ->where('favoritable_type', (new $class)->getMorphClass())
            ->whereIn('favoritable_id', $ids)
            ->pluck('favoritable_id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * Add a `favorited` flag to each row of a `{data, meta}` listing payload,
     * matched by row id. Rows must carry an integer `id`.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function annotateListing(array $payload, ?User $viewer, string $type): array
    {
        $rows = $payload['data'] ?? [];
        $ids = array_map(fn (array $row): int => (int) $row['id'], $rows);
        $favorited = array_flip($this->favoritedIdsFor($viewer, $type, $ids));

        $payload['data'] = array_map(
            fn (array $row): array => $row + ['favorited' => isset($favorited[(int) $row['id']])],
            $rows,
        );

        return $payload;
    }

    /**
     * A uniform card for any favoritable item. The optional viewer lets avatar
     * thumbnails honour moderation: an unreviewed profile picture is shown only
     * to its owner, matching {@see UserPresenter::pictureUrl}. display_crop is
     * the thumbnail's photo without its solid border
     * ({@see PdqImageService::displayCrop}), or null.
     *
     * @return array<string, mixed>
     */
    public function present(Model $item, ?User $viewer = null): array
    {
        return $this->card($item, $viewer) + ['display_crop' => null];
    }

    /**
     * @return array<string, mixed>
     */
    private function card(Model $item, ?User $viewer): array
    {
        return match (true) {
            $item instanceof Media => [
                'type' => 'media',
                'id' => $item->id,
                // Favorite cards are visitor-facing, even when they appear on
                // the saver's own profile. Client filenames can identify an
                // otherwise pseudonymous uploader, so use a neutral fallback.
                'label' => $item->title ?: __('Untitled media'),
                'subtitle' => $item->type->isVideo() ? __('Video') : __('Photo'),
                'href' => $item->purpose === MediaPurpose::Event ? "/events?media={$item->ulid}" : "/m/{$item->ulid}",
                ...$this->visitorMediaThumb($item),
            ],
            $item instanceof Story => [
                'type' => 'story',
                'id' => $item->id,
                'label' => $item->title,
                'subtitle' => __('Story'),
                'href' => "/s/{$item->ulid}",
                'thumbnail_url' => null,
            ],
            $item instanceof Post => [
                'type' => 'post',
                'id' => $item->id,
                'label' => Str::limit((string) $item->body, 80) ?: __('Feed post'),
                'subtitle' => __('Feed post'),
                'href' => "/p/{$item->ulid}",
                'thumbnail_url' => null,
            ],
            $item instanceof User => [
                'type' => 'user',
                'id' => $item->id,
                'label' => $item->display_name ?: $item->name,
                'subtitle' => __('Profile'),
                'href' => "/users/{$item->id}",
                ...$this->pictureThumb($item->profilePicture, $viewer),
            ],
            $item instanceof Character => [
                'type' => 'character',
                'id' => $item->id,
                'label' => $item->display_name,
                'subtitle' => __('Character'),
                'href' => "/c/{$item->ulid}",
                ...$this->pictureThumb($item->profilePicture, $viewer),
            ],
            default => [
                'type' => 'unknown',
                'id' => $item->getKey(),
                'label' => '',
                'subtitle' => '',
                'href' => '#',
                'thumbnail_url' => null,
            ],
        };
    }

    /**
     * @return array{thumbnail_url: ?string, thumbnail_url_fallback: ?string, display_crop: ?array<string, float>}
     */
    private function visitorMediaThumb(Media $media): array
    {
        $payload = $this->responder->visitorPreview($media);
        $url = $payload['thumbnail_url'];

        return $payload + ['display_crop' => $url !== null ? PdqImageService::displayCrop($media) : null];
    }

    /**
     * A profile picture as a card thumbnail, with its crop.
     *
     * @return array{thumbnail_url: ?string, display_crop: ?array<string, float>}
     */
    private function pictureThumb(?Media $picture, ?User $viewer): array
    {
        $avatar = UserPresenter::picture($picture, $this->responder, $viewer);

        return ['thumbnail_url' => $avatar['avatar_url'], 'display_crop' => $avatar['avatar_crop']];
    }

    private function canSeeUser(User $viewer, User $target): bool
    {
        return $target->approved_at !== null
            && $target->isActive()
            && $this->profileGate->canView($viewer, $target);
    }
}
