<?php

namespace App\Enums;

/**
 * Site preferences that are not feature switches: where people start, who may
 * use the Library, and what the Library is called. Each has a fixed set of
 * values. Their deployment defaults are `instance.preferences` in
 * `config/instance.php`, except the signed-in home, which follows the enabled
 * features until a choice is saved.
 */
enum SitePreference: string
{
    /** What a signed-out visitor sees at `/`: the Home static page or the Event welcome. */
    case GuestHome = 'guest_home';
    /** Where a signed-in account starts: Events, the feed, or Settings. */
    case SignedInHome = 'signed_in_home';
    /** Whether every account may use the Library or only accounts an admin enabled. */
    case LibraryAccess = 'library_access';
    /** Whether pages call a person's Library "Library" or "My collection". */
    case LibraryName = 'library_name';

    /** @return list<string> */
    public function options(): array
    {
        return match ($this) {
            self::GuestHome => ['home_page', 'event_welcome'],
            self::SignedInHome => ['events', 'feed', 'settings'],
            self::LibraryAccess => ['per_account', 'everyone'],
            self::LibraryName => ['library', 'my_collection'],
        };
    }

    /** The value used when neither a saved choice nor a valid deployment default exists. */
    public function fallback(): string
    {
        return $this->options()[0];
    }
}
