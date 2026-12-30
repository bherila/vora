<?php

use App\Http\Controllers\ActivityController;
use App\Http\Controllers\Admin\AdminAppIconController;
use App\Http\Controllers\Admin\AdminAuditController;
use App\Http\Controllers\Admin\AdminDeletedContentController;
use App\Http\Controllers\Admin\AdminInterestController;
use App\Http\Controllers\Admin\AdminInviteController;
use App\Http\Controllers\Admin\AdminMailDeliveryController;
use App\Http\Controllers\Admin\AdminMediaController;
use App\Http\Controllers\Admin\AdminMediaDerivativeController;
use App\Http\Controllers\Admin\AdminMediaDuplicateController;
use App\Http\Controllers\Admin\AdminMediaProcessingController;
use App\Http\Controllers\Admin\AdminMediaSettingsController;
use App\Http\Controllers\Admin\AdminMediaStatsController;
use App\Http\Controllers\Admin\AdminPostCommentController;
use App\Http\Controllers\Admin\AdminPostController;
use App\Http\Controllers\Admin\AdminRefusedSignInController;
use App\Http\Controllers\Admin\AdminReportController;
use App\Http\Controllers\Admin\AdminSiteFeaturesController;
use App\Http\Controllers\Admin\AdminStaticPageController;
use App\Http\Controllers\Admin\AdminStorageSettingsController;
use App\Http\Controllers\Admin\AdminStoryController;
use App\Http\Controllers\Admin\AdminUserController;
use App\Http\Controllers\Admin\AdminUserRestrictionController;
use App\Http\Controllers\Admin\AdminWorkQueueController;
use App\Http\Controllers\Admin\AgentPhotoController;
use App\Http\Controllers\Admin\MediaTagController;
use App\Http\Controllers\AgentInvitationController;
use App\Http\Controllers\Auth\AgeEligibilityController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\PendingApprovalController;
use App\Http\Controllers\Auth\ProviderInvitationController;
use App\Http\Controllers\Auth\ProviderLoginController;
use App\Http\Controllers\BlockController;
use App\Http\Controllers\Branding\AppIconController;
use App\Http\Controllers\BulkTransferController;
use App\Http\Controllers\CanonicalDiscussionController;
use App\Http\Controllers\CharacterController;
use App\Http\Controllers\CharacterProfileController;
use App\Http\Controllers\ChatController;
use App\Http\Controllers\ChatPhotoController;
use App\Http\Controllers\ChatRequestController;
use App\Http\Controllers\ExploreController;
use App\Http\Controllers\FavoriteController;
use App\Http\Controllers\FeedController;
use App\Http\Controllers\Follow\FollowController;
use App\Http\Controllers\HiddenItemController;
use App\Http\Controllers\IdentityController;
use App\Http\Controllers\InterestController;
use App\Http\Controllers\JoinController;
use App\Http\Controllers\LibraryBulkController;
use App\Http\Controllers\LibraryContentController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MediaAssetController;
use App\Http\Controllers\MediaController;
use App\Http\Controllers\MediaShareLinkController;
use App\Http\Controllers\MediaUploadPageController;
use App\Http\Controllers\MuteController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\PostCommentController;
use App\Http\Controllers\PostController;
use App\Http\Controllers\PostReactionController;
use App\Http\Controllers\PrivacyCheckController;
use App\Http\Controllers\ProfileContentController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProfileSetupController;
use App\Http\Controllers\PublicShareController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\SideRailController;
use App\Http\Controllers\StaticPageController;
use App\Http\Controllers\Story\AuthorshipInviteController;
use App\Http\Controllers\Story\StoryAuthorController;
use App\Http\Controllers\StoryController;
use App\Http\Controllers\UploadAgentController;
use App\Http\Controllers\UploadController;
use App\Http\Controllers\UploadDuplicateController;
use App\Http\Controllers\UploadReminderController;
use App\Http\Controllers\VideoChapterController;
use App\Http\Controllers\VideoMomentController;
use App\Http\Controllers\YourMediaController;
use App\Services\Auth\SignIn;
use App\Services\Branding\AppIcon;
use App\Services\Media\AccountStorageUsage;
use App\Services\Media\HiddenItems;
use App\Support\InstanceFeatures;
use BWH\Auth\Http\Middleware\OAuthEndpointCors;
use BWH\Auth\OAuth\Server\OAuthProtectedResource;
use Illuminate\Support\Facades\Route;

if (config('bherila-auth.upload_agent.enabled')) {
    Route::get('/.well-known/oauth-protected-resource/api/mcp/uploads', fn () => OAuthProtectedResource::metadataResponse())
        ->withoutMiddleware('web')->middleware(OAuthEndpointCors::class)->name('upload-agent.metadata');
}

// Home page and static pages (public).
Route::get('/', [StaticPageController::class, 'home'])->name('home');
// Install metadata: the manifest and this installation's uploaded icon.
Route::get('/manifest.webmanifest', [AppIconController::class, 'manifest'])->name('manifest');
Route::get('/app-icon/{variant}.png', [AppIconController::class, 'icon'])
    ->whereIn('variant', array_keys(AppIcon::VARIANTS))->name('app-icon');
Route::get('/privacy', [StaticPageController::class, 'show'])->defaults('slug', 'privacy')->name('privacy');
Route::get('/terms', [StaticPageController::class, 'show'])->defaults('slug', 'terms')->name('terms');
Route::get('/page/{slug}', [StaticPageController::class, 'show'])->name('pages.show');

// Where an invite link opens: who is inviting, then on to the identity provider.
// The limit is generous because guests at one venue share an address.
Route::get('/join/{code}', JoinController::class)->where('code', '[A-Za-z0-9-]{6,40}')
    ->middleware('throttle:120,1,join')->name('join');

// Public share links (one read-only gallery item, no account needed). Each
// request re-checks the link; see ShareLinkService and PublicShareController.
Route::prefix('s/{token}')->where(['token' => '[A-Za-z0-9_-]{43}'])->group(function () {
    Route::get('/', [PublicShareController::class, 'show'])
        ->middleware('throttle:120,1,share-link-view')->name('share.show');
    Route::get('/image/preview', [PublicShareController::class, 'preview'])
        ->middleware('throttle:240,1,share-link-image')->name('share.preview');
    Route::get('/image/{variant}', [PublicShareController::class, 'image'])
        ->where('variant', 'display|poster')
        ->middleware('throttle:240,1,share-link-image')->name('share.image');
    Route::get('/hls/{path?}', [PublicShareController::class, 'hls'])
        ->where('path', '.*')
        ->middleware('throttle:600,1,share-link-hls')->name('share.hls');
});

