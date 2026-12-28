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
            [null, __('Work queue'), 'inbox', 'admin.home', true, array_keys($counts ?? [])],
            [__('People'), __('Users'), 'users', 'admin.users', true, ['users', 'appeals']],
            [__('People'), __('Invites & signups'), 'ticket', 'admin.invites', true],
            [__('Events'), __('Event upload review'), 'calendar-check', 'events.index', $on('events'), ['events'], ['review' => 1]],
            [__('Events'), __('Manage attendees'), 'users-round', 'events.organizer', $on('events')],
            [__('Events'), __('Create event'), 'calendar-plus', 'events.create', $on('events')],
            // Only while editing one, so the page has its name on the phone menu bar.
            [__('Events'), __('Edit event'), 'calendar-days', 'events.edit', $request->routeIs('events.edit'), [], $request->route()?->originalParameters() ?? []],
            [__('Moderation'), __('Abuse reports'), 'flag', 'admin.reports', true, ['reports']],
            [__('Moderation'), __('Media review'), 'image', 'admin.media', true, ['media', 'media_requested']],
            [__('Moderation'), __('Story review'), 'book-open', 'admin.stories', $on('stories'), ['stories']],
            [__('Moderation'), __('Posts review'), 'message-square-text', 'admin.posts', $on('feed'), ['posts']],
            [__('Moderation'), __('Duplicate clusters'), 'copy', 'admin.media-duplicates', true],
            [__('Moderation'), __('Deleted content'), 'trash', 'admin.deleted-content', true],
            [__('Media tools'), __('Media processing'), 'images', 'admin.media-processing', true, ['processing']],
            [__('Site settings'), __('Features'), 'toggle-right', 'admin.features', true],
            [__('Site settings'), __('Appearance'), 'palette', 'admin.app-icon', true],
            [__('Site settings'), __('Static pages'), 'file-text', 'admin.pages', true],
            [__('Site settings'), __('Interests'), 'heart', 'admin.interests', $on('interests'), ['interests']],
            [__('Site settings'), __('City list'), 'map-pin', 'admin.places', $on('galleries')],
            [__('Operations'), __('Email delivery'), 'mail', 'admin.mail-deliveries', true],
            [__('Operations'), __('Views & downloads'), 'chart-column', 'admin.media-stats', true],
            [__('Operations'), __('Sign-in & admin activity'), 'scroll-text', 'admin.audit-log', true],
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
