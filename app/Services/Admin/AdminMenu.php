<?php

namespace App\Services\Admin;

use App\Support\InstanceFeatures;

/** The admin pages this site has, for the Admin menu and the index on /admin. */
class AdminMenu
{
    /** The section that holds the landing page itself. */
    private const OVERVIEW = 'Overview';

    /** @return list<array{type: 'link', section: string, label: string, href: string}> */
    public function items(): array
    {
        $on = InstanceFeatures::enabled(...);
        $items = [];
        foreach ([
            [self::OVERVIEW, 'Work queue', 'admin.home', true],
            ['People', 'Users', 'admin.users', true],
            ['People', 'Invites & signups', 'admin.invites', true],
            ['Events', 'Event upload review', 'events.index', $on('events'), ['review' => 1]],
            ['Events', 'Manage attendees', 'events.organizer', $on('events')],
            ['Events', 'Create event', 'events.create', $on('events')],
            ['Moderation', 'Abuse reports', 'admin.reports', true],
            ['Moderation', 'Media review', 'admin.media', true],
            ['Moderation', 'Story review', 'admin.stories', $on('stories')],
            ['Moderation', 'Posts review', 'admin.posts', $on('feed')],
            ['Moderation', 'Duplicate clusters', 'admin.media-duplicates', true],
            ['Moderation', 'Deleted content', 'admin.deleted-content', true],
            ['Media tools', 'Thumbnails', 'admin.media-thumbnails', true],
            ['Site settings', 'Features', 'admin.features', true],
            ['Site settings', 'Static pages', 'admin.pages', true],
            ['Site settings', 'App icon & name', 'admin.app-icon', true],
            ['Site settings', 'Interests', 'admin.interests', $on('interests')],
            ['Site settings', 'City list', 'admin.places', $on('galleries')],
            ['Operations', 'Email delivery', 'admin.mail-deliveries', true],
            ['Operations', 'Views & downloads', 'admin.media-stats', true],
            ['Operations', 'Sign-in & admin activity', 'admin.audit-log', true],
        ] as $item) {
            [$section, $label, $route, $shown] = $item;
            if ($shown) {
                $items[] = ['type' => 'link', 'section' => $section, 'label' => $label, 'href' => route($route, $item[4] ?? [], false)];
            }
        }

        return $items;
    }

    /**
     * The same pages by section, without the landing page that lists them.
     *
     * @return array<string, list<array{type: 'link', section: string, label: string, href: string}>>
     */
    public function sections(): array
    {
        $sections = [];
        foreach ($this->items() as $item) {
            if ($item['section'] !== self::OVERVIEW) {
                $sections[$item['section']][] = $item;
            }
        }

        return $sections;
    }
}
