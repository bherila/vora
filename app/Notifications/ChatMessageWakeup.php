<?php

namespace App\Notifications;

use App\Models\ChatConversation;
use App\Models\User;
use App\Notifications\Concerns\RequiresSiteFeatures;
use App\Notifications\Contracts\RechecksPush;
use App\Notifications\Middleware\OnlyIfStillAllowed;
use App\Services\Chat\ChatGate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/** Best-effort browser wakeup. Durable chat state never depends on this. */
final class ChatMessageWakeup extends Notification implements RechecksPush, ShouldQueue
{
    use Queueable;
    use RequiresSiteFeatures;

    public function __construct(
        private readonly string $conversationUlid,
        private readonly string $senderPublicUlid,
        private readonly string $senderPublicName,
    ) {
        $this->onConnection('database')->onQueue('chat-notifications');
    }

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        if (! $this->siteFeaturesOn()) {
            return [];
        }

        return [WebPushChannel::class];
    }

    /** @return array<string, mixed> */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'chat_message',
            'actor_id' => $this->senderPublicUlid,
            'actor_name' => $this->senderPublicName,
            'conversation_id' => $this->conversationUlid,
            'url' => "/messages/{$this->conversationUlid}",
        ];
    }

    /** @return list<object> */
    public function middleware(object $notifiable, string $channel): array
    {
        return [new OnlyIfStillAllowed];
    }

    public function pushStillAllowed(User $recipient): bool
    {
        $conversation = ChatConversation::query()->with('participants.user')->where('ulid', $this->conversationUlid)->first();

        return $conversation !== null && app(ChatGate::class)->mayWake($recipient, $conversation);
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        $data = $this->toArray($notifiable);

        return (new WebPushMessage)
            ->title(__('New private message'))
            ->body(__(':actor sent you a message.', ['actor' => $this->senderPublicName]))
            ->icon('/favicon.ico')
            ->data([
                'url' => $data['url'],
                'type' => $data['type'],
            ]);
    }
}
