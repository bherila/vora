<?php

namespace App\Support;

use App\Models\FollowRequest;
use App\Models\InterestRating;
use App\Models\Post;
use App\Models\User;

/**
 * First-run guide shown on the feed (/feed, the post-login landing). Returns
 * null once every required step is complete or the account has dismissed it.
 * Each flag is a single existence check, kept cheap.
 *
 * A step whose module is disabled on this instance is omitted rather than left
 * incomplete: its page does not exist, so it could never be finished and the
 * guide would never go away.
 *
 * A profile picture is not a step: the account is asked for its name and
 * picture when it first shares something (ProfileSetup), not before.
 */
class Onboarding
{
    /**
     * @return array{
     *     display_name: string,
     *     has_personas: bool,
     *     steps: array{
     *         has_interests?: bool,
     *         is_following?: bool,
     *         has_posted: bool
     *     }
     * }|null
     */
    public static function payload(User $viewer): ?array
    {
        if ($viewer->onboarding_dismissed_at !== null) {
            return null;
        }

        // The step links to the People directory, a gallery page.
        $following = InstanceFeatures::enabled('following') && InstanceFeatures::enabled('galleries');
        $steps = array_filter([
            'has_interests' => InstanceFeatures::enabled('interests')
                ? InterestRating::query()
                    ->where('user_id', $viewer->id)
                    ->whereNull('character_id')
                    ->where('level', '>', 0)
                    ->exists()
                : null,
            'is_following' => $following
                ? FollowRequest::query()
                    ->where('requester_id', $viewer->id)
                    ->where('status', 'accepted')
                    // Onboarding asks whether the human follows another human;
                    // opting into a persona's audience does not complete this step.
                    ->whereNull('recipient_character_id')
                    ->exists()
                : null,
            'has_posted' => Post::query()->where('user_id', $viewer->id)->exists(),
        ], static fn (?bool $done): bool => $done !== null);

        if (! in_array(false, $steps, true)) {
            return null;
        }

        return [
            'display_name' => $viewer->display_name ?: $viewer->name,
            // Personas are optional. This flag controls a separate invitation;
            // it never contributes to the required-step count.
            'has_personas' => $viewer->characters()->exists(),
            'steps' => $steps,
        ];
    }
}
