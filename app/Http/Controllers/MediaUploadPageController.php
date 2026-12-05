<?php

namespace App\Http\Controllers;

use App\Enums\Audience;
use App\Models\User;
use App\Services\Media\MediaResponseService;
use App\Support\MediaUploadContext;
use App\Support\UserPresenter;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * The full-page profile media uploader. Uploads still go through the
 * throttled /api/media endpoints; this only renders the page and its context.
 */
class MediaUploadPageController extends Controller
{
    public function __construct(private readonly MediaResponseService $mediaResponder) {}

    public function __invoke(Request $request): View
    {
        $user = $request->user();

        return view('media.upload', [
            'initialData' => [
                'mediaUpload' => MediaUploadContext::forUser($user),
                'profileSetup' => $this->profileSetup($user),
            ],
        ]);
    }

    /**
     * What the one-time profile step before the first upload starts from, or
     * null once the account has confirmed its profile. Sharing is the first
     * time other people see this account, so it is where the app asks.
     *
     * @return array{display_name: string, avatar_url: string|null, profile_audience: string, audience_user_ids: list<int>}|null
     */
    private function profileSetup(User $user): ?array
    {
        if ($user->profile_setup_at !== null) {
            return null;
        }

        return [
            'display_name' => (string) ($user->display_name ?: $user->name),
            'avatar_url' => UserPresenter::avatarUrl($user, $this->mediaResponder, $user),
            'profile_audience' => $user->profile_audience->value,
            'audience_user_ids' => $user->profile_audience === Audience::SpecificPeople
                ? $user->profileAudienceMembers()->pluck('user_id')->map(fn ($id): int => (int) $id)->sort()->values()->all()
                : [],
        ];
    }
}
