<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An earlier appeal kept because the account was on legal hold when it would
 * have been cleared. For admins only: the person is never shown it, and it goes
 * when the hold is lifted. Written only by AccountModeration.
 */
final class HeldAppeal extends Model
{
    public $timestamps = false;

    protected $guarded = ['*'];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['sent_at' => 'datetime', 'reviewed_at' => 'datetime', 'kept_at' => 'datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id')->withTrashed();
    }
}
