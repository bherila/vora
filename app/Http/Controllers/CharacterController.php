<?php

namespace App\Http\Controllers;

use App\Enums\Audience;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Http\Requests\Character\CompleteCharacterProfilePictureRequest;
use App\Http\Requests\Character\StoreCharacterProfilePictureRequest;
use App\Http\Requests\Character\UpsertCharacterRequest;
use App\Models\Character;
use App\Models\Media;
use App\Models\User;
use App\Services\Media\MediaResponseService;
use App\Services\Media\MediaService;
use App\Services\Media\MediaUploadService;
use App\Services\Privacy\PrivacyAuditor;
use App\Support\CharacterPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class CharacterController extends Controller
{
    public function __construct(
        private readonly MediaUploadService $uploads,
        private readonly MediaResponseService $responder,
        private readonly MediaService $media,
        private readonly PrivacyAuditor $auditor,
    ) {}

    public function createPage(): View
    {
        return $this->editorPage();
    }

    public function editPage(Request $request, string $ulid): View
    {
        $user = $request->user();
        $character = $user instanceof User
            ? $user->characters()
                ->where('ulid', $ulid)
                ->with(['profilePicture', 'audienceMembers'])
                ->first()
            : null;

        // Owner scope plus the same generic body for a foreign and missing ULID:
        // this page must not become a persona-existence oracle.
        abort_unless($character instanceof Character, 404, __('Not found.'));

        return $this->editorPage($character);
    }

    private function editorPage(?Character $character = null): View
    {
        return view('user.persona-editor', ['initialData' => [
            'personaEditor' => [
                'character' => $character instanceof Character
                    ? CharacterPresenter::manage($character, $this->responder)
                    : null,
            ],
        ]]);
    }

    public function index(): JsonResponse
    {
        $user = request()->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        return response()->json([
            'success' => true,
            'data' => $this->charactersPayload($user),
        ]);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function charactersPayload(User $user): Collection
    {
        $characters = $user->characters()->with(['profilePicture', 'audienceMembers'])->latest()->get();

        return collect(CharacterPresenter::list($characters, $this->responder));
    }

    public function store(UpsertCharacterRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        // Populate creation defaults on the in-memory model before audit
        // snapshots run; database defaults are not hydrated until refresh.
        $character = $user->characters()->create([
            'audience' => $request->audience(),
            'discoverable' => $request->discoverable(),
        ] + $this->payload($request));
        $this->syncCharacterAudience($request, $character);
        $this->auditor->recordCreation($character, $user, $character->privacySnapshot(), $request);

        return response()->json(['success' => true, 'data' => $this->present($character->refresh()->load('audienceMembers'))], 201);
    }

    public function update(UpsertCharacterRequest $request, Character $character): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || $character->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        return DB::transaction(function () use ($request, $character, $user): JsonResponse {
            $data = $request->validated();
            $privacyBefore = $character->privacySnapshot();
            $character->fill($this->payload($request))->save();
            $audienceChanged = $character->wasChanged('audience');
            if ($audienceChanged || array_key_exists('audience_user_ids', $data)) {
                $this->syncCharacterAudience($request, $character);
            }
            $this->auditor->record($character, $user, $privacyBefore, $character->privacySnapshot(), $request);
            $this->propagateCharacterPrivacy($character, $user, $request);

            return response()->json(['success' => true, 'data' => $this->present($character->refresh()->load('audienceMembers'))]);
        });
    }

    public function destroy(Character $character): JsonResponse
    {
        $user = request()->user();

        if (! $user instanceof User || $character->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        $avatar = $character->profilePicture;
        $character->delete();

        // The character's avatar media is owned by the user; remove it now that
        // the character no longer references it (unless something else does).
        if ($avatar instanceof Media) {
            $this->media->deleteIfUnreferenced($avatar);
        }

        return response()->json(['success' => true]);
    }

    public function storeProfilePicture(StoreCharacterProfilePictureRequest $request, Character $character): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || $character->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        $result = $this->uploads->createPendingUpload(
            $user,
            MediaType::Photo,
            $request->validated('filename'),
            $request->validated('content_type'),
            $character->display_name.' profile picture',
            $character->audience,
            [],
            false,
            null,
            MediaPurpose::ProfilePicture,
            $character->discoverable,
            $character->id,
            expectedSizeBytes: (int) $request->validated('size'),
        );
        $media = $result['media'];
        $media->syncAudienceMembers($this->characterAudienceUserIds($character));
        $this->auditor->recordCreation($media, $user, $media->privacySnapshot(), $request);

        return response()->json([
            'success' => true,
            'data' => $this->responder->item($media),
            'upload_url' => $result['upload_url'],
            'upload_headers' => $result['upload_headers'],
        ], 201);
    }

    public function completeProfilePicture(CompleteCharacterProfilePictureRequest $request, Character $character, Media $media): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User || $character->user_id !== $user->id || $media->user_id !== $user->id || ! $media->isProfilePicture()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        if (! $this->uploads->completeUpload($media)) {
            return response()->json(['success' => false, 'message' => __('Upload could not be verified.')], 422);
        }

        $previousMediaId = $character->profile_picture_media_id;
        $character->profile_picture_media_id = $media->id;
        $character->save();

        // Clean up the replaced avatar so it does not orphan its object/row.
        if ($previousMediaId !== null && $previousMediaId !== $media->id) {
            $previous = Media::query()->find($previousMediaId);
            if ($previous instanceof Media) {
                $this->media->deleteIfUnreferenced($previous);
            }
        }

        return response()->json(['success' => true, 'data' => $this->present($character->refresh())]);
    }

    public function removeProfilePicture(Character $character): JsonResponse
    {
        $user = request()->user();

        if (! $user instanceof User || $character->user_id !== $user->id) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        $mediaId = $character->profile_picture_media_id;
        $character->profile_picture_media_id = null;
        $character->save();

        if ($mediaId !== null) {
            $media = Media::query()->find($mediaId);
            if ($media instanceof Media) {
                $this->media->deleteIfUnreferenced($media);
            }
        }

        return response()->json(['success' => true, 'data' => $this->present($character->refresh())]);
    }

    /**
     * Build persona attributes with PATCH semantics: display_name is required,
     * while every optional field changes only when its key is present. Add new
     * optional fields to the resolver map so omission can never erase data.
     *
     * @return array<string, mixed>
     */
    private function payload(UpsertCharacterRequest $request): array
    {
        $data = $request->validated();
        $attributes = [
            'display_name' => $data['display_name'],
        ];

        $optionalResolvers = [
            'description' => static fn (): mixed => $data['description'],
            'gender' => static fn (): mixed => $data['gender'],
            'gender_other' => static fn (): mixed => $data['gender_other'],
            'user_type' => static fn (): mixed => $data['user_type'],
            'user_type_other' => static fn (): mixed => $data['user_type_other'],
            'is_linked' => static fn (): bool => (bool) $data['is_linked'],
            'discoverable' => fn (): bool => $request->discoverable(),
            'audience' => fn (): Audience => $request->audience(),
        ];

        foreach ($optionalResolvers as $field => $resolve) {
            if (array_key_exists($field, $data)) {
                $attributes[$field] = $resolve();
            }
        }

        // Explicitly changing a typed field away from "other" also clears its
        // now-inapplicable detail; merely omitting either field preserves both.
        if (array_key_exists('gender', $data) && $data['gender'] !== 'other') {
            $attributes['gender_other'] = null;
        }
        if (array_key_exists('user_type', $data) && $data['user_type'] !== 'other') {
            $attributes['user_type_other'] = null;
        }

        return $attributes;
    }

    private function syncCharacterAudience(UpsertCharacterRequest $request, Character $character): void
    {
        $character->syncAudienceMembers(
            $character->audience === Audience::SpecificPeople ? $request->audienceUserIds() : []
        );
    }

    private function propagateCharacterPrivacy(Character $character, User $actor, UpsertCharacterRequest $request): void
    {
        $memberIds = $this->characterAudienceUserIds($character);

        $character->media()->with('audienceMembers')->get()->each(function (Media $media) use ($actor, $character, $memberIds, $request): void {
            $privacyBefore = $media->privacySnapshot();
            $media->audience = $character->audience;
            $media->discoverable = $character->discoverable;
            $media->save();
            $media->syncAudienceMembers($memberIds);
            $this->auditor->record($media, $actor, $privacyBefore, $media->privacySnapshot(), $request);
        });
    }

    /**
     * @return list<int>
     */
    private function characterAudienceUserIds(Character $character): array
    {
        if ($character->audience !== Audience::SpecificPeople) {
            return [];
        }

        return $character->audienceMembers()->pluck('user_id')->map('intval')->sort()->values()->all();
    }

    /** @return array<string, mixed> */
    /**
     * @return array<string, mixed>
     */
    private function present(Character $character): array
    {
        return CharacterPresenter::manage($character, $this->responder);
    }
}
