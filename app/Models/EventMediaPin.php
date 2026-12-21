<?php

namespace App\Models;

use App\Services\Events\EventPins;
use Illuminate\Database\Eloquent\Model;

/**
 * One upload an organizer pinned above an Event's gallery. A pin ends when its
 * upload is deleted or leaves the Event; {@see EventPins} holds the rules.
 */
class EventMediaPin extends Model
{
    protected $fillable = ['event_id', 'media_id', 'position', 'pinned_by'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['event_id' => 'integer', 'media_id' => 'integer', 'position' => 'integer', 'pinned_by' => 'integer'];
    }
}
