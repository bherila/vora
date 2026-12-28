<?php

namespace App\Http\Controllers;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Enums\ModerationStatus;
use App\Enums\RestrictionCapability;
use App\Enums\SiteFeature;
use App\Exceptions\UploadDestinationUnavailable;
use App\Http\Requests\Media\AbortMultipartMediaUploadRequest;
use App\Http\Requests\Media\BulkMediaRequest;
use App\Http\Requests\Media\BulkUpdateMediaRequest;
use App\Http\Requests\Media\CompleteMediaUploadRequest;
use App\Http\Requests\Media\CompleteMultipartMediaUploadRequest;
use App\Http\Requests\Media\InitMultipartMediaUploadRequest;
use App\Http\Requests\Media\ListOwnMediaRequest;
use App\Http\Requests\Media\PresignMultipartMediaPartsRequest;
use App\Http\Requests\Media\StoreMediaRequest;
use App\Http\Requests\Media\UpdateMediaRequest;
use App\Models\Character;
use App\Models\Favorite;
use App\Models\Media;
use App\Models\MediaPlaybackAuditLog;
use App\Models\User;
use App\Services\Events\EventAccess;
use App\Services\Favorites\FavoriteService;
use App\Services\Library\LibraryAccess;
use App\Services\Media\ExploreMediaListing;
use App\Services\Media\GalleryPrivacy;
use App\Services\Media\HiddenItems;
use App\Services\Media\HlsService;
use App\Services\Media\MediaAccessLog;
use App\Services\Media\MediaDuplicateService;
use App\Services\Media\MediaNeighbours;
use App\Services\Media\MediaResponseService;
use App\Services\Media\MediaService;
use App\Services\Media\MediaUploadService;
use App\Services\Media\ShareLinkService;
use App\Services\Media\VideoChapterService;
use App\Services\Moderation\RestrictionGate;
use App\Services\Privacy\PrivacyAuditor;
use App\Services\Uploads\UploadReminders;
use App\Support\MediaFilter;
use App\Support\UserPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class MediaController extends Controller implements HasMiddleware
{
    /** @return list<Middleware> */
    public static function middleware(): array
    {
        // The owner's own list ("Your media") works on every instance that
        // can upload, event-only ones included; publishing to a profile does not.
        return [new Middleware('module:galleries', only: ['store', 'update'])];
    }

    public function __construct(
        private readonly MediaUploadService $uploads,
        private readonly MediaService $media,
        private readonly HlsService $hls,
        private readonly MediaDuplicateService $duplicates,
        private readonly MediaResponseService $responder,
        private readonly PrivacyAuditor $auditor,
        private readonly FavoriteService $favorites,
        private readonly RestrictionGate $restrictions,
        private readonly VideoChapterService $chapters,
        private readonly ShareLinkService $shareLinks,
        private readonly MediaNeighbours $neighbours,
        private readonly ExploreMediaListing $exploreListing,
        private readonly GalleryPrivacy $privacy,
    ) {}

    /**
     * A shareable single-media view page (resolved client-side by ulid).
     */
    public function viewPage(Request $request, string $ulid): View|RedirectResponse
    {
        $eventMedia = Media::query()->where('ulid', $ulid)->where('purpose', MediaPurpose::Event->value)->first();
        if ($eventMedia instanceof Media) {
            abort_unless(app(EventAccess::class)->enabled() && $request->user()?->can('view', $eventMedia), 404);

            return redirect('/events?media='.$eventMedia->ulid);
        }

        return view('media.show', ['initialData' => [
            'mediaView' => $this->findByUlidPayload($request, $ulid, withNeighbours: true),
        ]]);
    }

    /**
     * The Edit media page (/m/{ulid}/edit): the single-item editor that used to
     * open as a dialog on the view page. Authorized exactly as the PATCH
     * endpoint it saves through, so anyone who could not save (or the item is
     * missing, trashed, or not gallery media) gets the same 404.
     */
    public function editPage(Request $request, string $ulid): View
    {
        $media = Media::query()
            ->where('purpose', MediaPurpose::Gallery->value)
            ->where('ulid', $ulid)
            ->first();
        if ($media === null) {
            abort(404, __('Not found.'));
        }
        $this->authorizeOr404('update', $media);

        // The owner-management relations are what make ownerView() include
        // the editable block (see MediaPresenter::editable()).
        $media->load(['interests', 'character:id,display_name', 'audienceMembers', 'user.characters:id,user_id,display_name']);

        $media->loadCount(['shareLinks as active_share_links_count' => fn ($links) => $links->active()]);

        return view('media.edit', ['initialData' => [
            'mediaEdit' => $this->responder->item($media, resolveHls: false),
        ]]);
    }

    /**
     * List the current user's own media (every status), newest first, paginated.
     * Accepts the shared type/interest discovery filters.
     */
    public function index(ListOwnMediaRequest $request): JsonResponse
    {
        return response()->json([
            'success' => true,
            ...$this->indexPayload($request),
        ]);
    }

    /**
     * The owner's profile media, filtered and sorted for the Library's
     * "Profile media" view. Counts per audience share every filter except the
     * audience itself, so each choice shows how many items it would list.
     *
     * @return array<string, mixed>
     */
    private function indexPayload(ListOwnMediaRequest $request): array
    {
        $filter = MediaFilter::fromRequest($request);
        $scoped = fn () => $request->applyScopeFilters($filter->applyTo(
            Media::query()
                ->where('purpose', MediaPurpose::Gallery->value)
                ->where('user_id', $request->user()->id),
        ));

        $query = $request->applySort($request->applyAudienceFilter($scoped()))
            ->with(['character:id,display_name', 'interests'])
            ->withCount(['audienceMembers', 'shareLinks as active_share_links_count' => fn (Builder $links) => $links->active()]);

        $payload = $this->responder->page($query->paginate((int) config('media.page_size', 24)), includeOriginalVideoUrls: true, uploader: $request->user());
        $payload['meta']['audience_counts'] = $this->audienceCounts($scoped());
        if ($request->wantsSharingCounts()) {
            $payload['meta']['sharing_counts'] = $this->sharingCounts($scoped(), $request->user());
        }

        return $payload;
    }

    /**
     * The Privacy check's summary, under the same filters as the audience
     * counts: Everyone split by Explore listing, items with an active public
     * link (any audience), items others cannot see yet because they await
     * review. The discard count is always account-wide, like Delete all.
     *
     * @param  Builder<Media>  $query
     * @return array{explore: int, unlisted: int, public_link: int, in_review: int, not_submitted: int}
     */
    private function sharingCounts(Builder $query, User $owner): array
    {
        $everyone = (clone $query)->toBase()
            ->where('audience', Audience::Everyone->value)
            ->select('discoverable', DB::raw('COUNT(*) AS total'))
            ->groupBy('discoverable')
            ->pluck('total', 'discoverable')
            ->mapWithKeys(fn (mixed $total, mixed $discoverable): array => [(int) (bool) $discoverable => (int) $total]);

        return [
            'explore' => $everyone[1] ?? 0,
            'unlisted' => $everyone[0] ?? 0,
            'public_link' => (clone $query)->whereHas('shareLinks', fn (Builder $links) => $links->active())->count(),
            'in_review' => (clone $query)->whereNotNull('submitted_at')->where('moderation_status', '!=', ModerationStatus::Approved->value)->count(),
            'not_submitted' => $owner->unsubmittedUploadCount(),
        ];
    }

    /**
     * @param  Builder<Media>  $query
     * @return array<string, int>
     */
    private function audienceCounts(Builder $query): array
    {
        $byAudience = (clone $query)->toBase()
            ->select('audience', DB::raw('COUNT(*) AS total'))
            ->groupBy('audience')
            ->pluck('total', 'audience')
            ->map(fn (mixed $total): int => (int) $total);
        $onlyMe = (clone $query)->where('audience', Audience::SpecificPeople->value)->doesntHave('audienceMembers')->count();

        return [
            'only_me' => $onlyMe,
            'specific' => ($byAudience[Audience::SpecificPeople->value] ?? 0) - $onlyMe,
            'mutuals' => $byAudience[Audience::Mutuals->value] ?? 0,
            'followers' => $byAudience[Audience::Followers->value] ?? 0,
            'everyone' => $byAudience[Audience::Everyone->value] ?? 0,
        ];
    }

    /**
     * Create a pending media record and return a presigned upload URL.
     */
    public function store(StoreMediaRequest $request): JsonResponse
    {
        $character = $request->character();
        $audience = $character instanceof Character ? $character->audience : $request->audience();
        $discoverable = $character instanceof Character ? $character->discoverable : $request->discoverable();
        $fileHash = $request->validated('file_hash');

        // Block a byte-identical re-upload before creating anything (per-owner).
        $existing = $this->duplicates->findExactDuplicate($request->user(), $fileHash);
        if ($existing !== null) {
            return response()->json([
                'success' => false,
                'message' => __('You have already uploaded this file.'),
                'duplicate' => ['id' => $existing->id, 'ulid' => $existing->ulid, 'title' => $existing->title],
            ], 409);
        }

        $result = $this->uploads->createPendingUpload(
            $request->user(),
            MediaType::from($request->validated('type')),
            $request->validated('filename'),
            $request->validated('content_type'),
            $request->validated('title'),
            $audience,
            $request->interestIds(),
            (bool) $request->validated('has_thumbnail', false),
            $request->validated('perceptual_hash'),
            discoverable: $discoverable,
            characterId: $character?->id,
            fileHash: $fileHash,
            expectedSizeBytes: (int) $request->validated('size'),
            announceOnApproval: $request->announce(),
            thumbnailSizeBytes: $request->validated('thumbnail_size') !== null ? (int) $request->validated('thumbnail_size') : null,
            uploadBatch: $request->validated('upload_batch'),
            liveClip: $request->liveClip(),
            wantsDisplay: $request->displaySize() !== null,
            displaySizeBytes: $request->displaySize(),
        );

        $media = $result['media'];

        // Apply the allowlist. Character-associated media inherits from the
        // character; standalone media uses its own specific-people selection.
        $media->syncAudienceMembers($character instanceof Character
            ? $this->privacy->characterAudienceUserIds($character)
            : ($audience === Audience::SpecificPeople ? $request->audienceUserIds() : []));
        $this->auditor->recordCreation($media, $request->user(), $media->privacySnapshot(), $request);

        // Flag a likely near-duplicate photo for admin review (never blocking).
        $this->duplicates->flagPerceptualDuplicate($media);

        $media->load(['character:id,display_name', 'interests']);

        return response()->json([
            'success' => true,
            'data' => $this->responder->item($media, includeOriginalVideoUrl: true),
            'upload_url' => $result['upload_url'],
            'upload_headers' => $result['upload_headers'],
            'thumbnail_upload_url' => $result['thumbnail_upload_url'],
            'thumbnail_upload_headers' => $result['thumbnail_upload_headers'],
            'display_upload_url' => $result['display_upload_url'],
            'display_upload_headers' => $result['display_upload_headers'],
            'live_upload_url' => $result['live_upload_url'],
            'live_upload_headers' => $result['live_upload_headers'],
            'multipart' => [
                'enabled' => (bool) config('media.multipart.enabled', true)
                    && MediaType::from($request->validated('type'))->isVideo(),
                'threshold_bytes' => (int) config('media.multipart.threshold_bytes'),
                'part_size_bytes' => (int) config('media.multipart.part_size_bytes'),
            ],
        ], 201);
    }

    public function initMultipart(InitMultipartMediaUploadRequest $request, Media $media): JsonResponse
    {
        $this->authorizeOr404('complete', $media);

        if (! $media->supportsMultipartUpload()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        if (! (bool) config('media.multipart.enabled', true)) {
            return response()->json(['success' => false, 'message' => __('Multipart uploads are disabled.')], 422);
        }

        $session = $this->uploads->initMultipartUpload($media);
        if ($session === null) {
            return response()->json(['success' => false, 'message' => __('This upload cannot start a multipart session.')], 422);
        }

        return response()->json(['success' => true, 'data' => $session]);
    }

    public function presignMultipartParts(PresignMultipartMediaPartsRequest $request, Media $media, UploadReminders $reminders): JsonResponse
    {
        $this->authorizeOr404('complete', $media);

        if (! $media->supportsMultipartUpload()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        $parts = $this->uploads->signedMultipartPartUrls(
            $media,
            (string) $request->validated('upload_id'),
            $request->partNumbers(),
            $request->partSizes(),
        );

        if ($parts === null) {
            return response()->json(['success' => false, 'message' => __('Multipart upload session was not found.')], 404);
        }
        // Signing more parts shows an opted-in reminder that the transfer is alive.
        $reminders->touch($media->user_id, $media->upload_batch);

        return response()->json(['success' => true, 'data' => $parts]);
    }

    public function completeMultipart(CompleteMultipartMediaUploadRequest $request, Media $media): JsonResponse
    {
        $this->authorizeOr404('complete', $media);

        if (! $media->supportsMultipartUpload()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }
        $this->refuseUnavailableDestination($media);

        $completed = $this->uploads->completeMultipartUpload(
            $media,
            (string) $request->validated('upload_id'),
            $request->parts(),
        );

        if (! $completed) {
            return response()->json(['success' => false, 'message' => __('Multipart upload could not be completed. Check the file and your account storage limit.')], 422);
        }

        $media->refresh()->load('interests');

        return response()->json([
            'success' => true,
            'data' => $this->responder->item($media, includeOriginalVideoUrl: true),
        ]);
    }

    public function abortMultipart(AbortMultipartMediaUploadRequest $request, Media $media): JsonResponse
    {
        $this->authorizeOr404('complete', $media);

        if (! $media->supportsMultipartUpload()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        if (! $this->uploads->abortMultipartUpload($media, (string) $request->validated('upload_id'))) {
            return response()->json(['success' => false, 'message' => __('Multipart upload session was not found.')], 404);
        }

        return response()->json(['success' => true]);
    }

    public function cancelUpload(Request $request, Media $media): JsonResponse
    {
        $this->authorizeOr404('complete', $media);
        abort_unless($media->user_id === $request->user()->id
            && ($media->supportsMultipartUpload() || $media->purpose === MediaPurpose::ProfilePicture), 404, __('Not found.'));
        if (! $this->uploads->cancelPendingUpload($request->user(), $media)) {
            return response()->json(['success' => false, 'message' => __('A completed upload cannot be canceled.')], 409);
        }

        return response()->json(['success' => true]);
    }

    /**
     * Confirm an upload finished; verifies the object landed in storage.
     */
    public function complete(CompleteMediaUploadRequest $request, Media $media): JsonResponse
    {
        $this->authorizeOr404('complete', $media);

        if (! $media->supportsMultipartUpload()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }
        $this->refuseUnavailableDestination($media);

        if (! $this->uploads->completeUpload($media)) {
            return response()->json([
                'success' => false,
                'message' => $media->requiresPhotoPreview()
                    ? __('The HEIC/HEIF photo or its JPEG preview could not be verified. Please retry this photo.')
                    : __('Upload could not be verified — the file is missing, exceeds the size limit, or would exceed your account storage limit.'),
            ], 422);
        }

        $media->load('interests');

        return response()->json([
            'success' => true,
            'data' => $this->responder->item($media, includeOriginalVideoUrl: true),
        ]);
    }

    /**
     * An upload made by an older direct flow was shared when it was created,
     * so finishing it would add it to its destination. Refuse that while the
     * destination's feature is off. Unsubmitted drafts are private and finish
     * wherever they were headed; only Submit can share them.
     */
    private function refuseUnavailableDestination(Media $media): void
    {
        if ($media->submitted_at === null) {
            return;
        }
        $feature = match ($media->purpose) {
            MediaPurpose::Chat => SiteFeature::Chat,
            MediaPurpose::Gallery => SiteFeature::Galleries,
            MediaPurpose::Event => SiteFeature::Events,
            MediaPurpose::Library => SiteFeature::Library,
            default => null,
        };
        if ($feature !== null) {
            UploadDestinationUnavailable::unless($feature);
        }
    }

    public function requestGalleryReview(Request $request, string $ulid): JsonResponse
    {
        DB::transaction(function () use ($request, $ulid): void {
            $media = Media::query()->where('ulid', $ulid)->where('user_id', $request->user()->id)->lockForUpdate()->firstOrFail();
            abort_unless($media->isGalleryHidden(), 404);
            if ($media->moderation_status === ModerationStatus::Hidden) {
                $media->forceFill(['moderation_status' => ModerationStatus::Requested])->save();
            }
        });

        return response()->json(['success' => true]);
    }

    /**
     * Show a single item by id. Numeric ids are only for the uploader's
     * management surface (admins bypass via policy); shareable access uses ULIDs.
     */
    public function show(Request $request, Media $media): JsonResponse
    {
        $this->authorizeOr404('viewById', $media);
        $this->denyRestrictedNonOwnerView($request, $media);

        if (! $media->isGalleryMedia()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        $media->load('interests');
        $viewer = $request->user();
        $includeOriginalVideoUrl = $viewer instanceof User
            && ($media->user_id === $viewer->id || $viewer->isAdmin());

        return response()->json([
            'success' => true,
            'data' => $this->responder->forUploader($this->responder->item($media, includeOriginalVideoUrl: $includeOriginalVideoUrl), $media, $viewer),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function findByUlidPayload(Request $request, string $ulid, bool $withNeighbours = false): array
    {
        $media = Media::query()
            ->where('purpose', MediaPurpose::Gallery->value)
            ->where('ulid', $ulid)
            ->first();
        // first() + a generic abort (not firstOrFail) so a missing ulid yields the
        // same body as a hidden one — firstOrFail leaks the model name.
        if ($media === null) {
            abort(404, __('Not found.'));
        }
        $this->authorizeOr404('view', $media);
        $this->denyRestrictedNonOwnerView($request, $media);
        $viewer = $request->user();
        $isOwnerOrAdmin = $viewer instanceof User
            && ($media->user_id === $viewer->id || $viewer->isAdmin());
        $relations = ['interests', 'user.profilePicture', 'character.profilePicture'];
        if ($isOwnerOrAdmin) {
            $relations[] = 'audienceMembers';
            $relations[] = 'user.characters:id,user_id,display_name';
        }
        $media->load($relations);

        $payload = $isOwnerOrAdmin
            // Only the uploader, never an admin, gets the uploader-only block.
            ? $this->responder->forUploader($this->responder->item($media, includeOriginalVideoUrl: true), $media, $viewer)
            : $this->responder->visitorItem($media);
        $payload['favorited'] = $viewer instanceof User && Favorite::query()
            ->where('user_id', $viewer->id)
            ->where('favoritable_type', $media->getMorphClass())
            ->where('favoritable_id', $media->id)
            ->exists();
        $payload['favorite_count'] = $this->favorites->countFor($media);
        $payload['can_save_to_library'] = $viewer instanceof User && $viewer->canUseLibrary()
            && app(LibraryAccess::class)->canSaveMedia($viewer, $media);
        $payload['library_item_ulid'] = $viewer instanceof User
            ? $viewer->libraryItems()->where('media_id', $media->id)->value('ulid') : null;

        // Uploader context so the single-media view can frame the item inside the
        // owner's profile (a header back to Explore + a link to that profile).
        $owner = $media->user;
        $isSelf = $viewer instanceof User && $owner instanceof User && $owner->id === $viewer->id;
        $character = $media->character;
        if (! $isOwnerOrAdmin && $character instanceof Character && ! $character->is_linked) {
            $payload['owner'] = [
                'id' => null,
                'display_name' => $character->display_name,
                ...UserPresenter::picture($character->profilePicture, $this->responder, $viewer),
                'href' => route('characters.view', ['ulid' => $character->ulid], false),
                'is_self' => false,
            ];
        } else {
            $payload['owner'] = $owner instanceof User ? [
                'id' => $owner->id,
                'display_name' => $owner->display_name ?: $owner->name,
                ...UserPresenter::avatar($owner, $this->responder, $viewer),
                'href' => $isSelf ? route('me', [], false) : route('users.profile', $owner, false),
                'is_self' => $isSelf,
            ] : null;
        }
        // Anyone signed in who isn't the owner can report the item for abuse.
        $payload['can_report'] = $viewer instanceof User && ! $isSelf;
        // Hide is for oneself only; a pending item an admin opens to review stays in view.
        $payload['can_hide'] = $payload['can_report'] && $media->isReady() && $media->isApprovedContent();
        $payload['viewer_hidden'] = $viewer instanceof User ? app(HiddenItems::class)->state($viewer, $media) : null;
        if ($viewer instanceof User) {
            $canCreate = $this->shareLinks->canCreate($viewer, $media);
            $payload['share_links'] = [
                'can_create' => $canCreate,
                'available' => $canCreate || $this->shareLinks->hasVisibleLinks($viewer, $media),
            ];
        }

        if ($media->type->isVideo()) {
            $payload['video_duration_ms'] = $media->video_duration_ms;
            $payload['video_frame_rate'] = $media->video_frame_rate;
            $payload['chapters'] = $this->chapters->present($media->chapters()->get());
            $payload['can_edit_chapters'] = $viewer instanceof User && $viewer->can('editChapters', $media);
            $payload['chapters_vtt_url'] = route('media.chapters.vtt', ['ulid' => $media->ulid], false);
        }
        $discussion = $media->canonicalPost;
        $payload['canonical_post'] = $discussion === null ? null : [
            'id' => $discussion->id,
            'ulid' => $discussion->ulid,
            'comment_count' => $discussion->comments()->threadVisibleTo($viewer)->count(),
        ];
        if ($withNeighbours) {
            // Previous/Next within the Explore view the viewer came from, or
            // else the owning identity's gallery, as this viewer may list it.
            $explore = $viewer instanceof User ? $this->exploreListing->context($request->query('from'), $viewer) : null;
            $payload['neighbours'] = match (true) {
                ! $viewer instanceof User => null,
                $explore !== null => $this->neighbours->inExplore($media, $viewer, $explore),
                default => $this->neighbours->around($media, $viewer, $request->string('submitted')->toString()),
            };
            // Where "Back" returns to: the same Explore view, filters included.
            $payload['back_href'] = $explore['return_path'] ?? null;
        }

        return $payload;
    }

    /**
     * Resolve a shareable item by its ulid, honouring visibility.
     */
    public function showByUlid(Request $request, string $ulid): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $this->findByUlidPayload($request, $ulid),
        ]);
    }

    public function destroy(Request $request, Media $media): JsonResponse
    {
        $this->authorizeOr404('delete', $media);

        if (! in_array($media->purpose, [MediaPurpose::Gallery, MediaPurpose::Event], true)) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        $this->media->softDelete($media);

        return response()->json(['success' => true, 'message' => __('Media deleted.')]);
    }

    /**
     * Edit a single gallery item (title, privacy, character). Character media
     * inherits the character's privacy, so privacy fields are ignored while a
     * character is attached — detach first to set privacy directly.
     */
    public function update(UpdateMediaRequest $request, Media $media): JsonResponse
    {
        $this->authorizeOr404('update', $media);

        if (! $media->isGalleryMedia()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        $user = $request->user();

        return DB::transaction(function () use ($request, $media, $user): JsonResponse {
            $media = Media::query()->where('purpose', MediaPurpose::Gallery->value)->lockForUpdate()->findOrFail($media->id);
            $this->authorizeOr404('update', $media);
            $privacyBefore = $media->privacySnapshot();
            if ($request->has('title')) {
                $title = $request->input('title');
                $media->title = is_string($title) && trim($title) !== '' ? trim($title) : null;
            }

            if ($request->has('character_id')) {
                $character = $request->character();
                if ($character instanceof Character) {
                    $this->privacy->assignCharacter($media, $character);
                } else {
                    $media->character_id = null;
                    $media->save();
                }
            } elseif ($request->has('audience')) {
                if ($media->character_id !== null) {
                    return response()->json([
                        'success' => false,
                        'message' => __('Character media inherits character privacy. Detach the character to set privacy directly.'),
                    ], 422);
                }
                $this->privacy->setPrivacy($media, $request->audience(), $request->discoverable(), $request->audienceUserIds());
            } else {
                $media->save();
            }

            $this->auditor->record($media, $user, $privacyBefore, $media->privacySnapshot(), $request);
            $this->privacy->submitIfShared($media);

            return response()->json([
                'success' => true,
                'data' => $this->responder->item(
                    $media->fresh(['character:id,display_name', 'interests']),
                    resolveHls: false,
                    includeOriginalVideoUrl: true,
                ),
            ]);
        });
    }

    public function bulkUpdate(BulkUpdateMediaRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        $action = $request->action();
        $character = $request->character();
        $characterAudienceUserIds = $character instanceof Character ? $this->privacy->characterAudienceUserIds($character) : [];

        DB::transaction(function () use (
            $action,
            $character,
            $characterAudienceUserIds,
            $request,
            $user,
        ): void {
            $media = Media::query()
                ->whereIn('id', $request->mediaIds())
                ->where('user_id', $user->id)
                ->where('purpose', MediaPurpose::Gallery->value)
                ->with(['audienceMembers', 'character:id,display_name', 'interests'])
                ->orderBy('id')->lockForUpdate()->get();

            foreach ($media as $item) {
                $privacyBefore = $item->privacySnapshot();

                if ($action === BulkUpdateMediaRequest::ACTION_ASSIGN_CHARACTER && $character instanceof Character) {
                    $this->privacy->assignCharacter($item, $character, $characterAudienceUserIds);
                    $this->auditor->record($item, $user, $privacyBefore, $item->privacySnapshot(), $request);
                    $this->privacy->submitIfShared($item);
                } elseif ($action === BulkUpdateMediaRequest::ACTION_CLEAR_CHARACTER) {
                    $item->character_id = null;
                    $item->save();
                } elseif ($action === BulkUpdateMediaRequest::ACTION_SET_PRIVACY) {
                    if ($item->character_id !== null) {
                        throw ValidationException::withMessages(['media_ids' => __('Clear the character before editing privacy.')]);
                    }
                    $this->privacy->setPrivacy($item, $request->audience(), $request->discoverable(), $request->audienceUserIds());
                    $this->auditor->record($item, $user, $privacyBefore, $item->privacySnapshot(), $request);
                    $this->privacy->submitIfShared($item);
                }
            }
        });

        $fresh = Media::query()
            ->whereIn('id', $request->mediaIds())
            ->where('user_id', $user->id)
            ->with(['character:id,display_name', 'interests'])
            ->latest()
            ->get()
            ->map(fn (Media $item): array => $this->responder->item($item, resolveHls: false, includeOriginalVideoUrl: true))
            ->values()
            ->all();

        return response()->json(['success' => true, 'data' => $fresh]);
    }

    public function bulkDestroy(BulkMediaRequest $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        $media = Media::query()
            ->whereIn('id', $request->mediaIds())
            ->where('user_id', $user->id)
            ->where('purpose', MediaPurpose::Gallery->value)
            ->get();

        foreach ($media as $item) {
            $this->media->softDelete($item);
        }

        return response()->json([
            'success' => true,
            'message' => __('Media deleted.'),
            'deleted_count' => $media->count(),
        ]);
    }

    /**
     * Authenticated HLS playback proxy. Manifests (`.m3u8`) are returned inline
     * with child URIs rewritten back through this endpoint; segment/init objects
     * are 302-redirected to short-lived presigned R2 URLs so the app does not
     * carry segment bandwidth.
     */
    public function streamHls(Request $request, Media $media, string $path = 'master.m3u8'): Response|RedirectResponse|JsonResponse
    {
        $this->authorizePlayback($media);
        $this->denyRestrictedNonOwnerView($request, $media, $this->hls->keyId($path) !== null);

        if (! in_array($media->purpose, [MediaPurpose::Gallery, MediaPurpose::Event], true)) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        if (! $media->type->isVideo()) {
            return response()->json(['success' => false, 'message' => __('Not a video.')], 404);
        }

        if (! $this->hls->isSafeRelativePath($path)) {
            return response()->json(['success' => false, 'message' => __('Invalid path.')], 422);
        }
        // Only playback files: metadata, scene analyses and frames have their
        // own access rules and must not be reachable by every viewer here.
        if (! $this->hls->isPlayerAssetPath($path)) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        if (! $this->hls->ensureResolved($media)) {
            return response()->json(['success' => false, 'message' => __('HLS not available for this video.')], 404);
        }

        if (($dkId = $this->hls->keyId($path)) !== null) {
            $key = $this->hls->dataKey($media, $dkId, false);
            abort_if($key === null, 404, __('Not found.'));
            $this->auditPlayback($request, $media, 'hls_key', $path);

            return response($key, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store']);
        }

        if ($this->hls->isManifestPath($path)) {
            $base = route('media.hls', ['media' => $media->id]);
            $manifest = $this->hls->manifest($media, $path, fn (string $child): string => $base.'/'.$child);

            if ($manifest === null) {
                return response()->json(['success' => false, 'message' => __('Manifest not found.')], 404);
            }

            $this->auditPlayback($request, $media, 'hls_manifest', $path, [
                'content_type' => $manifest['contentType'],
            ]);
            if ($request->user() instanceof User) {
                app(MediaAccessLog::class)->played($request->user(), $media);
            }

            return response($manifest['body'], 200, [
                'Content-Type' => $manifest['contentType'],
                'Cache-Control' => $media->purpose === MediaPurpose::Event ? 'private, no-store' : 'private, max-age=10',
            ]);
        }

        $segment = $this->hls->segmentRedirect($media, $path);
        if ($segment === null) {
            return response()->json(['success' => false, 'message' => __('Segment not found.')], 404);
        }

        $this->auditPlayback($request, $media, 'hls_segment_redirect', $path);

        // A cached redirect (and the segment it points at) is reused without
        // another request, so a repeat fetch within max-age is not audited.
        return redirect()->away($segment['url'], 302, ['Cache-Control' => $segment['cache_control']]);
    }

    /**
     * A Live Photo's clip rendition: the same access and proxying as a video's
     * HLS, for the clip stored on the photo row.
     */
    public function streamLive(Request $request, Media $media, string $path = 'master.m3u8'): Response|RedirectResponse|JsonResponse
    {
        $this->authorizePlayback($media);
        $this->denyRestrictedNonOwnerView($request, $media, $this->hls->keyId($path) !== null);

        if (! in_array($media->purpose, [MediaPurpose::Gallery, MediaPurpose::Event], true) || ! $media->hasLiveClip()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }
        if (! $this->hls->isSafeRelativePath($path)) {
            return response()->json(['success' => false, 'message' => __('Invalid path.')], 422);
        }
        if (! $this->hls->isPlayerAssetPath($path) || ! $this->hls->ensureLiveResolved($media)) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        if (($dkId = $this->hls->keyId($path)) !== null) {
            $key = $this->hls->dataKey($media, $dkId, true);
            abort_if($key === null, 404, __('Not found.'));
            $this->auditPlayback($request, $media, 'hls_key', $path);

            return response($key, 200, ['Content-Type' => 'application/octet-stream', 'Cache-Control' => 'private, no-store']);
        }

        if ($this->hls->isManifestPath($path)) {
            $base = route('media.live', ['media' => $media->id]);
            $manifest = $this->hls->liveManifest($media, $path, fn (string $child): string => $base.'/'.$child);
            if ($manifest === null) {
                return response()->json(['success' => false, 'message' => __('Manifest not found.')], 404);
            }
            $this->auditPlayback($request, $media, 'live_manifest', $path);

            return response($manifest['body'], 200, [
                'Content-Type' => $manifest['contentType'],
                'Cache-Control' => $media->purpose === MediaPurpose::Event ? 'private, no-store' : 'private, max-age=10',
            ]);
        }

        $segment = $this->hls->liveSegmentRedirect($media, $path);
        if ($segment === null) {
            return response()->json(['success' => false, 'message' => __('Segment not found.')], 404);
        }
        $this->auditPlayback($request, $media, 'live_segment_redirect', $path);

        return redirect()->away($segment['url'], 302, ['Cache-Control' => $segment['cache_control']]);
    }

    /** Viewers of published media, and an Event's host checking an upload before approving it. */
    private function authorizePlayback(Media $media): void
    {
        if (! Gate::allows('view', $media)) {
            $this->authorizeOr404('review', $media);
        }
    }

    private function denyRestrictedNonOwnerView(Request $request, Media $media, bool $hide = false): void
    {
        $viewer = $request->user();
        if ($viewer instanceof User
            && $media->user_id !== $viewer->id
            && $this->restrictions->denies($viewer, RestrictionCapability::MediaView)) {
            abort_if($hide, 404, __('Not found.'));
            abort(403, __('Your account is restricted from viewing media.'));
        }
    }

    /**
     * Keep a lightweight audit trail of successful HLS playback access. Do not
     * persist the generated R2 URL; it is a credential-bearing artifact.
     *
     * @param  array<string, mixed>  $metadata
     */
    private function auditPlayback(Request $request, Media $media, string $action, string $path, array $metadata = []): void
    {
        MediaPlaybackAuditLog::query()->create([
            'media_id' => $media->id,
            'user_id' => $request->user()?->id,
            'action' => $action,
            'path' => $path,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'metadata' => $metadata === [] ? null : $metadata,
        ]);
    }
}