/*
|--------------------------------------------------------------------------
| Sign-in
|--------------------------------------------------------------------------
| The identity provider (external or embedded) owns passwords, passkeys,
| registration and recovery. /login sends the person there.
*/
Route::get('/login', [LoginController::class, 'show'])->middleware('guest')->name('login');

require __DIR__.'/sign-in-links.php';

// Open to everyone: the language menu is on signed-out pages and account gates too.
Route::post('/api/locale', [LocaleController::class, 'update'])->middleware('throttle:30,1,locale')->name('locale.update');

// The identity provider returns here. Not guest-only: the package refuses a
// response for a flow this session did not start.
Route::get('/oauth/callback', [ProviderLoginController::class, 'callback'])
    // Per address, which a room of guests signing in together shares.
    ->middleware('throttle:120,1,oauth-callback')->name('oauth.callback');

// Outside `auth`: a page left open past its session must still end the
// provider's session, or the next sign-in returns without a prompt.
Route::post('/logout', [ProviderLoginController::class, 'logout'])->name('logout');

/*
|--------------------------------------------------------------------------
| Authenticated (no approval gate — these are the gate pages themselves)
|--------------------------------------------------------------------------
*/
Route::middleware('auth')->group(function () {
    Route::get('/email/verify', [EmailVerificationController::class, 'notice'])->name('verification.notice');
    Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])
        ->middleware(['signed', 'throttle:6,1,verification-verify'])->name('verification.verify');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'resend'])
        ->middleware('throttle:6,1,verification-send')->name('verification.send');
    Route::get('/email/verification-status', [EmailVerificationController::class, 'status'])
        ->middleware('throttle:60,1,verification-status')->name('verification.status');

    Route::patch('/api/account', [ProfileController::class, 'update'])
        ->middleware('throttle:60,1,account-update')->name('account.update');
    Route::post('/api/account/profile-picture', [ProfileController::class, 'storeProfilePicture']);
    Route::post('/api/account/profile-picture/{media}/complete', [ProfileController::class, 'completeProfilePicture']);
    Route::delete('/api/account/profile-picture', [ProfileController::class, 'removeProfilePicture']);
    Route::get('/api/account/profile-setup', [ProfileSetupController::class, 'show']);
    Route::post('/api/account/profile-setup', [ProfileSetupController::class, 'complete'])
        ->middleware('throttle:30,1,profile-setup')->name('account.profile-setup');
    // Rebuilds the whole account export on every request.
    Route::get('/api/account/export', [ProfileController::class, 'export'])->middleware('throttle:3,10,export')->name('account.export');
    Route::get('/api/account/storage', [ProfileController::class, 'storageUsage']);
    Route::post('/api/account/deactivate', [ProfileController::class, 'deactivate']);
    Route::post('/api/account/delete', [ProfileController::class, 'destroy']);

    Route::get('/api/push-subscriptions', [PushSubscriptionController::class, 'status']);
    Route::post('/api/push-subscriptions', [PushSubscriptionController::class, 'store'])->middleware('throttle:10,1,push-subscribe');
    Route::delete('/api/push-subscriptions', [PushSubscriptionController::class, 'destroy']);

    // Viewer-side identity mutes. Settings is available before approval, so its
    // list/unmute API belongs in the same authenticated route group.
    Route::get('/api/mutes', [MuteController::class, 'index']);
    Route::post('/api/mutes', [MuteController::class, 'store']);
    Route::delete('/api/mutes', [MuteController::class, 'destroy']);

    Route::get('/age-eligibility', AgeEligibilityController::class)->name('age.eligibility');
    Route::post('/age-eligibility/birth-date', [AgeEligibilityController::class, 'storeBirthDate'])
        ->middleware('throttle:10,1,age-birth-date')->name('age.birth-date');
    Route::get('/pending-approval', PendingApprovalController::class)->name('approval.pending');
    Route::get('/user/settings', function (AccountStorageUsage $storageUsage) {
        $user = auth()->user();

        return view('user.settings', ['initialData' => ['userSettings' => [
            'name' => $user->name,
            'display_name' => $user->display_name,
            'birth_date' => $user->birth_date?->toDateString(),
            'email' => $user->email,
            'gender' => $user->gender,
            'gender_other' => $user->gender_other,
            'user_type' => $user->user_type,
            'user_type_other' => $user->user_type_other,
            'preferred_user_types' => $user->preferred_user_types ?? [],
            'preferred_genders' => $user->preferred_genders ?? [],
            'profile_audience' => $user->profile_audience?->value ?? 'everyone',
            'audience_user_ids' => $user->profileAudienceMembers()->pluck('user_id')->map(fn ($id) => (int) $id)->values()->all(),
            'id_verified_at' => $user->id_verified_at?->toIso8601String(),
            'name_locked' => (bool) $user->name_locked,
            'provider_account_url' => SignIn::accountSettingsUrl(),
            'notify_new_post' => (bool) $user->notify_new_post,
            'notify_post_reaction' => (bool) $user->notify_post_reaction,
            'notify_post_comment' => (bool) $user->notify_post_comment,
            'notify_follow_request' => (bool) $user->notify_follow_request,
            'notify_follow_accepted' => (bool) $user->notify_follow_accepted,
            'notify_co_author_invite' => (bool) $user->notify_co_author_invite,
            'notify_co_author_invite_accepted' => (bool) $user->notify_co_author_invite_accepted,
            'notify_favorite' => (bool) $user->notify_favorite,
            'notify_message' => (bool) $user->notify_message,
            'web_push_public_key' => config('webpush.vapid.public_key'),
            'web_push_subscription_count' => $user->pushSubscriptions()->count(),
            'storage_usage' => $storageUsage->forUser($user),
            // Null hides the Privacy card: the Hidden items page needs an approved account.
            'hidden_item_count' => $user->isApproved() ? app(HiddenItems::class)->count($user) : null,
            'can_manage_interests' => (bool) (! $user->is_disabled && $user->hasVerifiedEmail() && $user->isApproved()),
        ]]]);
    })->name('user.settings');

    // Reachable while deactivated (exempt in EnsureNotDeactivated) so the user
    // can reactivate or sign out.
    Route::get('/account/deactivated', fn () => view('auth.deactivated'))->name('account.deactivated');
    Route::post('/account/reactivate', [ProfileController::class, 'reactivate'])->name('account.reactivate');

    // Reachable while banned (exempt in EnsureNotBanned) so the user can appeal,
    // deactivate, delete, or sign out.
    Route::get('/account/banned', [ProfileController::class, 'bannedPage'])->name('account.banned');
    Route::get('/account/restrictions', [ProfileController::class, 'restrictionsPage'])->name('account.restrictions');
    Route::post('/api/account/appeal', [ProfileController::class, 'appeal'])->middleware('throttle:account-appeal')->name('account.appeal');

});

