<?php

namespace App\Support;

use App\Enums\Audience;
use App\Models\User;
use App\Services\Media\MediaResponseService;

/**
 * The profile step shown before an account first shares something: an
 * upload, a post, a comment or a follow request. Browsing never asks; sharing
 * is the first time other people see the account. Saving the step sets
 * profile_setup_at; skipping it records nothing, so the next share asks again.
 */
final class ProfileSetup
{
    /** Whether the account still has the step to do. */
    public static function needed(?User $user): bool
    {
        return $user !== null
            && $user->profile_setup_at === null
            && InstanceFeatures::enabled('galleries');
    }

    /**
     * What the step starts from, or null once the account has saved it.
     *
     * @return array{display_name: string, avatar_url: string|null, avatar_crop: array<string, float>|null, profile_audience: string, audience_user_ids: list<int>}|null
     */
    public static function payload(User $user, MediaResponseService $mediaResponder): ?array
    {
        if (! self::needed($user)) {
            return null;
        }

        return [
            'display_name' => (string) ($user->display_name ?: $user->name),
            ...UserPresenter::avatar($user, $mediaResponder, $user),
            'profile_audience' => $user->profile_audience->value,
            'audience_user_ids' => $user->profile_audience === Audience::SpecificPeople
                ? $user->profileAudienceMembers()->pluck('user_id')->map(fn ($id): int => (int) $id)->sort()->values()->all()
                : [],
        ];
    }
}
