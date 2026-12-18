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
}
