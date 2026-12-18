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
            self::Events => 'Events',
            self::Galleries => 'Personal galleries',
            self::Personas => 'Personas',
            self::Stories => 'Stories',
            self::Chat => 'Messaging',
            self::Discussions => 'Comments',
            self::Feed => 'Activity feed',
            self::Explore => 'Explore',
            self::Following => 'Following',
            self::Interests => 'Interests',
            self::Library => 'Library and collections',
            self::Favorites => 'Favorites',
        };
    }

    /** One sentence on what turning it on gives people. */
    public function description(): string
    {
        return match ($this) {
            self::Events => 'Event galleries that attendees upload to and browse, with attendee pages.',
            self::Galleries => 'Member profile pages with their own photo and video galleries, share links, the People directory and city locations.',
            self::Personas => 'Extra identities members can post as, each with its own profile and audience.',
            self::Stories => 'Writing, co-authoring and reading stories.',
            self::Chat => 'Private messages between members who follow each other.',
            self::Discussions => 'Comments and replies on posts, stories and Event uploads.',
            self::Feed => 'Posts, reactions and announcements from people you follow, with the side rail and Your activity.',
            self::Explore => 'Browsing media, stories and personas their owners made discoverable.',
            self::Following => 'Follow requests and follower lists for members and personas.',
            self::Interests => 'Interests members rate on their profile and add to their uploads.',
            self::Library => 'A private Library of uploads and saved items, organized into collections.',
            self::Favorites => 'Marking posts, uploads, stories and people as favorites, and Event featured curators.',
        };
    }

    /**
     * Features that must also be on for this one to be saved as on. Saving
     * validates the whole proposed configuration against these and never
     * turns anything on by itself ({@see SiteFeatures::conflicts()}).
     *
     * @return list<self>
     */
    public function requires(): array
    {
        return match ($this) {
            // Who may message whom is a separate policy: today, accounts that
            // follow each other. Enabling chat never changes it.
            self::Chat => [self::Following],
            // Interests are rated on a member's own profile page.
            self::Interests => [self::Galleries],
            default => [],
        };
    }

    /** Why this feature needs $required, for a conflict message. */
    public function requirementReason(self $required): string
    {
        return match (true) {
            $this === self::Chat && $required === self::Following => 'Only members who follow each other can message each other.',
            $this === self::Interests && $required === self::Galleries => 'Members choose their interests on their profile page.',
            default => '',
        };
    }

    /**
     * Pages and menu entries that appear or disappear with this feature, for
     * the summary shown before saving. A key without an entry lists nothing.
     *
     * @return list<string>
     */
    public function pages(): array
    {
        return self::PAGES[$this->value] ?? [];
    }

    /** @var array<string, list<string>> */
    private const PAGES = [
        'events' => ['Events and Attendees in the menu', 'Event galleries and uploads to Events'],
        'galleries' => ['Profile and People in the menu', 'Personal galleries and share links', 'City list in Admin'],
        'personas' => ['Persona pages', 'The identity switcher'],
        'stories' => ['Stories', 'Story review in Admin'],
        'chat' => ['Messages in the menu'],
        'discussions' => ['Comment threads'],
        'feed' => ['Feed in the menu', 'Your activity', 'Posts review in Admin'],
        'explore' => ['Explore in the menu'],
        'following' => ['Follow buttons and follower lists', 'Follow requests'],
        'interests' => ['Interest pages', 'Interests in Admin'],
        'library' => ['The Library in the account menu', 'Save to Library'],
        'favorites' => ['Favorite buttons', 'Featured picks'],
    ];
}
