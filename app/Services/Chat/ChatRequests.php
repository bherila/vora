<?php

namespace App\Services\Chat;

use App\Enums\EventVisibility;
use App\Models\User;
use App\Support\InstanceFeatures;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as Query;
use Illuminate\Support\Facades\DB;

final class ChatRequests
{
    /** @return Builder<User> */
    public function incoming(User $viewer): Builder
    {
        $query = User::query()->active()->whereNull('users.banned_at')->whereNotNull('users.approved_at')
            ->join('chat_requests as cr', 'users.id', '=', 'cr.sender_id')
            ->where('cr.recipient_id', $viewer->id)->where('cr.status', 'pending')
            ->whereNotExists(fn (Query $b) => $b->from('blocks')->whereColumn('blocker_id', 'users.id')->where('blocked_user_id', $viewer->id))
            ->whereNotExists(fn (Query $b) => $b->from('blocks')->whereColumn('blocked_user_id', 'users.id')->where('blocker_id', $viewer->id));

        return $this->attendees($query, $viewer);
    }

    /** No organizer bypass for either side of a private invitation.
     * @param  Builder<User>  $query
     * @return Builder<User>
     */
    private function attendees(Builder $query, User $viewer): Builder
    {
        if (! InstanceFeatures::enabled('events')) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereExists(fn (Query $event) => $event->from('events')
            ->where('events.visibility', EventVisibility::Everyone->value)
            ->orWhere(fn (Query $both) => $both
                ->whereExists(fn (Query $members) => $members->from('event_user')->whereColumn('event_id', 'events.id')->where('user_id', $viewer->id))
                ->whereExists(fn (Query $members) => $members->from('event_user')->whereColumn('event_id', 'events.id')->whereColumn('user_id', 'users.id'))));
    }

    public function sharedEvent(User $a, User $b): bool
    {
        return InstanceFeatures::enabled('events') && $this->attendees(User::query()->whereKey($b->id), $a)->exists();
    }

    private function pair(User $a, User $b): Query
    {
        return DB::table('chat_requests')->whereIn('sender_id', [$a->id, $b->id])->whereIn('recipient_id', [$a->id, $b->id]);
    }

    public function accepted(User $a, User $b): bool
    {
        return InstanceFeatures::enabled('events') && $this->pair($a, $b)->where('status', 'accepted')->exists()
            && $this->sharedEvent($a, $b);
    }

    /** Both accounts are locked in ID order by the caller. A decline is sticky
     * and indistinguishable from an unanswered request to the sender. */
    public function request(User $sender, User $recipient): string
    {
        $existing = $this->pair($sender, $recipient)->first();
        if ($existing !== null) {
            return $existing->status === 'pending' && $existing->recipient_id === $sender->id ? 'incoming' : 'pending';
        }
        DB::table('chat_requests')->insert(['sender_id' => $sender->id, 'recipient_id' => $recipient->id, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now()]);
        $this->touch($sender, $recipient);

        return 'pending';
    }

    public function respond(User $viewer, User $sender, bool $accept): void
    {
        abort_unless(DB::table('chat_requests')->where('sender_id', $sender->id)->where('recipient_id', $viewer->id)
            ->where('status', 'pending')->update(['status' => $accept ? 'accepted' : 'declined', 'updated_at' => now()]) === 1, 404);
        $this->touch($sender, $viewer);
    }

    private function touch(User $a, User $b): void
    {
        User::query()->whereKey([$a->id, $b->id])->increment('chat_sync_version');
    }
}
