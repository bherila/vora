<?php

$profile = env('APP_PROFILE', 'vora');
if (! in_array($profile, ['vora', 'event'], true)) {
    throw new InvalidArgumentException('APP_PROFILE must be vora or event.');
}

$event = $profile === 'event';
$module = static function (string $name, bool $default): bool {
    $value = filter_var(env('MODULE_'.strtoupper($name).'_ENABLED', $default), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    if ($value === null) {
        throw new InvalidArgumentException('Module settings must be boolean values.');
    }

    return $value;
};

// Feed and Explore were split from MODULE_COMMUNITY, personal galleries and
// following from MODULE_PROFILES; each still follows its old override.
$community = $module('community', ! $event);
$profiles = $module('profiles', ! $event);

// Deployment defaults only. App\Support\SiteFeatures resolves what is in
// effect: a choice saved in the settings table wins over these, and a
// MODULE_<NAME>_ENABLED override wins over the APP_PROFILE default. The
// profile itself identifies the deployment target (ops:instance-profile).
return [
    'profile' => $profile,
    'modules' => [
        'events' => $module('events', $event),
        'galleries' => $module('galleries', $profiles),
        'personas' => $module('personas', ! $event),
        'stories' => $module('stories', ! $event),
        'chat' => $module('chat', ! $event),
        'discussions' => $module('discussions', true),
        'feed' => $module('feed', $community),
        'explore' => $module('explore', $community),
        'following' => $module('following', $profiles),
        'interests' => $module('interests', ! $event),
        'library' => $module('library', true),
        'favorites' => $module('favorites', true),
    ],
    // App\Enums\SitePreference values. The signed-in home is not listed: until
    // saved it follows the enabled features (Events, else the feed, else Settings).
    'preferences' => [
        'guest_home' => $event ? 'event_welcome' : 'home_page',
        'library_access' => $event ? 'everyone' : 'per_account',
        'library_name' => $event ? 'my_collection' : 'library',
        // Capture time suits Events; "recent" opens on the newest uploads.
        'gallery_sort' => 'taken',
        'accent' => 'ocean',
    ],
];
