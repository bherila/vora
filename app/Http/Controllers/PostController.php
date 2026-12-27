<?php

namespace App\Http\Controllers;

use App\Enums\RestrictionCapability;
use App\Http\Requests\Post\ListPostAttachmentsRequest;
use App\Http\Requests\Post\StorePostRequest;
use App\Models\Post;
use App\Models\User;
use App\Services\Favorites\FavoriteService;
use App\Services\Media\MediaResponseService;
use App\Services\Moderation\RestrictionGate;
use App\Services\Post\PostService;
use App\Support\HideGraph;
use App\Support\InstanceFeatures;
use App\Support\PostPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class PostController extends Controller
{
    public function __construct(
        private readonly PostService $posts,
        private readonly MediaResponseService $mediaResponder,
        private readonly RestrictionGate $restrictions,
        private readonly FavoriteService $favorites,
    ) {}

    /**
     * A shareable single-post page (resolved client-side by ulid), mirroring the
     * media and story view pages. This is the URL notifications link to.
     */
    public function viewPage(Request $request, string $ulid): View
    {
        return view('posts.show', ['initialData' => [
            'postView' => $this->findByUlidPayload($request, $ulid),
        ]]);
    }

    /**
     * The current user's own posts, newest first.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $posts = Post::query()
            ->where('user_id', $user?->id)
            ->with(Post::listingRelations($user))->withCount(Post::attachmentCount($user))
            ->withEngagementCounts($user)
            ->latest()
            ->get();

        $saved = $this->savedPostIds($user, $posts->modelKeys());

        return response()->json([
            'success' => true,
            'data' => $posts->map(fn (Post $post): array => $this->present($post, $user, $saved))->values(),
        ]);
    }

    public function store(StorePostRequest $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $post = $this->posts->create(
            $user,
            $request->validated('body'),
            $request->audience(),
            $request->discoverable(),
            $request->attachmentsInput(),
            $request->audienceUserIds(),
            $request,
            $request->characterId(),
            $request->contextInterestId(),
        );

        $post->load(Post::listingRelations($user))->loadCount(Post::attachmentCount($user));

        return response()->json([
            'success' => true,
            'data' => $this->present($post, $user),
        ], 201);
    }

    /**
     * Resolve a shareable post by ulid, honouring audience + moderation.
     */
    public function showByUlid(Request $request, string $ulid): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->findByUlidPayload($request, $ulid),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function findByUlidPayload(Request $request, string $ulid): array
    {
        $post = Post::query()->where('ulid', $ulid)->withEngagementCounts($request->user())->first();
        $this->authorizeOr404('view', $post);

        $post->load(Post::listingRelations($request->user()))->loadCount(Post::attachmentCount($request->user()));

        return $this->present($post, $request->user());
    }

    /**
     * One page of a post's attachments, for an update holding more than the
     * first page its listing shows (one feed update per upload batch). The
     * post's own view policy gates the page; each attachment is then shown
     * only to a viewer who could open it on its own, as in the listing.
     */
    public function attachments(ListPostAttachmentsRequest $request, string $ulid): JsonResponse
    {
        $post = Post::query()->where('ulid', $ulid)->first();
        $this->authorizeOr404('view', $post);

        $viewer = $request->user();
        $attachments = $post->attachments();
        if ($viewer instanceof User) {
            HideGraph::excludeHiddenAttachments($attachments->getQuery(), $viewer->id);
        }
        $page = $attachments->with('attachable')
            ->paginate(Post::ATTACHMENT_PAGE_SIZE, ['*'], 'page', $request->page());

        return response()->json([
            'success' => true,
            'data' => PostPresenter::attachmentPage(
                $post,
                $page->items(),
                $viewer,
                canViewNonOwnedMedia: ! ($viewer instanceof User)
                    || ! $this->restrictions->denies($viewer, RestrictionCapability::MediaView),
                mediaResponder: $this->mediaResponder,
            ),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    /**
     * Saved post ids for the viewer as a lookup set, in one query; null when
     * there is no saved state to report (Favorites off, or no viewer).
     *
     * @param  list<int>  $ids
     * @return array<int, int>|null
     */
    private function savedPostIds(?User $viewer, array $ids): ?array
    {
        if (! InstanceFeatures::enabled('favorites') || ! $viewer instanceof User) {
            return null;
        }

        return array_flip($this->favorites->favoritedIdsFor($viewer, 'post', $ids));
    }

    /**
     * @param  array<int, int>|null|false  $saved  a listing's precomputed {@see savedPostIds()};
     *                                             false looks up this one post
     * @return array<string, mixed>
     */
    private function present(Post $post, ?User $viewer, array|null|false $saved = false): array
    {
        $saved = $saved === false ? $this->savedPostIds($viewer, [$post->id]) : $saved;

        return PostPresenter::view(
            $post,
            $viewer,
            $this->mediaResponder,
            canViewNonOwnedMedia: ! ($viewer instanceof User)
                || ! $this->restrictions->denies($viewer, RestrictionCapability::MediaView),
        ) + ($saved === null ? [] : ['favorited' => isset($saved[$post->id])]);
    }

    public function destroy(Request $request, Post $post): JsonResponse
    {
        $this->authorizeOr404('delete', $post);

        $post->delete();

        return response()->json(['success' => true, 'message' => __('Post deleted.')]);
    }
}
