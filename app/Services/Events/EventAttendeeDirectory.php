<?php

namespace App\Services\Events;

use App\Models\Event;
use App\Models\User;
use App\Support\BlockGraph;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who an account can find among Event attendees: the Attendees directory, the
 * "Uploaded by" and "Favorites by" filters, attendee pages, featured curator
 * names and Library's "Specific attendees" picker.
 *
 * An account can discover an attendee only when there is an Event that both of
 * them can view, by the rule {@see EventAccess} applies to Events. An Event
 * visible to everyone is viewable by every approved, active account, so it
 * makes them all discoverable to each other. Blocking hides an account in both
 * directions, as {@see BlockGraph} does everywhere else. An account can always
 * find itself.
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
        $shared = $this->access->viewableByUserColumn($this->access->visibleTo(Event::query(), $viewer), 'users.id');

        return $query->where(fn (Builder $users) => $users->whereKey($viewer->id)
            ->orWhereExists($shared->select('events.id')->toBase()));
    }

    public function canDiscover(User $viewer, int $userId): bool
    {
        return $this->discoverableBy(User::query(), $viewer)->whereKey($userId)->exists();
    }
}
