<?php

namespace App\Http\Controllers;

use App\Enums\MediaPurpose;
use App\Enums\ModerationStatus;
use App\Enums\RestrictionCapability;
use App\Enums\StoryStatus;
use App\Http\Requests\Media\ExplorePageRequest;
use App\Http\Requests\Media\ListMediaRequest;
use App\Models\Character;
use App\Models\InterestRating;
use App\Models\Media;
use App\Models\Story;
use App\Models\User;
use App\Services\Favorites\FavoriteService;
use App\Services\Media\MediaResponseService;
use App\Services\Media\PhotoVersionGroups;
use App\Services\Moderation\RestrictionGate;
use App\Services\SettingsService;
use App\Support\CharacterPresenter;
use App\Support\MediaFilter;
use App\Support\MuteGraph;
use App\Support\PaginationMeta;
use App\Support\StoryPresenter;
use App\Support\UserPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Cross-user media exploration. This is the privacy-aware counterpart to the
 * owner's library: it lists media uploaded by *anyone*, but only rows the viewer
 * is allowed to discover.
 *
 * The discovery filters (type, interests) and the response shape are shared with
 * {@see MediaController} via {@see MediaFilter} and {@see MediaResponseService};
 * the only thing that differs here is the base scoping — `discoverable`
 * (strictly any-user visibility, with no owner or admin exception) intersected
 * with approved moderation. Keeping that intersection in one query is what makes
 * the privacy rule auditable as search/exploration grows.
 */
class ExploreController extends Controller
{
    public function __construct(
        private readonly MediaResponseService $responder,
        private readonly FavoriteService $favorites,
        private readonly RestrictionGate $restrictions,
        private readonly SettingsService $settings,
        private readonly PhotoVersionGroups $versions,
    ) {}

    /**
     * The exploration page (later pages are fetched client-side from the APIs).
     * The URL carries the view state (tab, type, interests; see
     * {@see ExplorePageRequest}), so the server-rendered first pages match a
     * shared link or a Back navigation.
     */
    public function page(ExplorePageRequest $request): View
    {
        // Explore opens pre-filtered to the viewer's own interests unless the
        // link names a selection; `interests=` (an explicit empty selection)
        // browses everything. Seeding the request keeps the server-rendered
        // first pages on the filter the client shows.
        $defaultInterestIds = $this->defaultInterestIds($request->user());
        $interestIds = $request->interestSelection() ?? $defaultInterestIds;
        $request->merge(['interest_ids' => $interestIds]);

        return view('user.explore', ['initialData' => [
            'explore' => [
                'media' => $this->mediaPayload($request),
                'stories' => $this->storiesPayload($request),
                'personas' => $this->personasPayload($request),
                'default_interest_ids' => $defaultInterestIds,
                // The selection applied above, with unknown ids already dropped.
                'interest_ids' => $interestIds,
                'include_own' => $request->user()?->explore_include_own !== false,
            ],
        ]]);
    }

    /**
     * The viewer's own rated interests (level > 0), used as the default Explore
     * filter. Empty when the viewer has rated nothing — Explore then shows
     * everything rather than a blank page.
     *
     * @return list<int>
     */
    private function defaultInterestIds(?User $user): array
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
     * List media discoverable by the current viewer, newest first, paginated.
     */
    public function apiIndex(ListMediaRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            ...$this->mediaPayload($request),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function mediaPayload(Request $request): array
    {
        $viewer = $request->user();
        $showUploader = $this->settings->exploreShowsUploader();

        $query = Media::query()
            ->where('purpose', MediaPurpose::Gallery->value)
            ->discoverable($viewer)
            ->moderationStatus(ModerationStatus::Approved)
            ->where('upload_status', 'ready')
            // Hide media owned by deactivated, disabled, or deleted accounts.
            // whereHas respects the User soft-delete scope, so trashed owners
            // drop out too; active() covers deactivated + disabled.
            ->whereHas('user', fn ($q) => $q->active())
            ->with($showUploader
                ? ['interests', 'user.profilePicture', 'character.profilePicture']
                : ['interests']);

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
            MuteGraph::excludeMutedIdentities(
                $query,
                $viewer->id,
                'media.user_id',
                'media.character_id',
            );
        }

        $visible = MediaFilter::fromRequest($request)->applyTo($query);
        // Versions of one photo from different uploaders share a card. Every
        // filter above runs first, so a version this viewer cannot see never
        // picks the card, its image or its count.
        $paginator = $this->versions->collapseExplore($visible)
            ->latest()
            ->paginate((int) config('media.page_size', 24));

        $page = $this->responder->visitorPage($paginator);
        $versions = $this->versions->exploreVersions($visible, $paginator->getCollection());
        if ($showUploader) {
            $page = $this->withUploaders($page, $paginator->items(), $viewer);
        }
        $page = $this->withVersions($page, $versions, $showUploader, $viewer);

        return $this->favorites->annotateListing($page, $viewer, 'media');
    }

