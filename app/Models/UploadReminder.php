<?php

namespace App\Models;

use App\Enums\UploadReminderState;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A batch the owner's page is transferring, tracked only while the owner has
 * upload reminders on for the device (docs/media/upload-draft-review.md).
 * Holds counts and timestamps, never names, paths, destinations or URLs.
 */
class UploadReminder extends Model
{
    protected $guarded = ['id'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'push_subscription_id' => 'integer',
            'state' => UploadReminderState::class,
            'remaining' => 'integer',
            'progress' => 'integer',
            'seq' => 'integer',
            'last_activity_at' => 'datetime',
            'reminded_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<PushSubscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(PushSubscription::class, 'push_subscription_id');
    }
}
