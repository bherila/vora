<?php

namespace App\Services\Admin;

use App\Support\InstanceFeatures;
use Illuminate\Http\Request;

/** The admin pages this site has, for the sidebar on every admin page and the list on /admin. */
class AdminMenu
{
    /**
     * By section, in the shape of the shared sidebar (BWH\Ui\Navigation). The
     * first section has no name and holds the landing page.
     *
     * @param  array<string, int>|null  $counts  what waits in each queue (AdminWorkQueue::counts()), or null when unknown
     * @return list<array{label: string|null, items: list<array{id: string, label: string, href: string, icon: string, active: bool, count: int|null}>}>
     */
    public function sections(Request $request, ?array $counts): array
    {
        $on = InstanceFeatures::enabled(...);
        $sections = [];
        // Section, label, icon, route, whether this site has it, its queues, and the link's query.
        foreach ([
            [null, 'Work queue', 'inbox', 'admin.home', true, array_keys($counts ?? [])],
            ['People', 'Users', 'users', 'admin.users', true, ['users', 'appeals']],
            ['People', 'Invites & signups', 'ticket', 'admin.invites', true],
            ['Events', 'Event upload review', 'calendar-check', 'events.index', $on('events'), ['events'], ['review' => 1]],
            ['Events', 'Manage attendees', 'users-round', 'events.organizer', $on('events')],
            ['Events', 'Create event', 'calendar-plus', 'events.create', $on('events')],
            // Only while editing one, so the page has its name on the phone menu bar.
            ['Events', 'Edit event', 'calendar-days', 'events.edit', $request->routeIs('events.edit'), [], $request->route()?->originalParameters() ?? []],
            ['Moderation', 'Abuse reports', 'flag', 'admin.reports', true, ['reports']],
            ['Moderation', 'Media review', 'image', 'admin.media', true, ['media', 'media_requested']],
            ['Moderation', 'Story review', 'book-open', 'admin.stories', $on('stories'), ['stories']],
            ['Moderation', 'Posts review', 'message-square-text', 'admin.posts', $on('feed'), ['posts']],
            ['Moderation', 'Duplicate clusters', 'copy', 'admin.media-duplicates', true],
            ['Moderation', 'Deleted content', 'trash', 'admin.deleted-content', true],
            ['Media tools', 'Thumbnails', 'images', 'admin.media-thumbnails', true],
            ['Site settings', 'Features', 'toggle-right', 'admin.features', true],
            ['Site settings', 'Appearance', 'palette', 'admin.app-icon', true],
            ['Site settings', 'Static pages', 'file-text', 'admin.pages', true],
            ['Site settings', 'Interests', 'heart', 'admin.interests', $on('interests'), ['interests']],
            ['Site settings', 'City list', 'map-pin', 'admin.places', $on('galleries')],
            ['Operations', 'Email delivery', 'mail', 'admin.mail-deliveries', true],
            ['Operations', 'Views & downloads', 'chart-column', 'admin.media-stats', true],
            ['Operations', 'Sign-in & admin activity', 'scroll-text', 'admin.audit-log', true],
        ] as $item) {
            [$section, $label, $icon, $route, $shown] = $item;
            if (! $shown) {
                continue;
            }
            $queues = array_intersect_key($counts ?? [], array_flip($item[5] ?? []));
            $sections[$section ?? ''][] = [
                'id' => $route,
                'label' => $label,
                'href' => route($route, $item[6] ?? [], false),
                'icon' => $icon,
                'active' => $request->routeIs($route),
                'count' => $queues === [] ? null : array_sum($queues),
            ];
        }

        return array_map(
            static fn (string $section, array $items): array => ['label' => $section === '' ? null : $section, 'items' => $items],
            array_keys($sections),
            array_values($sections),
        );
    }
}
