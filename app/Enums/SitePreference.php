<?php

namespace App\Enums;

use BWH\Ui\Accent;

/**
 * Site preferences that are not feature switches: where people start, who may
 * use the Library, what the Library is called, how Event galleries are
 * ordered and the site's color. Each has a fixed set of values. Their deployment defaults are
 * `instance.preferences` in `config/instance.php`, except the signed-in home,
 * which follows the enabled features until a choice is saved.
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
    /** The order an Event gallery opens in: when photos were taken, or newest uploads first. */
    case GallerySort = 'gallery_sort';
    /** The color of the site's top bar, headings and admin sidebar (BWH\Ui\Accent), chosen on Admin → Appearance. */
    case Accent = 'accent';

    /**
     * The values, in fallback order: a choice whose feature is off falls back
     * to the first value whose feature is on.
     *
     * @return list<string>
     */
    public function options(): array
    {
        return match ($this) {
            self::GuestHome => ['home_page', 'event_welcome'],
            self::SignedInHome => ['events', 'feed', 'settings'],
            self::LibraryAccess => ['per_account', 'everyone'],
            self::LibraryName => ['library', 'my_collection'],
            self::GallerySort => ['taken', 'recent'],
            self::Accent => array_column(Accent::cases(), 'value'),
        };
    }

    /** The value used when neither a saved choice nor a valid deployment default exists. */
    public function fallback(): string
    {
        return $this->options()[0];
    }

    /** The plain name admins see on Admin → Features. */
    public function label(): string
    {
        return match ($this) {
            self::GuestHome => 'Home page for signed-out visitors',
            self::SignedInHome => 'Where signed-in people start',
            self::LibraryAccess => 'Who can use the Library',
            self::LibraryName => 'What the Library is called',
            self::GallerySort => 'Default order of Event galleries',
            self::Accent => 'Site color',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::GuestHome => 'What someone sees at the site address before signing in.',
            self::SignedInHome => 'The page people land on after signing in. If its feature is off, they start at the next available page.',
            self::LibraryAccess => 'Everyone lets every account save and upload to its own Library. Otherwise, admins enable it per account on Users.',
            self::LibraryName => 'Used everywhere pages name it: the account menu, Library pages, uploads, Save and bulk actions. Its groups are always called collections.',
            self::GallerySort => 'People can still switch the order while browsing.',
            self::Accent => 'Colors the top bar, headings and admin sidebar, in light and dark.',
        };
    }

    /** The plain name of one of {@see options()}. */
    public function optionLabel(string $option): string
    {
        return match ($this->value.'.'.$option) {
            'guest_home.home_page' => 'Home page',
            'guest_home.event_welcome' => 'Event welcome',
            'signed_in_home.events' => 'Events',
            'signed_in_home.feed' => 'Feed',
            'signed_in_home.settings' => 'Settings',
            'library_access.per_account' => 'Accounts an admin enables',
            'library_access.everyone' => 'Everyone',
            'library_name.library' => 'Library',
            'library_name.my_collection' => 'My collection',
            'gallery_sort.taken' => 'Time taken',
            'gallery_sort.recent' => 'Recently uploaded',
            default => $this === self::Accent ? Accent::from($option)->label() : $option,
        };
    }

    /**
     * What choosing an option grants or exposes, for the summary Admin →
     * Features shows before saving; null when there is nothing to warn about.
     */
    public function optionNotice(string $option): ?string
    {
        return match ($this->value.'.'.$option) {
            'library_access.everyone' => 'Every account will be able to save and upload to its own Library, which uses storage.',
            default => null,
        };
    }

    /** The feature this preference applies to; while it is off the preference has no effect. */
    public function feature(): ?SiteFeature
    {
        return match ($this) {
            self::GuestHome, self::SignedInHome, self::Accent => null,
            self::LibraryAccess, self::LibraryName => SiteFeature::Library,
            self::GallerySort => SiteFeature::Events,
        };
    }

    /** The feature an option needs to take effect; while it is off the preference falls back. */
    public function optionRequires(string $option): ?SiteFeature
    {
        return match ($this->value.'.'.$option) {
            'guest_home.event_welcome', 'signed_in_home.events' => SiteFeature::Events,
            'signed_in_home.feed' => SiteFeature::Feed,
            default => null,
        };
    }
}
