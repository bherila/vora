<?php

namespace App\Services\Profile;

use App\Models\Character;
use App\Models\FollowRequest;
use App\Models\User;
use App\Services\Media\MediaResponseService;
use App\Services\Privacy\ProfileGate;
use App\Services\Privacy\ViewAsContext;
use App\Support\BlockGraph;
use App\Support\FollowGraph;
use App\Support\MuteGraph;
use App\Support\PaginationMeta;
use App\Support\UserPresenter;
use Illuminate\Http\Request;

/**
 * One persona's follower list. GET /api/characters/{character}/followers and
 * the /c/{ulid}/followers page both go through this class, so they resolve the
 * same viewer, refuse the same viewers with the same generic 404, and return
 * the same rows.
 *
 * Followers include account followers when the persona is Linked; FollowGraph
 * owns that subsumption rule. Each requester appears once without exposing
 * which qualifying edge they used, and the oldest edge supplies followed_at
 * when both edge scopes exist.
 */
class PersonaFollowerList
{
    public const PER_PAGE = 30;

    public function __construct(
        private readonly ProfileGate $gate,
        private readonly MediaResponseService $mediaResponder,
        private readonly ViewAsContext $viewAs,
    ) {}

    /**
     * The viewer the list is built for: the signed-in account, or the owner's
     * view_as simulation. A persona the viewer may not see answers the same
     * generic 404 as a missing one, so this is never an existence oracle.
     */
    public function viewerFor(Request $request, Character $character): User
    {
        $character->loadMissing(['user', 'profilePicture']);
        $viewer = $this->viewAs->viewerFor($request, $character->user, $character);
        if (! $character->isViewableBy($viewer)) {
            abort(404, __('Not found.'));
        }

        return $viewer;
    }

    /**
     * @return array{
     *     count: int,
     *     viewer_is_following: bool,
     *     followers: list<array{follower: array<string, mixed>, followed_at: string|null}>,
     *     meta: array{current_page: int, last_page: int, per_page: int, total: int, has_more: bool}
     * }
     */
    public function page(Character $character, User $viewer, int $page = 1): array
    {
        $query = FollowGraph::followersOfIdentity($character->user_id, $character->id)
            // Public output must stay fail-closed even if a legacy/imported row
            // violates the write endpoints' self-follow rejection.
            ->where('requester_id', '!=', $character->user_id)
            ->whereHas('requester', fn ($query) => $query->active())
            ->whereNotExists(fn ($blocks) => BlockGraph::constrainDenied(
                $blocks,
                'follow_requests.requester_id',
                $viewer->id,
            ))
            ->whereNotExists(fn ($blocks) => BlockGraph::constrainHidden(
                $blocks,
                'follow_requests.requester_id',
                $viewer->id,
            ));

        MuteGraph::excludeMutedIdentities(
            $query,
            $viewer->id,
            'follow_requests.requester_id',
        );

        // One row per requester, dated by their oldest qualifying edge, so a
        // Linked persona's account-and-persona follower is listed (and
        // counted) once and pages never split or repeat a person.
        $paginator = $query
            ->select('requester_id')
            ->selectRaw('MIN(responded_at) as responded_at')
            ->groupBy('requester_id')
            ->orderByRaw('MIN(responded_at) asc')
            ->orderBy('requester_id')
            ->with([
                'requester:id,name,display_name,profile_audience,profile_picture_media_id',
                'requester.profilePicture',
            ])
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, $page));

        /** @var list<FollowRequest> $followers */
        $followers = $paginator->items();
        $requesters = collect($followers)->pluck('requester')->filter()->values();
        $canView = $this->gate->canViewMany($viewer, $requesters);

        return [
            'count' => $paginator->total(),
            'viewer_is_following' => FollowGraph::followsIdentity(
                $viewer->id,
                $character->user_id,
                $character->id,
            ),
            'followers' => array_map(function (FollowRequest $followRequest) use ($canView, $viewer): array {
                $follower = $followRequest->requester;
                $visible = $follower instanceof User && ($canView[$follower->id] ?? false);

                return [
                    'follower' => [
                        'id' => $follower?->id,
                        'display_name' => $follower?->display_name ?: $follower?->name,
                        ...UserPresenter::avatar($follower, $this->mediaResponder, $viewer),
                        'restricted' => ! $visible,
                    ],
                    'followed_at' => $followRequest->responded_at?->toIso8601String(),
                ];
            }, $followers),
            'meta' => PaginationMeta::from($paginator),
        ];
    }
}
