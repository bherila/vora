<?php

namespace App\Http\Controllers;

use App\Http\Requests\Media\StoreMediaShareLinkRequest;
use App\Models\Media;
use App\Models\MediaShareLink;
use App\Models\User;
use App\Services\Media\ShareLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Creating, listing and revoking public share links from the media page.
 */
class MediaShareLinkController extends Controller
{
    public function __construct(private readonly ShareLinkService $links) {}

    public function index(Request $request, string $ulid): JsonResponse
    {
        $viewer = $this->viewer($request);
        $media = $this->media($ulid);

        return response()->json([
            'success' => true,
            'data' => $this->links->visibleLinks($viewer, $media)
                ->map(fn (MediaShareLink $link): array => $this->present($link, $viewer))
                ->values()
                ->all(),
            'meta' => [
                'can_create' => $this->links->canCreate($viewer, $media),
                'can_include_preview' => $this->links->canIncludePreview($viewer, $media),
                'can_include_live' => $this->links->canIncludeLive($viewer, $media),
                'expiry_days' => ShareLinkService::EXPIRY_DAYS,
                'default_expiry_days' => ShareLinkService::DEFAULT_EXPIRY_DAYS,
            ],
        ]);
    }

    public function store(StoreMediaShareLinkRequest $request, string $ulid): JsonResponse
    {
        $viewer = $this->viewer($request);
        $media = $this->media($ulid);

        if (! $this->links->canCreate($viewer, $media)) {
            return response()->json(['success' => false, 'message' => __('You cannot create a public link to this item.')], 403);
        }
        if ($this->links->activeCount($viewer, $media) >= ShareLinkService::MAX_ACTIVE_PER_ITEM
            || $this->links->activeCount($viewer) >= ShareLinkService::MAX_ACTIVE_PER_CREATOR) {
            return response()->json(['success' => false, 'message' => __('Revoke an existing link before creating another.')], 422);
        }

        $created = $this->links->create(
            $viewer, $media, (int) $request->validated('expires_in_days'),
            $request->boolean('include_live'), $request->boolean('include_preview'),
        );
        $link = $created['link']->setRelation('creator', $viewer);

        return response()->json(['success' => true, 'data' => $this->present($link, $viewer)], 201);
    }

    public function destroy(Request $request, string $linkUlid): JsonResponse
    {
        $viewer = $this->viewer($request);
        $link = MediaShareLink::query()->where('ulid', $linkUlid)->with(['media', 'creator'])->first();
        abort_unless($link instanceof MediaShareLink && $this->links->canRevoke($viewer, $link), 404, __('Not found.'));

        $this->links->revoke($link, $viewer);

        return response()->json(['success' => true, 'data' => $this->present($link->refresh()->load('creator'), $viewer)]);
    }

    private function viewer(Request $request): User
    {
        $viewer = $request->user();
        abort_unless($viewer instanceof User, 401);

        return $viewer;
    }

    private function media(string $ulid): Media
    {
        $media = Media::query()->where('ulid', $ulid)->first();
        $this->authorizeOr404('view', $media);
        abort_unless($media instanceof Media, 404, __('Not found.'));

        return $media;
    }

    /** @return array<string, mixed> */
    private function present(MediaShareLink $link, User $viewer): array
    {
        $mine = $link->created_by_user_id === $viewer->id;
        $creator = $link->creator;

        return [
            'ulid' => $link->ulid,
            // Only the creator can copy the link again.
            'url' => $mine && $link->isActive() ? route('share.show', ['token' => $link->token]) : null,
            'expires_at' => $link->expires_at->toIso8601String(),
            'revoked_at' => $link->revoked_at?->toIso8601String(),
            'active' => $link->isActive(),
            'include_live' => $link->include_live,
            'include_preview' => $link->include_preview,
            'view_count' => $link->view_count,
            'last_viewed_at' => $link->last_viewed_at?->toIso8601String(),
            'created_at' => $link->created_at?->toIso8601String(),
            'created_by' => [
                'display_name' => $creator instanceof User ? ($creator->display_name ?: __('Member')) : __('Former member'),
                'is_self' => $mine,
            ],
        ];
    }
}