    /**
     * How many versions a card stands for, and with bylines on who shared the
     * best of them, each named as {@see self::uploader()} names one item.
     *
     * @param  array<string, mixed>  $page
     * @param  array<int, array{count: int, ids: list<int>}>  $versions
     * @return array<string, mixed>
     */
    private function withVersions(array $page, array $versions, bool $showUploader, ?User $viewer): array
    {
        if ($versions === []) {
            return $page;
        }
        $media = $showUploader
            ? Media::query()->whereIn('id', array_merge(...array_column($versions, 'ids')))
                ->with(['user.profilePicture', 'character.profilePicture'])->get()->keyBy('id')
            : collect();
        $page['data'] = array_map(function (array $item) use ($versions, $media, $showUploader, $viewer): array {
            $group = $versions[$item['id']] ?? null;
            if ($group === null) {
                return $item;
            }
            $summary = ['count' => $group['count']];
            if ($showUploader) {
                $uploaders = [];
                foreach ($group['ids'] as $id) {
                    $version = $media->get($id);
                    $byline = $version instanceof Media ? $this->uploader($version, $viewer) : null;
                    if ($byline !== null) {
                        $uploaders[$byline['href']] ??= $byline;
                    }
                }
                $summary['uploaders'] = array_values($uploaders);
            }

            return $item + ['versions' => $summary];
        }, $page['data']);

        return $page;
    }

    /**
     * Name who shared each item. Media shared as a persona names the persona
     * and links to it, never the account behind it: a Separate persona's
     * owner must stay private, and a Linked persona is still the identity the
     * owner chose to share as.
     *
     * @param  array<string, mixed>  $page
     * @param  array<int, Media>  $items
     * @return array<string, mixed>
     */
    private function withUploaders(array $page, array $items, ?User $viewer): array
    {
        $uploaders = [];
        foreach ($items as $media) {
            $uploaders[$media->id] = $this->uploader($media, $viewer);
        }

        $page['data'] = array_map(
            fn (array $item): array => $item + ['byline' => $uploaders[$item['id']] ?? null],
            $page['data'],
        );

        return $page;
    }

    /**
     * @return array{display_name: string, avatar_url: ?string, avatar_crop: ?array<string, float>, href: string, is_self: bool}|null
     */
    private function uploader(Media $media, ?User $viewer): ?array
    {
        $isSelf = $viewer instanceof User && $media->user_id === $viewer->id;
        $character = $media->character;
        if ($character instanceof Character) {
            return [
                'display_name' => $character->display_name,
                ...UserPresenter::picture($character->profilePicture, $this->responder, $viewer),
                'href' => route('characters.view', ['ulid' => $character->ulid], false),
                'is_self' => $isSelf,
            ];
        }

        // A persona that no longer loads (deleted) must not fall back to
        // naming the account: that would unmask a Separate persona's owner.
        $owner = $media->user;
        if ($media->character_id !== null || ! $owner instanceof User) {
            return null;
        }

        return [
            'display_name' => $owner->display_name ?: $owner->name,
            ...UserPresenter::avatar($owner, $this->responder, $viewer),
            'href' => $isSelf ? route('me', [], false) : route('users.profile', $owner, false),
            'is_self' => $isSelf,
        ];
    }

    /**
     * List published, approved stories discoverable by the current viewer.
     */
    public function apiStories(ListMediaRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            ...$this->storiesPayload($request),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function storiesPayload(Request $request): array
    {
        $interestIds = array_values(array_unique(array_map(
            'intval',
            (array) $request->input('interest_ids', []),
        )));

        $query = Story::query()
            ->where('status', StoryStatus::Published->value)
            ->discoverable($request->user())
            ->moderationStatus(ModerationStatus::Approved)
            ->whereHas('user', fn ($q) => $q->active())
            ->with(['user', 'interests', 'authors.user', 'authors.character'])
            ->withCount('nodes')
            ->withAnyInterest($interestIds)
            ->latest('published_at')
            ->latest('id');

        if ($request->user() instanceof User) {
            MuteGraph::excludeMutedStoryAuthors($query, $request->user()->id);
        }

        $paginator = $query->paginate((int) config('media.page_size', 24));

        return $this->favorites->annotateListing([
            'data' => collect($paginator->items())
                ->map(fn (Story $story): array => StoryPresenter::discoverableView($story))
                ->values()
                ->all(),
            'meta' => PaginationMeta::from($paginator),
        ], $request->user(), 'story');
    }

    /**
     * List personas discoverable by the current viewer.
     */
    public function apiPersonas(ListMediaRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            ...$this->personasPayload($request),
        ]);
    }

    /**
     * Discoverable personas: strictly the Everyone audience, opted into
     * discovery, with an active + approved owner — `discoverable = false`
     * means the persona page is direct-link-only and never listed here. The
     * interest filter matches only a persona's *own* ratings: an inheriting
     * persona has no rows of its own, which is deliberate — matching through
     * inheritance would surface the owner's interest fingerprint on a
     * pseudonymous card.
     *
     * @return array<string, mixed>
     */
    private function personasPayload(Request $request): array
    {
        $interestIds = array_values(array_unique(array_map(
            'intval',
            (array) $request->input('interest_ids', []),
        )));

        $query = Character::query()
            ->discoverable($request->user())
            ->whereHas('user', fn ($q) => $q->active()->whereNotNull('approved_at'))
            ->with('profilePicture')
            ->when($interestIds !== [], fn ($q) => $q->whereHas(
                'interestRatings',
                fn ($ratings) => $ratings->where('level', '>', 0)->whereIn('interest_id', $interestIds),
            ))
            ->latest()
            ->latest('id');

        if ($request->user() instanceof User) {
            MuteGraph::excludeMutedIdentities(
                $query,
                $request->user()->id,
                'characters.user_id',
                'characters.id',
            );
        }

        $paginator = $query->paginate((int) config('media.page_size', 24));
        $viewer = $request->user();

        return $this->favorites->annotateListing([
            'data' => collect($paginator->items())
                ->map(fn (Character $character): array => CharacterPresenter::publicCard($character, $this->responder, $viewer))
                ->values()
                ->all(),
            'meta' => PaginationMeta::from($paginator),
        ], $viewer, 'character');
    }
}
