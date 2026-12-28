<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Someone who used an Event's guest link. `settled_at` is null until they are on the guest list.
 * After that no link adds them again, so removing them from the guest list lasts. People removed
 * who never used a link have a row without `joined_at`.
 *
 * @property int $id
 * @property int $event_id
 * @property int $user_id
 * @property int|null $event_guest_link_id
 * @property Carbon|null $joined_at
 * @property Carbon|null $settled_at
 */
class EventGuestJoin extends Model
{
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime', 'settled_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Event, $this> */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class);
    }
}
