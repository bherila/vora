<?php

namespace App\Services\Uploads;

use App\Enums\UploadReminderState;
use App\Models\PushSubscription;
use App\Models\UploadReminder;
use App\Models\User;
use App\Notifications\UploadInterruptedReminder;
use App\Notifications\UploadReminderDevice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Sends the one interrupted-upload reminder (docs/media/upload-draft-review.md)
 * from the scheduler, since a suspended page cannot run a timer.
 *
 * A batch is due when the page last said it was transferring, files remain,
 * and nothing has moved for the configured delay: neither the page's
 * progress nor a reserve or completion on the server. Each due row is
 * claimed with one conditional UPDATE, so overlapping or retried runs send
 * once, and a stop or finish that lands first wins. A batch is reminded at
 * most once. Every due batch on one device becomes one push, and a device
 * gets at most one per cooldown. Just before sending, the device, its
 * opt-in, the account and the reporting session are checked again.
 */
final class UploadReminderDispatcher
{
    public function __construct(private readonly UploadReminders $reminders) {}

    /**
     * Due rows grouped by device.
     *
     * @return array<int, list<int>>
     */
    public function dueGroups(int $limit = 200): array
    {
        $groups = [];
        foreach ($this->due(UploadReminder::query())->orderBy('last_activity_at')->orderBy('id')->limit($limit)
            ->get(['id', 'push_subscription_id']) as $row) {
            $groups[$row->push_subscription_id][] = $row->id;
        }

        return $groups;
    }

    /** Remind every due device; returns how many pushes were sent. */
    public function run(int $limit = 200): int
    {
        $sent = 0;
        foreach ($this->dueGroups($limit) as $subscriptionId => $ids) {
            $sent += $this->remindDevice($subscriptionId, $ids) ? 1 : 0;
        }

        return $sent;
    }

    /**
     * Claim the device's due rows and send one push if any is still
     * eligible. True when a push was sent.
     *
     * @param  list<int>  $ids
     */
    public function remindDevice(int $subscriptionId, array $ids): bool
    {
        $lock = Cache::lock('upload-reminder-device:'.$subscriptionId, 60);
        if (! $lock->get()) {
            return false;
        }

        try {
            return $this->claimAndSend($subscriptionId, $ids);
        } finally {
            $lock->release();
        }
    }

    /** @param  list<int>  $ids */
    private function claimAndSend(int $subscriptionId, array $ids): bool
    {
        $claimed = [];
        foreach ($ids as $id) {
            $won = $this->due(UploadReminder::query()->whereKey($id)->where('push_subscription_id', $subscriptionId))
                ->update(['reminded_at' => now()]);
            if ($won === 1) {
                $claimed[] = $id;
            }
        }
        if ($claimed === []) {
            return false;
        }

        $device = PushSubscription::query()->find($subscriptionId);
        if (! $device instanceof PushSubscription || $device->upload_reminders_at === null
            || $device->subscribable_type !== (new User)->getMorphClass()) {
            return false;
        }
        $owner = User::query()->find($device->subscribable_id);
        if (! $owner instanceof User || ! $owner->canLogin() || ! $owner->isApproved() || $owner->isDeactivated() || $owner->isBanned()) {
            return false;
        }

        // Read again just before sending: a stop, finish or progress that
        // arrived after the claim still wins.
        $eligible = UploadReminder::query()->whereKey($claimed)->where('user_id', $owner->id)
            ->where('push_subscription_id', $device->id)->where('state', UploadReminderState::Active)
            ->where('remaining', '>', 0)->where('last_activity_at', '<=', $this->cutoff())
            ->get(['id', 'session_key'])
            ->filter(fn (UploadReminder $row): bool => $this->sessionStillSignedIn($owner->id, $row->session_key));
        if ($eligible->isEmpty()) {
            return false;
        }

        $cooldown = 'upload-reminder-sent:'.$device->id;
        if (Cache::has($cooldown)) {
            return false;
        }

        try {
            Notification::sendNow(new UploadReminderDevice($device), new UploadInterruptedReminder);
        } catch (Throwable $error) {
            // Never log the endpoint, the batch or anything about the files.
            Log::warning('Upload reminder push failed', ['error' => $error::class]);

            return false;
        }
        Cache::put($cooldown, true, now()->addMinutes(max(1, (int) config('media.upload_reminders.device_cooldown_minutes', 60))));

        return true;
    }

    /**
     * @param  Builder<UploadReminder>  $query
     * @return Builder<UploadReminder>
     */
    private function due(Builder $query): Builder
    {
        return $query->where('state', UploadReminderState::Active)->whereNull('reminded_at')
            ->where('remaining', '>', 0)->where('last_activity_at', '<=', $this->cutoff())
            ->where('expires_at', '>', now());
    }

    private function cutoff(): Carbon
    {
        return now()->subMinutes($this->reminders->delayMinutes());
    }

    /**
     * The session that reported the batch must still be this account's.
     * Signing out, an expired session, or another account signing in on
     * the device ends it. Checkable only with database sessions; with other
     * drivers sign-out (UploadReminders::forgetSession) and the device's
     * ownership still apply.
     */
    private function sessionStillSignedIn(int $userId, ?string $sessionKey): bool
    {
        if ($sessionKey === null) {
            return false;
        }
        if (config('session.driver') !== 'database') {
            return true;
        }

        $ids = DB::connection(config('session.connection'))->table((string) config('session.table', 'sessions'))
            ->where('user_id', $userId)
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime', 120))->getTimestamp())
            ->limit(200)->pluck('id');
        foreach ($ids as $id) {
            if (hash_equals($sessionKey, (string) $this->reminders->sessionKey((string) $id))) {
                return true;
            }
        }

        return false;
    }
}
