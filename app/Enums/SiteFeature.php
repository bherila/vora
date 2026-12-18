<?php

namespace App\Enums;

use App\Support\SiteFeatures;

/**
 * The allowlist of site-wide features an installation can switch on or off.
 * {@see SiteFeatures} resolves each one; nothing else
 * reads feature state from configuration.
 *
 * To add or split a feature: add a case, give it a deployment default in
 * `config/instance.php` (`instance.modules`), declare what it needs in
 * {@see requires()}, and, when it replaces an existing key, map a saved value
 * in {@see SiteFeatures::upgradeSaved()} so installations
 * that already saved their choices keep them.
 */
enum SiteFeature: string
{
    case Events = 'events';
    case Personas = 'personas';
    case Stories = 'stories';
    case Chat = 'chat';
    case Discussions = 'discussions';
    case Community = 'community';
    case Profiles = 'profiles';
    case Interests = 'interests';
    case Library = 'library';
    case Favorites = 'favorites';

    /**
     * Features that must also be on for this one to be saved as on. Saving
     * validates the whole proposed configuration against these.
     *
     * @return list<self>
     */
    public function requires(): array
    {
        return [];
    }

    /** The plain name admins see on Admin → Features. */
    public function label(): string
    {
        return match ($this) {
            self::Events => 'Events',
            self::Personas => 'Personas',
            self::Stories => 'Stories',
            self::Chat => 'Messaging',
            self::Discussions => 'Comments',
            self::Community => 'Feed and Explore',
            self::Profiles => 'Profiles and personal galleries',
            self::Interests => 'Interests',
            self::Library => 'Library',
            self::Favorites => 'Favorites',
        };
    }

    /** One short sentence on what the feature gives people. */
    public function description(): string
    {
        return match ($this) {
            self::Events => 'Shared Event galleries with attendee lists, uploads and organizer tools.',
            self::Personas => 'Linked or separate identities that people can post and chat as.',
            self::Stories => 'Written and choose-your-path stories, with co-authors.',
            self::Chat => 'One-to-one messages between people who follow each other.',
            self::Discussions => 'Comments and replies on photos, videos, posts and stories.',
            self::Community => 'Posts, the activity feed, Explore and Your activity.',
            self::Profiles => 'Personal profiles with their own galleries, follows and the People directory.',
            self::Interests => 'Interest tags that people rate on their profiles.',
            self::Library => 'A private place to save media and organize it into collections.',
            self::Favorites => 'Marking photos, posts and stories as favorites, and featured picks.',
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
        'personas' => ['Persona pages', 'The identity switcher'],
        'stories' => ['Stories', 'Story review in Admin'],
        'chat' => ['Messages in the menu'],
        'discussions' => ['Comment threads'],
        'community' => ['Feed and Explore in the menu', 'Your activity', 'Posts review in Admin'],
        'profiles' => ['Profile and People in the menu', 'Follow requests', 'Personal galleries', 'City list in Admin'],
        'interests' => ['Interest pages', 'Interests in Admin'],
        'library' => ['The Library in the account menu', 'Save to Library'],
        'favorites' => ['Favorite buttons', 'Featured picks'],
    ];
}
