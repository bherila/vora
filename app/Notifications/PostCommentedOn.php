<?php

namespace App\Notifications;

use App\Enums\SiteFeature;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Notifications\Concerns\DeliversWebPush;
use App\Notifications\Concerns\HasDatabaseActor;
use App\Notifications\Concerns\RequiresSiteFeatures;
use App\Notifications\Concerns\SuppressesMutedActor;
use App\Notifications\Contracts\RechecksPush;
use App\Services\Events\EventAccess;
use App\Support\InstanceFeatures;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * Sent to a post's author when someone comments on it.
 */
class PostCommentedOn extends Notification implements RechecksPush, ShouldQueue
{
    use DeliversWebPush;
    use HasDatabaseActor;
    use Queueable;
    use RequiresSiteFeatures;
    use SuppressesMutedActor;

    public function __construct(
        private readonly Post $post,
        private readonly User $actor,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        if (! $this->siteFeaturesOn()) {
            return [];
        }

        if ($this->actorIsMuted($notifiable, $this->actor->id)) {
            return [];
        }

        if ($this->post->event_media_id !== null && $this->eventUrl($notifiable) === null) {
            return [];
        }

        return $this->deliveryChannels($notifiable, 'notify_post_comment');
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'post_comment',
            'actor_id' => $this->actor->id,
            'actor_name' => $this->actor->display_name ?: $this->actor->name,
            'post_id' => $this->post->id,
            'post_ulid' => $this->post->ulid,
            'url' => $this->post->event_media_id === null ? '/p/'.$this->post->ulid : $this->eventUrl($notifiable),
        ];
    }

    /** @return array<string, mixed> */
    public function toDatabase(object $notifiable): array
    {
        return $this->withDatabaseActor($this->toArray($notifiable), $this->actor->id);
    }

    /** Comments, and the place the post lives: an Event upload or the feed. */
    protected function requiredSiteFeatures(): array
    {
        return [SiteFeature::Discussions, $this->post->event_media_id === null ? SiteFeature::Feed : SiteFeature::Events];
    }

    private function eventUrl(object $recipient): ?string
    {
        if (! $recipient instanceof User || ! InstanceFeatures::enabled('discussions')) {
            return null;
        }
        $item = Media::query()->find($this->post->event_media_id);
        if (! $item || ! $item->event?->discussions_enabled || ! app(EventAccess::class)->canView($recipient, $item->event)) {
            return null;
        }

        return '/events?item='.$item->ulid;
    }

    protected function subjectStillVisibleTo(User $recipient): bool
    {
        return Post::query()->whereKey($this->post->id)->exists();
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        $data = $this->toArray($notifiable);
        $actor = (string) ($data['actor_name'] ?? __('Someone'));

        return $this->webPushMessage(__('New comment'), $this->post->event_media_id === null
            ? __(':actor commented on your post.', ['actor' => $actor])
            : __(':actor commented on your event upload.', ['actor' => $actor]), $data);
    }
}
