<?php

namespace App\Listeners;

use App\Models\User;
use App\Support\Locales;
use Illuminate\Auth\Events\Login;

class UpdateLastLoginDate
{
    public function handle(Login $event): void
    {
        // Embedded Auth Manager emits the same event for its separate directory.
        if ($event->guard !== 'web' || ! $event->user instanceof User) {
            return;
        }

        $user = $event->user;
        $usesTimestamps = $user->timestamps;

        $user->timestamps = false;

        try {
            $user->forceFill([
                'last_login_at' => now(),
                // Notifications are written later, without this browser to ask,
                // so a first sign-in keeps the language the site was shown in.
                'locale' => $user->locale ?? Locales::match(app()->getLocale()),
            ])->saveQuietly();
        } finally {
            $user->timestamps = $usesTimestamps;
        }
    }
}
