<?php

namespace App\Enums;

/** Where Submit sends an upload: the owner's profile, an event, or a Library collection. */
enum UploadDestinationKind: string
{
    case Profile = 'profile';
    case Event = 'event';
    case Collection = 'collection';

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(fn (self $kind): string => $kind->value, self::cases());
    }
}
