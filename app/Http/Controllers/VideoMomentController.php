<?php

namespace App\Http\Controllers;

use App\Enums\MediaPurpose;
use App\Enums\RestrictionCapability;
use App\Http\Requests\Media\StoreVideoMomentRequest;
use App\Http\Requests\Media\UpdateVideoMomentRequest;
use App\Http\Requests\Media\UseMomentAsCoverRequest;
use App\Models\Media;
use App\Models\User;
use App\Models\VideoMoment;
use App\Services\Media\VideoMomentService;
use App\Services\Moderation\RestrictionGate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Saved frames of a gallery video. Everyone who can watch the video may save
 * moments and see shared ones; images are served per viewer (see
 * VideoMomentService::imageBytes).
 */
class VideoMomentController extends Controller
{
    /** Page size for the moments list. */
    private const PAGE_SIZE = 100;

    public function __construct(
        private readonly VideoMomentService $moments,
        private readonly RestrictionGate $restrictions,
    ) {}

    public function index(Request $request, string $ulid): JsonResponse
    {
        $viewer = $this->viewer($request);
        $video = $this->findVideo($viewer, $ulid);
        $page = $this->moments->visibleTo($video, $viewer)
            ->with(['user.profilePicture', 'character.profilePicture', 'media:id,user_id'])
            ->orderBy('time_ms')->orderBy('id')
            ->cursorPaginate(self::PAGE_SIZE);

        return response()->json([
            'success' => true,
            'data' => collect($page->items())->map(fn (VideoMoment $m): array => $this->moments->present($m, $video, $viewer))->values(),
            'next_cursor' => $page->nextCursor()?->encode(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(StoreVideoMomentRequest $request, string $ulid): JsonResponse
    {
        $viewer = $this->viewer($request);
        $video = $this->findVideo($viewer, $ulid);
        $result = $this->moments->create(
            $video,
            $viewer,
            (int) $request->validated('time_ms'),
            $request->caption(),
            (string) $request->validated('visibility'),
            (bool) $request->validated('wants_provisional', false) ? (int) $request->validated('capture_bytes') : null,
        );
        $result['moment']->load(['user.profilePicture', 'character.profilePicture']);

        return response()->json([
            'success' => true,
            'data' => $this->moments->present($result['moment'], $video, $viewer),
            'provisional_upload' => $result['provisional_upload'],
        ], 201);
    }

    public function completeProvisional(Request $request, VideoMoment $moment): JsonResponse
    {
        [$viewer, $video] = $this->authorizeMoment($request, $moment, authorOnly: true);
        $this->moments->completeProvisional($moment);

        return response()->json(['success' => true, 'data' => $this->moments->present($moment->refresh(), $video, $viewer)]);
    }

    public function update(UpdateVideoMomentRequest $request, VideoMoment $moment): JsonResponse
    {
        [$viewer, $video] = $this->authorizeMoment($request, $moment, authorOnly: true);
        $changes = $request->validated();
        if (array_key_exists('caption', $changes)) {
            $caption = is_string($changes['caption']) ? trim($changes['caption']) : '';
            $changes['caption'] = $caption === '' ? null : $caption;
        }
        $moment->forceFill($changes)->save();

        return response()->json(['success' => true, 'data' => $this->moments->present($moment, $video, $viewer)]);
    }

    public function retry(Request $request, VideoMoment $moment): JsonResponse
    {
        [$viewer, $video] = $this->authorizeMoment($request, $moment, authorOnly: true);
        $this->moments->retry($moment, $video);

        return response()->json(['success' => true, 'data' => $this->moments->present($moment, $video, $viewer)]);
    }

    public function destroy(Request $request, VideoMoment $moment): JsonResponse
    {
        [$viewer, $video] = $this->authorizeMoment($request, $moment, authorOnly: false);
        // Authors remove their own; uploaders curate moments on their video.
        abort_unless($moment->user_id === $viewer->id || $video->user_id === $viewer->id || $viewer->isAdmin(), 403, __('You cannot remove this moment.'));
        $this->moments->delete($moment);

        return response()->json(['success' => true]);
    }

    public function image(Request $request, VideoMoment $moment, string $variant): Response
    {
        [$viewer] = $this->authorizeMoment($request, $moment, authorOnly: false);
        $bytes = $this->moments->imageBytes($moment, $viewer, $variant === 'thumb');
        abort_if($bytes === null, 404, __('Not found.'));

        // A storage redirect would grant access even after the source
        // video's audience changed. Reauthorize every image request.
        return response($bytes, 200, [
            'Content-Type' => str_starts_with($bytes, 'RIFF') ? 'image/webp' : 'image/jpeg',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    public function useAsCover(UseMomentAsCoverRequest $request, string $ulid): JsonResponse
    {
        $viewer = $this->viewer($request);
        $video = $this->findVideo($viewer, $ulid);
        abort_unless(Gate::allows('update', $video) && $video->isApprovedContent(), 403, __('Only the uploader can change the cover.'));
        $moment = $this->moments->visibleTo($video, $viewer, includeCopies: false)->where('ulid', (string) $request->validated('moment'))->first();
        abort_unless($moment instanceof VideoMoment, 404, __('Not found.'));
        $this->moments->useAsCover($video, $moment);

        return response()->json(['success' => true]);
    }

    private function viewer(Request $request): User
    {
        $viewer = $request->user();
        abort_unless($viewer instanceof User, 401);

        return $viewer;
    }

    private function findVideo(User $viewer, string $ulid): Media
    {
        return $this->authorizeVideo($viewer, Media::query()->where('ulid', $ulid)->first());
    }

    private function authorizeVideo(User $viewer, ?Media $video): Media
    {
        abort_unless($video instanceof Media && $video->purpose === MediaPurpose::Gallery
            && $video->type->isVideo() && ! $video->trashed() && ! $video->isRejected(), 404, __('Not found.'));
        $this->authorizeOr404('view', $video);
        if ($video->user_id !== $viewer->id && $this->restrictions->denies($viewer, RestrictionCapability::MediaView)) {
            abort(403, __('Your account is restricted from viewing media.'));
        }

        return $video;
    }

    /**
     * A moment is reachable only through its video's access and the moments
     * visibility rules; anything else answers 404.
     *
     * @return array{0: User, 1: Media}
     */
    private function authorizeMoment(Request $request, VideoMoment $moment, bool $authorOnly): array
    {
        $viewer = $this->viewer($request);
        $video = $this->authorizeVideo($viewer, $moment->media);
        abort_unless($this->moments->visibleTo($video, $viewer, includeCopies: false)->whereKey($moment->id)->exists(), 404, __('Not found.'));
        abort_if($authorOnly && $moment->user_id !== $viewer->id, 403, __('Only the author can change this moment.'));

        return [$viewer, $video];
    }
}
