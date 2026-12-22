<?php

namespace App\Services\Media;

use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Enums\RestrictionCapability;
use App\Http\Requests\Media\ExplorePageRequest;
use App\Models\Interest;
use App\Models\InterestRating;
use App\Models\Media;
use App\Models\User;
use App\Services\Moderation\RestrictionGate;
use App\Support\HideGraph;
use App\Support\MediaFilter;
use App\Support\MuteGraph;
use Illuminate\Database\Eloquent\Builder;

/**
 * Explore's media listing for one viewer: the cards its Media tab shows, in
 * its order (newest first, ties by id).
 *
 * The Explore page and the single media page's Previous/Next both read
 * {@see self::cards()}, so a Previous/Next link opened from Explore only ever
 * leads to a card the viewer's own Explore view lists, in the same order.
 */
class ExploreMediaListing
{
    /** Longer than any `from` the Explore grid writes (100 interest ids of up to 15 digits fit easily). */
    private const MAX_FROM_LENGTH = 2000;

    public function __construct(
        private readonly RestrictionGate $restrictions,
        private readonly PhotoVersionGroups $versions,
    ) {}

    /**
     * Every row the viewer may discover with the filters applied, before
     * versions of one photo are collapsed into a card. No order, no eager loads.
     *
     * @return Builder<Media>
     */
    public function visible(?User $viewer, MediaFilter $filter): Builder
    {
        $query = Media::query()
            ->where('purpose', MediaPurpose::Gallery->value)
            ->discoverable($viewer)
            ->moderationStatus(ModerationStatus::Approved)
            ->where('upload_status', 'ready')
            // Hide media owned by deactivated, disabled, or deleted accounts.
            // whereHas respects the User soft-delete scope, so trashed owners
            // drop out too; active() covers deactivated + disabled.
            ->whereHas('user', fn ($q) => $q->active());

        if ($viewer instanceof User) {
            if ($this->restrictions->denies($viewer, RestrictionCapability::MediaView)) {
                // A viewer who may not see others' media still sees their own,
                // whatever their Explore preference says.
                $query->where('media.user_id', $viewer->id);
            } elseif ($viewer->explore_include_own === false) {
                // media.user_id is the owning account, so this also hides
                // media shared as any of the viewer's own personas.
                $query->where('media.user_id', '!=', $viewer->id);
            }
            MuteGraph::excludeMutedIdentities($query, $viewer->id, 'media.user_id', 'media.character_id');
            HideGraph::excludeHidden($query, $viewer->id);
        }

        return $filter->applyTo($query);
    }

    /**
     * One card per version group among $visible, as the Media tab lists them.
     * Versions of one photo from different uploaders share a card; every filter
     * runs first, so a version this viewer cannot see never picks the card.
     *
     * @param  Builder<Media>  $visible
     * @return Builder<Media>
     */
    public function cards(Builder $visible): Builder
    {
        return $this->versions->collapseExplore($visible);
    }

    /**
     * Newest first, ties by id, so pages and Previous/Next agree on one order.
     *
     * @param  Builder<Media>  $cards
     * @return Builder<Media>
     */
    public function ordered(Builder $cards): Builder
    {
        return $cards->orderByDesc('media.created_at')->orderByDesc('media.id');
    }

    /**
     * The viewer's own rated interests (level > 0), Explore's default filter.
     * Empty when the viewer has rated nothing: Explore then shows everything
     * rather than a blank page.
     *
     * @return list<int>
     */
    public function defaultInterestIds(?User $user): array
    {
        if ($user === null) {
            return [];
        }

        return InterestRating::query()
            ->where('user_id', $user->id)
            ->whereNull('character_id')
            ->where('level', '>', 0)
            ->pluck('interest_id')
            ->map(fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * The Explore Media view named by a media page's `from` (the Explore URL
     * its grid was showing), read as {@see ExplorePageRequest} reads the page's
     * own URL: `type` and `interests`, with no `interests` meaning the viewer's
     * own. Null when `from` names anything else, so the page falls back to the
     * owner's gallery. The return path is rebuilt from what was read, never
     * echoed.
     *
     * @return array{filter: MediaFilter, return_path: string}|null
     */
    public function context(mixed $from, User $viewer): ?array
    {
        if (! is_string($from) || $from === '' || strlen($from) > self::MAX_FROM_LENGTH) {
            return null;
        }
        $url = parse_url($from);
        if ($url === false || ($url['path'] ?? null) !== '/explore' || isset($url['scheme']) || isset($url['host'])) {
            return null;
        }
        parse_str($url['query'] ?? '', $params);
        $tab = $params['tab'] ?? null;
        if ($tab !== null && $tab !== 'media') {
            return null;
        }
        $type = $params['type'] ?? null;
        $type = in_array($type, ['photo', 'video'], true) ? $type : null;

        $query = [];
        if ($type !== null) {
            $query[] = 'type='.$type;
        }
        $interests = $params['interests'] ?? null;
        if (is_string($interests)) {
            $ids = ExplorePageRequest::parseInterestIds($interests);
            // Ids that no longer exist are dropped, as the Explore page drops them.
            $known = $ids === [] ? [] : Interest::query()->whereIn('id', $ids)->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $ids = array_values(array_filter($ids, fn (int $id): bool => in_array($id, $known, true)));
            $query[] = 'interests='.implode(',', $ids);
        } else {
            $ids = $this->defaultInterestIds($viewer);
        }

        return [
            'filter' => new MediaFilter($type === null ? null : MediaType::from($type), $ids),
            'return_path' => '/explore'.($query === [] ? '' : '?'.implode('&', $query)),
        ];
    }
}
