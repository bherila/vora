<?php

namespace App\Notifications\Middleware;

use App\Models\User;
use App\Notifications\Contracts\RechecksPush;
use Closure;
use Illuminate\Notifications\SendQueuedNotifications;

/**
 * Queue middleware for web pushes. A push waits in the queue, and shows on a
 * lock screen: by the time it is delivered its recipient may have blocked or
 * muted the sender, been blocked, left, or turned the notification off, and
 * the thing it is about may be gone. Asks again and drops it if so.
 */
final class OnlyIfStillAllowed
{
    public function handle(SendQueuedNotifications $job, Closure $next): void
    {
        $notification = $job->notification;
        // Queued models come back even if they were soft-deleted, so look again.
        $recipient = User::query()->active()->whereNull('banned_at')->find($job->notifiables->first()?->getKey());

        if ($notification instanceof RechecksPush
            && $recipient instanceof User
            && $notification->via($recipient) !== []
            && $notification->pushStillAllowed($recipient)) {
            $next($job);
        }
    }
}
