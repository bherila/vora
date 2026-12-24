<?php

namespace App\Notifications\Concerns;

use App\Models\User;
use App\Notifications\Middleware\OnlyIfStillAllowed;
use App\Services\Branding\AppIcon;
use App\Support\BellNotifications;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

trait DeliversWebPush
{
    /**
     * @return array<int, string>
     */
    protected function deliveryChannels(object $notifiable, ?string $preference = null): array
    {
        if ($preference !== null && ! (bool) ($notifiable->{$preference} ?? true)) {
            return [];
        }

        // The database write is synchronous and fast; web push requires an
        // outbound HTTP call to the browser push service. Separating the channels
        // lets 'database' run inline while web push is dispatched asynchronously
        // to the queue so a slow or unreachable push service cannot delay or fail
        // the caller's request.
        return ['database', WebPushChannel::class];
    }

    /**
     * @return array<string, string>
     */
    public function viaConnections(): array
    {
        return [
            'database' => 'sync',
            WebPushChannel::class => (string) config('queue.default', 'sync'),
        ];
    }

    /** @return list<object> */
    public function middleware(object $notifiable, string $channel): array
    {
        return $channel === WebPushChannel::class ? [new OnlyIfStillAllowed] : [];
    }

    /** The bell row was written first, under the same id: push only what the bell still shows. */
    public function pushStillAllowed(User $recipient): bool
    {
        return BellNotifications::shows($recipient, $this->id) && $this->subjectStillVisibleTo($recipient);
    }

    /** Whether what the notification is about is still there for them to open. */
    protected function subjectStillVisibleTo(User $recipient): bool
    {
        return true;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function webPushMessage(string $title, string $body, array $data): WebPushMessage
    {
        return (new WebPushMessage)
            ->title($title)
            ->body($body)
            ->icon(app(AppIcon::class)->url('icon-192') ?? '/favicon.ico')
            ->data([
                'url' => $data['url'] ?? '/',
                'type' => $data['type'] ?? null,
            ]);
    }
}
