<?php

namespace App\Enums;

/**
 * What the upload page last reported for a batch. Only Active can lead to a
 * reminder; the others are deliberate (Paused, Stopped) or done (Finished).
 */
enum UploadReminderState: string
{
    /** Files are still being checked or sent. */
    case Active = 'active';

    /** Held until the owner signs in again or the account question is settled. */
    case Paused = 'paused';

    /** Stop, discard, start over, leaving the page or closing it. */
    case Stopped = 'stopped';

    /** Nothing left to send: uploaded, submitted, or kept as private drafts. */
    case Finished = 'finished';
}
