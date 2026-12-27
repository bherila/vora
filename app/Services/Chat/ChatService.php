<?php

namespace App\Services\Chat;

use App\Jobs\DeliverChatMessageNotification;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Models\ChatParticipant;
use App\Models\User;
use DomainException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class ChatService
{
    public function __construct(private readonly ChatGate $gate) {}

    public function conversationBetween(User $sender, User $recipient): ChatConversation
    {
        if (! $this->gate->mayCreateOrSend($sender, $recipient)) {
            throw new DomainException(__('Messaging is unavailable.'));
        }

        [$lowerUserId, $higherUserId] = $this->orderedPair($sender->id, $recipient->id);

        $existing = $this->findPair($lowerUserId, $higherUserId);
        if ($existing instanceof ChatConversation) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($lowerUserId, $higherUserId): ChatConversation {
                $createdAt = now();
                $conversation = ChatConversation::query()->create([
                    'ulid' => (string) Str::ulid(),
                    'lower_user_id' => $lowerUserId,
                    'higher_user_id' => $higherUserId,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);

                ChatParticipant::query()->insert([
                    [
                        'conversation_id' => $conversation->id,
                        'user_id' => $lowerUserId,
                        'unread_count' => 0,
                        'last_activity_at' => $createdAt,
                        'created_at' => $createdAt,
                        'updated_at' => $createdAt,
                    ],
                    [
                        'conversation_id' => $conversation->id,
                        'user_id' => $higherUserId,
                        'unread_count' => 0,
                        'last_activity_at' => $createdAt,
                        'created_at' => $createdAt,
                        'updated_at' => $createdAt,
                    ],
                ]);

                User::query()
                    ->whereIn('id', [$lowerUserId, $higherUserId])
                    ->increment('chat_sync_version');

                return $conversation;
            }, 3);
        } catch (QueryException $exception) {
            $conversation = $this->findPair($lowerUserId, $higherUserId);
            if ($conversation instanceof ChatConversation) {
                return $conversation;
            }

            throw $exception;
        }
    }

    public function send(
        User $sender,
        ChatConversation $conversation,
        string $clientMessageId,
        string $body,
        ?string $photo = null,
    ): ChatMessage {
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 5000) {
            throw new DomainException(__('The message must contain between 1 and 5,000 characters.'));
        }

        $otherUserId = $conversation->otherUserId($sender->id);
        $recipient = $otherUserId === null ? null : User::query()->find($otherUserId);

        if (! $recipient instanceof User || ! $this->gate->mayCreateOrSend($sender, $recipient)) {
            throw new DomainException(__('Messaging is unavailable.'));
        }

        try {
            return DB::transaction(function () use ($sender, $conversation, $clientMessageId, $body, $recipient, $photo): ChatMessage {
                $lockedConversation = ChatConversation::query()
                    ->whereKey($conversation->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $existing = ChatMessage::query()
                    ->where('sender_user_id', $sender->id)
                    ->where('client_message_id', $clientMessageId)
                    ->first();

                if ($existing instanceof ChatMessage) {
                    return $this->resolveIdempotentMessage($existing, $lockedConversation, $body, $photo);
                }

                $sentAt = now();
                $message = ChatMessage::query()->create([
                    'ulid' => (string) Str::ulid(),
                    'conversation_id' => $lockedConversation->id,
                    'sender_user_id' => $sender->id,
                    'sender_public_ulid' => $sender->public_ulid,
                    'sender_public_name' => $sender->display_name ?: $sender->name,
                    'client_message_id' => $clientMessageId,
                    'body' => $body,
                    'media_id' => $photo === null ? null : app(ChatPhotos::class)->attach($sender, $photo)->id,
                    'attachment_ulid' => $photo,
                    'created_at' => $sentAt,
                    'updated_at' => $sentAt,
                ]);

                $lockedConversation->forceFill(['last_message_at' => $sentAt])->save();

                ChatParticipant::query()
                    ->where('conversation_id', $lockedConversation->id)
                    ->where('user_id', $sender->id)
                    ->update(['last_activity_at' => $sentAt, 'updated_at' => $sentAt]);

                ChatParticipant::query()
                    ->where('conversation_id', $lockedConversation->id)
                    ->where('user_id', $recipient->id)
                    ->update([
                        'unread_count' => DB::raw('unread_count + 1'),
                        'last_activity_at' => $sentAt,
                        'updated_at' => $sentAt,
                    ]);

                User::query()
                    ->whereIn('id', [$sender->id, $recipient->id])
                    ->increment('chat_sync_version');

                DeliverChatMessageNotification::dispatch($message->ulid)->afterCommit();

                return $message->refresh();
            }, 3);
        } catch (QueryException $exception) {
            $existing = ChatMessage::query()
                ->where('sender_user_id', $sender->id)
                ->where('client_message_id', $clientMessageId)
                ->first();

            if ($existing instanceof ChatMessage) {
                return $this->resolveIdempotentMessage($existing, $conversation, $body, $photo);
            }

            throw $exception;
        }
    }

    public function markRead(User $reader, ChatConversation $conversation, ChatMessage $message): ChatMessage
    {
        abort_unless($this->gate->mayRead($reader, $conversation) && $message->conversation_id === $conversation->id && $reader->id !== $message->sender_user_id, 404);

        return $this->transition($conversation, $message, $reader->id, false);
    }

    public function unsend(User $sender, ChatConversation $conversation, ChatMessage $message): void
    {
        $recipient = $conversation->otherUserId($sender->id);
        abort_unless($recipient && $this->gate->mayRead($sender, $conversation) && $message->conversation_id === $conversation->id && $sender->id === $message->sender_user_id, 404);
        $this->transition($conversation, $message, $recipient, true);
    }

    public function keep(User $user, ChatConversation $conversation, string $id, bool $save): ChatMessage
    {
        abort_unless($this->gate->mayRead($user, $conversation), 404);

        return DB::transaction(function () use ($conversation, $id, $save): ChatMessage {
            $message = ChatMessage::query()->where('conversation_id', $conversation->id)->where('ulid', $id)->unexpired()->lockForUpdate()->firstOrFail();
            if ($message->saved !== $save) {
                $message->forceFill(['saved' => $save, 'expires_at' => ! $save && $message->viewed_at !== null ? now()->addHours(12) : null])->save();
                User::query()->whereKey([$conversation->lower_user_id, $conversation->higher_user_id])->increment('chat_sync_version');
            }

            return $message;
        }, 3);
    }

    private function transition(ChatConversation $conversation, ChatMessage $message, int $recipient, bool $unsend): ChatMessage
    {
        return DB::transaction(function () use ($recipient, $conversation, $message, $unsend): ChatMessage {
            $locked = ChatMessage::query()->whereKey($message->id)->unexpired()->lockForUpdate()->firstOrFail();
            abort_if($unsend && ! $locked->unopened, 409, __('Already viewed.'));
            if ($locked->viewed_at !== null) {
                return $locked;
            }
            $unread = $locked->unopened;
            $locked->forceFill(['expires_at' => $unsend ? now() : ($locked->saved ? null : now()->addHours(12)), 'viewed_at' => $unsend ? null : now(), 'unopened' => false, 'saved' => ! $unsend && $locked->saved])->save();
            $participant = ChatParticipant::query()->where('conversation_id', $conversation->id)->where('user_id', $recipient)->lockForUpdate()->firstOrFail();
            if ($unread) {
                $participant->unread_count = max(0, $participant->unread_count - 1);
            }
            if (! $unsend) {
                $participant->last_read_message_id = max($participant->last_read_message_id ?? 0, $locked->id);
            }
            $participant->save();
            User::query()->whereKey([$locked->sender_user_id, $recipient])->increment('chat_sync_version');

            return $locked;
        }, 3);
    }

    /** @return array{0: int, 1: int} */
    private function orderedPair(int $firstUserId, int $secondUserId): array
    {
        return $firstUserId < $secondUserId
            ? [$firstUserId, $secondUserId]
            : [$secondUserId, $firstUserId];
    }

    private function findPair(int $lowerUserId, int $higherUserId): ?ChatConversation
    {
        return ChatConversation::query()
            ->where('lower_user_id', $lowerUserId)
            ->where('higher_user_id', $higherUserId)
            ->first();
    }

    private function resolveIdempotentMessage(
        ChatMessage $message,
        ChatConversation $conversation,
        string $body,
        ?string $photo = null,
    ): ChatMessage {
        if ($message->attachment_ulid !== $photo || $message->expires_at?->lessThanOrEqualTo(now()) || $message->conversation_id !== $conversation->id || ! hash_equals($message->body, $body)) {
            throw new DomainException(__('That message key has already been used.'));
        }

        return $message;
    }
}
