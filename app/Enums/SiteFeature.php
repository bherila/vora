<?php

namespace App\Enums;

use App\Support\SiteFeatures;

/**
 * The allowlist of site-wide features an installation can switch on or off.
 * {@see SiteFeatures} resolves each one; nothing else
 * reads feature state from configuration.
 *
 * Only features with a working way to turn them off are listed. Account and
 * basic profile management, media ownership, private drafts, privacy,
 * moderation, blocking, reporting, export and deletion are always available.
 *
 * To add or split a feature: add a case with a label and description, give it
 * a deployment default in `config/instance.php` (`instance.modules`), declare
 * what it needs in {@see requires()}, and, when it replaces an existing key,
 * map a saved value in {@see SiteFeatures::upgradeSaved()} so installations
 * that already saved their choices keep them.
 */
enum SiteFeature: string
{
    case Events = 'events';
    case Galleries = 'galleries';
    case Personas = 'personas';
    case Stories = 'stories';
    case Chat = 'chat';
    case Discussions = 'discussions';
    case Feed = 'feed';
    case Explore = 'explore';
    case Following = 'following';
    case Interests = 'interests';
    case Library = 'library';
    case Favorites = 'favorites';

    /** The plain name an admin sees. */
    public function label(): string
    {
        return match ($this) {
            self::Events => __('Events'),
            self::Galleries => __('Personal galleries'),
            self::Personas => __('Personas'),
            self::Stories => __('Stories'),
            self::Chat => __('Messaging'),
            self::Discussions => __('Comments'),
            self::Feed => __('Activity feed'),
            self::Explore => __('Explore'),
            self::Following => __('Following'),
            self::Interests => __('Interests'),
            self::Library => __('Library and collections'),
            self::Favorites => __('Favorites'),
        };
    }

    /** One sentence on what turning it on gives people. */
    public function description(): string
    {
        return match ($this) {
            self::Events => __('Event galleries that attendees upload to and browse, with attendee pages.'),
            self::Galleries => __('Member profile pages with their own photo and video galleries, share links, the People directory and city locations.'),
            self::Personas => __('Extra identities members can post as, each with its own profile and audience.'),
            self::Stories => __('Writing, co-authoring and reading stories.'),
            self::Chat => __('Mutual followers can chat immediately. Guests at the same Event can ask to chat. No message arrives until the other guest accepts.'),
            self::Discussions => __('Comments and replies on posts, stories and Event uploads.'),
            self::Feed => __('Posts, reactions and announcements from people you follow, with the side rail and Your activity.'),
            self::Explore => __('Browsing media, stories and personas their owners made discoverable.'),
            self::Following => __('Follow requests and follower lists for members and personas.'),
            self::Interests => __('Interests members rate on their profile and add to their uploads.'),
            self::Library => __('A private Library of uploads and saved items, organized into collections.'),
            self::Favorites => __('Marking posts, uploads, stories and people as favorites, and Event featured curators.'),
        };
    }

    /**
     * Features that must also be on for this one to be saved as on. Saving
     * validates the whole proposed configuration against these and never
     * turns anything on by itself ({@see SiteFeatures::conflicts()}).
     *
     * @return list<self>
     */
    public function requires(bool $eventsEnabled = false): array
    {
        return match ($this) {
            self::Chat => $eventsEnabled ? [] : [self::Following],
            // Interests are rated on a member's own profile page.
            self::Interests => [self::Galleries],
            default => [],
        };
    }

    /** Why this feature needs $required, for a conflict message. */
    public function requirementReason(self $required): string
    {
        return match (true) {
            $this === self::Chat && $required === self::Following => __('Without Events, only mutual followers can message each other.'),
            $this === self::Interests && $required === self::Galleries => __('Members choose their interests on their profile page.'),
            default => '',
        };
    }

    /**
     * Pages and menu entries that appear or disappear with this feature, for
     * the summary shown before saving.
     *
     * @return list<string>
     */
    public function pages(): array
    {
        return match ($this) {
            self::Events => [__('Events and Attendees in the menu'), __('Event galleries and uploads to Events')],
            self::Galleries => [__('Profile and People in the menu'), __('Personal galleries and share links'), __('City list in Admin')],
            self::Personas => [__('Persona pages'), __('The identity switcher')],
            self::Stories => [__('Stories'), __('Story review in Admin')],
            self::Chat => [__('Messages in the menu')],
            self::Discussions => [__('Comment threads')],
            self::Feed => [__('Feed in the menu'), __('Your activity'), __('Posts review in Admin')],
            self::Explore => [__('Explore in the menu')],
            self::Following => [__('Follow buttons and follower lists'), __('Follow requests')],
            self::Interests => [__('Interest pages'), __('Interests in Admin')],
            self::Library => [__('The Library in the account menu'), __('Save to Library')],
            self::Favorites => [__('Favorite buttons'), __('Featured picks')],
        };
    }
}
