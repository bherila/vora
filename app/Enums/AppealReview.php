<?php

namespace App\Enums;

/** What came of an administrator's attempt to close an appeal. */
enum AppealReview
{
    /** Closed; the sanction stays. */
    case Upheld;

    /** The person sent a different appeal than the one the administrator read. */
    case Changed;

    /** Nothing waits: another administrator closed it, or the sanction ended. */
    case NotWaiting;
}
