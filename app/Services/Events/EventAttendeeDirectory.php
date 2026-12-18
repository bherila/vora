<?php

namespace App\Services\Events;

use App\Enums\EventVisibility;
use App\Models\Event;
use App\Models\User;
use App\Support\BlockGraph;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Who an account can find among Event attendees: the Attendees directory, the
 * "Uploaded by" and "Favorites by" filters, attendee pages, featured curator
 * names and Library's "Specific attendees" picker.
 *
 * Admins can browse every Event. Only membership puts someone on a
 * restricted guest list, including an admin. An Everyone Event includes all
 * approved, active accounts. Blocking applies in both directions.
 *
 * This answers discoverability only. Viewing media, messaging someone and the
 * community People directory each keep their own rules.
 */
final class EventAttendeeDirectory
{
    public function __construct(private readonly EventAccess $access) {}

    /**
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    public function discoverableBy(Builder $query, User $viewer): Builder
    {
        $query->active()->whereNotNull('users.approved_at');
        BlockGraph::visibleTo($query, $viewer, 'users.id');
        $shared = $this->access->visibleTo(Event::query(), $viewer)
            ->where(fn (Builder $event) => $event->where('events.visibility', EventVisibility::Everyone->value)
                ->orWhereExists(fn (QueryBuilder $members) => $members->from('event_user')
                    ->whereColumn('event_user.event_id', 'events.id')
                    ->whereColumn('event_user.user_id', 'users.id')));

        return $query->where(fn (Builder $users) => $users->whereKey($viewer->id)
            ->orWhereExists($shared->select('events.id')->toBase()));
    }

    public function canDiscover(User $viewer, int $userId): bool
    {
        return $this->discoverableBy(User::query(), $viewer)->whereKey($userId)->exists();
    }
}
