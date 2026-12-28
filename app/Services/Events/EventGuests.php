<?php

namespace App\Services\Events;

use App\Enums\EventVisibility;
use App\Models\Event;
use App\Models\User;
use App\Services\Admin\AdminActivityLog;
use App\Services\Admin\AttendeeAccess;
use App\Support\BlockGraph;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The guest list of one Event, as its hosts and administrators look after it.
 * Callers check EventAccess::canManage() first; every change checks it again
 * under the Event's lock.
 *
 * A host learns nothing about accounts outside the Event: the list follows the
 * Attendees directory, and adding someone gives one answer for every address
 * that cannot be added, whatever the reason.
 */
final class EventGuests
{
    public function __construct(
        private readonly EventAccess $access,
        private readonly EventAttendeeDirectory $directory,
        private readonly AttendeeAccess $accounts,
        private readonly AdminActivityLog $log,
    ) {}

    /** @return Builder<User> hosts first, then by name */
    public function list(User $viewer, Event $event, string $search = ''): Builder
    {
        $query = $this->directory->discoverableBy(User::query(), $viewer)
            ->join('event_user', fn ($join) => $join->on('event_user.user_id', '=', 'users.id')->where('event_user.event_id', $event->id))
            ->select('users.*')->with('profilePicture');
        $this->accounts->search($query, $search, ['display_name']);

        return $query->orderByDesc('event_user.is_host')->orderBy('users.display_name')->orderBy('users.id');
    }

    public function add(Request $request, Event $event, string $email): User
    {
        return DB::transaction(function () use ($request, $event, $email): User {
            // The account before the Event, as uploads and Event edits lock them.
            $guest = BlockGraph::visibleTo(User::query(), $request->user(), 'users.id')
                ->whereRaw('LOWER(users.email) = ?', [mb_strtolower(trim($email), 'UTF-8')])->lockForUpdate()->first();
            $locked = $this->lock($request->user(), $event);
            abort_if($locked->visibility === EventVisibility::Everyone, 422, __('Everyone with an approved account can already see this event.'));
            abort_if($guest === null || $this->accounts->membershipBlocker($guest) !== null, 422,
                __('No account with that email can be added yet. Ask them to sign in here first. New accounts may also need approval from a site administrator.'));
            if ($locked->members()->syncWithoutDetaching([$guest->id])['attached'] !== []) {
                $this->log->record($request, AdminActivityLog::EVENT_ACCESS_CHANGED, $guest, ['added' => [$locked->ulid], 'removed' => []]);
            }

            return $guest;
        });
    }

    public function remove(Request $request, Event $event, int $userId): void
    {
        DB::transaction(function () use ($request, $event, $userId): void {
            $guest = User::withTrashed()->whereKey($userId)->lockForUpdate()->first();
            $locked = $this->lock($request->user(), $event);
            // Someone this account cannot see on the list answers as someone who is not on it.
            abort_unless($guest !== null && ($request->user()->isAdmin() ? $locked->members()->withTrashed()->whereKey($userId)->exists()
                : $this->list($request->user(), $locked)->where('users.id', $userId)->exists()), 404, __('Not found.'));
            abort_if(! $request->user()->isAdmin() && $locked->hosts()->whereKey($userId)->exists(), 422,
                __('Only a site administrator can remove a host.'));
            $locked->members()->detach($userId);
            app(GuestLinks::class)->keepOut($locked, [$userId]);
            $this->log->record($request, AdminActivityLog::EVENT_ACCESS_CHANGED, $guest, ['added' => [], 'removed' => [$locked->ulid]]);
        });
    }

    private function lock(User $actor, Event $event): Event
    {
        $locked = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
        abort_unless($this->access->canManage($actor, $locked), 403);

        return $locked;
    }
}
