<?php

namespace App\Services\Events;

use App\Models\User;
use App\Services\SettingsService;
use App\Support\BlockGraph;
use App\Support\InstanceFeatures;
use Illuminate\Support\Collection;

class EventSettings
{
    public const FEATURED_CURATOR_IDS = 'event_featured_curator_ids';

    public function __construct(
        private readonly SettingsService $settings,
        private readonly EventAttendeeDirectory $directory,
        private readonly EventMediaQueries $queries,
        private readonly EventAccess $access,
    ) {}

    /** @return list<int> */
    public function featuredCuratorIds(): array
    {
        $value = json_decode($this->settings->get(self::FEATURED_CURATOR_IDS, '[]') ?? '[]', true);

        return is_array($value) ? array_values(array_unique(array_filter($value, fn (mixed $id): bool => is_int($id) && $id > 0))) : [];
    }

    /** @param list<int> $ids */
    public function setFeaturedCuratorIds(array $ids): void
    {
        $this->settings->set(self::FEATURED_CURATOR_IDS, json_encode(array_values(array_unique($ids)), JSON_THROW_ON_ERROR));
    }

    /** @return Collection<int, User> */
    public function featuredCurators(?User $viewer = null): Collection
    {
        if (! InstanceFeatures::enabled('favorites')) {
            return collect();
        }
        $ids = $this->featuredCuratorIds();
        $users = User::query()->active()->whereNotNull('approved_at')->whereIn('id', $ids)->get(['id', 'display_name'])->keyBy('id');

        return collect($ids)->map(fn (int $id): ?User => $users->get($id))->filter()
            ->filter(fn (User $user): bool => $viewer === null || $viewer->isAdmin() || BlockGraph::canViewIdentity($viewer, $user->id))->values();
    }

    /** @return array<string, mixed> */
    public function payload(User $viewer): array
    {
        $curators = $this->featuredCurators($viewer);
        // Name only curators this account can discover. Organizers see the
        // whole list, which the curator editor saves back.
        if (! $viewer->isAdmin() && $curators->isNotEmpty()) {
            $named = array_flip($this->directory->discoverableBy(User::query()->whereKey($curators->pluck('id')->all()), $viewer)
                ->pluck('users.id')->map(fn (mixed $id): int => (int) $id)->all());
            $curators = $curators->filter(fn (User $user): bool => isset($named[$user->id]))->values();
        }

        $reviews = $this->access->managesAny($viewer);

        return [
            'featured_curators' => $curators->map(fn (User $user): array => ['id' => $user->id, 'display_name' => $user->display_name])->all(),
            'is_admin' => $viewer->isAdmin(), 'viewer_id' => $viewer->id,
            'uploads_require_review' => ! InstanceFeatures::enabled('events') || ! $viewer->event_uploads_auto_approved,
            // Organizers see how many finished uploads wait for review: hosts, those in their own Events.
            'can_review' => $reviews,
            'pending_review_count' => $reviews ? $this->queries->awaitingReview($viewer)->count() : null,
        ];
    }
}