/*
|--------------------------------------------------------------------------
| Authenticated + verified + approved app area
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'approved'])->group(function () {
    // The retired dashboard forwards old bookmarks and route callers to the feed.
    Route::get('/dashboard', fn () => redirect()->route('feed'))->name('dashboard');
    Route::get('/feed', [FeedController::class, 'page'])->name('feed');
    Route::get('/me/activity', [ActivityController::class, 'page'])->name('activity.index');
    Route::get('/me/privacy', PrivacyCheckController::class)->name('privacy-check');
    // Every instance: unsubmitted uploads must never be stranded (profiles off included).
    Route::get('/me/media', YourMediaController::class)->name('your-media');
    // Every instance: each viewer's own Hide list, from Event photos and Explore alike.
    Route::get('/me/hidden', [HiddenItemController::class, 'page'])->name('hidden-items');
    Route::get('/api/hidden-items', [HiddenItemController::class, 'index']);
    Route::post('/api/hidden-items', [HiddenItemController::class, 'store'])->middleware('throttle:60,1,hidden-items');
    Route::post('/api/hidden-items/bulk', [HiddenItemController::class, 'storeSelection'])->middleware('throttle:20,1,hidden-items-bulk');
    Route::delete('/api/hidden-items/bulk', [HiddenItemController::class, 'destroySelection'])->middleware('throttle:20,1,hidden-items-bulk-undo');
    Route::delete('/api/hidden-items/{ulid}', [HiddenItemController::class, 'destroy'])->whereUlid('ulid')->middleware('throttle:60,1,hidden-items');
    Route::get('/api/me/activity', [ActivityController::class, 'index'])->name('activity.api.index');
    Route::delete('/api/me/activity/comments/{ulid}', [ActivityController::class, 'destroyComment'])
        ->name('activity.comments.destroy');
    Route::get('/interests/{interest}', [InterestController::class, 'show'])->name('interests.show');
    Route::get('/messages/{conversation?}', [ChatController::class, 'page'])
        ->where('conversation', '[0-9A-HJKMNP-TV-Z]{26}')
        ->name('chat.index');
    Route::post('/api/onboarding/dismiss', [OnboardingController::class, 'dismiss']);
    Route::post('/api/identity', [IdentityController::class, 'update']);
    Route::get('/api/side-rail', [SideRailController::class, 'show']);
    Route::delete('/api/side-rail/history', [SideRailController::class, 'clearHistory']);
    Route::get('/api/blocks', [BlockController::class, 'index']);
    Route::delete('/api/blocks/{block}', [BlockController::class, 'destroy']);
    Route::prefix('api/chat')->group(function () {
        Route::post('/requests/{account}/{action}', [ChatRequestController::class, 'handle'])
            ->whereUlid('account')->whereIn('action', ['ask', 'accept', 'decline'])->middleware('throttle:10,1,chat-request');
        Route::get('/messages/{ulid}/play/{path}', [ChatPhotoController::class, 'play'])->whereUlid('ulid')->where('path', '.*')->name('chat.attachment');
        Route::get('/photos', [ChatPhotoController::class, 'choices']);
        Route::get('/photos/{photo}', [ChatPhotoController::class, 'preview'])->whereUlid('photo');
        Route::get('/messages/{message}/photo', [ChatPhotoController::class, 'show'])->whereUlid('message');
        Route::get('/messages/{message}/links', [ChatPhotoController::class, 'links'])->whereUlid('message');
        Route::get('/media/{ulid}/sends', [ChatController::class, 'mediaSends'])->whereUlid('ulid')->middleware('throttle:120,1,chat-media-sends');
        Route::post('/messages/{message}/library', [ChatPhotoController::class, 'save'])->whereUlid('message')->middleware('throttle:30,1,chat-library');
        Route::get('/sync', [ChatController::class, 'sync']);
        Route::get('/unread-count', [ChatController::class, 'unreadCount']);
        Route::get('/conversations', [ChatController::class, 'index']);
        Route::post('/conversations', [ChatController::class, 'store'])->middleware('throttle:30,1,chat-start');
        Route::get('/conversations/{conversation}', [ChatController::class, 'show']);
        Route::get('/conversations/{conversation}/messages', [ChatController::class, 'messages']);
        Route::post('/conversations/{conversation}/messages', [ChatController::class, 'send'])
            ->middleware('throttle:60,1,chat-send');
        Route::post('/conversations/{conversation}/read', [ChatController::class, 'markRead'])->middleware('throttle:300,1,chat-view');
        Route::match(['put', 'delete'], '/conversations/{conversation}/messages/{message}/saved', [ChatController::class, 'keep'])->middleware('throttle:60,1,chat-keep');
        Route::delete('/conversations/{conversation}/messages/{message}', [ChatController::class, 'unsend'])->middleware('throttle:60,1,chat-unsend');
    });
    // Keep the retired characters index pointed at the profile for old bookmarks;
    // create/edit use the dedicated persona editor routes below.
    Route::get('/characters', fn () => redirect()->route('me'))->name('characters');
    Route::get('/personas/new', [CharacterController::class, 'createPage'])->name('characters.create');

    // An administrator, or anyone with invites left from a balance an
    // administrator issued, asks the provider to email an invitation.
    Route::get('/invitations', [ProviderInvitationController::class, 'page'])->name('invitations');
    Route::get('/api/invitations', [ProviderInvitationController::class, 'index']);
    Route::middleware('throttle:20,1,provider-invitations')->group(function () {
        Route::post('/api/invitations', [ProviderInvitationController::class, 'store']);
        Route::post('/api/invitations/{providerInvitation}/resend', [ProviderInvitationController::class, 'resend']);
        Route::post('/api/invitations/{providerInvitation}/revoke', [ProviderInvitationController::class, 'revoke']);
        Route::patch('/api/invitations/{providerInvitation}/administrator', [ProviderInvitationController::class, 'administrator']);
        Route::post('/api/invite-links', [ProviderInvitationController::class, 'storeLink']);
        Route::post('/api/invite-links/{inviteLink}/cancel', [ProviderInvitationController::class, 'cancelLink']);
    });

    // /media is retired: media now lives on the profile (upload + management) and
    // Explore is the cross-profile browse. Redirect old links/bookmarks there.
    Route::get('/media', fn () => redirect()->route('explore'))->name('media');
    Route::get('/m/{ulid}', [MediaController::class, 'viewPage'])->name('media.view');
    Route::get('/m/{ulid}/edit', [MediaController::class, 'editPage'])->where('ulid', '[0-9A-HJKMNP-TV-Z]{26}')->name('media.edit');
    // One upload page for every destination; the query picks where it starts.
    Route::get('/upload', [MediaUploadPageController::class, 'page'])->name('media.upload');

    Route::get('/library', [LibraryController::class, 'page'])->name('library');
    Route::get('/library/upload', [MediaUploadPageController::class, 'libraryRedirect'])->name('library.upload');
    Route::get('/library/items/{ulid}', [LibraryController::class, 'itemPage'])->where('ulid', '[0-9A-HJKMNP-TV-Z]{26}')->name('library.items.show');
    Route::get('/api/bulk-downloads/{token}', [BulkTransferController::class, 'download'])->where('token', '[A-Za-z0-9]{48}')->middleware('throttle:10,1,bulk-download')->name('bulk-transfer.download');
    Route::prefix('api/library')->group(function () {
        Route::get('/items', [LibraryController::class, 'index']);
        Route::post('/notes', [LibraryController::class, 'storeNote']);
        Route::post('/upload-duplicates', UploadDuplicateController::class)->middleware('throttle:60,1,library-upload-duplicates')->name('library.upload-duplicates');
        // Superseded by POST /api/uploads; kept for one release for cached clients and the service worker.
        Route::post('/uploads', [LibraryController::class, 'upload'])->middleware('throttle:library-upload-reserve');
        Route::post('/save', [LibraryController::class, 'save']);
        Route::post('/items/bulk', LibraryBulkController::class);
        Route::post('/items/bulk-save', [BulkTransferController::class, 'save'])->middleware('throttle:10,1,bulk-save')->name('bulk-transfer.library.save');
        Route::post('/items/bulk-downloads', [BulkTransferController::class, 'prepare'])->middleware('throttle:5,1,bulk-prepare')->name('bulk-transfer.library.prepare');
        Route::get('/personas', [LibraryController::class, 'personas']);
        Route::get('/collections', [LibraryController::class, 'collections']);
        Route::post('/collections', [LibraryController::class, 'storeCollection']);
        Route::patch('/collections/{ulid}', [LibraryController::class, 'updateCollection']);
        Route::delete('/collections/{ulid}', [LibraryController::class, 'destroyCollection']);
        Route::put('/collections/{ulid}/sharing', [LibraryController::class, 'shareCollection']);
        Route::get('/items/{ulid}', [LibraryController::class, 'show']);
        Route::patch('/items/{ulid}', [LibraryController::class, 'updateItem']);
        Route::delete('/items/{ulid}', [LibraryController::class, 'destroyItem']);
        Route::put('/items/{ulid}/sharing', [LibraryController::class, 'shareItem']);
        Route::post('/items/{ulid}/collections', [LibraryController::class, 'addMembership']);
        Route::delete('/items/{ulid}/collections/{collectionUlid}', [LibraryController::class, 'removeMembership']);
        Route::get('/items/{ulid}/assets/{variant}', [LibraryContentController::class, 'asset'])->name('library.asset');
        Route::get('/items/{ulid}/download', [BulkTransferController::class, 'downloadItem'])->middleware('throttle:20,1,library-download')->name('library.download');
        Route::get('/items/{ulid}/live/{path?}', [LibraryContentController::class, 'live'])
            ->where('path', '.*')->name('library.live');
        Route::get('/items/{ulid}/hls/{path?}', [LibraryContentController::class, 'hls'])
            ->where('path', '.*')->name('library.hls');
    });

    // Cross-user exploration of approved, discoverable media.
    Route::get('/explore', [ExploreController::class, 'page'])->name('explore');
    Route::get('/api/explore', [ExploreController::class, 'apiIndex']);
    Route::get('/api/explore/stories', [ExploreController::class, 'apiStories']);
    Route::get('/api/explore/personas', [ExploreController::class, 'apiPersonas']);

    // A persona's public profile, resolved by ulid. Gated on the character's
    // own audience — deliberately independent of the owner's profile gate.
    Route::get('/c/{ulid}/edit', [CharacterController::class, 'editPage'])->name('characters.edit');
    // Same viewer rule and rows as GET /api/characters/{character}/followers.
    Route::get('/c/{ulid}/followers', [FollowController::class, 'characterFollowersPage'])->name('characters.followers');
    Route::get('/c/{ulid}', [CharacterProfileController::class, 'page'])->name('characters.view');
    Route::prefix('api/c/{ulid}')->group(function () {
        Route::get('/counts', [CharacterProfileController::class, 'counts']);
        Route::get('/media', [CharacterProfileController::class, 'media']);
        Route::get('/stories', [CharacterProfileController::class, 'stories']);
        Route::get('/posts', [CharacterProfileController::class, 'posts']);
    });

    // Stories workspace + shareable single-story reader.
    Route::get('/stories', [StoryController::class, 'page'])->name('stories');
    Route::get('/s/{ulid}', [StoryController::class, 'readerPage'])->name('stories.view');

    // The signed-in user's own profile (the same container view as other people's
    // profiles, in owner mode).
    Route::get('/me', [FollowController::class, 'me'])->name('me');
    Route::get('/me/edit', [FollowController::class, 'edit'])->name('me.edit');

    Route::get('/users', [FollowController::class, 'directory'])->name('users.directory');
    Route::get('/users/follow-requests', [FollowController::class, 'inboxPage'])->name('users.follow-requests');
    Route::get('/users/{user}', [FollowController::class, 'profilePage'])->name('users.profile');

    Route::prefix('api/characters')->group(function () {
        Route::get('/', [CharacterController::class, 'index']);
        Route::post('/', [CharacterController::class, 'store']);
        Route::patch('/{character}', [CharacterController::class, 'update']);
        Route::delete('/{character}', [CharacterController::class, 'destroy']);
        Route::get('/{character}/followers', [FollowController::class, 'characterFollowers']);
        Route::post('/{character}/follow', [FollowController::class, 'followCharacter']);
        Route::post('/{blockCharacter}/block', [BlockController::class, 'blockCharacter']);
        Route::delete('/{character}/block', [BlockController::class, 'unblockCharacter']);
        Route::post('/{character}/profile-picture', [CharacterController::class, 'storeProfilePicture']);
        Route::post('/{character}/profile-picture/{media}/complete', [CharacterController::class, 'completeProfilePicture']);
        Route::delete('/{character}/profile-picture', [CharacterController::class, 'removeProfilePicture']);
    });

    // Saved favorites (polymorphic). Toggling is on the current user; the listing
    // is per-profile and privacy-intersected in the controller.
    Route::post('/api/favorites', [FavoriteController::class, 'store'])->middleware('throttle:60,1,favorites');
    Route::delete('/api/favorites', [FavoriteController::class, 'destroy'])->middleware('throttle:60,1,favorites');

    // Abuse reports (polymorphic: media, stories, posts). Throttled — a handful
    // of reports a minute is plenty and this blunts report-spam.
    Route::post('/api/reports', [ReportController::class, 'store'])->middleware('throttle:10,1,reports');
    Route::delete('/api/share-links/{linkUlid}', [MediaShareLinkController::class, 'destroy'])->middleware('throttle:60,1,share-link-revoke');

    Route::prefix('api/users')->group(function () {
        Route::get('/', [FollowController::class, 'users']);
        Route::get('/follow-requests/count', [FollowController::class, 'count']);
        Route::get('/follow-requests', [FollowController::class, 'inbox']);
        Route::post('/follow-requests/{followRequest}/accept', [FollowController::class, 'accept']);
        Route::post('/follow-requests/{followRequest}/decline', [FollowController::class, 'decline']);
        Route::get('/{user}/favorites', [FavoriteController::class, 'index']);
        Route::get('/{user}/content-counts', [ProfileContentController::class, 'counts']);
        Route::get('/{user}/recent-content', [ProfileContentController::class, 'recent']);
        Route::get('/{user}/media', [ProfileContentController::class, 'media']);
        Route::get('/{user}/stories', [ProfileContentController::class, 'stories']);
        Route::get('/{user}/posts', [ProfileContentController::class, 'posts']);
        Route::get('/{user}', [FollowController::class, 'profile']);
        Route::post('/{user}/follow-requests', [FollowController::class, 'requestFollow']);
        Route::post('/{blockUser}/block', [BlockController::class, 'blockUser']);
        Route::delete('/{user}/block', [BlockController::class, 'unblockUser']);
    });

    Route::prefix('api/stories')->group(function () {
        Route::get('/', [StoryController::class, 'index']);
        Route::post('/', [StoryController::class, 'store']);
        Route::get('/by-ulid/{ulid}', [StoryController::class, 'showByUlid']);
        Route::get('/{story}', [StoryController::class, 'show']);
        Route::patch('/{story}', [StoryController::class, 'update']);
        Route::delete('/{story}', [StoryController::class, 'destroy']);
        Route::put('/{story}/graph', [StoryController::class, 'saveGraph']);
        Route::get('/{story}/authors', [StoryAuthorController::class, 'index']);
        Route::post('/{story}/authors', [StoryAuthorController::class, 'invite']);
        Route::patch('/{story}/authors/{user}', [StoryAuthorController::class, 'update']);
        // withTrashed: a co-author who soft-deleted their account still has a
        // story_authors row the owner must be able to remove.
        Route::delete('/{story}/authors/{user}', [StoryAuthorController::class, 'destroy'])->withTrashed();
    });

    // Co-author invitations — the story side of the shared acceptance inbox.
    Route::prefix('api/authorship-invites')->group(function () {
        Route::get('/', [AuthorshipInviteController::class, 'inbox']);
        Route::get('/count', [AuthorshipInviteController::class, 'count']);
        Route::post('/{storyAuthor}/accept', [AuthorshipInviteController::class, 'accept']);
        Route::post('/{storyAuthor}/decline', [AuthorshipInviteController::class, 'decline']);
    });

    Route::prefix('uploads/agent')->name('upload-agent.')->controller(UploadAgentController::class)->group(function (): void {
        Route::get('/', 'show')->name('show');
        Route::post('/connect', 'connect')->middleware('throttle:upload-agent-connect')->name('connect');
        Route::post('/revoke', 'revoke')->middleware('throttle:upload-agent-revoke')->name('revoke');
        Route::get('/invitations/{id}', [AgentInvitationController::class, 'show'])
            ->whereUuid('id')->middleware('throttle:upload-agent-review')->name('invitations');
        Route::post('/invitations/{id}', [AgentInvitationController::class, 'apply'])
            ->whereUuid('id')->middleware('throttle:20,1,provider-invitations')->name('invitations.apply');
        Route::get('/photos/{id}', [AgentPhotoController::class, 'show'])
            ->whereUuid('id')->middleware(['can:admin-only', 'throttle:upload-agent-review'])->name('photos');
        Route::post('/photos/{id}', [AgentPhotoController::class, 'apply'])
            ->whereUuid('id')->middleware(['can:admin-only', 'throttle:agent-photo-apply'])->name('photos.apply');
        Route::get('/review/{id}', 'review')->whereUuid('id')->middleware('throttle:upload-agent-review')->name('review');
        Route::post('/review/{id}', 'confirm')->whereUuid('id')->middleware('throttle:upload-submit')->name('confirm');
    });

    // Upload now, share on Submit (docs/media/upload-draft-review.md). The
    // reserved files complete through the /api/media routes below. These work
    // on every instance that can upload, event-only ones included.
    Route::prefix('api/uploads')->group(function () {
        // Per account and destination kind (RateLimits), never per destination ulid.
        Route::post('/', [UploadController::class, 'reserve'])->middleware('throttle:upload-reserve');
        Route::post('/duplicates', [UploadController::class, 'duplicates'])->middleware('throttle:upload-duplicates');
        // Submit can announce a batch to followers: its own, tighter limiter.
        Route::post('/commit', [UploadController::class, 'commit'])->middleware('throttle:upload-submit');
        Route::get('/batches', [UploadController::class, 'batches']);
        Route::patch('/batches/{batch}/destination', [UploadController::class, 'choose'])->whereUuid('batch')->middleware('throttle:upload-reserve');
        Route::get('/batches/{batch}', [UploadController::class, 'batch']);
        Route::delete('/unsubmitted', [UploadController::class, 'discard'])->middleware('throttle:upload-discard');
        // Opt-in reminders for interrupted uploads: this device's choice, and
        // the page's coalesced report for one batch (RateLimits).
        Route::get('/reminders', [UploadReminderController::class, 'show']);
        Route::put('/reminders', [UploadReminderController::class, 'update'])->middleware('throttle:upload-reminder-opt-in');
        Route::post('/batches/{batch}/reminder', [UploadReminderController::class, 'signal'])->whereUuid('batch')->middleware('throttle:upload-reminder-signal');
    });

    Route::prefix('api/media')->group(function () {
        Route::get('/', [MediaController::class, 'index']);
        Route::post('/upload-duplicates', UploadDuplicateController::class)->middleware(['module:galleries', 'throttle:60,1,media-upload-duplicates'])->name('media.upload-duplicates');
        // Each upload compares its hash with the owner's recent photos. Superseded
        // by POST /api/uploads; kept for one release for cached clients.
        Route::post('/', [MediaController::class, 'store'])->middleware('throttle:120,1,media-upload');
        Route::patch('/bulk', [MediaController::class, 'bulkUpdate']);
        Route::delete('/bulk', [MediaController::class, 'bulkDestroy']);
        Route::post('/by-ulid/{ulid}/request-review', [MediaController::class, 'requestGalleryReview'])->whereUlid('ulid')->middleware('throttle:10,1,media-review-request');
        Route::get('/by-ulid/{ulid}', [MediaController::class, 'showByUlid']);
        Route::get('/by-ulid/{ulid}/asset/{variant}', [MediaAssetController::class, 'show'])
            ->where('variant', 'original|display|thumbnail')
            ->name('media.asset');
        Route::get('/by-ulid/{ulid}/share-links', [MediaShareLinkController::class, 'index']);
        Route::post('/by-ulid/{ulid}/share-links', [MediaShareLinkController::class, 'store'])
            ->middleware('throttle:30,60,share-link-create');
        Route::get('/by-ulid/{ulid}/chapters.vtt', [VideoChapterController::class, 'vtt'])->name('media.chapters.vtt');
        Route::put('/by-ulid/{ulid}/chapters', [VideoChapterController::class, 'update'])
            ->middleware('throttle:30,1,video-chapters');
        Route::get('/by-ulid/{ulid}/moments', [VideoMomentController::class, 'index']);
        // Each new moment can write a frame request and wake the frame worker.
        Route::post('/by-ulid/{ulid}/moments', [VideoMomentController::class, 'store'])
            ->middleware('throttle:30,1,video-moments');
        Route::post('/by-ulid/{ulid}/cover', [VideoMomentController::class, 'useAsCover'])
            ->middleware('throttle:10,1,video-cover');
        Route::get('/by-ulid/{ulid}/scene-suggestions', [VideoChapterController::class, 'sceneSuggestions'])
            ->name('media.scene-suggestions');
        Route::get('/by-ulid/{ulid}/scene-suggestions/{ms}/thumbnail', [VideoChapterController::class, 'sceneThumbnail'])
            ->where('ms', '[0-9]{1,9}')
            ->name('media.scene-thumbnail');
        Route::post('/{media}/multipart/init', [MediaController::class, 'initMultipart']);
        Route::post('/{media}/multipart/parts', [MediaController::class, 'presignMultipartParts']);
        // Completing an upload can queue a video's review copy (and its
        // transcode); one bucket for both completion routes, matching creation.
        Route::post('/{media}/multipart/complete', [MediaController::class, 'completeMultipart'])
            ->middleware('throttle:120,1,media-complete');
        Route::post('/{media}/multipart/abort', [MediaController::class, 'abortMultipart']);
        // HLS playback proxy: manifests served inline (rewritten), segments 302-redirected to R2.
        Route::get('/{media}/hls/{path?}', [MediaController::class, 'streamHls'])
            ->where('path', '.*')
            ->name('media.hls');
        // A Live Photo's clip rendition, proxied the same way.
        Route::get('/{media}/live/{path?}', [MediaController::class, 'streamLive'])
            ->where('path', '.*')
            ->name('media.live');
        Route::post('/{media}/complete', [MediaController::class, 'complete'])
            ->middleware('throttle:120,1,media-complete');
        Route::post('/{media}/cancel-upload', [MediaController::class, 'cancelUpload']);
        Route::get('/{media}', [MediaController::class, 'show']);
        Route::patch('/{media}', [MediaController::class, 'update']);
        Route::delete('/{media}', [MediaController::class, 'destroy']);
    });

    Route::prefix('api/moments')->group(function () {
        Route::post('/{moment}/provisional/complete', [VideoMomentController::class, 'completeProvisional'])
            ->middleware('throttle:30,1,video-moments');
        Route::post('/{moment}/retry', [VideoMomentController::class, 'retry'])
            ->middleware('throttle:30,1,video-moments');
        Route::patch('/{moment}', [VideoMomentController::class, 'update'])->middleware('throttle:60,1,video-moment-edits');
        Route::delete('/{moment}', [VideoMomentController::class, 'destroy'])->middleware('throttle:60,1,video-moment-edits');
        Route::get('/{moment}/image/{variant}', [VideoMomentController::class, 'image'])
            ->where('variant', 'full|thumb')
            ->name('moments.image');
    });

    Route::prefix('api/posts')->group(function () {
        Route::get('/', [PostController::class, 'index']);
        // Each post fans out to every follower.
        Route::post('/', [PostController::class, 'store'])->middleware('throttle:10,1,post-create');
        Route::get('/by-ulid/{ulid}', [PostController::class, 'showByUlid']);
        Route::get('/by-ulid/{ulid}/attachments', [PostController::class, 'attachments'])
            ->middleware('throttle:120,1,post-attachments-read')
            ->name('posts.attachments.index');
        Route::delete('/{post}', [PostController::class, 'destroy']);
        Route::post('/{post}/reactions', [PostReactionController::class, 'store'])->middleware('throttle:60,1,reactions');
        Route::delete('/{post}/reactions', [PostReactionController::class, 'destroy'])->middleware('throttle:60,1,reactions');
        Route::get('/{post}/comments', [PostCommentController::class, 'index'])
            ->middleware('throttle:120,1,post-comments-read')
            ->name('posts.comments.index');
        Route::post('/{post}/comments', [PostCommentController::class, 'store'])->middleware('throttle:20,1,comment-create');
        Route::delete('/{post}/comments/{comment}', [PostCommentController::class, 'destroy']);
    });

    // Shareable single-post page (the URL notifications link to).
    Route::get('/p/{ulid}', [PostController::class, 'viewPage'])->name('posts.view');

    Route::get('/api/feed', [FeedController::class, 'index']);
    Route::post('/api/media/by-ulid/{ulid}/discussion', [CanonicalDiscussionController::class, 'media'])
        ->name('media.discussion.start');
    Route::post('/api/stories/by-ulid/{ulid}/discussion', [CanonicalDiscussionController::class, 'story'])
        ->name('stories.discussion.start');

    Route::view('/notifications', 'notifications.index')->name('notifications.index');
    Route::prefix('api/notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::get('/unread-count', [NotificationController::class, 'unreadCount']);
        Route::post('/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('/{id}/read', [NotificationController::class, 'markRead']);
    });
});

/*
|--------------------------------------------------------------------------
| Admin (approved admins only)
|--------------------------------------------------------------------------
*/
Route::middleware(['auth', 'approved', 'can:admin-only'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', AdminWorkQueueController::class)->name('home');
    // The work queue's address before it became the landing page.
    Route::get('/work-queue', fn () => redirect()->route('admin.home'))->name('work-queue');
    Route::get('/users', [AdminUserController::class, 'index'])->name('users');
    Route::get('/invites', [AdminInviteController::class, 'index'])->name('invites');
    Route::get('/audit-log', [AdminAuditController::class, 'index'])->name('audit-log');
    Route::get('/mail-deliveries', [AdminMailDeliveryController::class, 'index'])->name('mail-deliveries');
    Route::get('/media-stats', [AdminMediaStatsController::class, 'index'])->name('media-stats');
    Route::get('/app-icon', [AdminAppIconController::class, 'index'])->name('app-icon');
    Route::get('/interests', [AdminInterestController::class, 'index'])->name('interests');
    Route::get('/media', [AdminMediaController::class, 'index'])->name('media');
    Route::get('/media-duplicates', [AdminMediaDuplicateController::class, 'index'])->name('media-duplicates');
    Route::get('/media/processing', [AdminMediaProcessingController::class, 'index'])->name('media-processing');
    // The Thumbnails page, now the Photos tab.
    Route::redirect('/media/thumbnails', '/admin/media/processing?tab=photos')->name('media-thumbnails');
    Route::get('/reports', [AdminReportController::class, 'index'])->name('reports');
    Route::get('/stories', [AdminStoryController::class, 'index'])->name('stories');
    Route::get('/deleted-content', [AdminDeletedContentController::class, 'index'])->name('deleted-content');
    Route::get('/pages', [AdminStaticPageController::class, 'index'])->name('pages');
    Route::get('/posts', fn () => view('admin.posts'))->name('posts');
    Route::get('/features', [AdminSiteFeaturesController::class, 'index'])->name('features');
});

