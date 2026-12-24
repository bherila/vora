<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Notifications\DatabaseNotification;

/**
 * The notifications a person's bell shows now: not those from someone who
 * blocked them or whom they blocked or muted since, nor those of a feature
 * that is off. The list, the unread count, mark-as-read and web push all use
 * this one rule.
 */
final class BellNotifications
{
    /** @return Builder<DatabaseNotification> */
    public static function visibleTo(User $viewer): Builder
    {
        $query = $viewer->notifications()->getQuery();
        BlockGraph::notificationsVisibleTo($query, $viewer);
        MuteGraph::excludeMutedNotifications($query, $viewer->id);
        NotificationFeatures::hideUnavailable($query);

        return $query;
    }

    public static function shows(User $viewer, ?string $id): bool
    {
        return $id !== null && self::visibleTo($viewer)->whereKey($id)->exists();
    }
}
