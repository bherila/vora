<?php

namespace App\Notifications\Contracts;

use App\Models\User;

/** A notification whose queued web push is checked again when it is delivered. */
interface RechecksPush
{
    /** Whether this person may still be told, as things are now. */
    public function pushStillAllowed(User $recipient): bool;
}
