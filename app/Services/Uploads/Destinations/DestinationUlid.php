<?php

namespace App\Services\Uploads\Destinations;

/** Whether a destination kind takes `destination.ulid`. */
enum DestinationUlid
{
    /** An event is always named. */
    case Required;

    /** The profile is the caller's own; there is nothing to name. */
    case Prohibited;

    /** A collection, or none: the owner's Library itself. */
    case Optional;
}
