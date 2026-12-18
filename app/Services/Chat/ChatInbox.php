<?php

namespace App\Services\Chat;

use App\Models\ChatConversation;
use App\Models\ChatParticipant;
use App\Models\FollowRequest;
use App\Models\User;
use App\Support\InstanceFeatures;
use Illuminate\Database\Query\Builder as QueryBuilder;

final class ChatInbox
{
    public function __construct(private readonly ChatGate $gate, private readonly ChatRequests $requests) {}

    /**
     * Whether Messages has anything for the viewer: a conversation it can see,
     * or someone it may start one with (a mutual account follow). The navbar
     * leaves Messages out until then.
     */
    public function hasAnyone(User $viewer): bool
    {
        return $this->gate->constrainVisibleConversations(ChatConversation::query(), $viewer)->exists()
            || $this->requests->incoming($viewer)->exists()
            || InstanceFeatures::enabled('following') && FollowRequest::query()
                ->where('requester_id', $viewer->id)
                ->whereNull('recipient_character_id')
                ->where('status', FollowRequest::STATUS_ACCEPTED)
                ->whereExists(function (QueryBuilder $back) use ($viewer): void {
                    $back->selectRaw('1')
                        ->from('follow_requests as back_follows')
                        ->whereColumn('back_follows.requester_id', 'follow_requests.recipient_id')
                        ->where('back_follows.recipient_id', $viewer->id)
                        ->whereNull('back_follows.recipient_character_id')
                        ->where('back_follows.status', FollowRequest::STATUS_ACCEPTED);
                })
                ->exists();
    }

    public function unreadCount(User $viewer): int
    {
        $visibleConversationIds = $this->gate
            ->constrainVisibleConversations(ChatConversation::query(), $viewer)
            // A human-account mute suppresses the global badge, but not the
            // explicit thread's own unread state or retained history.
            ->whereExists(function (QueryBuilder $other) use ($viewer): void {
                $other->selectRaw('1')
                    ->from('chat_participants as badge_other_participants')
                    ->whereColumn('badge_other_participants.conversation_id', 'chat_conversations.id')
                    ->where('badge_other_participants.user_id', '!=', $viewer->id)
                    ->whereNotExists(function (QueryBuilder $mutes) use ($viewer): void {
                        $mutes->selectRaw('1')
                            ->from('mutes')
                            ->where('mutes.user_id', $viewer->id)
                            ->whereColumn('mutes.muted_user_id', 'badge_other_participants.user_id')
                            ->whereNull('mutes.muted_character_id');
                    });
            })
            ->select('chat_conversations.id');

        $pending = $this->requests->incoming($viewer)->whereNotExists(fn (QueryBuilder $mutes) => $mutes->from('mutes')->where('user_id', $viewer->id)->whereColumn('muted_user_id', 'users.id')->whereNull('muted_character_id'))->count();

        return $pending + (int) ChatParticipant::query()
            ->where('user_id', $viewer->id)
            ->whereIn('conversation_id', $visibleConversationIds)
            ->sum('unread_count');
    }
}
