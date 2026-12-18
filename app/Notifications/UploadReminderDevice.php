<?php

namespace App\Notifications;

use App\Models\PushSubscription;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Notifications\RoutesNotifications;

/**
 * One device as a notification target: the upload reminder goes only to the
 * subscription whose owner turned it on, never to the account's other devices.
 */
final class UploadReminderDevice
{
    use RoutesNotifications;

    public function __construct(public readonly PushSubscription $subscription) {}

    public function getKey(): int
    {
        return (int) $this->subscription->getKey();
    }

    /** @return Collection<int, PushSubscription> */
    public function routeNotificationForWebPush(): Collection
    {
        return new Collection([$this->subscription]);
    }
}
