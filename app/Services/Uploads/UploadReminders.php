<?php

namespace App\Services\Uploads;

use App\Enums\UploadReminderState;
use App\Models\PushSubscription;
use App\Models\UploadReminder;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The opt-in transfer signal behind interrupted-upload reminders
 * (docs/media/upload-draft-review.md). The page reports one batch at a time,
 * at most about once a minute plus each state change; reserve and completion
 * on the server count as progress too. Only devices whose owner turned upload
 * reminders on are tracked, and only counts and timestamps are kept.
 * UploadReminderDispatcher decides when to send.
 */
final class UploadReminders
{
    /** Tracked batches per account; the oldest go first. */
    public const MAX_TRACKED_PER_USER = 20;

    /** A stopped or finished row stays this long, so a late report cannot revive it. */
    public const SETTLED_TTL_MINUTES = 60;

    public function delayMinutes(): int
    {
        return max(1, (int) config('media.upload_reminders.delay_minutes', 10));
    }

    /** A keyed hash of the session id, so the row never holds the session id itself. */
    public function sessionKey(?string $sessionId): ?string
    {
        return $sessionId === null || $sessionId === '' ? null : hash_hmac('sha256', $sessionId, (string) config('app.key'));
    }

    /** This account's own subscription for the endpoint, or null. */
    public function device(User $user, string $endpoint): ?PushSubscription
    {
        $subscription = $user->pushSubscriptions()->where('endpoint', $endpoint)->first();

        return $subscription instanceof PushSubscription ? $subscription : null;
    }

    /** This account's subscription for the endpoint when upload reminders are on for it. */
    public function optedInDevice(User $user, string $endpoint): ?PushSubscription
    {
        $device = $this->device($user, $endpoint);

        return $device?->upload_reminders_at !== null ? $device : null;
    }

    /**
     * Turn upload reminders on or off for one of the account's own devices.
     * Null when the endpoint is not this account's subscription.
     */
    public function setOptIn(User $user, string $endpoint, bool $enabled): ?bool
    {
        $device = $this->device($user, $endpoint);
        if ($device === null) {
            return null;
        }

        if ($enabled) {
            if ($device->upload_reminders_at === null) {
                $device->forceFill(['upload_reminders_at' => now()])->save();
            }

            return true;
        }

        DB::transaction(function () use ($device): void {
            $device->forceFill(['upload_reminders_at' => null])->save();
            UploadReminder::query()->where('push_subscription_id', $device->id)->delete();
        });

        return false;
    }

    /**
     * Record what the page reports for one batch. Reports arrive in `seq`
     * order per page; an older one is ignored, so a late "active" cannot undo
     * a stop. Progress is evidence of activity only when it moves forward.
     * Returns false when this device is not tracked (reminders off, or the
     * endpoint is not this account's), after forgetting any row for the batch.
     *
     * @param  array{endpoint: string, state: string, remaining: int, progress: int, seq: int}  $report
     */
    public function signal(User $user, string $batch, array $report, ?string $sessionKey): bool
    {
        $batch = strtolower($batch);
        $device = $this->optedInDevice($user, $report['endpoint']);
        if ($device === null) {
            UploadReminder::query()->where('user_id', $user->id)->where('batch', $batch)->delete();

            return false;
        }

        $now = now();
        $state = UploadReminderState::from($report['state']);
        $created = UploadReminder::query()->createOrFirst(['user_id' => $user->id, 'batch' => $batch], [
            'push_subscription_id' => $device->id,
            'state' => $state,
            'last_activity_at' => $now,
            'expires_at' => $this->expiry($state, $now),
        ]);
        if ($created->wasRecentlyCreated) {
            $this->capTracked($user, $created->id);
        }

        DB::transaction(function () use ($user, $batch, $report, $state, $device, $sessionKey, $now): void {
            $row = UploadReminder::query()->where('user_id', $user->id)->where('batch', $batch)->lockForUpdate()->first();
            if ($row === null || $report['seq'] <= $row->seq) {
                return;
            }

            $progressed = $row->seq === 0
                || $row->push_subscription_id !== $device->id
                || $row->state !== UploadReminderState::Active
                || $report['progress'] > $row->progress
                || $report['remaining'] < $row->remaining;

            $row->forceFill([
                'push_subscription_id' => $device->id,
                'session_key' => $sessionKey,
                'state' => $state,
                'remaining' => $report['remaining'],
                'progress' => $report['progress'],
                'seq' => $report['seq'],
                'last_activity_at' => $state === UploadReminderState::Active && $progressed ? $now : $row->last_activity_at,
                'expires_at' => $this->expiry($state, $now),
            ])->save();
        });

        return true;
    }

    /**
     * A reserve or part signature for the batch reached the
     * server: the transfer is alive even if the page has not reported.
     */
    public function touch(int $userId, ?string $batch): void
    {
        if ($batch === null || $batch === '') {
            return;
        }

        UploadReminder::query()->where('user_id', $userId)->where('batch', strtolower($batch))
            ->where('state', UploadReminderState::Active)
            ->update(['last_activity_at' => now()]);
    }

    /** A sleeping page cannot report the files finished by its worker. */
    public function completedFile(int $userId, string $batch): void
    {
        UploadReminder::query()->where('user_id', $userId)->where('batch', strtolower($batch))
            ->where('state', UploadReminderState::Active)->where('remaining', '>', 0)
            ->decrement('remaining', 1, ['last_activity_at' => now()]);
    }

    /** The owner discarded the batch. */
    public function stop(int $userId, string $batch): void
    {
        UploadReminder::query()->where('user_id', $userId)->where('batch', strtolower($batch))
            ->update(['state' => UploadReminderState::Stopped, 'expires_at' => now()->addMinutes(self::SETTLED_TTL_MINUTES)]);
    }

    /** Signing out on a device ends what that session reported. */
    public function forgetSession(int $userId, ?string $sessionKey): void
    {
        if ($sessionKey === null) {
            return;
        }

        UploadReminder::query()->where('user_id', $userId)->where('session_key', $sessionKey)->delete();
    }

    public function prune(): int
    {
        return UploadReminder::query()->where('expires_at', '<=', now())->delete();
    }

    private function expiry(UploadReminderState $state, Carbon $now): Carbon
    {
        return $state === UploadReminderState::Active || $state === UploadReminderState::Paused
            ? $now->copy()->addHours(max(1, (int) config('media.upload_reminders.ttl_hours', 6)))
            : $now->copy()->addMinutes(self::SETTLED_TTL_MINUTES);
    }

    private function capTracked(User $user, int $keepId): void
    {
        $excess = UploadReminder::query()->where('user_id', $user->id)->count() - self::MAX_TRACKED_PER_USER;
        if ($excess <= 0) {
            return;
        }

        $oldest = UploadReminder::query()->where('user_id', $user->id)->whereKeyNot($keepId)
            ->orderBy('updated_at')->orderBy('id')->limit($excess)->pluck('id');
        UploadReminder::query()->whereKey($oldest)->delete();
    }
}
