<?php

namespace App\Services\Navigation;

use App\Models\User;
use App\Services\Admin\AdminMenu;
use App\Services\Auth\AgeEligibility;
use App\Support\InstanceFeatures;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The pages the Cmd+K dialog lists beside those in the site's own menus, which
 * the navbar already has: shortcuts from inside the profile, and for an
 * administrator every admin page.
 */
class PageFinder
{
    public function __construct(
        private readonly AdminMenu $adminMenu,
        private readonly AgeEligibility $eligibility,
    ) {}

    /**
     * Null where there is no dialog: signed out, or held at an account gate
     * that would send every one of these links back to itself.
     *
     * @param  array<string, int>|null  $queueCounts  as for AdminMenu::sections()
     * @return array{pages: list<array{label: string, href: string, icon: string}>, admin: list<array{label: string|null, items: list<array{id: string, label: string, href: string, icon: string, active: bool, count: int|null}>}>}|null
     */
    public function payload(Request $request, ?User $user, ?array $queueCounts): ?array
    {
        if ($user === null || ! $user->canLogin() || $user->isBanned() || $user->isDeactivated()
            || ! $user->hasVerifiedEmail() || ! $user->isApproved() || $this->eligibility->reason($user) !== null) {
            return null;
        }

        return [
            'pages' => $this->pages($user),
            'admin' => Gate::forUser($user)->allows('admin-only') ? $this->adminMenu->sections($request, $queueCounts) : [],
        ];
    }

    /** @return list<array{label: string, href: string, icon: string}> */
    private function pages(User $user): array
    {
        $on = InstanceFeatures::enabled(...);
        $pages = [];
        foreach ([
            // The upload page answers 404 with nowhere to upload to.
            [__('Upload media'), 'images', 'media.upload', $on('galleries') || $on('events') || $user->canUseLibrary()],
            [__('Edit profile'), 'circle-user', 'me.edit', $on('galleries')],
            [__('Privacy check'), 'eye-off', 'privacy-check', $on('galleries')],
            [__('New persona'), 'users-round', 'characters.create', $on('personas')],
        ] as [$label, $icon, $route, $shown]) {
            if ($shown) {
                $pages[] = ['label' => $label, 'href' => route($route, [], false), 'icon' => $icon];
            }
        }

        return $pages;
    }
}
