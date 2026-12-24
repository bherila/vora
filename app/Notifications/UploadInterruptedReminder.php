<?php

namespace App\Notifications;

use App\Services\Branding\AppIcon;
use Illuminate\Notifications\Notification;
use NotificationChannels\WebPush\WebPushChannel;
use NotificationChannels\WebPush\WebPushMessage;

/**
 * The interrupted-upload reminder (docs/media/upload-draft-review.md). Push
 * only: no bell row, so unread counts never change. The text is the same for
 * everyone and names no file, place, person or count, because it can show on
 * a lock screen; the page checks the account and batch when it opens.
 */
final class UploadInterruptedReminder extends Notification
{
    public const TYPE = 'upload_reminder';

    /** Opens or focuses this, never a batch, a file or an action. */
    public const URL = '/upload';

    /** A later reminder on the device replaces an earlier one. */
    public const TAG = 'upload-reminder';

    /** @return array<int, string> */
    public function via(object $notifiable): array
    {
        return [WebPushChannel::class];
    }

    public function toWebPush(object $notifiable, Notification $notification): WebPushMessage
    {
        $app = trim((string) config('app.name')) ?: 'Vora';

        return (new WebPushMessage)
            ->title($app)
            ->body(__('Open :app to continue your upload.', ['app' => $app]))
            ->icon(app(AppIcon::class)->url('icon-192') ?? '/favicon.ico')
            ->tag(self::TAG)
            ->data(['url' => self::URL, 'type' => self::TYPE])
            // Undelivered after an hour, it is no longer useful.
            ->options(['TTL' => 3600, 'urgency' => 'normal']);
    }
}