// Admin JSON API — session-authenticated (web middleware), admin-gated. The
// admin-only ability already enforces the full access model (admin + approved +
// not disabled) and returns a clean 403 for JSON callers.
Route::middleware(['auth', 'approved', 'can:admin-only'])->prefix('api/admin')->group(function () {
    Route::get('/media-tags', [MediaTagController::class, 'index']);
    Route::middleware('throttle:30,1,manage-media-tags')->group(function (): void {
        Route::post('/media-tags', [MediaTagController::class, 'store']);
        Route::put('/media-tags/{mediaTag}', [MediaTagController::class, 'update']);
        Route::delete('/media-tags/{mediaTag}', [MediaTagController::class, 'destroy']);
    });
    Route::get('/users', [AdminUserController::class, 'apiIndex']);
    Route::get('/users/{user}', [AdminUserController::class, 'show'])->withTrashed();
    Route::put('/storage-settings', AdminStorageSettingsController::class);
    Route::get('/features', [AdminSiteFeaturesController::class, 'show']);
    Route::put('/features', [AdminSiteFeaturesController::class, 'update'])->middleware('throttle:admin-site-features');
    Route::post('/users/{user}/approve', [AdminUserController::class, 'approve']);
    Route::patch('/users/{user}', [AdminUserController::class, 'update']);
    Route::post('/users/{user}/ban', [AdminUserController::class, 'ban']);
    Route::post('/users/{user}/unban', [AdminUserController::class, 'unban']);
    // Read the appeal, keep the ban or restriction. Lifting either answers it too.
    Route::post('/users/{user}/appeal/uphold', [AdminUserController::class, 'upholdAppeal'])->middleware('throttle:admin-appeal-reviews');
    Route::post('/users/{user}/legal-hold', [AdminUserController::class, 'legalHold']);
    Route::get('/users/{user}/restrictions', [AdminUserRestrictionController::class, 'index']);
    Route::post('/users/{user}/restrictions', [AdminUserRestrictionController::class, 'store']);
    Route::delete('/users/{user}/restrictions/{restriction}', [AdminUserRestrictionController::class, 'destroy']);
    // Invite balances fund invitations sent through the identity provider.
    Route::post('/users/{user}/invites', [AdminUserController::class, 'issueInvites'])->middleware('throttle:admin-user-invites');
    // Purge/restore also operate on soft-deleted users, so include trashed in the binding.
    Route::delete('/users/{user}', [AdminUserController::class, 'destroy'])->withTrashed();
    Route::post('/users/{user}/restore', [AdminUserController::class, 'restore'])->withTrashed();
    // Identities refused sign-in after an admin purge, and lifting one.
    Route::get('/refused-sign-ins', [AdminRefusedSignInController::class, 'index']);
    Route::delete('/refused-sign-ins/{refusedSignIn}', [AdminRefusedSignInController::class, 'destroy'])
        ->middleware('throttle:admin-refused-sign-ins');

    Route::get('/invites', [AdminInviteController::class, 'apiIndex']);
    Route::put('/invites/settings', [AdminInviteController::class, 'updateSettings']);
    Route::prefix('group-invite-links')->middleware('throttle:20,1,group-invite-links')->group(function (): void {
        Route::get('/', [ProviderInvitationController::class, 'groups']);
        Route::post('/', [ProviderInvitationController::class, 'storeGroup']);
        Route::post('/{codeId}/revoke', [ProviderInvitationController::class, 'revokeGroup'])->whereNumber('codeId');
    });
    // Gives invites to every eligible account at once (one provider change each under its rules).
    Route::post('/invites/issue', [AdminInviteController::class, 'issueToAll'])->middleware('throttle:admin-invites-issue-all');

    Route::get('/mail-deliveries', [AdminMailDeliveryController::class, 'apiIndex']);
    Route::get('/media-stats/events', [AdminMediaStatsController::class, 'events']);
    Route::get('/media-stats/events/{ulid}/items', [AdminMediaStatsController::class, 'eventItems'])->where('ulid', '[0-9A-Za-z]{26}|none');
    Route::get('/media-stats/users/{user}/access', [AdminMediaStatsController::class, 'userAccess'])->withTrashed();
    Route::get('/media/{ulid}/access', [AdminMediaStatsController::class, 'mediaAccess'])->whereUlid('ulid');
    Route::get('/app-icon', [AdminAppIconController::class, 'show']);
    Route::post('/app-icon', [AdminAppIconController::class, 'store']);
    Route::delete('/app-icon', [AdminAppIconController::class, 'destroy']);
    Route::put('/app-icon/short-name', [AdminAppIconController::class, 'updateShortName']);

    Route::get('/interests', [AdminInterestController::class, 'apiIndex']);
    Route::post('/interests', [AdminInterestController::class, 'store']);
    Route::put('/interests/{interest:id}', [AdminInterestController::class, 'update']);
    Route::delete('/interests/{interest:id}', [AdminInterestController::class, 'destroy']);
    Route::get('/interest-requests', [AdminInterestController::class, 'apiRequestIndex']);
    Route::put('/interest-requests/{interestRequest}', [AdminInterestController::class, 'updateRequest']);
    Route::delete('/interest-requests/{interestRequest}', [AdminInterestController::class, 'destroyRequest']);
    Route::post('/interest-requests/{interestRequest}/approve', [AdminInterestController::class, 'approveRequest']);
    Route::post('/interest-requests/{interestRequest}/reject', [AdminInterestController::class, 'rejectRequest']);

    Route::get('/media', [AdminMediaController::class, 'apiIndex'])->middleware('throttle:admin-media-review');
    Route::get('/media/processing-state', [AdminMediaController::class, 'processingState'])->middleware('throttle:admin-media-review');
    Route::put('/media/settings', AdminMediaSettingsController::class);
    Route::get('/media-duplicates', [AdminMediaDuplicateController::class, 'apiIndex']);
    Route::post('/media/{media}/duplicate-review', [AdminMediaDuplicateController::class, 'queueReview']);
    Route::post('/media/{media}/moderate', [AdminMediaController::class, 'moderate'])->withTrashed();
    Route::put('/media/{media}/photo-border', [AdminMediaController::class, 'photoBorder'])->withTrashed();
    // Media processing (docs/media/media-processing.md).
    Route::get('/media/processing', [AdminMediaProcessingController::class, 'status'])->middleware('throttle:admin-media-processing');
    Route::get('/media/processing/photos', [AdminMediaProcessingController::class, 'photos'])->middleware('throttle:admin-media-processing');
    Route::post('/media/{media}/transcode-retry', [AdminMediaProcessingController::class, 'retry'])->middleware('throttle:admin-transcode-retry');
    // Thumbnail rebuild tool (docs/media/thumbnail-rebuild.md); each step has its own limiter.
    Route::get('/media/thumbnails/scan', [AdminMediaDerivativeController::class, 'scan'])->middleware('throttle:admin-derivative-scan');
    Route::post('/media/{media}/derivative-rebuilds', [AdminMediaDerivativeController::class, 'start'])->middleware('throttle:admin-derivative-start');
    Route::get('/media/derivative-rebuilds/{rebuild}/source', [AdminMediaDerivativeController::class, 'source'])->middleware('throttle:admin-derivative-source');
    Route::post('/media/derivative-rebuilds/{rebuild}/upload', [AdminMediaDerivativeController::class, 'upload'])->middleware('throttle:admin-derivative-upload');
    Route::post('/media/derivative-rebuilds/{rebuild}/complete', [AdminMediaDerivativeController::class, 'complete'])->middleware('throttle:admin-derivative-complete');

    Route::get('/reports', [AdminReportController::class, 'apiIndex']);
    Route::get('/reports/{ulid}/play/{path}', [ChatPhotoController::class, 'play'])->whereNumber('ulid')->where('path', '.*')->name('reports.attachment');
    Route::get('/reports/{report}/photo', [ChatPhotoController::class, 'reported']);
    Route::post('/reports/{report}/act', [AdminReportController::class, 'act']);

    Route::get('/deleted-content', [AdminDeletedContentController::class, 'apiIndex']);
    Route::post('/deleted-content/{type}/{id}/restore', [AdminDeletedContentController::class, 'restore']);
    Route::delete('/deleted-content/{type}/{id}', [AdminDeletedContentController::class, 'destroy']);

    Route::get('/posts', [AdminPostController::class, 'apiIndex']);
    Route::post('/posts/{post}/moderate', [AdminPostController::class, 'moderate']);
    Route::get('/post-comments', [AdminPostCommentController::class, 'apiIndex']);
    Route::post('/post-comments/{postComment}/moderate', [AdminPostCommentController::class, 'moderate']);

    Route::get('/stories', [AdminStoryController::class, 'apiIndex']);
    Route::post('/stories/{story}/moderate', [AdminStoryController::class, 'moderate']);

    Route::get('/pages', [AdminStaticPageController::class, 'apiIndex']);
    Route::post('/pages', [AdminStaticPageController::class, 'store']);
    Route::post('/pages/seed-defaults', [AdminStaticPageController::class, 'seedDefaults']);
    Route::put('/pages/{staticPage}', [AdminStaticPageController::class, 'update']);
});

Route::middleware(['auth', 'approved'])->prefix('api/interests')->group(function () {
    // Ratings target (user, character|null); character_id is passed in the query
    // (GET) or body (POST) so the same endpoints serve user and character profiles.
    Route::get('/', [InterestController::class, 'apiIndex']);
    Route::post('/ratings', [InterestController::class, 'batchRate']);
    Route::post('/inherit', [InterestController::class, 'setInheritance']);
    Route::post('/request', [InterestController::class, 'requestNew']);
});

require __DIR__.'/events.php';
require __DIR__.'/location.php';

// Keep route names stable for existing links and cached routes. The deployment
// capability is enforced on every request, including direct API requests.
foreach (Route::getRoutes() as $instanceRoute) {
    foreach (InstanceFeatures::routeModules($instanceRoute->uri()) as $module) {
        $instanceRoute->middleware('module:'.$module);
    }
}
