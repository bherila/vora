<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\Uploads\UploadReminders;
use Illuminate\Auth\Events\Logout;

/** Signing out ends the upload reminders that session's pages reported. */
class ForgetUploadRemindersOnLogout
{
    public function __construct(private readonly UploadReminders $reminders) {}

    public function handle(Logout $event): void
    {
        if ($event->guard !== 'web' || ! $event->user instanceof User) {
            return;
        }

        $request = request();
        $this->reminders->forgetSession(
            $event->user->id,
            $this->reminders->sessionKey($request->hasSession() ? $request->session()->getId() : null),
        );
    }
}
