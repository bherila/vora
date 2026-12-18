<?php

namespace App\Support;

use App\Enums\SiteFeature;
use App\Notifications\ChatMessageWakeup;
use App\Notifications\CoAuthorInviteAccepted;
use App\Notifications\CoAuthorInviteReceived;
use App\Notifications\ContentFavorited;
use App\Notifications\FollowedUserPosted;
use App\Notifications\FollowRequestAccepted;
use App\Notifications\FollowRequestReceived;
use App\Notifications\PostCommentedOn;
use App\Notifications\PostReactedTo;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

/**
 * Which site features each kind of notification belongs to. A disabled
 * feature sends none of its notifications, and the ones already stored are
 * left out of the list, the unread count and mark-as-read until the feature
 * returns. They are kept, not deleted.
 */
final class NotificationFeatures
{
    /** @var array<class-string, list<SiteFeature>> */
    public const REQUIRES = [
        FollowRequestReceived::class => [SiteFeature::Following],
        FollowRequestAccepted::class => [SiteFeature::Following],
        FollowedUserPosted::class => [SiteFeature::Feed],
        PostReactedTo::class => [SiteFeature::Feed],
        PostCommentedOn::class => [SiteFeature::Discussions],
        ContentFavorited::class => [SiteFeature::Favorites],
        CoAuthorInviteReceived::class => [SiteFeature::Stories],
        CoAuthorInviteAccepted::class => [SiteFeature::Stories],
        ChatMessageWakeup::class => [SiteFeature::Chat],
    ];

    /** @return list<class-string> stored notification types to leave out now */
    public static function unavailableTypes(): array
    {
        $types = [];
        foreach (self::REQUIRES as $type => $features) {
            foreach ($features as $feature) {
                if (! InstanceFeatures::enabled($feature)) {
                    $types[] = $type;
                    break;
                }
            }
        }

        return $types;
    }

    /** @param  Builder<DatabaseNotification>  $query */
    public static function hideUnavailable(Builder $query): void
    {
        $hidden = self::unavailableTypes();
        if ($hidden !== []) {
            $query->whereNotIn('type', $hidden);
        }
    }
}
