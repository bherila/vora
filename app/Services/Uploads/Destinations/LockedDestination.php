<?php

namespace App\Services\Uploads\Destinations;

use App\Models\Character;
use App\Models\Event;
use App\Services\Uploads\UploadDestination;

/** A Submit destination under Submit's locks, with what the locks read. */
final readonly class LockedDestination
{
    /** @param  list<int>  $characterMembers  the persona's audience, when Submit posts as one */
    public function __construct(
        public UploadDestination $destination,
        public ?Event $event = null,
        public bool $sharedCollection = false,
        public ?Character $character = null,
        public array $characterMembers = [],
    ) {}
}
