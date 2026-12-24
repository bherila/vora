<?php

namespace App\Services;

use App\Enums\SiteFeature;
use App\Enums\SitePreference;
use App\Exceptions\SiteFeaturesConflict;
use App\Models\SiteFeatureChange;
use App\Models\User;
use App\Support\SiteFeatures;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Saves a change to the site features and preferences together with its audit
 * record, in one transaction: either both are written or neither is. Used by
 * Admin → Features and by `ops:site-features --set`.
 */
final class SiteFeatureChanges
{
    /** How many recent changes Admin → Features lists. */
    public const RECENT = 20;

    public function __construct(
        private readonly SiteFeatures $features,
        private readonly SettingsService $settings,
    ) {}

    /**
     * Apply the given values on top of the saved revision $expectedRevision.
     * Values equal to the current ones are not changes; when nothing changes,
     * nothing is written and null is returned.
     *
     * @param  array<string, bool>  $features
     * @param  array<string, string>  $preferences
     *
     * @throws SiteFeaturesConflict when the saved state is no longer $expectedRevision
     * @throws InvalidArgumentException for an unknown key, a wrong value or a missing requirement
     */
    public function apply(array $features, array $preferences, int $expectedRevision, ?User $actor, string $source): ?SiteFeatureChange
    {
        try {
            return DB::transaction(function () use ($features, $preferences, $expectedRevision, $actor, $source): ?SiteFeatureChange {
                // Compare against the stored row, not a cached copy or this
                // request's memo: the diff must describe what is replaced.
                $this->settings->forget(SiteFeatures::SETTING_KEY);
                $this->features->forgetMemo();
                if ($this->features->revision() !== $expectedRevision) {
                    throw new SiteFeaturesConflict;
                }
                $changes = $this->diff($features, $preferences);
                if ($changes === []) {
                    return null;
                }
                $this->features->save($features, $preferences, $expectedRevision);

                return SiteFeatureChange::create([
                    'user_id' => $actor?->id,
                    'revision' => $expectedRevision + 1,
                    'source' => $source,
                    'changes' => $changes,
                ]);
            });
        } finally {
            // save() clears the cached row inside the transaction; clear it
            // again once committed (or rolled back) so no reader that ran
            // meanwhile keeps the old row until the cache expires.
            $this->settings->forget(SiteFeatures::SETTING_KEY);
            $this->features->forgetMemo();
        }
    }

    /**
     * The most recent changes, newest first, with their actors.
     *
     * @return Collection<int, SiteFeatureChange>
     */
    public function recent(): Collection
    {
        return SiteFeatureChange::query()->with('actor:id,name,display_name')
            ->orderByDesc('id')->limit(self::RECENT)->get();
    }

    /**
     * @param  array<string, bool>  $features
     * @param  array<string, string>  $preferences
     * @return list<array{kind: string, key: string, from: bool|string|null, to: bool|string}>
     */
    private function diff(array $features, array $preferences): array
    {
        $currentFeatures = $this->features->all();
        $currentPreferences = $this->features->preferences();
        $changes = [];
        foreach ($features as $key => $value) {
            if (($currentFeatures[$key] ?? null) !== $value) {
                $changes[] = ['kind' => 'feature', 'key' => (string) $key, 'from' => $currentFeatures[$key] ?? null, 'to' => $value];
            }
        }
        foreach ($preferences as $key => $value) {
            if (($currentPreferences[$key] ?? null) !== $value) {
                $changes[] = ['kind' => 'preference', 'key' => (string) $key, 'from' => $currentPreferences[$key] ?? null, 'to' => $value];
            }
        }

        return $changes;
    }

    /**
     * A change as Admin → Features shows it, with plain names. A key this
     * release no longer knows keeps its stored name.
     *
     * @return array{id: int, at: string, actor: array{id: int, name: string}|null, source: string, changes: list<array{kind: string, key: string, label: string, from: string|null, to: string}>}
     */
    public static function present(SiteFeatureChange $change): array
    {
        $actor = $change->actor;

        return [
            'id' => $change->id,
            'at' => $change->created_at->toIso8601String(),
            'actor' => $actor instanceof User ? ['id' => $actor->id, 'name' => (string) ($actor->display_name ?: $actor->name)] : null,
            'source' => $change->source,
            'changes' => array_map(static function (array $row): array {
                if ($row['kind'] === 'feature') {
                    $feature = SiteFeature::tryFrom($row['key']);
                    $value = static fn (mixed $on): ?string => is_bool($on) ? ($on ? __('On') : __('Off')) : null;

                    return ['kind' => 'feature', 'key' => $row['key'], 'label' => $feature?->label() ?? $row['key'], 'from' => $value($row['from']), 'to' => (string) $value($row['to'])];
                }
                $preference = SitePreference::tryFrom($row['key']);
                $value = static fn (mixed $option): ?string => is_string($option) ? ($preference?->optionLabel($option) ?? $option) : null;

                return ['kind' => 'preference', 'key' => $row['key'], 'label' => $preference?->label() ?? $row['key'], 'from' => $value($row['from']), 'to' => (string) $value($row['to'])];
            }, $change->changes),
        ];
    }
}
