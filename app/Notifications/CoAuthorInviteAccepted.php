<?php

namespace App\Notifications;

use App\Models\StoryAuthor;
use App\Notifications\Concerns\DeliversWebPush;
use App\Notifications\Concerns\HasDatabaseActor;
use App\Notifications\Concerns\RequiresSiteFeatures;
use App\Notifications\Concerns\SuppressesMutedActor;
use App\Notifications\Contracts\RechecksPush;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

class CoAuthorInviteAccepted extends Notification implements RechecksPush, ShouldQueue
{
    use DeliversWebPush;
    use HasDatabaseActor;
    use Queueable;
    use RequiresSiteFeatures;
    use SuppressesMutedActor;

    public function __construct(private readonly StoryAuthor $storyAuthor) {}

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        if (! $this->siteFeaturesOn()) {
            return [];
        }

        if ($this->actorIsMuted($notifiable, $this->storyAuthor->user_id)) {
            return [];
        }

        return $this->deliveryChannels($notifiable, 'notify_co_author_invite_accepted');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $author = $this->storyAuthor->user;
        $story = $this->storyAuthor->story;

        return [
            'type' => 'co_author_invite_accepted',
            'actor_id' => $this->storyAuthor->user_id,
            'actor_name' => $author?->display_name ?: $author?->name,
            'story_id' => $story?->id,
            'story_ulid' => $story?->ulid,
            'story_title' => $story?->title,
            'url' => '/stories',
        ];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->withDatabaseActor($this->toArray($notifiable), $this->storyAuthor->user_id);
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        $data = $this->toArray($notifiable);
        $actor = (string) ($data['actor_name'] ?? __('Someone'));

        return $this->webPushMessage(__('Co-author invitation accepted'), __(':actor accepted your co-author invitation.', ['actor' => $actor]), $data);
    }
}
