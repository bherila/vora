<?php

namespace App\Http\Controllers;

use App\Enums\Audience;
use App\Enums\LocationAudience;
use App\Enums\MediaPurpose;
use App\Enums\MediaType;
use App\Http\Requests\Profile\BanAppealRequest;
use App\Http\Requests\Profile\CompleteProfilePictureRequest;
use App\Http\Requests\Profile\StoreProfilePictureRequest;
use App\Http\Requests\Profile\UpdateProfileRequest;
use App\Models\Media;
use App\Models\MediaHide;
use App\Models\Mute;
use App\Models\PostComment;
use App\Models\PostReaction;
use App\Models\User;
use App\Services\Chat\ChatState;
use App\Services\Library\LibraryExport;
use App\Services\Location\LocationPresenter;
use App\Services\Media\AccountStorageUsage;
use App\Services\Media\MediaResponseService;
use App\Services\Media\MediaService;
use App\Services\Media\MediaUploadService;
use App\Services\Moderation\AccountModeration;
use App\Services\Moderation\RestrictionGate;
use App\Services\Profile\RecentProfileTrail;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function __construct(
        private readonly MediaUploadService $uploads,
        private readonly MediaResponseService $responder,
        private readonly MediaService $media,
        private readonly ChatState $chatState,
    ) {}

    public function storageUsage(Request $request, AccountStorageUsage $usage): JsonResponse
    {
        return response()->json([
            'success' => true,
            'data' => $usage->forUser($request->user()),
        ]);
    }

    public function storeProfilePicture(StoreProfilePictureRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        $result = $this->uploads->createPendingUpload(
            $user,
            MediaType::Photo,
            $request->validated('filename'),
            $request->validated('content_type'),
            'Profile picture',
            Audience::Everyone,
            [],
            false,
            null,
            MediaPurpose::ProfilePicture,
            expectedSizeBytes: (int) $request->validated('size'),
        );

        return response()->json([
            'success' => true,
            'data' => $this->responder->item($result['media']),
            'upload_url' => $result['upload_url'],
            'upload_headers' => $result['upload_headers'],
        ], 201);
    }

    public function completeProfilePicture(CompleteProfilePictureRequest $request, Media $media): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        if ($media->user_id !== $user->id || ! $media->isProfilePicture()) {
            return response()->json(['success' => false, 'message' => __('Not found.')], 404);
        }

        if (! $this->uploads->completeUpload($media)) {
            return response()->json([
                'success' => false,
                'message' => __('Upload could not be verified — the file is missing or exceeds the size limit.'),
            ], 422);
        }

        $previousMediaId = $user->profile_picture_media_id;
        $user->profile_picture_media_id = $media->id;
        $user->save();

        // Clean up the replaced avatar so it does not orphan its object/row.
        if ($previousMediaId !== null && $previousMediaId !== $media->id) {
            $previous = Media::query()->find($previousMediaId);
            if ($previous instanceof Media) {
                $this->media->deleteIfUnreferenced($previous);
            }
        }

        return response()->json([
            'success' => true,
            'data' => $this->responder->item($media->refresh()),
        ]);
    }

    /**
     * Remove the current profile picture and delete its media if nothing else
     * references it.
     */
    public function removeProfilePicture(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        $mediaId = $user->profile_picture_media_id;
        $user->profile_picture_media_id = null;
        $user->save();

        if ($mediaId !== null) {
            $media = Media::query()->find($mediaId);
            if ($media instanceof Media) {
                $this->media->deleteIfUnreferenced($media);
            }
        }

        return response()->json(['success' => true, 'message' => __('Profile picture removed.')]);
    }

    /**
     * Self-service deactivation: hide the account from other users. The user can
     * still log in but is gated to the reactivate page until they reactivate.
     */
    public function deactivate(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        $user->deactivated_at = now();
        $user->saveOrFail();
        $this->chatState->touchUserAndPeers($user);

        return response()->json(['success' => true, 'message' => __('Account deactivated.')]);
    }

    /**
     * Reactivate a deactivated account. Served as a page form so it is reachable
     * from the deactivated gate.
     */
    public function reactivate(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($user instanceof User && $user->isDeactivated()) {
            $user->deactivated_at = null;
            $user->save();
            $this->chatState->touchUserAndPeers($user);
        }

        return redirect('/');
    }

    /**
     * Self-service deletion. This is a soft delete: the user is logged out and
     * cannot recover the account themselves — only an admin can restore or
     * permanently delete it.
     */
    public function destroy(Request $request, RecentProfileTrail $recentProfiles): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        // Legal hold blocks deletion only, and is surfaced to the user only here
        // (when they actually attempt to delete). Deactivation remains available.
        if ($user->isOnLegalHold()) {
            return response()->json([
                'success' => false,
                'message' => __('Your account cannot be deleted at this time. Please contact support.'),
            ], 403);
        }

        // Protect the app from being left with no administrator who can restore
        // or manage accounts (mirrors the admin delete guards).
        if ($user->isPrimaryAdmin()) {
            return response()->json(['success' => false, 'message' => __('The primary admin account cannot be deleted.')], 403);
        }

        if ($user->isAdmin()) {
            $otherActiveAdmins = User::query()
                ->whereKeyNot($user->id)
                ->whereNotNull('approved_at')
                ->whereNull('deactivated_at')
                ->where('is_disabled', false)
                ->where(fn ($q) => $q->where('is_admin', true)->orWhere('id', 1))
                ->count();

            if ($otherActiveAdmins === 0) {
                return response()->json(['success' => false, 'message' => __('You are the last administrator and cannot delete your account.')], 403);
            }
        }

        DB::transaction(function () use ($user, $recentProfiles): void {
            $recentProfiles->clear($user);
            $this->chatState->touchUserAndPeers($user);
            // A deleted account keeps its row until it is purged; its location is
            // not kept for that period (restoring the account leaves it unset).
            $user->forceFill([
                'place_id' => null,
                'location_country_audience' => LocationAudience::Nobody,
                'location_city_audience' => LocationAudience::Nobody,
            ])->save();
            $user->delete();
        });

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->json(['success' => true, 'message' => __('Account deleted.')]);
    }

    /**
     * The ban notice page. Non-banned users are sent home. Bootstraps the ban
     * reason, any prior appeal and when it was reviewed for the React page. Who
     * reviewed it and their note stay with the admins.
     */
    public function bannedPage(Request $request): RedirectResponse|View
    {
        $user = $request->user();

        if (! $user instanceof User || ! $user->isBanned()) {
            return redirect('/');
        }

        return view('auth.banned', [
            'initialData' => ['banned' => [
                'reason' => $user->ban_reason,
                'appeal_message' => $user->ban_appeal_message,
                'appeal_at' => $user->ban_appeal_at?->toIso8601String(),
                'appeal_reviewed_at' => $user->ban_appeal_reviewed_at?->toIso8601String(),
            ]],
        ]);
    }

    /**
     * Scoped restrictions leave the app usable, but their subject can inspect
     * the sanction and use the same appeal endpoint as a banned account.
     */
    public function restrictionsPage(Request $request, RestrictionGate $restrictions): RedirectResponse|View
    {
        $user = $request->user();
        if (! $user instanceof User || $restrictions->activeFor($user)->isEmpty()) {
            return redirect('/');
        }

        return view('auth.restricted', [
            'initialData' => ['restrictionAppeal' => [
                'restrictions' => $restrictions->subjectPayload($user),
                'appeal_message' => $user->ban_appeal_message,
                'appeal_at' => $user->ban_appeal_at?->toIso8601String(),
                'appeal_reviewed_at' => $user->ban_appeal_reviewed_at?->toIso8601String(),
            ]],
        ]);
    }

    /**
     * A banned or restricted person's appeal. Stored on the account and listed
     * in the admin work queue; reachable while banned (see EnsureNotBanned).
     */
    public function appeal(BanAppealRequest $request, AccountModeration $moderation): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        if (! $moderation->submitAppeal($user, $request->validated('message'))) {
            return response()->json(['success' => false, 'message' => __('Your account has no active sanction to appeal.')], 422);
        }

        return response()->json(['success' => true, 'message' => __('Your appeal has been submitted.')]);
    }

    public function update(UpdateProfileRequest $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        $data = $request->validated();
        $emailChanged = isset($data['email']) && $user->email !== $data['email'];
        $nameChanged = array_key_exists('name', $data) && $user->name !== $data['name'];
        $displayNameChanged = array_key_exists('display_name', $data) && $user->display_name !== $data['display_name'];
        if ($nameChanged && $user->name_locked) {
            return response()->json([
                'success' => false,
                'message' => __('Your real name is locked and cannot be changed.'),
            ], 403);
        }

        // No session changes the address here. The identity provider owns a bound
        // account's address and sends it again at every sign-in; an unbound account
        // signs in only with an operator's break-glass link, and its address is the
        // operator's to provision.
        if ($emailChanged) {
            return response()->json([
                'success' => false,
                'message' => $user->oauth_subject !== null
                    ? __('Your email is managed by your sign-in provider.')
                    : __('Your email cannot be changed while signed in with a break-glass link.'),
            ], 403);
        }

        if ($nameChanged) {
            $user->name = $data['name'];
        }
        if ($displayNameChanged) {
            $user->display_name = $data['display_name'];
        }
        if (array_key_exists('bio', $data)) {
            $user->bio = $data['bio'];
        }
        if (array_key_exists('pronouns', $data)) {
            $user->pronouns = $data['pronouns'];
        }
        $gender = array_key_exists('gender', $data) ? $data['gender'] : $user->gender;
        $genderOther = array_key_exists('gender_other', $data) ? $data['gender_other'] : $user->gender_other;
        $userType = array_key_exists('user_type', $data) ? $data['user_type'] : $user->user_type;
        $userTypeOther = array_key_exists('user_type_other', $data) ? $data['user_type_other'] : $user->user_type_other;

        $user->gender = $gender;
        $user->gender_other = $gender === 'other' ? $genderOther : null;
        $user->user_type = $userType;
        $user->user_type_other = $userType === 'other' ? $userTypeOther : null;
        if (array_key_exists('preferred_user_types', $data)) {
            $user->preferred_user_types = $data['preferred_user_types'];
        }
        if (array_key_exists('preferred_genders', $data)) {
            $user->preferred_genders = $data['preferred_genders'];
        }
        if (array_key_exists('profile_audience', $data)) {
            $user->profile_audience = Audience::from($data['profile_audience']);
        }
        if (array_key_exists('profile_audience', $data) || array_key_exists('audience_user_ids', $data)) {
            if ($user->profile_audience === Audience::SpecificPeople) {
                $this->syncProfileAudienceMembers($user, $request->audienceUserIds());
            } else {
                // Leaving the specific tier drops any stale grants, so switching
                // back later cannot silently re-enable old access.
                $user->profileAudienceMembers()->delete();
            }
        }
        foreach ([
            'notify_new_post',
            'notify_post_reaction',
            'notify_post_comment',
            'notify_follow_request',
            'notify_follow_accepted',
            'notify_co_author_invite',
            'notify_co_author_invite_accepted',
            'notify_favorite',
            'notify_message',
            'explore_include_own',
        ] as $pref) {
            if (array_key_exists($pref, $data)) {
                $user->{$pref} = (bool) $data[$pref];
            }
        }
        $user->save();

        return response()->json([
            'success' => true,
            'message' => __('Account updated.'),
            'data' => [
                'name' => $user->name,
                'display_name' => $user->display_name,
                'email' => $user->email,
                'bio' => $user->bio,
                'pronouns' => $user->pronouns,
                'gender' => $user->gender,
                'gender_other' => $user->gender_other,
                'user_type' => $user->user_type,
                'user_type_other' => $user->user_type_other,
                'profile_audience' => $user->profile_audience->value,
                'audience_user_ids' => $user->profileAudienceMembers()->pluck('user_id')->map('intval')->sort()->values()->all(),
                'preferred_user_types' => $user->preferred_user_types,
                'preferred_genders' => $user->preferred_genders,
                'notify_new_post' => (bool) $user->notify_new_post,
                'notify_post_reaction' => (bool) $user->notify_post_reaction,
                'notify_post_comment' => (bool) $user->notify_post_comment,
                'notify_follow_request' => (bool) $user->notify_follow_request,
                'notify_follow_accepted' => (bool) $user->notify_follow_accepted,
                'notify_co_author_invite' => (bool) $user->notify_co_author_invite,
                'notify_co_author_invite_accepted' => (bool) $user->notify_co_author_invite_accepted,
                'notify_favorite' => (bool) $user->notify_favorite,
                'notify_message' => (bool) $user->notify_message,
                'explore_include_own' => (bool) $user->explore_include_own,
            ],
        ]);
    }

    public function export(Request $request, RecentProfileTrail $recentProfiles, LocationPresenter $location, LibraryExport $library): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return response()->json(['success' => false, 'message' => __('Unauthenticated.')], 401);
        }

        $user->load([
            'characters.audienceMembers',
            'media.audienceMembers',
            'media.interests',
            'posts.attachments',
            'posts.audienceMembers',
            'stories.interests',
            'stories.involvements',
            'sentFollowRequests.recipient:id,display_name,name',
            'receivedFollowRequests.requester:id,display_name,name',
            'profileAudienceMembers',
            'interestRatings.interest:id,name',
            'restrictions',
        ]);

        $comments = PostComment::query()
            ->where('user_id', $user->id)
            ->with('post:id,ulid,body')
            ->latest()
            ->get();
        $reactions = PostReaction::query()
            ->where('user_id', $user->id)
            ->with('post:id,ulid,body')
            ->latest()
            ->get();
        $mutes = Mute::query()
            ->where('user_id', $user->id)
            ->latest()
            ->get();
        $hides = MediaHide::query()->where('user_id', $user->id)->with('media:id,ulid')->latest('id')->get();

        return response()->json([
            'success' => true,
            'data' => [
                'exported_at' => now()->toIso8601String(),
                'library' => $library->forUser($user),
                'account' => [
                    'id' => $user->id,
                    'name' => $user->name,
                    'display_name' => $user->display_name,
                    'email' => $user->email,
                    'birth_date' => $user->birth_date?->toDateString(),
                    'gender' => $user->gender,
                    'gender_other' => $user->gender_other,
                    'user_type' => $user->user_type,
                    'user_type_other' => $user->user_type_other,
                    'profile_audience' => $user->profile_audience->value,
                    'profile_audience_user_ids' => $user->profileAudienceMembers->pluck('user_id')->map(fn ($id): int => (int) $id)->values()->all(),
                    'preferred_user_types' => $user->preferred_user_types,
                    'preferred_genders' => $user->preferred_genders,
                    'location' => $location->settings($user),
                    'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                    'approved_at' => $user->approved_at?->toIso8601String(),
                    'deactivated_at' => $user->deactivated_at?->toIso8601String(),
                    'created_at' => $user->created_at?->toIso8601String(),
                    'updated_at' => $user->updated_at?->toIso8601String(),
                ],
                'notification_preferences' => [
                    'notify_new_post' => (bool) $user->notify_new_post,
                    'notify_post_reaction' => (bool) $user->notify_post_reaction,
                    'notify_post_comment' => (bool) $user->notify_post_comment,
                    'notify_follow_request' => (bool) $user->notify_follow_request,
                    'notify_follow_accepted' => (bool) $user->notify_follow_accepted,
                ],
                'restrictions' => $user->restrictions->map(fn ($restriction): array => [
                    'capability' => $restriction->capability->value,
                    'reason' => $restriction->reason,
                    'expires_at' => $restriction->expires_at?->toIso8601String(),
                    'lifted_at' => $restriction->lifted_at?->toIso8601String(),
                    'created_at' => $restriction->created_at?->toIso8601String(),
                ])->values(),
                'characters' => $user->characters->map(fn ($character): array => [
                    'id' => $character->id,
                    'display_name' => $character->display_name,
                    'description' => $character->description,
                    'audience' => $character->audience->value,
                    'discoverable' => (bool) $character->discoverable,
                    'audience_user_ids' => $character->audienceMembers->pluck('user_id')->map(fn ($id): int => (int) $id)->values()->all(),
                    'gender' => $character->gender,
                    'user_type' => $character->user_type,
                    'created_at' => $character->created_at?->toIso8601String(),
                ])->values(),
                'media' => $user->media->map(fn (Media $media): array => [
                    'id' => $media->id,
                    'ulid' => $media->ulid,
                    'title' => $media->title,
                    'type' => $media->type->value,
                    'purpose' => $media->purpose->value,
                    'character_id' => $media->character_id,
                    'audience' => $media->audience->value,
                    'discoverable' => (bool) $media->discoverable,
                    'audience_user_ids' => $media->audienceMembers->pluck('user_id')->map(fn ($id): int => (int) $id)->values()->all(),
                    'interests' => $media->interests->pluck('name')->values(),
                    'created_at' => $media->created_at?->toIso8601String(),
                ])->values(),
                'stories' => $user->stories->map(fn ($story): array => [
                    'id' => $story->id,
                    'ulid' => $story->ulid,
                    'title' => $story->title,
                    'type' => $story->type->value,
                    'status' => $story->status->value,
                    'audience' => $story->audience->value,
                    'discoverable' => (bool) $story->discoverable,
                    'interests' => $story->interests->pluck('name')->values(),
                    'created_at' => $story->created_at?->toIso8601String(),
                ])->values(),
                'posts' => $user->posts->map(fn ($post): array => [
                    'id' => $post->id,
                    'ulid' => $post->ulid,
                    'body' => $post->body,
                    'audience' => $post->audience->value,
                    'discoverable' => (bool) $post->discoverable,
                    'character_id' => $post->character_id,
                    'audience_user_ids' => $post->audienceMembers->pluck('user_id')->map(fn ($id): int => (int) $id)->values()->all(),
                    'attachments' => $post->attachments->map(fn ($attachment): array => [
                        'type' => $attachment->attachable_type,
                        'id' => $attachment->attachable_id,
                    ])->values(),
                    'created_at' => $post->created_at?->toIso8601String(),
                ])->values(),
                'comments' => $comments->map(fn (PostComment $comment): array => [
                    'id' => $comment->id,
                    'post_ulid' => $comment->post?->ulid,
                    'parent_id' => $comment->parent_id,
                    'body' => $comment->body,
                    'created_at' => $comment->created_at?->toIso8601String(),
                ])->values(),
                'reactions' => $reactions->map(fn (PostReaction $reaction): array => [
                    'id' => $reaction->id,
                    'post_ulid' => $reaction->post?->ulid,
                    'type' => $reaction->type,
                    'created_at' => $reaction->created_at?->toIso8601String(),
                ])->values(),
                'follow_requests_sent' => $user->sentFollowRequests->map(fn ($follow): array => [
                    'recipient_id' => $follow->recipient_id,
                    'recipient_display_name' => $follow->recipient?->display_name ?? $follow->recipient?->name,
                    'status' => $follow->status,
                    'created_at' => $follow->created_at?->toIso8601String(),
                ])->values(),
                'follow_requests_received' => $user->receivedFollowRequests->map(fn ($follow): array => [
                    'requester_id' => $follow->requester_id,
                    'requester_display_name' => $follow->requester?->display_name ?? $follow->requester?->name,
                    'status' => $follow->status,
                    'created_at' => $follow->created_at?->toIso8601String(),
                ])->values(),
                'interest_ratings' => $user->interestRatings->map(fn ($rating): array => [
                    'interest_id' => $rating->interest_id,
                    'interest_name' => $rating->interest?->name,
                    'character_id' => $rating->character_id,
                    'level' => $rating->level,
                ])->values(),
                'recently_visited' => $recentProfiles->cards($user, forExport: true),
                'mutes' => $mutes->map(fn (Mute $mute): array => [
                    'muted_user_id' => $mute->muted_user_id,
                    'muted_character_id' => $mute->muted_character_id,
                    'created_at' => $mute->created_at?->toIso8601String(),
                ])->values(),
                'hidden_items' => $hides->map(fn (MediaHide $hide): array => [
                    'media_ulid' => $hide->media?->ulid,
                    'whole_photo' => $hide->whole_photo,
                    'created_at' => $hide->created_at?->toIso8601String(),
                ])->values(),
                'notifications' => $user->notifications()->latest()->get()->map(fn ($notification): array => [
                    'id' => $notification->id,
                    'type' => $notification->data['type'] ?? $notification->type,
                    'data' => $notification->data,
                    'read_at' => $notification->read_at?->toIso8601String(),
                    'created_at' => $notification->created_at?->toIso8601String(),
                ])->values(),
            ],
        ])->header('Content-Disposition', 'attachment; filename="vora-account-export.json"');
    }

    /**
     * @param  list<int>  $userIds
     */
    private function syncProfileAudienceMembers(User $user, array $userIds): void
    {
        $target = array_values(array_unique(array_filter($userIds, fn (int $id): bool => $id !== $user->id)));
        $existing = $user->profileAudienceMembers()->pluck('user_id')->map('intval')->all();

        $removed = array_values(array_diff($existing, $target));
        if ($removed !== []) {
            $user->profileAudienceMembers()->whereIn('user_id', $removed)->delete();
        }

        foreach (array_values(array_diff($target, $existing)) as $userId) {
            $user->profileAudienceMembers()->create(['user_id' => $userId]);
        }
    }
}
